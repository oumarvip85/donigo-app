<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\IntegrationConfig;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\MessageTemplate;
use App\Models\Permission;
use App\Models\Role;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Rbac;
use App\Support\Tenant;
use App\Support\Vehicles;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** D25 modèles de messages, D26 équipe et rôles, D27 journal, D28 paramètres. */
class TeamController extends TenantController
{
    public const VARIABLES = ['reference' => 'Référence de l\'envoi', 'date' => 'Date de l\'événement', 'statut' => 'Statut de l\'envoi', 'destinataire' => 'Nom du destinataire', 'entreprise' => 'Nom de votre entreprise', 'lien_suivi' => 'Lien de suivi limité'];

    public const TRIGGERS = ['shipment.assigned' => 'Livreur attribué', 'shipment.collected' => 'Colis collecté', 'shipment.en_route_dropoff' => 'En livraison', 'shipment.delivered' => 'Livré', 'shipment.failed_attempt' => 'Tentative échouée', 'shipment.rescheduled' => 'Relivraison programmée', 'shipment.returned' => 'Retourné'];

    public static function sendInvite(string $email, string $company, string $link, string $what): bool
    {
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return false;
        }
        try {
            Mail::raw("Bonjour,\n\n{$company} vous invite à rejoindre son espace {$what} sur ".config('donigo.brand_name').".\nCe lien personnel expire dans ".config('donigo.invitation_ttl_hours')." heures et ne peut servir qu'une fois :\n{$link}\n\nSi vous n'attendiez pas ce message, ignorez-le.", fn ($m) => $m->to($email)->subject('Invitation — '.$company));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    // ---------- D25 ----------
    private function channelReady(string $channel): bool
    {
        return match ($channel) {
            'in_app' => true,
            'email' => IntegrationConfig::where('key', 'mail')->value('status') === 'active',
            default => IntegrationConfig::where('key', $channel)->value('status') === 'active',
        };
    }

    public function templates(Request $r)
    {
        return response()->json(['variables' => self::VARIABLES, 'triggers' => self::TRIGGERS,
            'channels' => collect(['in_app' => 'Notification in-app', 'email' => 'E-mail', 'sms' => 'SMS', 'push' => 'Push'])->map(fn ($l, $k) => ['value' => $k, 'label' => $l, 'ready' => $this->channelReady($k)])->values(),
            'data' => MessageTemplate::where('company_id', $this->cid($r))->orderBy('trigger')->get()->map(fn ($t) => $t->only(['name', 'channel', 'locale', 'trigger', 'subject', 'body', 'active', 'version', 'updated_at']) + ['id' => $t->public_id])]);
    }

    private function checkVariables(string ...$texts): void
    {
        foreach ($texts as $t) {
            preg_match_all('/\{\{\s*([^}]*?)\s*\}\}/u', $t, $m);
            $unknown = array_diff($m[1], array_keys(self::VARIABLES));
            if ($unknown) {
                throw DomainError::rule('unknown_variable', 'Variable inconnue : '.implode(', ', array_map(fn ($v) => '{{'.$v.'}}', $unknown)).'.');
            }
            if (substr_count($t, '{{') !== substr_count($t, '}}')) {
                throw DomainError::rule('malformed_variable', 'Accolades de variable mal fermées.');
            }
        }
    }

    public function saveTemplate(Request $r, ?string $id = null)
    {
        $this->requirePerm($r, 'templates.update');
        $d = $r->validate(['name' => 'required|string|max:120', 'channel' => 'required|in:in_app,email,sms,push', 'locale' => 'required|in:fr-CI', 'trigger' => 'required|in:'.implode(',', array_keys(self::TRIGGERS)),
            'subject' => 'nullable|string|max:190', 'body' => 'required|string|max:'.($r->input('channel') === 'sms' ? 480 : 4000), 'version' => 'nullable|integer']);
        $this->checkVariables($d['subject'] ?? '', $d['body']);
        $cid = $this->cid($r);
        if ($id) {
            $t = MessageTemplate::where('company_id', $cid)->where('public_id', $id)->firstOrFail();
            if (isset($d['version']) && (int) $d['version'] !== (int) $t->version) {
                throw DomainError::conflict('stale_version', 'Modèle modifié entre-temps.');
            }
            $t->update(array_diff_key($d, ['version' => 1]) + ['version' => $t->version + 1, 'updated_by' => $r->user()->id]);
        } else {
            $t = MessageTemplate::create(array_diff_key($d, ['version' => 1]) + ['company_id' => $cid, 'active' => false, 'updated_by' => $r->user()->id]);
        }
        Tenant::audit($r, $id ? 'template.updated' : 'template.created', 'template', $t->public_id, after: ['trigger' => $t->trigger, 'channel' => $t->channel, 'version' => $t->version]);

        return response()->json(['data' => ['id' => $t->public_id, 'version' => $t->version]], $id ? 200 : 201);
    }

    public function toggleTemplate(Request $r, string $id)
    {
        $this->requirePerm($r, 'templates.update');
        $t = MessageTemplate::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        if (! $t->active && ! $this->channelReady($t->channel)) {
            throw DomainError::rule('channel_not_ready', 'Canal non configuré ou non vérifié : activation impossible.');
        }
        $t->update(['active' => ! $t->active]);
        Tenant::audit($r, $t->active ? 'template.activated' : 'template.deactivated', 'template', $t->public_id);

        return response()->json(['data' => ['active' => $t->active]]);
    }

    /** Aperçu avec valeurs d'exemple explicitement marquées comme telles. */
    public function previewTemplate(Request $r)
    {
        $d = $r->validate(['subject' => 'nullable|string|max:190', 'body' => 'required|string|max:4000']);
        $this->checkVariables($d['subject'] ?? '', $d['body']);
        $sample = ['reference' => 'LIV-EXEMPLE', 'date' => now()->timezone('Africa/Abidjan')->format('d/m/Y H:i'), 'statut' => 'Livré', 'destinataire' => 'Destinataire exemple', 'entreprise' => Tenant::company($r)->trade_name, 'lien_suivi' => url('/suivi/exemple')];
        $render = fn ($s) => preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn ($m) => $sample[$m[1]] ?? $m[0], (string) $s);

        return response()->json(['data' => ['subject' => $render($d['subject'] ?? ''), 'body' => $render($d['body']), 'sample' => true]]);
    }

