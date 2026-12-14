<?php

namespace App\Support;

use App\Domain\Dispatch;
use App\Models\CourierPosition;
use App\Models\Shipment;
use App\Models\TrackingState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Suivi en direct d'une mission (cahier navigation §4–§8).
 * - Le livreur attribué envoie ses fixes GPS ; le serveur valide (mission, fraîcheur, ordre), garde le dernier état,
 *   calcule la progression le long de l'itinéraire routier de l'étape et ne recalcule l'itinéraire qu'au besoin
 *   (nouvelle étape, écart durable, itinéraire ancien) : jamais un appel payant par point.
 * - L'état n'est jamais déduit de la position : les étapes viennent des statuts métier (ShipmentFlow).
 * - Diffusion : instantané HTTPS + Firebase Realtime Database si configurée ; aucune ETA ni position inventée.
 */
class Tracking
{
    /** Statut → [étape, phase]. ACCEPTED : mission acceptée, le livreur n'a pas encore appuyé sur « Je suis en route » (ni itinéraire ni ETA). Les autres statuts ferment le suivi. */
    public const LIVE = [
        'ASSIGNED' => ['pickup', 'ACCEPTED'], 'EN_ROUTE_PICKUP' => ['pickup', 'TO_PICKUP'], 'ARRIVED_PICKUP' => ['pickup', 'WAITING_PICKUP'],
        'COLLECTED' => ['dropoff', 'TO_DROPOFF'], 'EN_ROUTE_DROPOFF' => ['dropoff', 'TO_DROPOFF'], 'ARRIVED_DROPOFF' => ['dropoff', 'WAITING_DROPOFF'],
        'RETURNING' => ['return', 'RETURNING'],
    ];

    public const GOOD_M = 50;      // précision au-delà : position faible

    public const EXACT_M = 100;    // au-delà : position approximative, jamais utilisée pour la progression

    public const OFF_ROUTE_M = 60; // écart au tracé

    public static function leg(Shipment $s): ?string
    {
        return self::LIVE[$s->status][0] ?? null;
    }

    public static function target(Shipment $s, ?string $leg): ?array
    {
        return match ($leg) {
            'pickup', 'return' => $s->origin_lat === null ? null : ['lat' => $s->origin_lat, 'lng' => $s->origin_lng, 'label' => $s->origin_label, 'kind' => $leg === 'return' ? 'return' : 'pickup'],
            'dropoff' => $s->dest_lat === null ? null : ['lat' => $s->dest_lat, 'lng' => $s->dest_lng, 'label' => $s->destination_label, 'kind' => 'dropoff'],
            default => null,
        };
    }

    /** État de suivi de la mission ; nouvel état (nouveau flux) si le livreur a changé. */
    public static function state(Shipment $s): ?TrackingState
    {
        if (! $s->courier_id) {
            return null;
        }
        $t = TrackingState::where('shipment_id', $s->id)->first();
        if ($t && (int) $t->courier_id !== (int) $s->courier_id) {
            // réattribution : l'ancien flux est révoqué et aucune ancienne position n'est conservée
            self::closeFeed($t);
            $t->update(['courier_id' => $s->courier_id, 'rt_key' => Str::random(32), 'epoch' => $t->epoch + 1, 'stream' => null, 'seq' => null, 'lat' => null, 'lng' => null,
                'accuracy_m' => null, 'speed_mps' => null, 'bearing_deg' => null, 'quality' => null, 'captured_at' => null, 'received_at' => null, 'closed_at' => null] + self::noRoute());
        }

        return $t ?? TrackingState::create(['shipment_id' => $s->id, 'courier_id' => $s->courier_id, 'rt_key' => Str::random(32)]);
    }

    private static function noRoute(): array
    {
        return ['route_polyline' => null, 'route_leg' => null, 'route_leg_version' => null, 'route_distance_m' => null, 'route_duration_s' => null, 'route_source' => null,
            'route_error' => null, 'route_computed_at' => null, 'route_index' => 0, 'off_route' => 0, 'remaining_m' => null, 'remaining_s' => null, 'progress_at' => null,
            'eta_speed_mps' => null, 'eta_obs_s' => 0, 'device_eta_s' => null, 'device_eta_at' => null];
    }

