<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\OutboxEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Services transverses : audit immuable, outbox, références, masquage, CSV, erreurs. */
class Platform
{
    public static function audit(?User $actor, string $action, ?string $objectType = null, $objectId = null, ?array $before = null, ?array $after = null, ?string $reason = null, ?int $companyId = null, string $outcome = 'success', ?string $role = null): AuditLog
    {
        $req = app()->bound('request') ? request() : null;
        $role ??= $req?->attributes->get('tenant_role') ?? $actor?->platformMembership()?->role?->name;

        return AuditLog::create([
            'actor_id' => $actor?->id,
            'actor_label' => $actor ? $actor->name : 'Système',
            'actor_role' => $role,
            'company_id' => $companyId,
            'action' => $action,
            'object_type' => $objectType,
            'object_id' => $objectId !== null ? (string) $objectId : null,
            'outcome' => $outcome,
            'before' => self::redact($before),
            'after' => self::redact($after),
            'reason' => $reason,
            'ip' => $req?->ip(),
            'correlation_id' => $req?->attributes->get('correlation_id'),
            'created_at' => now(),
        ]);
    }

    /** Retire secrets et coordonnées des diffs d'audit. */
    public static function redact(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }
        $sensitive = ['password', 'secret', 'totp_secret', 'token', 'token_hash', 'recovery_codes', 'remember_token'];
        $pii = ['contact_phone', 'phone', 'contact_email', 'email'];
        foreach ($data as $k => $v) {
            if (in_array($k, $sensitive, true)) {
                $data[$k] = '[secret]';
            } elseif (in_array($k, $pii, true) && is_string($v)) {
                $data[$k] = self::mask($v);
            } elseif (is_array($v)) {
                $data[$k] = self::redact($v);
            }
        }

        return $data;
    }

    public static function mask(?string $v): ?string
    {
        if ($v === null || $v === '') {
            return $v;
        }
        if (str_contains($v, '@')) {
            [$a, $d] = explode('@', $v, 2);

            return mb_substr($a, 0, 2).'***@'.$d;
        }

        return mb_substr($v, 0, 4).str_repeat('•', max(0, mb_strlen($v) - 6)).mb_substr($v, -2);
    }

    public static function emit(string $type, string $resourceType, $resourceId, ?int $tenantId = null, array $payload = []): OutboxEvent
    {
        return OutboxEvent::create([
            'event_id' => (string) Str::uuid(),
            'type' => $type,
            'resource_type' => $resourceType,
            'resource_id' => (string) $resourceId,
            'tenant_id' => $tenantId,
            'payload' => $payload,
            'occurred_at' => now(),
        ]);
    }

    /** Référence lisible unique : PREFIX-AAAAMM-XXXXX (séquence par préfixe, verrouillée). */
    public static function reference(string $prefix, string $table, string $column = 'reference'): string
    {
        return DB::transaction(function () use ($prefix, $table, $column) {
            $stem = $prefix.'-'.now()->format('ym').'-';
            $last = DB::table($table)->where($column, 'like', $stem.'%')->lockForUpdate()->orderByDesc($column)->value($column);
            $n = $last ? ((int) substr($last, strlen($stem))) + 1 : 1;

            return $stem.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
        });
    }

    public static function csv(string $filename, array $header, iterable $rows)
    {
        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header, ';');
            foreach ($rows as $r) {
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $r), ';');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public static function error(string $code, string $message, int $status, array $extra = [])
    {
        return response()->json(['error' => array_merge(['code' => $code, 'message' => $message, 'correlation_id' => request()->attributes->get('correlation_id')], $extra)], $status);
    }

    public static function perPage(Request $r): int
    {
        return max(1, min(100, (int) $r->query('per_page', 25)));
    }
}
