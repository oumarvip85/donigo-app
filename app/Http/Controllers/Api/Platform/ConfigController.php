<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DeliveryCompany;
use App\Models\IntegrationConfig;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\ParcelTemplate;
use App\Models\Permission;
use App\Models\PlatformSetting;
use App\Models\Promotion;
use App\Models\Role;
use App\Models\SystemHealthCheck;
use App\Models\SystemIncident;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Health;
use App\Support\Integrations;
use App\Support\Platform;
use App\Support\AppConfig;
use App\Support\Settings;
use App\Support\Sms;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** S10 équipe, S11 journal, S12 système, S13 paramètres, S22 gabarits, S23 promotions. */
class ConfigController extends Controller
{
    // ---------------- S10 ----------------
    public function team(Request $r)
    {
        $members = Membership::where('scope', 'platform')->with(['user', 'role'])->orderByDesc('status')->get()->map(fn ($m) => [
            'id' => $m->id, 'user_id' => $m->user->public_id, 'name' => $m->user->name, 'email' => $r->user()->hasPlatformPermission('team.manage') ? $m->user->email : $m->user->maskedEmail(),
            'role' => $m->role->name, 'role_key' => $m->role->key, 'role_id' => $m->role_id, 'scope' => 'Plateforme', 'last_login_at' => $m->user->last_login_at,
            'mfa' => (bool) $m->user->totp_confirmed_at, 'status' => $m->status, 'is_self' => $m->user_id === $r->user()->id,
        ]);
        $roles = Role::where('scope', 'platform')->with('permissions:id,key')->orderByDesc('rank')->get()->map(fn ($x) => ['id' => $x->id, 'key' => $x->key, 'name' => $x->name, 'rank' => $x->rank, 'system' => $x->is_system, 'permissions' => $x->permissions->pluck('key')]);
        $invites = Invitation::where('scope', 'platform')->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->with('role')->get()->map(fn ($i) => ['id' => $i->public_id, 'email' => $i->email, 'role' => $i->role->name, 'expires_at' => $i->expires_at]);

        return response()->json(['members' => $members, 'roles' => $roles, 'invitations' => $invites, 'permissions' => Permission::where('scope', 'platform')->orderBy('module')->get(['key', 'module', 'label'])]);
    }

