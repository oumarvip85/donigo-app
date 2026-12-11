<?php

namespace App\Support;

use App\Models\CompanySetting;
use App\Models\DeliveryCompany;
use App\Models\InboxNotification;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Contexte tenant (entreprise de livraison). Le tenant est toujours dérivé du membership en session,
 * jamais d'un identifiant envoyé par le client.
 */
class Tenant
{
    public static function company(?Request $r = null): DeliveryCompany
    {
        $c = ($r ?? request())->attributes->get('tenant');
        if (! $c) {
            throw new DomainError('tenant_required', 'Contexte entreprise requis.', 403);
        }

        return $c;
    }

    public static function id(?Request $r = null): int
    {
        return self::company($r)->id;
    }

    public static function audit(Request $r, string $action, ?string $objectType = null, $objectId = null, ?array $before = null, ?array $after = null, ?string $reason = null, string $outcome = 'success')
    {
        return Platform::audit($r->user(), $action, $objectType, $objectId, $before, $after, $reason, self::id($r), $outcome);
    }

    /** Valeurs par défaut de développement explicites ; toutes modifiables en D28. Aucune valeur commerciale. */
    public const DEFAULTS = [
        'general' => ['display_name' => null, 'timezone' => 'Africa/Abidjan', 'currency' => 'XOF', 'support_email' => null, 'support_phone' => null],
        'hours' => [
            'mon' => ['closed' => true, 'open' => null, 'close' => null], 'tue' => ['closed' => true, 'open' => null, 'close' => null],
            'wed' => ['closed' => true, 'open' => null, 'close' => null], 'thu' => ['closed' => true, 'open' => null, 'close' => null],
            'fri' => ['closed' => true, 'open' => null, 'close' => null], 'sat' => ['closed' => true, 'open' => null, 'close' => null],
            'sun' => ['closed' => true, 'open' => null, 'close' => null],
        ],
        'dispatch' => ['max_active_per_courier' => 1, 'gps_stale_minutes' => 5, 'late_after_minutes' => 15, 'require_available' => true, 'claim_due_hours' => 72],
        'courier_pay' => ['mode' => 'none', 'value' => 0],
        'courier_requirements' => [
            'foot' => ['identity'], 'bike' => ['identity'],
            'moto' => ['identity', 'license', 'insurance', 'vehicle'], 'car' => ['identity', 'license', 'insurance', 'vehicle'], 'van' => ['identity', 'license', 'insurance', 'vehicle'],
        ],
        'proof' => ['delivery' => ['photo']],
        'notifications' => ['inapp_incident' => true, 'inapp_claim' => true, 'inapp_ticket' => true, 'email_incident' => false],
        'security' => ['session_minutes' => 480],
        'pickup' => ['windows' => [], 'days_ahead' => 7, 'lead_minutes' => 60],
    ];

    public static function settings(int $companyId): array
    {
        $row = CompanySetting::where('company_id', $companyId)->first();
        $v = $row?->value ?? [];
        $out = [];
        foreach (self::DEFAULTS as $k => $def) {
            $out[$k] = array_replace($def, $v[$k] ?? []);
        }
        $out['_version'] = $row?->version ?? 0;

        return $out;
    }

    public static function setting(int $companyId, string $section, string $key, $default = null)
    {
        return self::settings($companyId)[$section][$key] ?? $default;
    }

    /** Membres actifs du tenant (utilisateurs) disposant d'une permission. */
    public static function usersWith(int $companyId, string $perm)
    {
        return Membership::where(['scope' => 'tenant', 'scope_id' => $companyId, 'status' => 'active'])->with('user')->get()
            ->filter(fn ($m) => $m->user && in_array($perm, Rbac::permissionsOf($m->user, 'tenant', $companyId), true))
            ->pluck('user');
    }

    public static function notify(int $companyId, string $perm, string $type, string $title, ?string $link = null, ?string $dedupe = null, ?string $body = null): void
    {
        foreach (self::usersWith($companyId, $perm) as $u) {
            $attrs = ['user_id' => $u->id, 'type' => $type, 'title' => $title, 'body' => $body, 'link' => $link];
            $dedupe ? InboxNotification::firstOrCreate(['dedupe_key' => $dedupe.':'.$u->id], $attrs) : InboxNotification::create($attrs);
        }
    }

    public static function notifyUser(User $u, string $type, string $title, ?string $link = null, ?string $body = null): void
    {
        InboxNotification::create(['user_id' => $u->id, 'type' => $type, 'title' => $title, 'body' => $body, 'link' => $link]);
    }
}
