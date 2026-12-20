<?php

namespace App\Support;

use App\Domain\Station;
use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\Shipment;
use App\Models\TrackingState;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Suivi du destinataire par lien secret (/suivi/{jeton}), sans compte ni application.
 * Aucune coordonnée GPS n'est exposée : statut, étapes, temps et distance restants estimés, code de remise.
 * Lien révocable par l'expéditeur ; inutilisable 24 h après la fin de la course.
 */
class PublicTracking
{
    public const KEEP_HOURS = 24;

    private const DONE = ['DELIVERED', 'CANCELLED', 'RETURNED'];

    public static function token(DeliveryRequest $q): string
    {
        if (! $q->track_token) {
            $q->forceFill(['track_token' => Str::random(32)])->save();
        }

        return $q->track_token;
    }

    public static function url(DeliveryRequest $q): ?string
    {
        return $q->track_token ? rtrim((string) config('app.url'), '/').'/suivi/'.$q->track_token : null;
    }

    /** Fin de course (livrée, annulée, retournée, recherche sans suite) et son heure. */
    private static function finishedAt(DeliveryRequest $q, ?Shipment $s): ?\Illuminate\Support\Carbon
    {
        if ($s) {
            return in_array($s->status, self::DONE, true) ? ($s->delivered_at ?? $s->updated_at) : null;
        }

        return in_array($q->status, ['cancelled', 'expired'], true) ? $q->updated_at : null;
    }

    public static function view(string $token): ?array
    {
        $q = DeliveryRequest::where('track_token', $token)->first();
        if (! $q) {
            return null;
        }
        $s = $q->shipment;
        $end = self::finishedAt($q, $s);
        if ($end && $end->lt(now()->subHours(self::KEEP_HOURS))) {
            return null;
        }
        $status = $s?->status;
        $station = $s && Station::of($s) ? Station::of($s) : ($q->station ?: null);
        [$state, $label] = self::state($q, $status, (bool) $station);
        $sender = User::find($q->sender_user_id);
        $courier = $s && $q->matched_courier_id && ! in_array($status, ['CANCELLED'], true) ? CourierProfile::with('user:id,first_name,name')->find($q->matched_courier_id) : null;

        return [
            'reference' => $q->reference,
            'state' => $state, 'label' => $label,
            'sender' => $sender ? ($sender->first_name ?: explode(' ', (string) $sender->name)[0]) : null,
            'recipient' => $q->recipient_name,
            'dropoff' => ['label' => $station ? null : $q->dropoff_label, 'commune' => $q->dropoff_commune],
            'station' => $station ? ['company' => $station['company'] ?? null, 'city' => $station['city'] ?? null, 'deposited_at' => $station['deposited_at'] ?? null] : null,
            'courier' => $courier ? ['name' => $courier->user->first_name ?: explode(' ', (string) $courier->user->name)[0], 'vehicle' => Vehicles::label($courier->vehicle)] : null,
            'eta' => $s ? self::eta($s) : null,
            'steps' => self::steps($q, $s, (bool) $station),
            'delivery_code' => $q->delivery_code && ! $end && ! $station ? Crypt::decryptString($q->delivery_code) : null,
            'to_pay' => self::toPay($q, $s, $end),
            'finished' => (bool) $end,
            'updated_at' => now()->toIso8601ZuluString(),
            'refresh_s' => $end ? 0 : 15,
        ];
    }

    /** Montant à remettre au livreur à la réception : article payé à la livraison et course si payée à la livraison. */
    private static function toPay(DeliveryRequest $q, ?Shipment $s, $end): ?array
    {
        if ($end || ($s && in_array($s->status, ['RETURN_PENDING', 'RETURNING'], true))) {
            return null;
        }
        $article = $s ? ($s->cod_status === 'expected' ? (int) $s->cod_amount_xof : 0) : (int) $q->article_xof;
        $mode = $s ? ($s->snapshot['payment_mode'] ?? null) : $q->payment_mode;
        $fee = $mode === 'cash_delivery' && (! $s || $s->payment_status !== 'paid') ? (int) ($s?->price_xof ?? $q->agreed_price_xof ?? $q->proposed_price_xof) : 0;
        if ($article + $fee <= 0) {
            return null;
        }

        return ['article_xof' => $article ?: null, 'delivery_xof' => $fee ?: null, 'total_xof' => $article + $fee];
    }

