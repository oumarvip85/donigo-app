<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Api\Platform\PartnerController;
use App\Http\Controllers\Controller;
use App\Models\CompanyDocument;
use App\Models\DeliveryCompany;
use App\Models\InboxNotification;
use App\Models\Membership;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Otp;
use App\Support\Platform;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * W06 / S26 — candidature en ligne d'une entreprise de livraison.
 * Le demandeur crée son compte et un dossier brouillon, vérifie son e-mail, dépose ses pièces dans cet espace privé
 * puis soumet. Aucun accès à la gestion logistique (D) avant approbation par l'administration.
 */
class ApplicationController extends Controller
{
    public const OPEN = ['draft', 'needs_info', 'pending', 'rejected'];

    public function register(Request $r)
    {
        $d = $r->validate(PartnerController::companyRules() + [
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190',
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()],
            'accept_terms' => 'accepted',
        ], PartnerController::MESSAGES + ['accept_terms.accepted' => 'Acceptez les conditions d\'utilisation.']);
        $key = 'preg:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return Platform::error('rate_limited', 'Trop de demandes, réessayez plus tard.', 429);
        }
        RateLimiter::hit($key, 3600);
        $email = mb_strtolower($d['email']);
        if (User::where('email', $email)->exists()) {
            return Platform::error('email_taken', 'Un compte existe déjà avec cette adresse : connectez-vous ou réinitialisez le mot de passe.', 422, ['fields' => ['email' => ['Adresse déjà utilisée : connectez-vous.']]]);
        }
        $d = PartnerController::normalize($d);
        [$user, $company] = DB::transaction(function () use ($d, $email) {
            $user = User::create(['name' => $d['name'], 'email' => $email, 'phone' => $d['contact_phone'], 'password' => $d['password'], 'status' => 'active',
                'preferences' => ['onboarding' => 'partner', 'terms_accepted_at' => now()->toIso8601String()]]);
            $company = DeliveryCompany::create([
                'legal_name' => $d['legal_name'], 'trade_name' => $d['trade_name'], 'registration_number' => $d['registration_number'] ?? null, 'tax_id' => $d['tax_id'] ?? null,
                'city' => $d['city'], 'zones' => $d['zones'] ?? [], 'contact_name' => $d['name'], 'contact_email' => $email, 'contact_phone' => $d['contact_phone'],
                'status' => 'draft', 'source' => 'self', 'created_by' => $user->id,
            ]);
            Platform::audit($user, 'partner.application_created', 'delivery_company', $company->public_id, after: $company->only(['trade_name', 'city']), companyId: $company->id, role: '—');

            return [$user, $company];
        });
        $user->refresh(); // valeurs par défaut de la base (version de session)
        $this->open($r, $user, $company);
        try {
            $sent = Otp::send($user, 'register');
        } catch (DomainError $e) {
            $sent = null; // compte créé : le code pourra être renvoyé depuis l'espace candidature
        }

        return response()->json(['step' => 'verify', 'code' => $sent, 'application' => $this->detail($company->fresh(), $user)], 201);
    }

    /** Candidature ouverte par le demandeur, utilisée par la connexion tenant quand aucun espace n'est actif. */
    public static function pendingFor(User $u): ?DeliveryCompany
    {
        return DeliveryCompany::where(['created_by' => $u->id, 'source' => 'self'])->whereIn('status', self::OPEN)->latest('id')->first();
    }

    public function open(Request $r, User $u, DeliveryCompany $c): void
    {
        Auth::guard('web')->login($u);
        $r->session()->regenerate();
        $r->session()->forget(['platform_mfa', 'sv', 'tenant_id', 'tenant_sv', 'tenant_pending']);
        $r->session()->put('applicant', ['uid' => $u->id, 'cid' => $c->id, 'sv' => $u->session_version]);
    }

    public function show(Request $r)
    {
        [$u, $c] = $this->current($r);

        return response()->json(['data' => $this->detail($c, $u)]);
    }

    public function verify(Request $r)
    {
        [$u, $c] = $this->current($r);
        $d = $r->validate(['code' => 'required|digits:6']);
        if (! $u->email_verified_at) {
            Otp::check($u, 'register', $d['code']);
            $u->email_verified_at = now();
            $u->save();
            Platform::audit($u, 'partner.application_email_verified', 'user', $u->public_id, companyId: $c->id, role: '—');
        }

        return response()->json(['data' => $this->detail($c->fresh(), $u)]);
    }

    public function resend(Request $r)
    {
        [$u] = $this->current($r);
        if ($u->email_verified_at) {
            throw DomainError::conflict('already_verified', 'Adresse déjà vérifiée.');
        }

        return response()->json(['code' => Otp::send($u, 'register')]);
    }

    public function update(Request $r)
    {
        [$u, $c] = $this->current($r);
        $this->editable($c);
        $d = $r->validate(PartnerController::companyRules($c) + ['version' => 'required|integer'], PartnerController::MESSAGES);
        $d = PartnerController::normalize($d);
        unset($d['version']);
        DB::transaction(function () use ($c, $d, $r, $u) {
            $fresh = DeliveryCompany::lockForUpdate()->find($c->id);
            if ($fresh->version !== (int) $r->version) {
                throw DomainError::conflict('version_conflict', 'Le dossier a été modifié entre-temps. Rechargez la page.');
            }
            $before = $fresh->only(array_keys($d));
            $fresh->fill($d + ['zones' => $d['zones'] ?? []]);
            $fresh->version++;
            $fresh->save();
            Platform::audit($u, 'partner.application_updated', 'delivery_company', $fresh->public_id, $before, $fresh->only(array_keys($d)), companyId: $fresh->id, role: '—');
        });

        return response()->json(['data' => $this->detail($c->fresh(), $u)]);
    }

    public function uploadDocument(Request $r)
    {
        [$u, $c] = $this->current($r);
        $this->editable($c);
        $this->verified($u);
        $doc = PartnerController::storeDocument($c, $r, $u);
        Platform::audit($u, 'partner.document_added', 'company_document', $doc->public_id, after: ['type' => $doc->type, 'name' => $doc->original_name], companyId: $c->id, role: '—');

        return response()->json(['data' => $this->detail($c->fresh(), $u)], 201);
    }

    public function deleteDocument(Request $r, string $document)
    {
        [$u, $c] = $this->current($r);
        $this->editable($c);
        $doc = CompanyDocument::where(['company_id' => $c->id, 'public_id' => $document])->firstOrFail();
        Storage::disk('local')->delete($doc->path);
        Platform::audit($u, 'partner.document_removed', 'company_document', $doc->public_id, ['type' => $doc->type, 'name' => $doc->original_name], companyId: $c->id, role: '—');
        $doc->delete();

        return response()->json(['data' => $this->detail($c->fresh(), $u)]);
    }

    public function downloadDocument(Request $r, string $document)
    {
        [, $c] = $this->current($r);
        $doc = CompanyDocument::where(['company_id' => $c->id, 'public_id' => $document])->firstOrFail();

        return Storage::disk('local')->response($doc->path, $doc->original_name, [
            'Content-Type' => $doc->mime, 'Cache-Control' => 'private, no-store', 'Content-Disposition' => 'inline; filename="'.addslashes($doc->original_name).'"',
        ]);
    }

    public function submit(Request $r)
    {
        [$u, $c] = $this->current($r);
        $this->editable($c);
        $this->verified($u);
        $r->validate(['version' => 'required|integer']);
        if ($missing = PartnerController::missing($c)) {
            throw new DomainError('incomplete', 'Dossier incomplet : '.implode(', ', $missing).'.', 422);
        }
        DB::transaction(function () use ($c, $u, $r) {
            $fresh = DeliveryCompany::lockForUpdate()->find($c->id);
            if ($fresh->version !== (int) $r->version) {
                throw DomainError::conflict('version_conflict', 'Le dossier a été modifié entre-temps. Rechargez la page.');
            }
            $before = $fresh->only(['status']);
            $fresh->fill(['status' => 'pending', 'submitted_at' => now()]);
            $fresh->version++;
            $fresh->save();
            $fresh->decisions()->create(['decision' => 'submitted', 'actor_id' => $u->id]);
            Platform::audit($u, 'partner.submitted', 'delivery_company', $fresh->public_id, $before, ['status' => 'pending'], companyId: $fresh->id, role: '—');
            Platform::emit('company.pending', 'delivery_company', $fresh->public_id, $fresh->id, ['status' => 'pending']);
            $reviewers = Membership::where('scope', 'platform')->where('status', 'active')->with('user', 'role.permissions')->get()
                ->filter(fn ($m) => $m->role->permissions->contains('key', 'partners.approve') && $m->user?->status === 'active');
            foreach ($reviewers as $m) {
                InboxNotification::firstOrCreate(['dedupe_key' => 'app:'.$fresh->public_id.':'.$fresh->version.':'.$m->user_id],
                    ['user_id' => $m->user_id, 'type' => 'partner', 'title' => 'Nouvelle candidature : '.$fresh->trade_name, 'body' => $fresh->city, 'link' => '/admin/partenaires/'.$fresh->public_id.'/approbation']);
            }
        });

        return response()->json(['data' => $this->detail($c->fresh(), $u)]);
    }

    public function logout(Request $r)
    {
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------

    /** Demandeur et dossier issus de la session uniquement ; revérifiés à chaque requête. */
    private function current(Request $r): array
    {
        $s = $r->session()->get('applicant');
        $u = Auth::guard('web')->user();
        $c = $s ? DeliveryCompany::find($s['cid']) : null;
        if (! $s || ! $u || $u->id !== $s['uid'] || $u->status !== 'active' || (int) $u->session_version !== (int) $s['sv']
            || ! $c || $c->created_by !== $u->id || $c->source !== 'self') {
            throw new DomainError('unauthenticated', 'Session requise.', 401);
        }
        if (! in_array($c->status, self::OPEN, true)) {
            // candidature approuvée ou suspendue : l'espace de gestion prend le relais
            throw new DomainError('application_closed', 'Votre candidature a été traitée : connectez-vous à votre espace de gestion.', 409);
        }

        return [$u, $c];
    }

    private function editable(DeliveryCompany $c): void
    {
        if (! in_array($c->status, ['draft', 'needs_info'], true)) {
            throw DomainError::rule('not_editable', $c->status === 'pending' ? 'Dossier en cours d\'examen : il ne peut plus être modifié.' : 'Ce dossier ne peut plus être modifié.');
        }
    }

    private function verified(User $u): void
    {
        if (! $u->email_verified_at) {
            throw DomainError::rule('email_unverified', 'Vérifiez d\'abord votre adresse e-mail avec le code reçu.');
        }
    }

    private function detail(DeliveryCompany $c, User $u): array
    {
        $reason = $c->decisions()->whereIn('decision', ['needs_info', 'rejected'])->latest('id')->first();

        return [
            'id' => $c->public_id, 'status' => $c->status, 'version' => $c->version,
            'legal_name' => $c->legal_name, 'trade_name' => $c->trade_name, 'registration_number' => $c->registration_number, 'tax_id' => $c->tax_id,
            'city' => $c->city, 'zones' => $c->zones ?? [], 'contact_phone' => $c->contact_phone,
            'applicant' => ['name' => $u->name, 'email' => $u->email, 'email_verified' => (bool) $u->email_verified_at],
            'document_types' => Settings::get('partners')['document_types'],
            'documents' => $c->documents()->get()->map(fn ($d) => ['id' => $d->public_id, 'type' => $d->type, 'name' => $d->original_name, 'size' => $d->size, 'at' => $d->created_at]),
            'missing' => in_array($c->status, ['draft', 'needs_info'], true) ? PartnerController::missing($c) : [],
            'reason' => in_array($c->status, ['needs_info', 'rejected'], true) ? $reason?->reason : null,
            'submitted_at' => $c->submitted_at,
        ];
    }
}