    /** Test d'envoi uniquement vers l'adresse de l'utilisateur connecté, en canal e-mail vérifié, hors production. */
    public function testTemplate(Request $r, string $id)
    {
        $this->requirePerm($r, 'templates.update');
        $t = MessageTemplate::where('company_id', $this->cid($r))->where('public_id', $id)->firstOrFail();
        if (app()->environment('production')) {
            throw DomainError::forbidden('test_env_only', 'Test d\'envoi réservé à l\'environnement de test.');
        }
        if ($t->channel !== 'email' || ! $this->channelReady('email')) {
            throw DomainError::rule('channel_not_ready', 'Test disponible pour le canal e-mail vérifié uniquement.');
        }
        Mail::raw('[TEST] '.$t->body, fn ($m) => $m->to($r->user()->email)->subject('[TEST] '.($t->subject ?: $t->name)));
        Tenant::audit($r, 'template.tested', 'template', $t->public_id);

        return response()->json(['data' => ['sent_to' => Platform::mask($r->user()->email)]]);
    }

    // ---------- D26 ----------
    private function myRank(Request $r): int
    {
        return (int) ($r->attributes->get('tenant_membership')?->role?->rank ?? 0);
    }

    public function team(Request $r)
    {
        $cid = $this->cid($r);
        $members = Membership::where(['scope' => 'tenant', 'scope_id' => $cid])->with(['user:id,public_id,name,email,last_login_at', 'role:id,key,name'])->orderBy('status')->get()
            ->map(fn ($m) => ['id' => $m->id, 'user' => $m->user->public_id, 'name' => $m->user->name, 'email' => Platform::mask($m->user->email), 'role' => $m->role->name, 'role_id' => $m->role_id, 'role_key' => $m->role->key,
                'status' => $m->status, 'last_login_at' => $m->user->last_login_at, 'me' => $m->user_id === $r->user()->id]);
        $roles = Role::where(['scope' => 'tenant', 'scope_id' => $cid])->with('permissions:id,key')->orderByDesc('rank')->get()
            ->map(fn ($x) => ['id' => $x->id, 'key' => $x->key, 'name' => $x->name, 'rank' => $x->rank, 'system' => $x->is_system, 'permissions' => $x->permissions->pluck('key')->map(fn ($k) => substr($k, 2))]);

        return response()->json(['members' => $members, 'roles' => $roles, 'my_rank' => $this->myRank($r),
            'invitations' => Invitation::where(['scope' => 'tenant', 'scope_id' => $cid])->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->with('role:id,name')->get()
                ->map(fn ($i) => ['id' => $i->public_id, 'email' => Platform::mask($i->email), 'role' => $i->role->name, 'expires_at' => $i->expires_at]),
            'permissions' => collect(Rbac::TENANT)->map(fn ($v, $k) => ['key' => $k, 'module' => $v[0], 'label' => $v[1]])->values()]);
    }