    /** Appelé après chaque changement de statut ou de livreur (après validation de la transaction). */
    public static function onStatus(Shipment $s): void
    {
        $t = self::state($s);
        if (! $t) {
            return;
        }
        $leg = self::leg($s);
        if (! $leg) {
            if (! $t->closed_at) {
                $t->update(['closed_at' => now(), 'status_version' => $t->status_version + 1, 'leg' => null] + self::noRoute());
                self::closeFeed($t);
            }

            return;
        }
        $patch = ['status_version' => $t->status_version + 1, 'closed_at' => null];
        if ($t->leg !== $leg) {
            // nouvelle étape : l'itinéraire et l'ETA de l'étape précédente sont invalidés
            $patch += ['leg' => $leg, 'leg_version' => $t->leg_version + 1] + self::noRoute();
        }
        $t->update($patch);
        if ($t->lat !== null && $t->leg_version !== $t->route_leg_version && in_array(self::LIVE[$s->status][1], ['TO_PICKUP', 'TO_DROPOFF', 'RETURNING'], true)) {
            self::refreshRoute($t, $s);
        }
        self::publish($t, $s, true);
    }

    /**
     * Fix GPS du livreur attribué. Renvoie ['accepted' => bool, 'reason' => ?, ...progression].
     * Ancien, doublon ou hors séquence : ignoré sans écraser le dernier fix valide.
     */
    public static function ingest(Shipment $s, array $d): array
    {
        $leg = self::leg($s);
        if (! $leg) {
            throw DomainError::conflict('tracking_closed', 'Mission terminée ou en attente : suivi arrêté.');
        }
        $now = now();
        $cap = Carbon::parse($d['captured_at']);
        if ($cap->gt($now->copy()->addSeconds(60)) || $cap->lt($now->copy()->subMinutes(5))) {
            // heure du téléphone fausse (fréquent) : le point est reçu maintenant, il est daté à la réception.
            // Un point réellement ancien est écarté par l'ordre des envois (seq) et la date du dernier point accepté.
            self::reject($s, 'clock_skew');
            $cap = $now->copy();
        }

        return DB::transaction(function () use ($s, $d, $cap, $now, $leg) {
            $t = self::state($s);
            $t = TrackingState::whereKey($t->id)->lockForUpdate()->first();
            if ($t->captured_at && $cap->lte($t->captured_at)) {
                self::reject($s, 'old_or_duplicate');

                return ['accepted' => false, 'reason' => 'old_or_duplicate'];
            }
            if ($t->stream === $d['stream'] && $t->seq !== null && (int) $d['seq'] <= (int) $t->seq) {
                self::reject($s, 'old_or_duplicate');

                return ['accepted' => false, 'reason' => 'old_or_duplicate'];
            }
            $acc = isset($d['accuracy_m']) ? (float) $d['accuracy_m'] : null;
            $quality = $acc === null || $acc > self::EXACT_M ? 'approximate' : ($acc > self::GOOD_M ? 'low' : 'good');
            if ($t->lat !== null && $t->captured_at && $quality !== 'approximate') {
                $dt = max(1, $t->captured_at->diffInMilliseconds($cap) / 1000);
                if (Dispatch::haversine($t->lat, $t->lng, (float) $d['lat'], (float) $d['lng']) / $dt > 70) {
                    $quality = 'suspect'; // saut > 250 km/h : conservé (pas de blocage abusif) mais non utilisé pour la progression
                }
            }
            $t->fill(['stream' => $d['stream'], 'seq' => (int) $d['seq'], 'lat' => (float) $d['lat'], 'lng' => (float) $d['lng'], 'accuracy_m' => $acc,
                'speed_mps' => isset($d['speed_mps']) && $d['speed_mps'] >= 0 ? (float) $d['speed_mps'] : null,
                'bearing_deg' => isset($d['bearing_deg']) && $d['bearing_deg'] >= 0 ? fmod((float) $d['bearing_deg'], 360) : null,
                'quality' => $quality, 'captured_at' => $cap, 'received_at' => $now, 'leg' => $t->leg ?? $leg]);
            if ($t->leg !== $leg) {
                $t->fill(['leg' => $leg, 'leg_version' => $t->leg_version + 1] + self::noRoute());
            }
            if (in_array($quality, ['good', 'low'], true)) {
                self::progress($t);
            }
            $t->save();
            // position du livreur pour l'attribution existante (même cadence qu'avant : 10 s)
            $last = Dispatch::lastPosition($s->courier_id);
            if (! $last || $last->recorded_at->lt(now()->subSeconds(10))) {
                CourierPosition::create(['courier_id' => $s->courier_id, 'lat' => $t->lat, 'lng' => $t->lng, 'accuracy_m' => $acc === null ? null : (int) round($acc), 'recorded_at' => $now]);
            }

            return ['accepted' => true, 'state' => $t];
        }, 3) + ['leg' => $leg];
    }