    /** État simplifié pour le destinataire. */
    private static function state(DeliveryRequest $q, ?string $st, bool $station): array
    {
        if (! $st) {
            return match ($q->status) {
                'cancelled', 'expired' => ['cancelled', 'Envoi annulé par l’expéditeur'],
                default => ['searching', $q->scheduled_at && $q->mode === 'scheduled' ? 'Livraison programmée' : 'Recherche d’un livreur en cours'],
            };
        }

        return match (true) {
            in_array($st, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'CONFIRMED', 'SEARCHING'], true) => ['pickup', 'Le livreur va récupérer le colis'],
            in_array($st, ['COLLECTED', 'EN_ROUTE_DROPOFF'], true) => ['on_the_way', $station ? 'Colis en route vers la gare' : 'Colis en route vers vous'],
            $st === 'ARRIVED_DROPOFF' => ['arrived', $station ? 'Le livreur est à la gare' : 'Le livreur est arrivé'],
            $st === 'DELIVERED' => ['delivered', $station ? 'Colis déposé à la gare' : 'Colis livré'],
            in_array($st, ['FAILED_ATTEMPT', 'RESCHEDULED'], true) => ['delayed', 'Livraison reportée : l’expéditeur vous recontactera'],
            in_array($st, ['RETURN_PENDING', 'RETURNING', 'RETURNED'], true) => ['returned', 'Colis retourné à l’expéditeur'],
            $st === 'CANCELLED' => ['cancelled', 'Envoi annulé'],
            default => ['pickup', 'Envoi en préparation'],
        };
    }

    /** Temps et distance restants vers le destinataire (estimation du suivi), jamais la position. */
    private static function eta(Shipment $s): ?array
    {
        if (! in_array($s->status, ['COLLECTED', 'EN_ROUTE_DROPOFF'], true)) {
            return null;
        }
        $t = TrackingState::where('shipment_id', $s->id)->first();
        $fresh = $t && $t->received_at && $t->received_at->gt(now()->subMinutes(3));
        if (! $fresh || $t->remaining_s === null || $t->route_leg_version !== $t->leg_version) {
            return null;
        }
        $min = max(1, (int) ceil($t->remaining_s / 60));

        return ['minutes' => $min, 'distance_km' => $t->remaining_m !== null ? round($t->remaining_m / 1000, 1) : null, 'arrive_at' => now()->addSeconds((int) $t->remaining_s)->toIso8601ZuluString()];
    }

    private static function steps(DeliveryRequest $q, ?Shipment $s, bool $station): array
    {
        $ev = $s ? \App\Models\ShipmentEvent::where('shipment_id', $s->id)->orderBy('occurred_at')->get(['to_status', 'occurred_at']) : collect();
        $at = fn (array $st) => $ev->first(fn ($e) => in_array($e->to_status, $st, true))?->occurred_at;
        $order = ['ASSIGNED' => 1, 'EN_ROUTE_PICKUP' => 1, 'ARRIVED_PICKUP' => 1, 'COLLECTED' => 2, 'EN_ROUTE_DROPOFF' => 2, 'ARRIVED_DROPOFF' => 3, 'DELIVERED' => 4];
        $lvl = $s ? ($order[$s->status] ?? ($s->status === 'FAILED_ATTEMPT' || $s->status === 'RESCHEDULED' ? 2 : 1)) : 0;

        return [
            ['label' => 'Envoi créé', 'done' => true, 'at' => $q->created_at],
            ['label' => 'Livreur trouvé', 'done' => $lvl >= 1, 'at' => $at(['ASSIGNED']) ?? ($s ? $s->created_at : null)],
            ['label' => 'Colis récupéré', 'done' => $lvl >= 2, 'at' => $at(['COLLECTED'])],
            ['label' => $station ? 'Arrivé à la gare' : 'Livreur arrivé', 'done' => $lvl >= 3, 'at' => $at(['ARRIVED_DROPOFF'])],
            ['label' => $station ? 'Déposé à la gare' : 'Livré', 'done' => $lvl >= 4, 'at' => $at(['DELIVERED'])],
        ];
    }
}