    public function invite(Request $r)
    {
        $this->requirePerm($r, 'team.manage');
        $d = $r->validate(['email' => 'required|email|max:190', 'name' => 'required|string|max:120', 'role_id' => 'required|integer']);
        $cid = $this->cid($r);
        $role = Role::where(['scope' => 'tenant', 'scope_id' => $cid])->findOrFail($d['role_id']);
        if ($role->rank > $this->myRank($r)) {
            throw DomainError::forbidden('rank', 'Vous ne pouvez pas attribuer un rôle supérieur au vôtre.');
        }
        $email = mb_strtolower($d['email']);
        if (Membership::where(['scope' => 'tenant', 'scope_id' => $cid, 'status' => 'active'])->whereHas('user', fn ($w) => $w->where('email', $email))->exists()) {
            throw DomainError::conflict('already_member', 'Cette personne est déjà membre.');
        }
        $token = Str::random(48);
        Invitation::where(['scope' => 'tenant', 'scope_id' => $cid, 'email' => $email])->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $inv = Invitation::create(['email' => $email, 'name' => $d['name'], 'scope' => 'tenant', 'scope_id' => $cid, 'role_id' => $role->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(config('donigo.invitation_ttl_hours')), 'invited_by' => $r->user()->id]);
        $link = url('/invitation/'.$token);
        $mailed = self::sendInvite($email, Tenant::company($r)->trade_name, $link, 'de gestion logistique');
        Tenant::audit($r, 'team.invited', 'invitation', $inv->public_id, after: ['email' => $email, 'role' => $role->key, 'mailed' => $mailed]);

        return response()->json(['data' => ['mailed' => $mailed, 'link' => $link, 'expires_at' => $inv->expires_at]], 201);
    }

    public function revokeInvitation(Request $r, string $id)
    {
        $this->requirePerm($r, 'team.manage');
        $i = Invitation::where(['scope' => 'tenant', 'scope_id' => $this->cid($r)])->where('public_id', $id)->whereNull('accepted_at')->firstOrFail();
        $i->update(['revoked_at' => now()]);
        Tenant::audit($r, 'team.invitation_revoked', 'invitation', $i->public_id);

        return response()->json(['ok' => true]);
    }

    /** Changement de rôle ou révocation ; interdit de retirer le dernier administrateur. Révocation = sessions invalidées. */
    public function updateMember(Request $r, int $id)
    {
        $this->requirePerm($r, 'team.manage');
        $d = $r->validate(['role_id' => 'nullable|integer', 'status' => 'nullable|in:active,revoked', 'confirm' => 'accepted']);
        $cid = $this->cid($r);
        DB::transaction(function () use ($r, $d, $cid, $id) {
            $m = Membership::where(['scope' => 'tenant', 'scope_id' => $cid])->with('role', 'user')->lockForUpdate()->findOrFail($id);
            if ($m->role->rank > $this->myRank($r)) {
                throw DomainError::forbidden('rank', 'Membre de rang supérieur au vôtre.');
            }
            $admin = Role::where(['scope' => 'tenant', 'scope_id' => $cid, 'key' => 'tenant_admin'])->value('id');
            $newRole = isset($d['role_id']) ? Role::where(['scope' => 'tenant', 'scope_id' => $cid])->findOrFail($d['role_id']) : $m->role;
            if ($newRole->rank > $this->myRank($r)) {
                throw DomainError::forbidden('rank', 'Vous ne pouvez pas attribuer un rôle supérieur au vôtre.');
            }
            $losesAdmin = $m->role_id === $admin && ($newRole->id !== $admin || ($d['status'] ?? 'active') === 'revoked');
            if ($losesAdmin && Membership::where(['scope' => 'tenant', 'scope_id' => $cid, 'role_id' => $admin, 'status' => 'active'])->lockForUpdate()->count() <= 1) {
                throw DomainError::conflict('last_admin', 'Impossible de retirer le dernier administrateur.');
            }
            $before = ['role' => $m->role->key, 'status' => $m->status];
            $m->update(['role_id' => $newRole->id, 'status' => $d['status'] ?? $m->status, 'revoked_at' => ($d['status'] ?? null) === 'revoked' ? now() : null]);
            $m->user->increment('session_version');
            Tenant::audit($r, ($d['status'] ?? null) === 'revoked' ? 'team.revoked' : 'team.role_changed', 'membership', $m->user->public_id, $before, ['role' => $newRole->key, 'status' => $m->status]);
        });

        return $this->team($r);
    }