    /** Compteur des points refusés ou corrigés par mission (diagnostic tracking:recent, 1 jour). */
    public static function reject(Shipment $s, string $reason): void
    {
        $k = "trk:rej:{$s->id}:{$reason}";
        Cache::add($k, 0, 86400);
        Cache::increment($k);
    }

    /** @return array<string,int> */
    public static function rejections(Shipment $s): array
    {
        $out = [];
        foreach (['clock_skew', 'old_or_duplicate'] as $r) {
            if ($n = (int) Cache::get("trk:rej:{$s->id}:{$r}", 0)) {
                $out[$r] = $n;
            }
        }

        return $out;
    }

    /** Après acceptation d'un fix : recalcul si nécessaire puis diffusion (hors transaction). */
    public static function afterIngest(TrackingState $t, Shipment $s): void
    {
        $phase = self::LIVE[$s->status][1] ?? null;
        $moving = in_array($phase, ['TO_PICKUP', 'TO_DROPOFF', 'RETURNING'], true);
        $good = $t->quality === 'good' || ($t->quality === 'low' && ($t->route_polyline === null || $t->off_route >= 3));
        if (self::deviceLive($t)) {
            $moving = false; // la navigation Google du livreur fournit l'itinéraire : pas de recalcul serveur concurrent
        }
        $newLeg = $t->route_leg_version !== $t->leg_version;
        $age = $t->route_computed_at ? $t->route_computed_at->diffInSeconds(now()) : PHP_INT_MAX;
        $published = false;
        if ($moving && $good && ($newLeg || ($t->off_route >= 2 && $age >= 20) || ($age >= 600 && ($t->speed_mps ?? 0) > 1))) {
            $published = self::refreshRoute($t, $s);
        }
        self::publish($t, $s, $published);
    }

