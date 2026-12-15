<?php

namespace App\Domain;

use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Envoi en gare routière (villes de l'intérieur) : le livreur dépose le colis à la compagnie de car choisie par l'expéditeur.
 * Frais de car fixés par l'expéditeur et remis en espèces au livreur à la collecte, avec la course. Le livreur n'avance rien.
 * Aucun frais ni commission DoniGo sur les frais de car : montants enregistrés pour information, hors comptabilité.
 */
class Station
{
    /** Instantané de la mission, créé à l'attribution. */
    public static function snapshot(DeliveryRequest $r): ?array
    {
        $x = $r->station;
        if (! $x) {
            return null;
        }

        return ['company' => $x['company'], 'city' => $x['city'], 'place_id' => $x['place_id'] ?? null,
            'fare_initial_xof' => (int) $x['fare_xof'], 'fare_xof' => (int) $x['fare_xof'], 'fare_received_at' => null,
            'pending' => null, 'extra_received' => false, 'paid_xof' => null, 'ticket' => null, 'deposited_at' => null, 'picked_up_at' => null];
    }

    public static function of(Shipment $s): ?array
    {
        return $s->snapshot['station'] ?? null;
    }

    /** Vue commune (expéditeur, livreur, console). Écart : complément à envoyer par l'expéditeur ou monnaie à lui rendre. */
    public static function view(?array $x): ?array
    {
        if (! $x) {
            return null;
        }
        $diff = (int) $x['fare_xof'] - (int) $x['fare_initial_xof'];

        return $x + ['extra_due_xof' => max(0, $diff), 'change_due_xof' => max(0, -$diff)];
    }

    private static function put(Shipment $s, array $x): void
    {
        $snap = $s->snapshot;
        $snap['station'] = $x;
        $s->snapshot = $snap;
        $s->save();
    }

    /** Collecte : le livreur confirme avoir reçu la course et les frais de car. */
    public static function onCollect(Shipment $s, array $d): array
    {
        $x = self::of($s);
        if (! filter_var($d['station_fare_received'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw DomainError::rule('station_fare_required', 'Confirmez avoir reçu les frais de car ('.number_format($x['fare_xof'], 0, ',', ' ').' F CFA) remis par l\'expéditeur.');
        }
        $x['fare_received_at'] = now()->toIso8601String();

        return $x;
    }

    /** Dépôt en gare : photo du reçu, numéro de bordereau, montant payé à la compagnie (égal au montant convenu). */
    public static function onDeposit(Shipment $s, CourierProfile $c, array $d): array
    {
        $x = self::of($s);
        if ($x['pending']) {
            throw DomainError::rule('fare_pending', 'Nouveau montant en attente de confirmation par l\'expéditeur.');
        }
        $ticket = trim((string) ($d['station_ticket'] ?? ''));
        if ($ticket === '' || mb_strlen($ticket) > 60) {
            throw DomainError::rule('ticket_required', 'Numéro du reçu ou du bordereau obligatoire.');
        }
        $paid = $d['station_fare_paid_xof'] ?? null;
        if (! is_numeric($paid) || (int) $paid !== (int) $x['fare_xof']) {
            throw DomainError::rule('fare_mismatch', 'Montant payé différent du montant convenu ('.number_format($x['fare_xof'], 0, ',', ' ').' F CFA) : appelez l\'expéditeur et demandez-lui de confirmer le nouveau montant.');
        }
        if ($x['fare_xof'] > $x['fare_initial_xof'] && ! filter_var($d['station_extra_received'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw DomainError::rule('extra_required', 'Confirmez avoir reçu le complément de '.number_format($x['fare_xof'] - $x['fare_initial_xof'], 0, ',', ' ').' F CFA envoyé par l\'expéditeur.');
        }
        $photo = $d['photo'] ?? null;
        if (! $photo instanceof UploadedFile) {
            throw DomainError::rule('receipt_required', 'Photo du reçu de la compagnie exigée.');
        }
        $p = ShipmentFlow::storeProof($s, 'delivery', 'station_receipt', $photo, 'courier', $c->id);
        $p->update(['meta' => $p->meta + ['ticket' => $ticket, 'company' => $x['company'], 'paid_xof' => (int) $paid]]);

        return array_merge($x, ['paid_xof' => (int) $paid, 'ticket' => $ticket, 'deposited_at' => now()->toIso8601String(),
            'extra_received' => $x['fare_xof'] > $x['fare_initial_xof']]);
    }

    /** La compagnie refuse le montant : après appel, le livreur saisit le nouveau montant, à confirmer par l'expéditeur. */
    public static function requestFare(Shipment $s, CourierProfile $c, int $amount): Shipment
    {
        return DB::transaction(function () use ($s, $c, $amount) {
            $s = ShipmentFlow::lock($s);
            $x = self::of($s);
            if (! $x || (int) $s->courier_id !== $c->id || ! in_array($s->status, ['COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'], true)) {
                throw DomainError::conflict('invalid_transition', 'Modification du montant impossible à cette étape.');
            }
            if ($amount === (int) $x['fare_xof']) {
                throw DomainError::rule('same_fare', 'Montant identique au montant convenu.');
            }
            $x['pending'] = ['amount_xof' => $amount, 'requested_at' => now()->toIso8601String()];
            self::put($s, $x);
            ShipmentFlow::event($s, 'fare_requested', null, null, 'courier', $c->id, 'Compagnie : '.number_format($amount, 0, ',', ' ').' F CFA demandés au lieu de '.number_format($x['fare_xof'], 0, ',', ' ').' F CFA');
            $req = DeliveryRequest::where('shipment_id', $s->id)->with('sender')->first();
            $req?->sender && Tenant::notifyUser($req->sender, 'request', 'Frais de car à confirmer : '.$s->reference, 's:/demandes/'.$req->public_id,
                $x['company'].' demande '.number_format($amount, 0, ',', ' ').' F CFA au lieu de '.number_format($x['fare_xof'], 0, ',', ' ').' F CFA.');

            return $s;
        });
    }

    /** L'expéditeur signale que le destinataire a récupéré le colis à la gare d'arrivée. */
    public static function pickedUp(Shipment $s, User $by): Shipment
    {
        return DB::transaction(function () use ($s, $by) {
            $s = ShipmentFlow::lock($s);
            $x = self::of($s);
            if (! $x || $s->status !== 'DELIVERED' || ! $x['deposited_at']) {
                throw DomainError::conflict('not_deposited', 'Colis pas encore déposé en gare.');
            }
            if ($x['picked_up_at'] ?? null) {
                throw DomainError::conflict('already_picked_up', 'Récupération déjà signalée.');
            }
            $x['picked_up_at'] = now()->toIso8601String();
            self::put($s, $x);
            ShipmentFlow::event($s, 'station_picked_up', null, null, 'sender', $by->id, 'Colis récupéré par le destinataire à '.$x['city']);
            Platform::audit($by, 'station.picked_up', 'shipment', $s->public_id, role: '—');

            return $s;
        });
    }

    /** Gares déjà utilisées par l'expéditeur (ou son organisation), la plus récente d'abord, sans doublon. */
    public static function favorites(string $ownerType, int $ownerId, int $limit = 8): array
    {
        return DeliveryRequest::where(['owner_type' => $ownerType, 'owner_id' => $ownerId])->whereNotNull('station')->latest('id')->limit(100)
            ->get(['station', 'dropoff_label', 'dropoff_commune', 'dropoff_lat', 'dropoff_lng', 'dropoff_notes', 'created_at'])
            ->unique(fn ($r) => mb_strtolower($r->station['company'].'|'.$r->dropoff_label))
            ->take($limit)
            ->map(fn ($r) => ['company' => $r->station['company'], 'city' => $r->station['city'], 'place_id' => $r->station['place_id'] ?? null,
                'label' => $r->dropoff_label, 'commune' => $r->dropoff_commune, 'lat' => $r->dropoff_lat, 'lng' => $r->dropoff_lng, 'notes' => $r->dropoff_notes, 'last_used_at' => $r->created_at])
            ->values()->all();
    }

    /** L'expéditeur accepte ou refuse le nouveau montant. */
    public static function decideFare(Shipment $s, User $by, bool $accept): Shipment
    {
        return DB::transaction(function () use ($s, $by, $accept) {
            $s = ShipmentFlow::lock($s);
            $x = self::of($s);
            if (! $x || ! $x['pending']) {
                throw DomainError::conflict('no_pending_fare', 'Aucun nouveau montant à confirmer.');
            }
            $amount = (int) $x['pending']['amount_xof'];
            $old = (int) $x['fare_xof'];
            $x['pending'] = null;
            if ($accept) {
                $x['fare_xof'] = $amount;
            }
            self::put($s, $x);
            ShipmentFlow::event($s, $accept ? 'fare_adjusted' : 'fare_refused', null, null, 'sender', $by->id,
                ($accept ? 'Nouveau montant confirmé : ' : 'Nouveau montant refusé : ').number_format($amount, 0, ',', ' ').' F CFA (au lieu de '.number_format($old, 0, ',', ' ').' F CFA)');
            Platform::audit($by, $accept ? 'station.fare_adjusted' : 'station.fare_refused', 'shipment', $s->public_id, ['fare' => $old], ['fare' => $accept ? $amount : $old], role: '—');
            $s->courier?->user && Tenant::notifyUser($s->courier->user, 'shipment', ($accept ? 'Montant confirmé par l\'expéditeur : ' : 'Montant refusé par l\'expéditeur : ').$s->reference, null,
                number_format($amount, 0, ',', ' ').' F CFA');

            return $s;
        });
    }
}