    public function saveRole(Request $r, ?int $id = null)
    {
        $this->requirePerm($r, 'team.manage');
        $d = $r->validate(['name' => 'required|string|max:80', 'permissions' => 'required|array|min:1', 'permissions.*' => 'string|in:'.implode(',', array_keys(Rbac::TENANT))]);
        $cid = $this->cid($r);
        $mine = Rbac::permissionsOf($r->user(), 'tenant', $cid);
        if ($extra = array_diff($d['permissions'], $mine)) {
            throw DomainError::forbidden('perm_escalation', 'Vous ne pouvez accorder que des permissions que vous détenez : '.implode(', ', $extra).'.');
        }
        $role = $id ? Role::where(['scope' => 'tenant', 'scope_id' => $cid])->findOrFail($id) : null;
        if ($role?->is_system) {
            throw DomainError::forbidden('system_role', 'Les rôles système ne sont pas modifiables : créez un rôle personnalisé.');
        }
        $role ??= Role::create(['scope' => 'tenant', 'scope_id' => $cid, 'key' => 'custom_'.Str::lower(Str::random(8)), 'name' => $d['name'], 'rank' => max(1, min($this->myRank($r) - 1, 70)), 'is_system' => false]);
        $role->update(['name' => $d['name']]);
        $role->permissions()->sync(Permission::whereIn('key', array_map(fn ($k) => 't:'.$k, $d['permissions']))->pluck('id'));
        Tenant::audit($r, $id ? 'team.role_updated' : 'team.role_created', 'role', $role->key, after: ['permissions' => $d['permissions']]);

        return $this->team($r);
    }

    // ---------- D27 ----------
    public function audit(Request $r)
    {
        $q = AuditLog::where('company_id', $this->cid($r))
            ->when($r->action, fn ($q, $a) => $q->where('action', 'like', $a.'%'))->when($r->actor, fn ($q, $a) => $q->where('actor_label', 'like', "%$a%"))
            ->when($r->object, fn ($q, $o) => $q->where(fn ($w) => $w->where('object_type', $o)->orWhere('object_id', 'like', "%$o%")))
            ->when($r->outcome, fn ($q, $o) => $q->where('outcome', $o))
            ->when($r->from, fn ($q, $f) => $q->where('created_at', '>=', $f))->when($r->to, fn ($q, $t) => $q->where('created_at', '<=', Carbon::parse($t)->endOfDay()))->orderByDesc('id');
        if ($r->query('format') === 'csv') {
            return $this->csv($r, 'journal.csv', ['Date', 'Acteur', 'Rôle', 'Action', 'Objet', 'Référence', 'Résultat', 'Motif', 'Corrélation'],
                $q->cursor()->map(fn ($a) => [$a->created_at, $a->actor_label, $a->actor_role, $a->action, $a->object_type, $a->object_id, $a->outcome, $a->reason, $a->correlation_id]), 'audit.exported');
        }
        $p = $q->paginate(Platform::perPage($r));

        return response()->json(['data' => collect($p->items())->map(fn ($a) => ['id' => $a->public_id, 'at' => $a->created_at, 'actor' => $a->actor_label, 'role' => $a->actor_role, 'action' => $a->action, 'object_type' => $a->object_type,
            'object_id' => $a->object_id, 'outcome' => $a->outcome, 'reason' => $a->reason, 'before' => $a->before, 'after' => $a->after, 'ip' => $a->ip ? preg_replace('/\.\d+$/', '.x', $a->ip) : null, 'correlation_id' => $a->correlation_id]), 'meta' => $this->meta($p)]);
    }

    // ---------- D28 ----------
    public function settings(Request $r)
    {
        return response()->json(['data' => Tenant::settings($this->cid($r)), 'company' => ['name' => Tenant::company($r)->trade_name, 'city' => Tenant::company($r)->city, 'network' => Tenant::company($r)->source === 'platform']]);
    }