    /** Recalcul de l'itinéraire de l'étape depuis le dernier fix (un seul calcul à la fois par mission). */
    public static function refreshRoute(TrackingState $t, Shipment $s): bool
    {
        $target = self::target($s, $t->leg);
        if (! $target || $t->lat === null || Cache::has("trk:rfail:{$t->id}")) {
            return false;
        }
        $lock = Cache::lock("trk:route:{$t->id}", 15);
        if (! $lock->get()) {
            return false;
        }
        try {
            $legVersion = $t->leg_version;
            try {
                $r = Geo::route($t->lat, $t->lng, $target['lat'], $target['lng']);
            } catch (GeoException $e) {
                Cache::put("trk:rfail:{$t->id}", 1, 30);
                $t->update(['route_error' => $e->errorCode]);

                return false;
            }
            $t->refresh();
            if ($t->leg_version !== $legVersion || self::deviceLive($t)) {
                return false; // réponse tardive d'une étape précédente, ou itinéraire de la navigation du livreur déjà en place : ignorée
            }
            $t->fill(['route_version' => $t->route_version + 1, 'route_leg' => $t->leg, 'route_leg_version' => $legVersion, 'route_polyline' => self::encode($r['points']),
                'route_distance_m' => $r['distance_m'], 'route_duration_s' => $r['duration_s'], 'route_source' => $r['provider'] ?? null, 'route_error' => null,
                'route_computed_at' => now(), 'route_index' => 0, 'off_route' => 0, 'remaining_m' => null]);
            self::progress($t);
            $t->save();

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Progression le long de l'itinéraire : projection du fix sur le tracé, près de la dernière position connue
     * (pas de saut vers une voie parallèle éloignée), reste mesuré le long du tracé et non à vol d'oiseau.
     */
    public static function progress(TrackingState $t): void
    {
        if (! $t->route_polyline || $t->lat === null || $t->route_leg_version !== $t->leg_version) {
            return;
        }
        $pts = Geo::decode($t->route_polyline);
        $n = count($pts);
        if ($n < 2) {
            return;
        }
        [$best, $bestD, $bestF] = self::project($pts, $t->lat, $t->lng, max(0, $t->route_index - 3), min($n - 2, $t->route_index + 80));
        if ($bestD > self::OFF_ROUTE_M) {
            $t->off_route = min(9, $t->off_route + 1);

            return; // hors tracé : dernière estimation conservée, recalcul demandé
        }
        $t->off_route = 0;
        $t->route_index = $best;
        $rest = (1 - $bestF) * self::dist($pts[$best], $pts[$best + 1]);
        for ($i = $best + 1; $i < $n - 1; $i++) {
            $rest += self::dist($pts[$i], $pts[$i + 1]);
        }
        $total = 0;
        for ($i = 0; $i < $n - 1; $i++) {
            $total += self::dist($pts[$i], $pts[$i + 1]);
        }
        $now = now();
        self::observeSpeed($t, $rest, $now);
        $t->remaining_m = (int) round($rest);
        $t->remaining_s = self::deviceLive($t)
            ? max(0, (int) $t->device_eta_s - (int) $t->device_eta_at->diffInSeconds($now)) // estimation Google (trafic compris) du trajet réellement suivi
            : self::eta($t, $rest, $total);
        $t->progress_at = $now;
    }

    /** Itinéraire et temps restant fournis par la navigation Google du livreur, encore frais (< 60 s). */
    public static function deviceLive(TrackingState $t): bool
    {
        return $t->route_source === 'device' && $t->device_eta_s !== null && $t->device_eta_at && $t->device_eta_at->gt(now()->subSeconds(60))
            && $t->route_leg_version === $t->leg_version;
    }

    /**
     * Itinéraire suivi par le livreur dans la navigation Google (tracé et/ou temps restant) : devient l'itinéraire affiché au client,
     * qui voit ainsi exactement le même parcours que le livreur. Ignoré si l'étape a changé entre-temps.
     *
     * @param  array{status:string,points?:array<int,array{0:float,1:float}>,remaining_s?:int|null,remaining_m?:int|null}  $d
     */
    public static function deviceRoute(Shipment $s, array $d): array
    {
        if ($d['status'] !== $s->status || ! self::leg($s)) {
            return ['accepted' => false, 'reason' => 'stale_status'];
        }
        $t = self::state($s);
        $routeChanged = false;
        DB::transaction(function () use ($s, $d, &$t, &$routeChanged) {
            $t = TrackingState::whereKey($t->id)->lockForUpdate()->first();
            $leg = self::leg($s);
            if ($t->leg !== $leg) {
                $t->fill(['leg' => $leg, 'leg_version' => $t->leg_version + 1] + self::noRoute());
            }
            if (! empty($d['points']) && count($d['points']) >= 2) {
                $t->fill(['route_version' => $t->route_version + 1, 'route_leg' => $leg, 'route_leg_version' => $t->leg_version, 'route_polyline' => self::encode($d['points']),
                    'route_distance_m' => $d['remaining_m'] ?? null, 'route_duration_s' => $d['remaining_s'] ?? null, 'route_source' => 'device', 'route_error' => null,
                    'route_computed_at' => now(), 'route_index' => 0, 'off_route' => 0, 'remaining_m' => null]);
                $routeChanged = true;
            }
            if (isset($d['remaining_s']) && $t->route_source === 'device') {
                $t->fill(['device_eta_s' => (int) $d['remaining_s'], 'device_eta_at' => now()]);
            }
            self::progress($t);
            if (isset($d['remaining_m']) && $t->route_source === 'device' && $t->remaining_m === null) {
                $t->remaining_m = (int) $d['remaining_m'];
            }
            $t->save();
        });
        self::publish($t, $s, $routeChanged);

        return ['accepted' => true, 'route_changed' => $routeChanged];
    }

    /** Constante de lissage de la vitesse observée (s) : réagit en ~1 min aux bouchons et accélérations, sans à-coups. */
    private const ETA_TAU_S = 45;

    /**
     * Vitesse réelle du livreur le long du tracé : distance effectivement gagnée vers la destination / temps écoulé
     * (arrêts, bouchons et ralentissements compris), moyenne lissée exponentiellement entre deux fixes.
     */
    private static function observeSpeed(TrackingState $t, float $rest, $now): void
    {
        if ($t->remaining_m === null || ! $t->progress_at) {
            return; // première mesure sur ce tracé : rien à comparer
        }
        $dt = $t->progress_at->diffInMilliseconds($now) / 1000;
        if ($dt < 1) {
            return;
        }
        if ($dt > 120) {
            $t->eta_speed_mps = null; // trou de suivi : on repart de la durée prévue
            $t->eta_obs_s = 0;

            return;
        }
        $v = max(0.0, ($t->remaining_m - $rest) / $dt);
        $v = min($v, 30.0); // > 108 km/h le long du tracé : bruit GPS
        $a = 1 - exp(-$dt / self::ETA_TAU_S);
        $t->eta_speed_mps = $t->eta_speed_mps === null ? $v : $t->eta_speed_mps + $a * ($v - $t->eta_speed_mps);
        $t->eta_obs_s = min(3600, (int) $t->eta_obs_s + (int) round($dt));
    }

    /**
     * Temps restant : durée prévue par l'itinéraire (rythme moyen de la route) corrigée par la vitesse réelle observée.
     * Le poids de l'observation monte avec le temps de suivi (70 % après 2 min) ; la vitesse retenue reste dans
     * [25 %, 250 %] du rythme prévu pour qu'un feu rouge ou un fix isolé ne fasse pas exploser l'estimation.
     */
    public static function eta(TrackingState $t, float $rest, float $total): ?int
    {
        if ($t->route_duration_s === null || $total <= 0) {
            return null;
        }
        $plan = $total / max(1, $t->route_duration_s); // m/s prévus
        $planned = $rest / $plan;
        if ($t->eta_speed_mps === null || $t->eta_obs_s < 20 || $rest < 30) {
            return (int) round($planned);
        }
        $w = min(0.7, $t->eta_obs_s / 120 * 0.7);
        $v = (1 - $w) * $plan + $w * (float) $t->eta_speed_mps;
        $v = max(0.25 * $plan, min(2.5 * $plan, $v));

        return (int) round($rest / $v);
    }

    /** [indice du segment, distance en m, fraction sur le segment] du point le plus proche dans [from, to]. */
    public static function project(array $pts, float $lat, float $lng, int $from, int $to): array
    {
        $k = cos(deg2rad($lat));
        $best = $from;
        $bestD = INF;
        $bestF = 0.0;
        for ($i = $from; $i <= $to; $i++) {
            $ax = ($pts[$i][1] - $lng) * $k * 111320;
            $ay = ($pts[$i][0] - $lat) * 110540;
            $bx = ($pts[$i + 1][1] - $lng) * $k * 111320;
            $by = ($pts[$i + 1][0] - $lat) * 110540;
            $dx = $bx - $ax;
            $dy = $by - $ay;
            $l2 = $dx * $dx + $dy * $dy;
            $f = $l2 > 0 ? max(0, min(1, -($ax * $dx + $ay * $dy) / $l2)) : 0;
            $d = hypot($ax + $f * $dx, $ay + $f * $dy);
            if ($d < $bestD) {
                [$best, $bestD, $bestF] = [$i, $d, $f];
            }
        }

        return [$best, $bestD, $bestF];
    }

    private static function dist(array $a, array $b): float
    {
        $k = cos(deg2rad(($a[0] + $b[0]) / 2));

        return hypot(($b[1] - $a[1]) * $k * 111320, ($b[0] - $a[0]) * 110540);
    }

    public static function encode(array $pts): string
    {
        $out = '';
        $pl = $pg = 0;
        foreach ($pts as [$la, $lo]) {
            $a = (int) round($la * 1e5);
            $b = (int) round($lo * 1e5);
            foreach ([$a - $pl, $b - $pg] as $v) {
                $v = $v < 0 ? ~($v << 1) : $v << 1;
                while ($v >= 0x20) {
                    $out .= chr((0x20 | ($v & 0x1F)) + 63);
                    $v >>= 5;
                }
                $out .= chr($v + 63);
            }
            [$pl, $pg] = [$a, $b];
        }

        return $out;
    }

    /** Instantané de suivi destiné aux observateurs autorisés et au livreur. */
    public static function snapshot(Shipment $s, ?TrackingState $t, bool $withRoute = true): array
    {
        [$leg, $phase] = self::LIVE[$s->status] ?? [null, null];
        $fresh = $t && $t->received_at ? (int) $t->received_at->diffInSeconds(now()) : null;
        $pos = $t && $t->lat !== null && $leg ? ['lat' => $t->lat, 'lng' => $t->lng, 'bearing_deg' => $t->bearing_deg, 'speed_mps' => $t->speed_mps, 'accuracy_m' => $t->accuracy_m,
            'quality' => $t->quality, 'captured_at' => $t->captured_at?->toIso8601ZuluString('millisecond'), 'received_at' => $t->received_at?->toIso8601ZuluString('millisecond'), 'age_s' => $fresh] : null;
        $routeOk = $t && $t->route_polyline && $t->route_leg_version === $t->leg_version;
        $moving = in_array($phase, ['TO_PICKUP', 'TO_DROPOFF', 'RETURNING'], true);
        $nav = $t && $moving ? ['route_version' => $routeOk ? $t->route_version : null, 'remaining_m' => $routeOk ? $t->remaining_m : null, 'remaining_s' => $routeOk ? $t->remaining_s : null,
            'computed_at' => $t->progress_at?->toIso8601ZuluString(), 'route_computed_at' => $t->route_computed_at?->toIso8601ZuluString(), 'source' => $t->route_source,
            'quality' => 'estimated', 'travel_mode' => 'DRIVE', 'off_route' => $t->off_route >= 2, 'error' => $routeOk ? null : $t->route_error] : null;

        return array_filter([
            'shipment_id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'phase' => $phase, 'live' => $leg !== null,
            'epoch' => $t?->epoch, 'status_version' => $t?->status_version, 'leg' => $leg, 'leg_version' => $t?->leg_version,
            'target' => self::target($s, $leg), 'pickup' => self::target($s, 'pickup'), 'dropoff' => self::target($s, 'dropoff'),
            'driver_position' => $pos, 'navigation' => $nav,
            'route' => $withRoute && $routeOk && $moving ? ['version' => $t->route_version, 'polyline' => $t->route_polyline, 'distance_m' => $t->route_distance_m, 'duration_s' => $t->route_duration_s] : null,
            'server_time' => now()->toIso8601ZuluString('millisecond'),
        ], fn ($v) => $v !== null) + ['driver_position' => null, 'navigation' => null];
    }

    /** Diffusion temps réel (si Firebase configurée) : état sans géométrie ; géométrie seulement quand l'itinéraire change. */
    public static function publish(TrackingState $t, Shipment $s, bool $routeChanged = false): void
    {
        if ($t->closed_at || ! Rtdb::available()) {
            return;
        }
        $snap = self::snapshot($s, $t, false);
        Rtdb::write('PATCH', "tracking/{$t->rt_key}", $snap);
        if ($routeChanged) {
            $full = self::snapshot($s, $t, true);
            Rtdb::write('PUT', "tracking/{$t->rt_key}/route", $full['route'] ?? null);
        }
    }

    /** Fin de mission ou réattribution : nœud et autorisations supprimés (les observateurs ne lisent plus rien). */
    public static function closeFeed(TrackingState $t): void
    {
        if (Rtdb::available()) {
            Rtdb::write('DELETE', "tracking/{$t->rt_key}");
            Rtdb::write('DELETE', "tracking_acl/{$t->rt_key}");
        }
    }

    /** Accès temps réel d'un observateur autorisé (contrôle de droits fait par l'appelant). */
    public static function access(TrackingState $t, int $userId): ?array
    {
        if ($t->closed_at || ! ($url = Rtdb::url())) {
            return null;
        }
        $uid = 'u'.substr(hash_hmac('sha256', (string) $userId, (string) config('app.key')), 0, 24);
        $ck = "trk:acl:{$t->rt_key}:$uid";
        if (! Cache::has($ck)) {
            if (! Rtdb::write('PUT', "tracking_acl/{$t->rt_key}/$uid", true)) {
                return null;
            }
            Cache::put($ck, 1, now()->addMinutes(50));
        }
        $tok = Rtdb::customToken($uid);

        return $tok ? ['url' => $url, 'path' => "tracking/{$t->rt_key}", 'token' => $tok, 'expires_in' => 3600] : null;
    }

    /**
     * Supervision (consoles) : dernier point GPS, fraîcheur et progression des missions suivies, sans tracé.
     *
     * @param  array<int>  $shipmentIds
     * @return array<int, array<string, mixed>> par identifiant interne de livraison
     */
    public static function board(array $shipmentIds): array
    {
        if (! $shipmentIds) {
            return [];
        }
        $out = [];
        foreach (TrackingState::whereIn('shipment_id', $shipmentIds)->whereNull('closed_at')->get() as $t) {
            $age = $t->captured_at ? max(0, (int) $t->captured_at->diffInSeconds(now())) : null;
            $routeOk = $t->route_polyline && $t->route_leg_version === $t->leg_version;
            $out[$t->shipment_id] = [
                'lat' => $t->lat, 'lng' => $t->lng, 'bearing_deg' => $t->bearing_deg, 'accuracy_m' => $t->accuracy_m, 'quality' => $t->quality,
                'captured_at' => $t->captured_at?->toIso8601ZuluString(), 'age_s' => $age, 'leg' => $t->leg,
                'freshness' => $age === null ? 'none' : ($age <= 15 ? 'live' : ($age <= 30 ? 'delayed' : ($age <= 60 ? 'last_known' : 'lost'))),
                'remaining_m' => $routeOk ? $t->remaining_m : null, 'remaining_s' => $routeOk ? $t->remaining_s : null,
                'off_route' => $t->off_route >= 2, 'route_error' => $routeOk ? null : $t->route_error,
            ];
        }

        return $out;
    }

    /** Cadence d'envoi conseillée au téléphone (s) : rapide en mouvement, lente à l'arrêt ou en attente. */
    public static function nextInterval(?TrackingState $t, Shipment $s): int
    {
        $phase = self::LIVE[$s->status][1] ?? null;
        if (! in_array($phase, ['TO_PICKUP', 'TO_DROPOFF', 'RETURNING'], true)) {
            return 15;
        }

        return ($t?->speed_mps ?? 0) > 1 ? 3 : 10;
    }

    /** Branché sur le modèle Shipment : exécuté après validation de la transaction, jamais bloquant. */
    public static function hook(Shipment $s): void
    {
        DB::afterCommit(function () use ($s) {
            try {
                self::onStatus($s->fresh());
            } catch (\Throwable $e) {
                Log::warning('tracking.on_status_failed', ['shipment' => $s->public_id, 'error' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 120)]);
            }
        });
    }
}