    public function invite(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'name' => 'nullable|string|max:120', 'role_id' => 'required|integer']);
        $role = Role::where('scope', 'platform')->findOrFail($d['role_id']);
        $this->guardRank($r->user(), $role);
        $email = mb_strtolower($d['email']);
        if (User::where('email', $email)->whereHas('memberships', fn ($q) => $q->where('scope', 'platform')->where('status', 'active'))->exists()) {
            throw ValidationHelper::fail('email', 'Cette personne est déjà membre.');
        }
        $token = Str::random(48);
        $inv = DB::transaction(function () use ($email, $d, $role, $token, $r) {
            Invitation::where(['scope' => 'platform', 'email' => $email])->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return Invitation::create(['email' => $email, 'name' => $d['name'] ?? null, 'scope' => 'platform', 'role_id' => $role->id, 'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHours((int) Settings::get('security')['invitation_ttl_hours']), 'invited_by' => $r->user()->id]);
        });
        $link = url('/invitation/'.$token);
        $mailed = false;
        if (! in_array(config('mail.default'), ['log', 'array'], true)) {
            try {
                Mail::raw("Vous êtes invité(e) à rejoindre l'administration de ".config('donigo.brand_name')." (rôle : {$role->name}).\nLien personnel, à usage unique : {$link}", fn ($m) => $m->to($email)->subject('Invitation administration'));
                $mailed = true;
            } catch (\Throwable $e) {
                report($e);
            }
        }
        Platform::audit($r->user(), 'team.invited', 'invitation', $inv->public_id, after: ['email' => $email, 'role' => $role->key, 'mailed' => $mailed]);

        return response()->json(['data' => ['link' => $link, 'mailed' => $mailed, 'expires_at' => $inv->expires_at]], 201);
    }

    public function revokeInvitation(Request $r, Invitation $invitation)
    {
        abort_unless($invitation->scope === 'platform', 404);
        $invitation->update(['revoked_at' => now()]);
        Platform::audit($r->user(), 'team.invitation_revoked', 'invitation', $invitation->public_id);

        return response()->json(['ok' => true]);
    }

    public function updateMember(Request $r, Membership $membership)
    {
        abort_unless($membership->scope === 'platform', 404);
        $d = $r->validate(['role_id' => 'nullable|integer', 'action' => 'required|in:change_role,revoke,reactivate']);
        $actor = $r->user();
        if ($membership->user_id === $actor->id) {
            throw DomainError::forbidden('self_change', 'Vous ne pouvez pas modifier votre propre accès.');
        }
        $this->guardRank($actor, $membership->role);
        DB::transaction(function () use ($membership, $d, $actor) {
            $m = Membership::lockForUpdate()->with('role')->find($membership->id);
            $before = ['role' => $m->role->key, 'status' => $m->status];
            if ($d['action'] === 'change_role') {
                $role = Role::where('scope', 'platform')->findOrFail($d['role_id']);
                $this->guardRank($actor, $role);
                $this->guardLastOwner($m, $role->key === 'owner');
                $m->role_id = $role->id;
            } elseif ($d['action'] === 'revoke') {
                $this->guardLastOwner($m, false);
                $m->status = 'revoked';
                $m->revoked_at = now();
            } else {
                $m->status = 'active';
                $m->revoked_at = null;
            }
            $m->save();
            User::whereKey($m->user_id)->increment('session_version'); // invalide les sessions ouvertes
            Platform::audit($actor, 'team.'.$d['action'], 'membership', $m->id, $before, ['role' => $m->fresh('role')->role->key, 'status' => $m->status]);
        });

        return $this->team($r);
    }

    public function saveRole(Request $r, ?Role $role = null)
    {
        $d = $r->validate(['name' => 'required|string|max:80', 'permissions' => 'required|array|min:1', 'permissions.*' => 'string|exists:permissions,key']);
        if ($role && ($role->is_system || $role->scope !== 'platform')) {
            throw DomainError::forbidden('system_role', 'Les rôles système ne sont pas modifiables.');
        }
        $mine = $r->user()->permissionsFor('platform');
        if ($extra = array_diff($d['permissions'], $mine)) {
            throw DomainError::forbidden('escalation', 'Vous ne pouvez pas accorder des droits que vous ne détenez pas : '.implode(', ', $extra));
        }
        $myRank = $r->user()->platformMembership()->role->rank;
        $role = DB::transaction(function () use ($d, $role, $myRank, $r) {
            $role ??= Role::create(['scope' => 'platform', 'key' => 'custom_'.Str::lower(Str::random(8)), 'name' => $d['name'], 'rank' => max(1, min($myRank - 1, 70)), 'is_system' => false]);
            $role->update(['name' => $d['name']]);
            $role->permissions()->sync(Permission::whereIn('key', $d['permissions'])->pluck('id'));
            User::whereIn('id', Membership::where('role_id', $role->id)->pluck('user_id'))->increment('session_version');
            Platform::audit($r->user(), 'team.role_saved', 'role', $role->id, after: ['name' => $d['name'], 'permissions' => $d['permissions']]);

            return $role;
        });

        return response()->json(['data' => ['id' => $role->id]], 201);
    }

    private function guardRank(User $actor, Role $target): void
    {
        $mine = $actor->platformMembership()?->role;
        if (! $mine) {
            throw DomainError::forbidden('forbidden', 'Accès refusé.');
        }
        if ($mine->key !== 'owner' && $target->rank >= $mine->rank) {
            throw DomainError::forbidden('escalation', 'Vous ne pouvez pas attribuer ou modifier un rôle de niveau égal ou supérieur au vôtre.');
        }
    }

    private function guardLastOwner(Membership $m, bool $staysOwner): void
    {
        if ($m->role->key === 'owner' && ! $staysOwner) {
            $owners = Membership::where('role_id', $m->role_id)->where('status', 'active')->count();
            if ($owners <= 1) {
                throw DomainError::conflict('last_owner', 'Impossible de retirer le dernier propriétaire.');
            }
        }
    }

    // ---------------- S11 ----------------
    public function audit(Request $r)
    {
        $q = AuditLog::query()
            ->when($r->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('action', 'like', "%$s%")->orWhere('object_id', 'like', "%$s%")->orWhere('actor_label', 'like', "%$s%")))
            ->when($r->actor, fn ($q, $a) => $q->where('actor_label', 'like', "%$a%"))
            ->when($r->object, fn ($q, $o) => $q->where('object_type', $o))
            ->when($r->outcome, fn ($q, $o) => $q->where('outcome', $o))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))
            ->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);
            Platform::audit($r->user(), 'audit.exported', 'audit', null, after: $r->query());

            return Platform::csv('journal.csv', ['Horodatage (UTC)', 'Acteur', 'Rôle', 'Action', 'Objet', 'ID objet', 'Résultat', 'Motif'],
                $q->orderByDesc('id')->limit(50000)->cursor()->map(fn ($a) => [$a->created_at->toIso8601String(), $a->actor_label, $a->actor_role, $a->action, $a->object_type, $a->object_id, $a->outcome, $a->reason]));
        }
        $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));

        return response()->json(['objects' => AuditLog::distinct()->whereNotNull('object_type')->pluck('object_type'),
            'data' => collect($p->items())->map(fn ($a) => ['id' => $a->public_id, 'at' => $a->created_at, 'actor' => $a->actor_label, 'role' => $a->actor_role, 'company_id' => $a->company_id,
                'action' => $a->action, 'object_type' => $a->object_type, 'object_id' => $a->object_id, 'outcome' => $a->outcome, 'reason' => $a->reason, 'before' => $a->before, 'after' => $a->after, 'ip' => $a->ip ? preg_replace('/\.\d+$/', '.x', $a->ip) : null, 'correlation_id' => $a->correlation_id]),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()]]);
    }

    // ---------------- S12 ----------------
    public function system(Request $r)
    {
        $latest = SystemHealthCheck::whereIn('id', SystemHealthCheck::select(DB::raw('max(id)'))->groupBy('service'))->get()->keyBy('service');
        $since = $r->query('period', '24h') === '7d' ? now()->subDays(7) : now()->subDay();
        $history = SystemHealthCheck::where('checked_at', '>=', $since)->orderBy('checked_at')->get(['service', 'status', 'latency_ms', 'checked_at'])->groupBy('service')
            ->map(fn ($rows) => ['availability' => round($rows->where('status', 'ok')->count() / max(1, $rows->count()) * 100, 1), 'points' => $rows->map(fn ($x) => ['t' => $x->checked_at, 'ms' => $x->latency_ms, 's' => $x->status])->values()]);
        $services = collect(Health::SERVICES)->map(fn ($label, $k) => ['key' => $k, 'label' => $label, 'status' => $latest[$k]->status ?? 'unknown', 'latency_ms' => $latest[$k]->latency_ms ?? null, 'detail' => $latest[$k]->detail ?? 'Jamais mesuré', 'checked_at' => $latest[$k]->checked_at ?? null])->values();
        $overall = $services->contains('status', 'down') ? 'down' : ($services->contains('status', 'degraded') ? 'degraded' : ($services->every(fn ($s) => $s['status'] === 'ok') ? 'ok' : 'partial'));

        return response()->json(['overall' => $overall, 'last_check' => $latest->max('checked_at'), 'services' => $services, 'history' => $history,
            'incidents' => SystemIncident::orderByDesc('started_at')->limit(50)->get(['id', 'service', 'severity', 'title', 'detail', 'started_at', 'resolved_at'])]);
    }

    public function runHealth(Request $r)
    {
        Health::runAll();
        Platform::audit($r->user(), 'system.health_run', 'system');

        return $this->system($r);
    }

    // ---------------- S13 ----------------
    public function settings(Request $r)
    {
        $sections = collect(Settings::DEFAULTS)->keys()->mapWithKeys(fn ($s) => [$s => ['value' => Settings::get($s), 'version' => Settings::version($s)]])->all();
        $sections['identity']['value']['logo_url'] = Settings::get('identity')['logo_path'] ? url('/media/logo') : null;

        return response()->json(['sections' => $sections, 'integrations' => $this->integrations()]);
    }

    /** Console : catalogue des fonctions, boutons, textes, bandeau et contacts des applications, version. */
    public function apps()
    {
        return response()->json(['data' => ['apps' => AppConfig::APPS, 'features' => AppConfig::catalog(), 'version' => Settings::version('apps')] + AppConfig::design()]);
    }

    /**
     * Section « apps » : chaque partie envoyée (fonctions, boutons, textes, bandeau, contacts, thème, public des fonctions,
     * comptes de test, versions, maintenance) remplace la précédente,
     * les autres sont conservées. Clés inconnues refusées, contraste des couleurs vérifié.
     */
    private function appsValue(array $d): array
    {
        $cur = Settings::get('apps');
        $err = [];
        if (array_key_exists('features', $d)) {
            $unknown = array_diff(array_keys($d['features']), array_keys(AppConfig::FEATURES));
            if ($unknown) {
                throw DomainError::rule('unknown_feature', 'Fonction inconnue : '.implode(', ', $unknown).'.');
            }
            $cur['features'] = array_map(fn ($x) => (bool) $x, $d['features']) + AppConfig::features();
        }
        $f = $cur['features'] + AppConfig::features();
        if (! $f['pay_pickup'] && ! $f['pay_delivery']) {
            throw DomainError::rule('payment_required', 'Gardez au moins un mode de paiement en espèces (collecte ou livraison).');
        }
        if (array_key_exists('buttons', $d)) {
            $unknown = array_diff(array_keys($d['buttons']), array_keys(AppConfig::BUTTONS));
            if ($unknown) {
                throw DomainError::rule('unknown_button', 'Bouton inconnu : '.implode(', ', $unknown).'.');
            }
            $cur['buttons'] = [];
            foreach ($d['buttons'] as $k => $b) {
                $o = [];
                if (array_key_exists('visible', $b) && ! $b['visible']) {
                    if (! AppConfig::BUTTONS[$k][4]) {
                        $err["buttons.$k.visible"] = 'Ce bouton est indispensable au parcours : il ne peut pas être masqué.';
                    }
                    $o['visible'] = false;
                }
                $label = trim((string) ($b['label'] ?? ''));
                if ($label !== '' && $label !== AppConfig::BUTTONS[$k][1]) {
                    $o['label'] = $label;
                }
                $color = strtoupper((string) ($b['color'] ?? ''));
                if ($color !== '' && $color !== AppConfig::BUTTONS[$k][5]) {
                    if ($issue = AppConfig::colorIssue($k, $color)) {
                        $err["buttons.$k.color"] = $issue;
                    }
                    $o['color'] = $color;
                }
                if ($o) {
                    $cur['buttons'][$k] = $o;
                }
            }
        }
        if (array_key_exists('texts', $d)) {
            $cur['texts'] = [];
            foreach ($d['texts'] as $k => $t) {
                if (! isset(AppConfig::TEXTS[$k])) {
                    throw DomainError::rule('unknown_text', 'Texte inconnu : '.$k.'.');
                }
                $t = trim((string) $t);
                if (mb_strlen($t) > AppConfig::TEXTS[$k][3]) {
                    $err["texts.$k"] = 'Maximum '.AppConfig::TEXTS[$k][3].' caractères.';
                }
                if ($t !== '' && $t !== AppConfig::TEXTS[$k][1]) {
                    $cur['texts'][$k] = $t;
                }
            }
        }
        if (array_key_exists('banner', $d)) {
            $b = $d['banner'];
            if (! empty($b['enabled']) && trim((string) ($b['text'] ?? '')) === '') {
                $err['banner.text'] = 'Texte du bandeau obligatoire pour l’afficher.';
            }
            if (! empty($b['enabled']) && empty($b['apps'])) {
                $err['banner.apps'] = 'Choisissez au moins une application.';
            }
            [$on, $e] = $this->untilCheck((bool) $b['enabled'], $b['until'] ?? null, $cur['banner']['until'] ?? null);
            if ($e) {
                $err['banner.until'] = $e;
            }
            $b['enabled'] = $on;
            $cur['banner'] = ['enabled' => (bool) $b['enabled'], 'text' => trim((string) ($b['text'] ?? '')), 'tone' => $b['tone'], 'apps' => array_values($b['apps'] ?? []), 'until' => $b['until'] ?? null];
        }
        if (array_key_exists('contacts', $d)) {
            $cur['contacts'] = array_map(fn ($v) => $v ?: null, array_intersect_key($d['contacts'] + ['phone' => null, 'whatsapp' => null, 'email' => null], array_flip(['phone', 'whatsapp', 'email'])));
        }
        if (array_key_exists('audience', $d)) {
            $unknown = array_diff(array_keys($d['audience']), array_keys(AppConfig::FEATURES));
            if ($unknown) {
                throw DomainError::rule('unknown_feature', 'Fonction inconnue : '.implode(', ', $unknown).'.');
            }
            // seuls l'essai et les villes sont stockés ; « tout le monde » est la valeur d'origine
            $cities = \App\Http\Controllers\Api\CityController::cities();
            $ac = [];
            foreach ($d['audience'] as $k => $v) {
                if ($v !== 'cities') {
                    continue;
                }
                $sel = array_values(array_intersect($cities, (array) (($d['audience_cities'] ?? [])[$k] ?? [])));
                if (! $sel) {
                    throw ValidationException::withMessages(["audience_cities.$k" => 'Choisissez au moins une ville pour « '.AppConfig::FEATURES[$k][1].' ».']);
                }
                $ac[$k] = $sel;
            }
            $cur['audience'] = array_filter($d['audience'], fn ($v) => in_array($v, ['testers', 'cities'], true));
            $cur['audience_cities'] = $ac;
        }
        if (array_key_exists('testers', $d)) {
            $cur['testers'] = array_values(array_unique(array_map(fn ($t) => str_contains($t, '@') ? mb_strtolower(trim($t)) : trim($t), $d['testers'])));
        }
        foreach (['update', 'maintenance'] as $part) {
            if (array_key_exists($part, $d)) {
                $unknown = array_diff(array_keys($d[$part]), array_keys(AppConfig::APPS));
                if ($unknown) {
                    throw DomainError::rule('unknown_app', 'Application inconnue : '.implode(', ', $unknown).'.');
                }
            }
        }
        if (array_key_exists('update', $d)) {
            $cur['update'] = (array) ($cur['update'] ?? []);
            foreach ($d['update'] as $app => $u) {
                $min = (int) ($u['min_build'] ?? 0);
                $rec = (int) ($u['recommended_build'] ?? 0);
                if ($rec && $min && $rec < $min) {
                    $err["update.$app.recommended_build"] = 'La version conseillée doit être au moins égale à la version minimale.';
                }
                $cur['update'][$app] = array_filter(['min_build' => $min, 'recommended_build' => $rec, 'message' => trim((string) ($u['message'] ?? '')) ?: null]);
            }
            $cur['update'] = array_filter($cur['update']);
        }
        if (array_key_exists('maintenance', $d)) {
            $cur['maintenance'] = (array) ($cur['maintenance'] ?? []);
            foreach ($d['maintenance'] as $app => $m) {
                [$on, $e] = $this->untilCheck((bool) $m['enabled'], $m['until'] ?? null, $cur['maintenance'][$app]['until'] ?? null);
                if ($e) {
                    $err["maintenance.$app.until"] = $e;
                }
                $m['enabled'] = $on;
                $cur['maintenance'][$app] = ['enabled' => (bool) $m['enabled'], 'message' => trim((string) ($m['message'] ?? '')) ?: null, 'until' => $m['until'] ?? null];
            }
        }
        if (array_key_exists('theme', $d)) {
            $unknown = array_diff(array_keys($d['theme']), array_keys(AppConfig::APPS));
            if ($unknown) {
                throw DomainError::rule('unknown_app', 'Application inconnue : '.implode(', ', $unknown).'.');
            }
            $cur['theme'] = (array) ($cur['theme'] ?? []);
            foreach ($d['theme'] as $app => $t) {
                $p = strtoupper((string) ($t['primary'] ?? '')) ?: AppConfig::THEME_DEFAULTS['primary'];
                $b = strtoupper((string) ($t['bg'] ?? '')) ?: AppConfig::THEME_DEFAULTS['bg'];
                foreach (AppConfig::themeIssues($p, $b) as $k => $m) {
                    $err["theme.$app.$k"] = $m;
                }
                // valeurs d'origine non stockées : « Couleurs d'origine » revient à un thème vide
                $cur['theme'][$app] = array_filter(['primary' => $p, 'bg' => $b], fn ($v, $k) => $v !== AppConfig::THEME_DEFAULTS[$k], ARRAY_FILTER_USE_BOTH);
            }
            $cur['theme'] = array_filter($cur['theme']);
        }
        if ($err) {
            throw \Illuminate\Validation\ValidationException::withMessages($err);
        }

        return $cur + ['version' => $d['version'], 'confirm_sensitive' => $d['confirm_sensitive'] ?? null];
    }

    /**
     * Date de fin d'un bandeau ou d'une maintenance : une nouvelle date doit être future ; une date déjà enregistrée et
     * passée (renvoyée telle quelle par la console) est acceptée et éteint l'élément. Retour : [actif, erreur].
     */
    private function untilCheck(bool $on, ?string $until, ?string $saved): array
    {
        if (! $until || \Illuminate\Support\Carbon::parse($until)->isFuture()) {
            return [$on, null];
        }
        if ($saved && \Illuminate\Support\Carbon::parse($saved)->equalTo(\Illuminate\Support\Carbon::parse($until))) {
            return [false, null];
        }

        return [$on, $on ? 'La date de fin doit être dans le futur.' : null];
    }

    public function updateSettings(Request $r, string $section)
    {
        abort_unless(array_key_exists($section, Settings::DEFAULTS), 404);
        $rules = [
            'identity' => ['brand_name' => 'required|string|max:60', 'support_email' => 'nullable|email', 'support_phone' => ['nullable', 'regex:/^\+225\d{10}$/']],
            'localization' => ['language' => 'required|in:fr-CI', 'currency' => 'required|in:XOF', 'timezone' => 'required|in:Africa/Abidjan', 'phone_prefix' => 'required|in:+225', 'cities' => 'required|array|min:1', 'cities.*' => 'string|max:80'],
            'finance' => ['default_commission_bps' => 'nullable|integer|min:0|max:5000', 'payout_min_xof' => 'required|integer|min:0', 'payout_requires_two_people' => 'required|accepted', 'invoice_due_days' => 'required|integer|min:1|max:120'],
            'security' => ['session_idle_minutes' => 'required|integer|min:5|max:240', 'invitation_ttl_hours' => 'required|integer|min:1|max:336', 'mfa_required_platform' => 'required|accepted', 'password_min_length' => 'required|integer|min:12|max:64'],
            'marketplace' => ['enabled' => 'required|boolean', 'commission_bps' => 'required_if:enabled,true|nullable|integer|min:0|max:5000', 'min_price_xof' => 'nullable|integer|min:0|max:1000000',
                'wave_seconds' => 'required|integer|min:10|max:600', 'max_radius_km' => 'required|numeric|min:1|max:200', 'offer_ttl_seconds' => 'required|integer|min:15|max:900',
                'gps_stale_minutes' => 'required|integer|min:1|max:60', 'search_minutes' => 'required|integer|min:2|max:240', 'booking_min_minutes' => 'required|integer|min:15|max:10080',
                'reminder_minutes' => 'array|max:5', 'reminder_minutes.*' => 'integer|min:5|max:1440', 'max_active_missions' => 'required|integer|min:1|max:10', 'article_remit_hours' => 'sometimes|integer|min:0|max:720', 'ring_enabled' => 'sometimes|boolean', 'ring_start_km' => 'sometimes|numeric|min:0.2|max:50', 'ring_step_km' => 'sometimes|numeric|min:0.2|max:50', 'ring_seconds' => 'sometimes|integer|min:10|max:300',
                'group_max_stops' => 'sometimes|integer|min:2|max:30', 'group_vehicles' => 'sometimes|array|max:20', 'group_vehicles.*' => ['string', Rule::in(\App\Support\Vehicles::codes())]],
            'apps' => ['features' => 'sometimes|array', 'features.*' => 'boolean',
                'buttons' => 'sometimes|array', 'buttons.*' => 'array', 'buttons.*.visible' => 'sometimes|boolean', 'buttons.*.label' => 'nullable|string|max:40', 'buttons.*.color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'texts' => 'sometimes|array', 'texts.*' => 'nullable|string|max:200',
                'banner' => 'sometimes|array', 'banner.enabled' => 'required_with:banner|boolean', 'banner.text' => 'nullable|string|max:200', 'banner.tone' => ['required_with:banner', Rule::in(array_keys(AppConfig::TONES))],
                'banner.apps' => 'required_with:banner|array', 'banner.apps.*' => Rule::in(array_keys(AppConfig::APPS)), 'banner.until' => 'nullable|date',
                'contacts' => 'sometimes|array', 'contacts.phone' => ['nullable', 'regex:/^\+225\d{10}$/'], 'contacts.whatsapp' => ['nullable', 'regex:/^\+225\d{10}$/'], 'contacts.email' => 'nullable|email|max:120',
                'theme' => 'sometimes|array', 'theme.*' => 'array', 'theme.*.primary' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'], 'theme.*.bg' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
                'audience' => 'sometimes|array', 'audience.*' => 'in:all,testers,cities', 'audience_cities' => 'sometimes|array', 'audience_cities.*' => 'array|max:50', 'audience_cities.*.*' => 'string|max:80',
                'testers' => 'sometimes|array|max:50', 'testers.*' => ['string', 'max:120', 'regex:/^(\+225\d{10}|[^@\s]+@[^@\s]+\.[^@\s]+)$/'],
                'update' => 'sometimes|array', 'update.*' => 'array', 'update.*.min_build' => 'nullable|integer|min:0|max:1000000', 'update.*.recommended_build' => 'nullable|integer|min:0|max:1000000', 'update.*.message' => 'nullable|string|max:200',
                'maintenance' => 'sometimes|array', 'maintenance.*' => 'array', 'maintenance.*.enabled' => 'required|boolean', 'maintenance.*.message' => 'nullable|string|max:200', 'maintenance.*.until' => 'nullable|date'],
            'partners' => ['checklist' => 'required|array|min:1', 'checklist.*' => 'string|max:120', 'document_types' => 'required|array|min:1', 'document_types.*.label' => 'required|string|max:120', 'document_types.*.required' => 'boolean'],
        ][$section];
        $d = $r->validate($rules + ['version' => 'required|integer', 'confirm_sensitive' => 'nullable|boolean']);
        if ($section === 'apps') {
            $d = $this->appsValue($d);
        }
        if (in_array($section, ['finance', 'security', 'marketplace', 'apps'], true) && ! $r->boolean('confirm_sensitive')) {
            throw DomainError::rule('confirmation_required', 'Ce changement sensible doit être confirmé.');
        }
        $value = collect($d)->except(['version', 'confirm_sensitive'])->all();
        if ($section === 'identity') {
            $value['logo_path'] = Settings::get('identity')['logo_path'];
        }
        DB::transaction(function () use ($section, $value, $d, $r) {
            $row = PlatformSetting::lockForUpdate()->firstOrNew(['section' => $section]);
            if ((int) ($row->version ?? 0) !== (int) $d['version']) {
                throw DomainError::conflict('version_conflict', 'Ces paramètres ont été modifiés entre-temps. Rechargez.');
            }
            $before = $row->value;
            $row->value = $value;
            $row->version = (int) ($row->version ?? 0) + 1;
            $row->updated_by = $r->user()->id;
            $row->save();
            Platform::audit($r->user(), 'settings.updated', 'settings', $section, $before, $value);
        });

        return $this->settings($r);
    }

    public function uploadLogo(Request $r)
    {
        $r->validate(['file' => 'required|image|mimes:png,jpg,jpeg|max:1024|dimensions:max_width=2000,max_height=2000']);
        $path = $r->file('file')->storeAs('private/branding', 'logo-'.Str::random(8).'.'.$r->file('file')->extension(), 'local');
        $row = PlatformSetting::firstOrNew(['section' => 'identity']);
        $value = Settings::get('identity');
        if ($value['logo_path']) {
            Storage::disk('local')->delete($value['logo_path']);
        }
        $value['logo_path'] = $path;
        $row->value = $value;
        $row->version = (int) ($row->version ?? 0) + 1;
        $row->updated_by = $r->user()->id;
        $row->save();
        Platform::audit($r->user(), 'settings.logo_uploaded', 'settings', 'identity');

        return $this->settings($r);
    }

    public function updateIntegration(Request $r, string $key)
    {
        $int = IntegrationConfig::where('key', $key)->firstOrFail();
        abort_unless(isset(Integrations::CATALOG[$key]), 404);
        $d = $r->validate(['action' => 'required|in:save,test,disable', 'password' => 'required_if:action,save|nullable|string|max:200', 'provider' => 'nullable|string|max:40', 'mode' => 'nullable|in:test,live',
            'public' => 'nullable|array', 'public.*' => 'nullable|string|max:200', 'secret' => 'nullable|array', 'secret.*' => 'nullable|string|max:8000', 'clear' => 'nullable|array', 'clear.*' => 'string|max:40']);
        $before = ['provider' => $int->provider, 'mode' => $int->mode, 'status' => $int->status];
        if ($d['action'] === 'save') {
            // ré-authentification : la saisie de secrets exige le mot de passe du compte
            if (! Hash::check((string) $d['password'], (string) $r->user()->password)) {
                throw ValidationException::withMessages(['password' => 'Mot de passe incorrect.']);
            }
            Integrations::apply($int, $d, $r->user()->id);
        } elseif ($d['action'] === 'disable') {
            $int->status = $int->secret || $key === 'mail' ? 'configured' : 'not_configured';
        } else {
            [$ok, $msg] = Integrations::test($int);
            $int->last_test_at = now();
            $int->last_test_result = mb_substr($msg, 0, 250);
            $int->status = $ok ? 'active' : ($int->status === 'active' ? 'configured' : $int->status);
        }
        $int->save();
        // jamais de valeur secrète dans le journal : uniquement les noms de champs modifiés
        Platform::audit($r->user(), 'integration.'.$d['action'], 'integration', $key, $before, ['provider' => $int->provider, 'mode' => $int->mode, 'status' => $int->status,
            'secret_fields' => array_keys(array_filter($d['secret'] ?? [], fn ($v) => trim((string) $v) !== '')), 'cleared' => $d['clear'] ?? []]);

        return response()->json(['integrations' => $this->integrations()]);
    }

    /** Envoi d'un SMS de test à un numéro saisi (service actif requis). Le numéro est masqué dans le journal. */
    public function smsTest(Request $r)
    {
        $d = $r->validate(['phone' => 'required|string|max:30'], ['phone.required' => 'Numéro obligatoire.']);
        if (! Sms::ivorian($d['phone'])) {
            throw ValidationException::withMessages(['phone' => 'Numéro ivoirien attendu (ex. 07 00 00 00 00).']);
        }
        $int = IntegrationConfig::where('key', 'sms')->firstOrFail();
        if ($int->status !== 'active') {
            throw DomainError::rule('sms_inactive', 'Service SMS inactif : lancez d\'abord « Tester la connexion ».');
        }
        [$ok, $res] = Sms::send($d['phone'], config('donigo.brand_name').' : SMS de test envoye depuis la console. Aucune action requise.', 'console_test');
        Platform::audit($r->user(), 'integration.sms_test', 'integration', 'sms', null, ['to' => Sms::mask((string) Sms::ivorian($d['phone'])), 'ok' => $ok]);

        $who = $int->provider === 'chapchapsend' ? 'ChapChapSend' : 'Orange';

        return response()->json(['ok' => $ok, 'message' => $ok ? 'SMS accepté par '.$who.' (réf. '.$res.'). Réception sous quelques secondes'.($int->provider === 'chapchapsend' ? ' (passerelle personnelle : téléphone passerelle allumé et en ligne).' : '.') : $res]);
    }

    /** Derniers SMS (numéros masqués) + URL d'accusés de réception à déclarer chez Orange. */
    public function smsLog()
    {
        Sms::ccsRefresh();
        $provider = IntegrationConfig::where('key', 'sms')->value('provider');
        $rows = DB::table('sms_messages')->latest('id')->limit(20)->get(['id', 'purpose', 'to_masked', 'provider', 'status', 'provider_id', 'delivery_status', 'delivery_at', 'error', 'created_at']);

        // URL d'accusés propre à Orange (ChapChapSend : statut interrogé, pas de rappel)
        return response()->json(['provider' => $provider, 'dr_url' => $provider === 'orange' ? Sms::drUrl() : null, 'data' => $rows]);
    }

    /** Signalement manuel « non reçu » (en l'absence d'accusé Orange). */
    public function smsNotReceived(Request $r, int $id)
    {
        $n = DB::table('sms_messages')->where('id', $id)->where('status', 'sent')
            ->where(fn ($q) => $q->whereNull('delivery_status')->orWhereIn('delivery_status', ['DeliveredToNetwork', 'MessageWaiting', 'DeliveryUncertain']))->update(['delivery_status' => 'ReportedNotReceived', 'delivery_at' => now(), 'updated_at' => now()]);
        abort_unless($n > 0, 404);
        Platform::audit($r->user(), 'integration.sms_not_received', 'integration', 'sms', null, ['sms_id' => $id]);

        return $this->smsLog();
    }

    public function smsDiagnostic()
    {
        return response()->json(Sms::diagnose());
    }

    private function integrations(): array
    {
        $order = array_keys(Integrations::CATALOG);

        return IntegrationConfig::whereIn('key', $order)->get()->sortBy(fn ($i) => array_search($i->key, $order, true))->map(fn ($i) => Integrations::row($i))->values()->all();
    }

    // ---------------- S22 ----------------
    public function templates()
    {
        return response()->json(['data' => ParcelTemplate::orderBy('sort')->orderBy('id')->get()->map(fn ($t) => $this->template($t))]);
    }

    public function saveTemplate(Request $r, ?ParcelTemplate $template = null)
    {
        $d = $r->validate([
            'code' => ['required', 'alpha_dash', 'max:30', Rule::unique('parcel_templates', 'code')->ignore($template?->id)],
            'name' => 'required|string|max:60', 'illustration' => 'required|in:envelope,small,medium,large',
            'max_length_cm' => 'required|integer|min:1|max:500', 'max_width_cm' => 'required|integer|min:1|max:500', 'max_height_cm' => 'required|integer|min:1|max:500',
            'max_weight_kg' => 'required|numeric|min:0.01|max:1000', 'surcharge_xof' => 'required|integer|min:0|max:1000000', 'active' => 'boolean', 'sort' => 'integer|min:0|max:999',
        ]);
        $data = collect($d)->except('max_weight_kg')->all() + ['max_weight_g' => (int) round($d['max_weight_kg'] * 1000)];
        if ($template) {
            $before = $this->template($template);
            $template->fill($data);
            if ($template->isDirty()) {
                $template->version++;
            }
            $template->save();
        } else {
            $template = ParcelTemplate::create($data);
            $before = null;
        }
        Platform::audit($r->user(), 'template.saved', 'parcel_template', $template->public_id, $before, $this->template($template));
        Platform::emit('service.changed', 'parcel_template', $template->public_id);

        return response()->json(['data' => $this->template($template)], $before ? 200 : 201);
    }

    private function template(ParcelTemplate $t): array
    {
        return ['id' => $t->public_id, 'code' => $t->code, 'name' => $t->name, 'illustration' => $t->illustration, 'max_length_cm' => $t->max_length_cm, 'max_width_cm' => $t->max_width_cm,
            'max_height_cm' => $t->max_height_cm, 'max_weight_kg' => $t->max_weight_g / 1000, 'surcharge_xof' => $t->surcharge_xof, 'active' => $t->active, 'version' => $t->version, 'sort' => $t->sort];
    }

    // ---------------- S23 ----------------
    public function promotions(Request $r)
    {
        $q = Promotion::with('company:id,public_id,trade_name')
            ->when($r->status, fn ($q, $s) => $s === 'expired' ? $q->where('ends_at', '<', now()) : $q->where('status', $s)->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>=', now())))
            ->when($r->target, fn ($q, $t) => $t === 'all' ? $q->whereNull('company_id') : $q->whereHas('company', fn ($w) => $w->where('public_id', $t)))
            ->when($r->q, fn ($q, $s) => $q->where('code', 'like', '%'.strtoupper($s).'%'));
        if ($r->query('format') === 'csv') {
            abort_unless($r->user()->hasPlatformPermission('exports.create'), 403);

            return Platform::csv('promotions.csv', ['Code', 'Cible', 'Type', 'Valeur', 'Début', 'Fin', 'Plafond', 'Utilisations', 'État'],
                $q->orderByDesc('id')->cursor()->map(fn ($p) => [$p->code, $p->company?->trade_name ?? 'Tous', $p->type, $p->type === 'percent' ? ($p->value / 100).' %' : $p->value, $p->starts_at->toDateString(), $p->ends_at?->toDateString(), $p->max_uses, $p->used_count, $this->promoState($p)]));
        }
        $p = $q->orderByDesc('id')->paginate(Platform::perPage($r));

        return response()->json(['data' => collect($p->items())->map(fn ($x) => $this->promo($x)), 'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()]]);
    }

    public function savePromotion(Request $r, ?Promotion $promotion = null)
    {
        $d = $r->validate([
            'code' => ['required', 'regex:/^[A-Z0-9\-]{3,40}$/', Rule::unique('promotions', 'code')->ignore($promotion?->id)],
            'company_id' => 'nullable|string', 'type' => 'required|in:percent,fixed', 'value' => 'required|numeric|min:0.01',
            'max_discount_xof' => 'nullable|integer|min:1', 'min_order_xof' => 'nullable|integer|min:0', 'starts_at' => 'required|date', 'ends_at' => 'nullable|date|after:starts_at',
            'max_uses' => 'nullable|integer|min:1', 'per_user_limit' => 'nullable|integer|min:1', 'priority' => 'integer|min:1|max:1000',
        ], ['code.regex' => 'Majuscules, chiffres et tirets, 3 à 40 caractères.']);
        if ($d['type'] === 'percent' && $d['value'] > 100) {
            throw ValidationHelper::fail('value', 'Un pourcentage ne peut dépasser 100.');
        }
        if ($promotion && $promotion->used_count > 0 && ($promotion->type !== $d['type'] || $promotion->code !== $d['code'])) {
            throw DomainError::rule('already_used', 'Code déjà utilisé : type et code ne peuvent plus changer.');
        }
        $data = ['code' => $d['code'], 'company_id' => ! empty($d['company_id']) ? DeliveryCompany::where('public_id', $d['company_id'])->value('id') ?? throw ValidationHelper::fail('company_id', 'Partenaire inconnu.') : null,
            'type' => $d['type'], 'value' => $d['type'] === 'percent' ? (int) round($d['value'] * 100) : (int) $d['value'], 'max_discount_xof' => $d['max_discount_xof'] ?? null,
            'min_order_xof' => $d['min_order_xof'] ?? null, 'starts_at' => $d['starts_at'], 'ends_at' => $d['ends_at'] ?? null, 'max_uses' => $d['max_uses'] ?? null,
            'per_user_limit' => $d['per_user_limit'] ?? null, 'priority' => $d['priority'] ?? 100];
        $before = $promotion ? $this->promo($promotion) : null;
        $promotion = $promotion ? tap($promotion)->update($data) : Promotion::create($data + ['status' => 'active', 'created_by' => $r->user()->id]);
        Platform::audit($r->user(), 'promotion.saved', 'promotion', $promotion->public_id, $before, $this->promo($promotion->fresh('company')));

        return response()->json(['data' => $this->promo($promotion->fresh('company'))], $before ? 200 : 201);
    }

    public function togglePromotion(Request $r, Promotion $promotion)
    {
        $r->validate(['active' => 'required|boolean', 'confirm' => 'accepted']);
        $promotion->update(['status' => $r->boolean('active') ? 'active' : 'disabled']);
        Platform::audit($r->user(), $r->boolean('active') ? 'promotion.enabled' : 'promotion.disabled', 'promotion', $promotion->public_id);

        return response()->json(['data' => $this->promo($promotion->fresh('company'))]);
    }

    /** Aperçu de l'effet d'une promotion sur un montant de devis (sans la consommer). */
    public static function discountFor(Promotion $p, int $amount): int
    {
        if ($p->min_order_xof && $amount < $p->min_order_xof) {
            return 0;
        }
        $disc = $p->type === 'percent' ? intdiv($amount * $p->value, 10000) : $p->value;
        if ($p->max_discount_xof) {
            $disc = min($disc, $p->max_discount_xof);
        }

        return min($disc, $amount);
    }

    private function promoState(Promotion $p): string
    {
        if ($p->status === 'disabled') {
            return 'disabled';
        }
        if ($p->ends_at && $p->ends_at->isPast()) {
            return 'expired';
        }
        if ($p->starts_at->isFuture()) {
            return 'scheduled';
        }
        if ($p->max_uses && $p->used_count >= $p->max_uses) {
            return 'exhausted';
        }

        return 'active';
    }

    private function promo(Promotion $p): array
    {
        return ['id' => $p->public_id, 'code' => $p->code, 'target' => $p->company?->trade_name ?? 'Tous les partenaires', 'company_id' => $p->company?->public_id, 'type' => $p->type,
            'value' => $p->type === 'percent' ? $p->value / 100 : $p->value, 'max_discount_xof' => $p->max_discount_xof, 'min_order_xof' => $p->min_order_xof,
            'starts_at' => $p->starts_at, 'ends_at' => $p->ends_at, 'max_uses' => $p->max_uses, 'per_user_limit' => $p->per_user_limit, 'used_count' => $p->used_count,
            'priority' => $p->priority, 'state' => $this->promoState($p), 'example_on_2500' => self::discountFor($p, 2500)];
    }
}
