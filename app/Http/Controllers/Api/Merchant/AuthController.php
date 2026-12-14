<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Models\DeliveryCompany;
use App\Models\InboxNotification;
use App\Models\Membership;
use App\Models\MerchantDocument;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\MerchantTerms;
use App\Models\RelationEvent;
use App\Models\Role;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Merchant;
use App\Support\MobileToken;
use App\Support\Otp;
use App\Support\Platform;
use App\Support\Rbac;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password as PasswordRule;

/** B01, B18 (session), B19 (inscription, vérification, organisation, dossier). Jetons porteurs courts, rotation. */
class AuthController extends Controller
{
    private const ORG_TTL_HOURS = 12;

    private const ONBOARDING_TTL_HOURS = 2;

    private const PERSONAL_TTL_HOURS = 72;

    // ---------- Session ----------
    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'password' => 'required|string|max:200', 'device' => 'nullable|string|max:80', 'space' => 'nullable|in:sender']);
        $key = 'mlogin:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 20)) {
            return Platform::error('rate_limited', 'Trop de tentatives, réessayez dans quelques minutes.', 429);
        }
        RateLimiter::hit($key, 600);
        $generic = fn () => Platform::error('invalid_credentials', 'Identifiants incorrects ou compte non autorisé.', 422);
        $user = User::where('email', mb_strtolower($d['email']))->first();
        if ($user && $user->locked_until && $user->locked_until->isFuture()) {
            return Platform::error('account_locked', 'Compte temporairement verrouillé après plusieurs échecs. Réessayez plus tard.', 423);
        }
        if (! $user || ! Hash::check($d['password'], $user->password)) {
            if ($user) {
                $user->failed_logins++;
                if ($user->failed_logins >= 5) {
                    $user->locked_until = now()->addMinutes(15);
                    $user->failed_logins = 0;
                }
                $user->save();
                Platform::audit($user, 'merchant.login_failed', 'user', $user->public_id, outcome: 'failure', role: '—');
            }

            return $generic();
        }
        if ($user->status !== 'active' || ! Merchant::isMerchantUser($user)) {
            Platform::audit($user, 'merchant.login_refused_scope', 'user', $user->public_id, outcome: 'failure', role: '—');

            return $generic();
        }
        $user->failed_logins = 0;
        $user->save();
        Platform::audit($user, 'merchant.login', 'user', $user->public_id, role: '—');

        return response()->json($this->sessionFor($user, $d['device'] ?? 'app', senderOnly: ($d['space'] ?? null) === 'sender'));
    }

    /** Ouvre la bonne étape : vérification e-mail, organisation, choix, ou application. */
    private function sessionFor(User $user, string $device, ?MerchantOrganization $prefer = null, bool $senderOnly = false): array
    {
        $orgs = $this->orgs($user);
        if (! $user->email_verified_at) {
            return ['step' => 'verify', 'token' => $this->issue($user, ['onboarding'], $device)];
        }
        // application Particuliers et commerçants : espace personnel, même si le compte appartient à une organisation
        if ($orgs->isEmpty() || $senderOnly) {
            return ['step' => 'personal', 'token' => $this->issue($user, ['onboarding', 'sender'], $device), 'me' => $this->personal($user)];
        }
        $org = $prefer ?? ($orgs->count() === 1 ? $orgs->first()[1] : null);
        if (! $org) {
            return ['step' => 'select', 'token' => $this->issue($user, ['onboarding'], $device),
                'organizations' => $orgs->map(fn ($x) => ['id' => $x[1]->public_id, 'name' => $x[1]->name, 'status' => $x[1]->status, 'role' => $x[0]->role?->name])->values()];
        }

        return ['step' => $org->status === 'pending' ? 'pending' : 'ok', 'token' => $this->issue($user, ['merchant:'.$org->id, 'sender'], $device), 'me' => $this->me($user, $org)];
    }

    /** Compte personnel (sans organisation) : profil minimal pour l'application Expéditeur. */
    private function personal(User $u): array
    {
        return ['id' => $u->public_id, 'name' => $u->name, 'first_name' => $u->first_name, 'email' => $u->email, 'phone' => $u->phone, 'organization' => null, 'permissions' => []];
    }

    private function orgs(User $u)
    {
        return Membership::where(['user_id' => $u->id, 'scope' => 'merchant', 'status' => 'active'])->with('role')->get()
            ->map(fn ($m) => [$m, MerchantOrganization::find($m->scope_id)])->filter(fn ($x) => $x[1] && $x[1]->status !== 'rejected')->values();
    }

    private function issue(User $u, array $abilities, string $device): array
    {
        $ttl = match (true) {
            // compte personnel (application Particuliers et commerçants) : même durée que l'application Livreur
            $abilities === ['onboarding', 'sender'] => self::PERSONAL_TTL_HOURS,
            in_array('onboarding', $abilities, true) => self::ONBOARDING_TTL_HOURS,
            default => self::ORG_TTL_HOURS,
        };
        $t = $u->createToken('b:'.mb_substr($device, 0, 60), $abilities, MobileToken::expiry($device, $ttl));

        return ['value' => $t->plainTextToken, 'expires_at' => $t->accessToken->expires_at];
    }

    public function select(Request $r)
    {
        $d = $r->validate(['organization' => 'required|uuid']);
        $org = MerchantOrganization::where('public_id', $d['organization'])->firstOrFail();
        $ok = Membership::where(['user_id' => $r->user()->id, 'scope' => 'merchant', 'scope_id' => $org->id, 'status' => 'active'])->exists();
        if (! $ok || $org->status === 'rejected') {
            throw new DomainError('not_found', 'Ressource introuvable.', 404);
        }
        $device = str_replace('b:', '', $r->user()->currentAccessToken()->name);
        $r->user()->currentAccessToken()->delete();

        return response()->json($this->sessionFor($r->user(), $device, $org));
    }

    /** Rotation : l'ancien jeton est supprimé, un nouveau est émis avec les mêmes capacités. */
    public function refresh(Request $r)
    {
        $t = $r->user()->currentAccessToken();
        $abilities = $t->abilities;
        $device = str_replace('b:', '', $t->name);
        // l'ancien jeton reste valable 10 min : une réponse perdue (réseau coupé) ne déconnecte pas
        $t->forceFill(['expires_at' => now()->addMinutes(10)])->save();

        return response()->json(['token' => $this->issue($r->user(), $abilities, $device)]);
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()->delete();
        Platform::audit($r->user(), 'merchant.logout', 'user', $r->user()->public_id, role: $r->attributes->get('merchant_role'));

        return response()->json(['ok' => true]);
    }

    public function forgot(Request $r)
    {
        return app(\App\Http\Controllers\Api\AuthController::class)->forgot($r);
    }

    public function show(Request $r)
    {
        return response()->json($this->me($r->user(), Merchant::org($r)));
    }

    public function me(User $u, MerchantOrganization $org): array
    {
        $m = Membership::where(['user_id' => $u->id, 'scope' => 'merchant', 'scope_id' => $org->id, 'status' => 'active'])->with('role')->first();

        return [
            'user' => ['id' => $u->public_id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'role' => $m?->role?->name, 'role_key' => $m?->role?->key,
                'permissions' => Rbac::permissionsOf($u, 'merchant', $org->id), 'preferences' => $this->prefs($u)],
            'organization' => ['id' => $org->public_id, 'name' => $org->name, 'status' => $org->status, 'activity' => $org->activity, 'city' => $org->city],
            'carriers' => $this->relations($org),
            'unread' => InboxNotification::where('user_id', $u->id)->whereNull('read_at')->where('link', 'like', 'b:'.$org->id.':%')->count(),
            'organizations' => $this->orgs($u)->count(),
        ];
    }

    public static function relations(MerchantOrganization $org): array
    {
        return MerchantRelation::where('merchant_id', $org->id)->with('company:id,public_id,trade_name,city,status')->get()->map(function ($rel) {
            $t = $rel->status === 'approved' ? MerchantTerms::where(['relation_id' => $rel->id, 'version' => $rel->current_terms_version, 'status' => 'approved'])->first() : null;

            return ['id' => $rel->company->public_id, 'name' => $rel->company->trade_name, 'city' => $rel->company->city, 'status' => $rel->status, 'reason' => $rel->decision_reason,
                'terms' => $t ? ['version' => $t->version, 'billing_mode' => $t->billing_mode, 'credit_limit_xof' => (int) $t->credit_limit_xof, 'services' => $t->services, 'cod_enabled' => (bool) $t->cod_enabled,
                    'cod_limit_xof' => (int) $t->cod_limit_xof, 'cod_fee_bps' => (int) $t->cod_fee_bps, 'payout_frequency' => $t->payout_frequency] : null,
                'usable' => $rel->status === 'approved' && $t && $rel->company->status === 'approved'];
        })->values()->all();
    }

    private function prefs(User $u): array
    {
        $p = $u->preferences ?? [];

        return ['notify_shipment' => $p['notify_shipment'] ?? true, 'notify_incident' => $p['notify_incident'] ?? true, 'notify_invoice' => $p['notify_invoice'] ?? true, 'notify_cod' => $p['notify_cod'] ?? true,
            'notify_support' => $p['notify_support'] ?? true, 'email_summary' => $p['email_summary'] ?? false, 'language' => 'fr'];
    }

    public function updatePreferences(Request $r)
    {
        $d = $r->validate(['notify_shipment' => 'required|boolean', 'notify_incident' => 'required|boolean', 'notify_invoice' => 'required|boolean', 'notify_cod' => 'required|boolean',
            'notify_support' => 'required|boolean', 'email_summary' => 'required|boolean', 'language' => 'required|in:fr']);
        $u = $r->user();
        $u->preferences = array_merge($u->preferences ?? [], $d);
        $u->save();
        Merchant::audit($r, 'merchant.preferences_updated', 'user', $u->public_id, after: $d);

        return response()->json(['data' => $this->prefs($u)]);
    }

    public function updateProfile(Request $r)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'phone' => ['nullable', 'regex:/^\+225\d{10}$/']], ['phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.']);
        $r->user()->update($d);

        return response()->json(['ok' => true]);
    }

    // ---------- Notifications B17 ----------
    public function notifications(Request $r)
    {
        $q = InboxNotification::where('user_id', $r->user()->id)->where('link', 'like', 'b:'.Merchant::id($r).':%')
            ->when($r->query('type'), fn ($w, $t) => $w->where('type', $t))->when($r->query('unread'), fn ($w) => $w->whereNull('read_at'));
        $rows = (clone $q)->latest('id')->paginate(Platform::perPage($r));

        return response()->json(['unread' => InboxNotification::where('user_id', $r->user()->id)->where('link', 'like', 'b:'.Merchant::id($r).':%')->whereNull('read_at')->count(),
            'data' => collect($rows->items())->map(fn ($n) => ['id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'body' => $n->body, 'link' => preg_replace('/^b:\d+:/', '', (string) $n->link) ?: null, 'read_at' => $n->read_at, 'created_at' => $n->created_at]),
            'meta' => ['page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()]]);
    }

    public function readNotifications(Request $r)
    {
        $d = $r->validate(['id' => 'nullable|integer']);
        InboxNotification::where('user_id', $r->user()->id)->where('link', 'like', 'b:'.Merchant::id($r).':%')->whereNull('read_at')
            ->when($d['id'] ?? null, fn ($q, $id) => $q->whereKey($id))->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    // ---------- B19 inscription ----------
    public function register(Request $r)
    {
        $d = $r->validate([
            'first_name' => 'required_without:name|nullable|string|max:80', 'last_name' => 'required_without:name|nullable|string|max:80',
            'name' => 'required_without:first_name|nullable|string|max:120', 'email' => 'required|email|max:190', 'phone' => ['required', 'regex:/^\+225\d{10}$/'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()], 'accept_terms' => 'accepted', 'device' => 'nullable|string|max:80',
        ], ['phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.', 'accept_terms.accepted' => 'Acceptez les conditions d\'utilisation.']);
        $key = 'mreg:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return Platform::error('rate_limited', 'Trop de demandes, réessayez plus tard.', 429);
        }
        RateLimiter::hit($key, 3600);
        if (User::where('email', mb_strtolower($d['email']))->exists()) {
            return Platform::error('email_taken', 'Un compte existe déjà avec cette adresse : connectez-vous ou réinitialisez le mot de passe.', 409, ['fields' => ['email' => ['Adresse déjà utilisée.']]]);
        }
        $name = trim(($d['first_name'] ?? '').' '.($d['last_name'] ?? '')) ?: $d['name'];
        // D25 : compte expéditeur personnel ; l'organisation professionnelle reste facultative
        $user = User::create(['name' => $name, 'first_name' => $d['first_name'] ?? null, 'last_name' => $d['last_name'] ?? null, 'email' => mb_strtolower($d['email']), 'phone' => $d['phone'], 'password' => $d['password'], 'status' => 'active',
            'preferences' => ['onboarding' => 'sender', 'terms_accepted_at' => now()->toIso8601String()]]);
        Platform::audit($user, 'merchant.registered', 'user', $user->public_id, role: '—');
        $sent = Otp::send($user, 'register');

        return response()->json(['step' => 'verify', 'token' => $this->issue($user, ['onboarding'], $d['device'] ?? 'app'), 'code' => $sent], 201);
    }

    public function resend(Request $r)
    {
        if ($r->user()->email_verified_at) {
            throw DomainError::conflict('already_verified', 'Adresse déjà vérifiée.');
        }

        return response()->json(['code' => Otp::send($r->user(), 'register')]);
    }

    public function verify(Request $r)
    {
        $d = $r->validate(['code' => 'required|digits:6', 'space' => 'nullable|in:sender']);
        $u = $r->user();
        if (! $u->email_verified_at) {
            Otp::check($u, 'register', $d['code']);
            $u->email_verified_at = now();
            $u->save();
            Platform::audit($u, 'merchant.email_verified', 'user', $u->public_id, role: '—');
        }

        if ($this->orgs($u)->isEmpty() || ($d['space'] ?? null) === 'sender') {
            // compte personnel prêt : nouveau jeton avec la capacité « sender » (D25)
            return response()->json(['step' => 'personal', 'token' => $this->issue($u, ['onboarding', 'sender'], 'app'), 'me' => $this->personal($u)]);
        }

        return response()->json(['step' => 'pending']);
    }

    /** Transporteurs approuvés auprès desquels demander une relation commerciale. */
    public function carriers(Request $r)
    {
        return response()->json(['data' => DeliveryCompany::where('status', 'approved')->where('source', '!=', 'platform')->orderBy('trade_name')->get(['public_id', 'trade_name', 'city', 'zones'])
            ->map(fn ($c) => ['id' => $c->public_id, 'name' => $c->trade_name, 'city' => $c->city, 'zones' => $c->zones])]);
    }

    private function orgRules(): array
    {
        return ['name' => 'required|string|max:160', 'activity' => 'required|string|max:120', 'city' => 'required|string|max:80', 'address' => 'required|string|max:255',
            'registration_number' => 'nullable|string|max:80', 'contact_name' => 'required|string|max:120', 'contact_email' => 'required|email|max:190',
            'contact_phone' => ['required', 'regex:/^\+225\d{10}$/'], 'billing_email' => 'nullable|email|max:190', 'carriers' => 'required|array|min:1|max:5', 'carriers.*' => 'uuid'];
    }

    /** Crée (ou corrige) l'organisation, le membership propriétaire et les demandes de relation. */
    public function saveOrganization(Request $r)
    {
        $u = $r->user();
        if (! $u->email_verified_at) {
            throw DomainError::forbidden('email_unverified', 'Vérifiez d\'abord votre adresse e-mail.');
        }
        $d = $r->validate($this->orgRules(), ['contact_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.']);
        $companies = DeliveryCompany::where('status', 'approved')->where('source', '!=', 'platform')->whereIn('public_id', $d['carriers'])->get();
        if ($companies->count() !== count(array_unique($d['carriers']))) {
            throw DomainError::rule('carrier_unavailable', 'Transporteur indisponible.');
        }
        $profile = collect($d)->only(['name', 'activity', 'city', 'address', 'registration_number', 'contact_name', 'contact_email', 'contact_phone', 'billing_email'])->all();
        $org = DB::transaction(function () use ($r, $u, $profile, $companies) {
            $org = $r->attributes->get('merchant');
            if ($org) {
                Merchant::requirePerm($r, 'organization.manage');
                $org = MerchantOrganization::whereKey($org->id)->lockForUpdate()->first();
                if (! in_array($org->status, ['pending'], true)) {
                    throw DomainError::conflict('organization_locked', 'Organisation déjà validée : modifiez-la depuis le compte.');
                }
                $org->update($profile);
            } else {
                $org = MerchantOrganization::create($profile + ['status' => 'pending', 'created_by' => $u->id, 'billing_name' => $profile['name'], 'billing_address' => $profile['address'], 'billing_contact' => $profile['contact_name'], 'billing_phone' => $profile['contact_phone']]);
                Rbac::syncMerchant($org->id);
                Membership::create(['user_id' => $u->id, 'scope' => 'merchant', 'scope_id' => $org->id, 'status' => 'active',
                    'role_id' => Role::where(['scope' => 'merchant', 'scope_id' => $org->id, 'key' => 'merchant_owner'])->value('id')]);
            }
            foreach ($companies as $c) {
                $rel = MerchantRelation::firstOrCreate(['company_id' => $c->id, 'merchant_id' => $org->id], ['status' => 'draft', 'source' => 'merchant']);
                if ($rel->wasRecentlyCreated) {
                    RelationEvent::create(['relation_id' => $rel->id, 'type' => 'requested', 'body' => 'Demande de relation créée par le commerçant', 'actor_id' => $u->id]);
                }
            }

            return $org;
        });
        Platform::audit($u, 'merchant.organization_saved', 'merchant', $org->public_id, after: ['name' => $org->name], role: 'Propriétaire commerçant');
        $device = str_replace('b:', '', $u->currentAccessToken()->name);
        $u->currentAccessToken()->delete();

        return response()->json(['organization' => ['id' => $org->public_id, 'status' => $org->status], 'token' => $this->issue($u, ['merchant:'.$org->id], $device)], 201);
    }

    public function onboarding(Request $r)
    {
        $org = $r->attributes->get('merchant');
        $u = $r->user();
        if (! $org) {
            // compte vérifié sans organisation : espace personnel d'expédition (D25), compte professionnel facultatif
            return response()->json(['step' => $u->email_verified_at ? 'personal' : 'verify', 'user' => ['name' => $u->name, 'email' => Platform::mask($u->email)],
                'me' => $u->email_verified_at ? $this->personal($u) : null]);
        }
        $docs = MerchantDocument::where('merchant_id', $org->id)->latest('id')->get()->map(fn ($x) => ['id' => $x->public_id, 'type' => $x->type, 'name' => $x->original_name, 'size' => $x->size, 'created_at' => $x->created_at]);
        $rels = self::relations($org);
        $required = MerchantRelation::where('merchant_id', $org->id)->get()->flatMap(fn ($rel) => MerchantTerms::where('relation_id', $rel->id)->latest('version')->value('required_documents') ?? [])->unique()->values();
        $step = match (true) {
            $org->status === 'active' && collect($rels)->contains('usable', true) => 'approved',
            collect($rels)->contains(fn ($x) => in_array($x['status'], ['needs_info', 'rejected'], true)) => 'correction',
            (bool) $org->submitted_at => 'pending',
            default => 'documents',
        };

        return response()->json(['step' => $step, 'organization' => collect($org->only(['name', 'activity', 'city', 'address', 'registration_number', 'contact_name', 'contact_email', 'contact_phone', 'billing_email', 'status', 'submitted_at']))->put('id', $org->public_id),
            'documents' => $docs, 'required_documents' => $required, 'carriers' => $rels]);
    }

    public function uploadDocument(Request $r)
    {
        $org = Merchant::org($r);
        Merchant::requirePerm($r, 'organization.manage');
        $d = $r->validate(['type' => 'required|in:registry,identity,tax,address,other', 'file' => 'required|file|max:'.config('donigo.documents_max_kb').'|mimes:'.implode(',', config('donigo.documents_mimes'))]);
        if (MerchantDocument::where('merchant_id', $org->id)->count() >= 20) {
            throw DomainError::rule('too_many_documents', 'Nombre maximal de pièces atteint.');
        }
        $f = $d['file'];
        $doc = MerchantDocument::create(['merchant_id' => $org->id, 'type' => $d['type'], 'path' => $f->store('merchant-docs/'.$org->id, 'local'), 'original_name' => mb_substr($f->getClientOriginalName(), 0, 180),
            'mime' => $f->getMimeType(), 'size' => $f->getSize(), 'uploaded_by' => $r->user()->id]);
        Merchant::audit($r, 'merchant.document_uploaded', 'merchant_document', $doc->public_id, after: ['type' => $doc->type]);

        return response()->json(['data' => ['id' => $doc->public_id, 'type' => $doc->type, 'name' => $doc->original_name]], 201);
    }

    public function deleteDocument(Request $r, string $id)
    {
        $org = Merchant::org($r);
        Merchant::requirePerm($r, 'organization.manage');
        $doc = MerchantDocument::where(['merchant_id' => $org->id, 'public_id' => $id])->firstOrFail();
        if ($org->submitted_at && $org->status !== 'pending') {
            throw DomainError::conflict('document_locked', 'Pièce rattachée à un dossier validé.');
        }
        Storage::disk('local')->delete($doc->path);
        $doc->delete();

        return response()->json(['ok' => true]);
    }

    /** Soumet (ou resoumet après correction) les demandes de relation aux transporteurs. */
    public function submit(Request $r)
    {
        $org = Merchant::org($r);
        Merchant::requirePerm($r, 'organization.manage');
        if (! MerchantDocument::where('merchant_id', $org->id)->exists()) {
            throw DomainError::rule('documents_missing', 'Ajoutez au moins une pièce justificative.');
        }
        $rels = MerchantRelation::where('merchant_id', $org->id)->whereIn('status', ['draft', 'needs_info'])->get();
        if ($rels->isEmpty() && $org->submitted_at) {
            throw DomainError::conflict('already_submitted', 'Dossier déjà transmis.');
        }
        DB::transaction(function () use ($r, $org, $rels) {
            $org->update(['submitted_at' => now()]);
            foreach ($rels as $rel) {
                $rel->update(['status' => 'pending', 'decision_reason' => null]);
                RelationEvent::create(['relation_id' => $rel->id, 'type' => 'submitted', 'body' => 'Dossier transmis par le commerçant', 'actor_id' => $r->user()->id]);
                Tenant::notify($rel->company_id, 'merchants.approve', 'merchant', 'Nouvelle demande commerçant : '.$org->name, '/pro/commercants/'.$rel->public_id, 'rel-req:'.$rel->id.':'.now()->timestamp);
                Platform::emit('merchant.relation_requested', 'merchant', $org->public_id, $rel->company_id);
            }
        });
        Merchant::audit($r, 'merchant.submitted', 'merchant', $org->public_id);

        return response()->json(['ok' => true, 'step' => 'pending']);
    }
}