    public function updateSettings(Request $r, string $section)
    {
        $this->requirePerm($r, 'settings.update');
        abort_unless(array_key_exists($section, Tenant::DEFAULTS), 404);
        abort_if($section === 'courier_requirements' && Tenant::company($r)->source !== 'platform', 404); // D43 : exigences fixées par la plateforme
        $rules = match ($section) {
            'general' => ['display_name' => 'nullable|string|max:120', 'support_email' => 'nullable|email|max:190', 'support_phone' => ['nullable', 'regex:/^\+225\d{10}$/']],
            'hours' => collect(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])->flatMap(fn ($k) => ["$k.closed" => 'required|boolean', "$k.open" => "nullable|required_if:$k.closed,false|date_format:H:i", "$k.close" => "nullable|required_if:$k.closed,false|date_format:H:i|after:$k.open"])->all(),
            'dispatch' => ['max_active_per_courier' => 'required|integer|min:1|max:20', 'gps_stale_minutes' => 'required|integer|min:1|max:120', 'late_after_minutes' => 'required|integer|min:0|max:1440', 'require_available' => 'required|boolean', 'claim_due_hours' => 'required|integer|min:1|max:720'],
            'courier_pay' => ['mode' => 'required|in:none,fixed,percent', 'value' => 'required|integer|min:0|max:100000000'],
            'courier_requirements' => collect(Vehicles::allCodes())->flatMap(fn ($k) => [$k => 'sometimes|array|min:1', "$k.*" => 'in:identity,license,insurance,vehicle,vehicle_photo,selfie'])->all(),
            'proof' => ['delivery' => 'required|array|min:1', 'delivery.*' => 'in:photo,otp,signature'],
            'notifications' => ['inapp_incident' => 'required|boolean', 'inapp_claim' => 'required|boolean', 'inapp_ticket' => 'required|boolean', 'email_incident' => 'required|boolean'],
            'security' => ['session_minutes' => 'required|integer|min:15|max:1440'],
            'pickup' => ['windows' => 'present|array|max:12', 'windows.*.start' => 'required|date_format:H:i', 'windows.*.end' => 'required|date_format:H:i', 'windows.*.capacity' => 'required|integer|min:1|max:1000',
                'days_ahead' => 'required|integer|min:1|max:60', 'lead_minutes' => 'required|integer|min:0|max:1440'],
        };
        $d = $r->validate($rules + ['version' => 'required|integer', 'confirm' => 'nullable|boolean'], ['support_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.']);
        $cid = $this->cid($r);
        if ($section === 'courier_pay' && $d['mode'] === 'percent' && $d['value'] > 10000) {
            throw DomainError::rule('value_invalid', 'Pourcentage exprimé en points de base (max 10 000).');
        }
        if ($section === 'proof' && in_array('otp', $d['delivery'], true) && IntegrationConfig::where('key', 'sms')->value('status') !== 'active') {
            throw DomainError::rule('channel_not_ready', 'Le code de remise exige un canal SMS configuré et vérifié.');
        }
        if (in_array($section, ['courier_pay', 'security', 'proof'], true) && empty($d['confirm'])) {
            throw DomainError::rule('confirm_required', 'Changement sensible : confirmation requise.');
        }
        if ($section === 'pickup') {
            foreach ($d['windows'] as $i => $w) {
                if ($w['end'] <= $w['start']) {
                    throw DomainError::rule('window_invalid', 'Créneau '.($i + 1).' : la fin doit suivre le début.');
                }
            }
            $d['windows'] = collect($d['windows'])->sortBy('start')->values()->all();
        }
        $val = array_diff_key($d, ['version' => 1, 'confirm' => 1]);
        $row = DB::transaction(function () use ($cid, $section, $val, $d, $r) {
            $row = CompanySetting::where('company_id', $cid)->lockForUpdate()->first();
            if ((int) ($row?->version ?? 0) !== (int) $d['version']) {
                throw DomainError::conflict('stale_version', 'Paramètres modifiés entre-temps.');
            }
            $all = $row?->value ?? [];
            $before = $all[$section] ?? Tenant::DEFAULTS[$section];
            $all[$section] = $val;
            $row ? $row->update(['value' => $all, 'version' => $row->version + 1, 'updated_by' => $r->user()->id]) : $row = CompanySetting::create(['company_id' => $cid, 'value' => $all, 'version' => 1, 'updated_by' => $r->user()->id]);
            Tenant::audit($r, 'settings.updated', 'settings', $section, $before, $val);

            return $row;
        });

        return response()->json(['data' => Tenant::settings($cid)]);
    }
}
