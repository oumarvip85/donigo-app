<?php

namespace App\Domain;

use App\Models\Assignment;
use App\Models\CourierPosition;
use App\Models\CourierProfile;
use App\Models\Shipment;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Éligibilité et attribution atomique (un seul livreur actif par mission). */
class Dispatch
{
    public const ASSIGNABLE = ['CONFIRMED', 'SEARCHING', 'ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'RETURN_PENDING'];

    public static function lastPosition(int $courierId): ?CourierPosition
    {
        return CourierPosition::where('courier_id', $courierId)->orderByDesc('recorded_at')->first();
    }

    public static function haversine(float $a1, float $o1, float $a2, float $o2): int
    {
        $r = 6371000;
        $dLat = deg2rad($a2 - $a1);
        $dLng = deg2rad($o2 - $o1);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a1)) * cos(deg2rad($a2)) * sin($dLng / 2) ** 2;

        return (int) round(2 * $r * asin(min(1, sqrt($h))));
    }

    /** Candidats du tenant avec critères d'éligibilité explicites. */
    public static function candidates(Shipment $s): array
    {
        $cfg = Tenant::settings($s->company_id)['dispatch'];
        $stale = (int) $cfg['gps_stale_minutes'];
        $couriers = CourierProfile::where('company_id', $s->company_id)->whereIn('status', ['approved', 'suspended'])->with('user:id,name')->get();
        $loads = Assignment::whereNotNull('active_shipment_id')->whereIn('courier_id', $couriers->pluck('id'))->selectRaw('courier_id, count(*) n')->groupBy('courier_id')->pluck('n', 'courier_id');
        $out = [];
        foreach ($couriers as $c) {
            $pos = self::lastPosition($c->id);
            $reasons = [];
            if ($c->status !== 'approved' || $c->suspended_at) {
                $reasons[] = 'Livreur suspendu';
            }
            if ($c->restricted_at) {
                $reasons[] = 'Restreint par la plateforme';
            }
            if ($cfg['require_available'] && ! $c->available) {
                $reasons[] = 'Hors ligne';
            }
            $load = (int) ($loads[$c->id] ?? 0);
            if ($load >= (int) $cfg['max_active_per_courier'] && (int) $s->courier_id !== $c->id) {
                $reasons[] = 'Charge maximale atteinte';
            }
            if ((int) $s->courier_id === $c->id && Assignment::where('active_shipment_id', $s->id)->where('courier_id', $c->id)->exists()) {
                $reasons[] = 'Déjà attribué à cette mission';
            }
            $distance = ($pos && $s->origin_lat !== null) ? self::haversine((float) $pos->lat, (float) $pos->lng, (float) $s->origin_lat, (float) $s->origin_lng) : null;
            $out[] = [
                'id' => $c->public_id, 'name' => $c->user?->name, 'vehicle' => $c->vehicle, 'zone' => $c->zone, 'available' => $c->available,
                'load' => $load, 'rating' => $c->rating_x100 ? round($c->rating_x100 / 100, 2) : null, 'missions' => $c->missions_count,
                'distance_m' => $distance, 'last_seen' => $pos?->recorded_at, 'gps_stale' => ! $pos || $pos->recorded_at->lt(now()->subMinutes($stale)),
                'eligible' => ! $reasons, 'reasons' => $reasons,
            ];
        }
        usort($out, fn ($a, $b) => [! $a['eligible'], $a['distance_m'] ?? PHP_INT_MAX, $a['load']] <=> [! $b['eligible'], $b['distance_m'] ?? PHP_INT_MAX, $b['load']]);

        return $out;
    }

    /**
     * Attribution transactionnelle. Conflit explicite (409) si la mission a changé ou si une autre attribution
     * active existe déjà ; l'index unique sur active_shipment_id garantit un seul gagnant même en course.
     */
    public static function assign(Shipment $s, CourierProfile $c, User $by, ?int $expectedVersion, ?string $reason = null): Shipment
    {
        try {
            return DB::transaction(function () use ($s, $c, $by, $expectedVersion, $reason) {
                $s = ShipmentFlow::lock($s, $expectedVersion);
                if (! in_array($s->status, self::ASSIGNABLE, true)) {
                    throw DomainError::conflict('not_assignable', 'Mission non attribuable dans son état actuel (garde du colis).');
                }
                if ($c->company_id !== $s->company_id) {
                    throw DomainError::forbidden('cross_tenant', 'Livreur hors de votre entreprise.');
                }
                $cand = collect(self::candidates($s))->firstWhere('id', $c->public_id);
                if (! $cand || ! $cand['eligible']) {
                    throw DomainError::rule('courier_not_eligible', 'Livreur non éligible : '.implode(', ', $cand['reasons'] ?? ['inconnu']).'.');
                }
                $active = Assignment::where('active_shipment_id', $s->id)->lockForUpdate()->first();
                $isReturn = $s->status === 'RETURN_PENDING';
                if ($active) {
                    if (! $reason || mb_strlen(trim($reason)) < 5) {
                        throw DomainError::rule('reason_required', 'Motif de réattribution obligatoire.');
                    }
                    ShipmentFlow::releaseActive($s, 'Réattribution : '.$reason);
                }
                Assignment::create([
                    'shipment_id' => $s->id, 'company_id' => $s->company_id, 'courier_id' => $c->id, 'kind' => $isReturn ? 'return' : 'delivery',
                    'status' => 'active', 'active_shipment_id' => $s->id, 'reason' => $reason, 'assigned_by' => $by->id,
                ]);
                $s = ShipmentFlow::move($s, $isReturn ? 'RETURN_PENDING' : 'ASSIGNED', $active ? 'reassigned' : 'assigned', 'staff', $by->id, $reason, ['courier_id' => $c->id]);
                if ($c->user) {
                    Tenant::notifyUser($c->user, 'mission', 'Nouvelle mission '.$s->reference, null, $s->origin_commune.' → '.$s->destination_commune);
                }
                Platform::emit('assignment.created', 'shipment', $s->public_id, $s->company_id, ['courier' => $c->public_id]);

                return $s;
            });
        } catch (QueryException $e) {
            if (str_contains(strtolower($e->getMessage()), 'unique')) {
                throw DomainError::conflict('already_assigned', 'Un autre livreur vient d\'être attribué à cette mission.');
            }
            throw $e;
        }
    }
}
