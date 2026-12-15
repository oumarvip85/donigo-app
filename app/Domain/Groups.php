<?php

namespace App\Domain;

use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\RequestGroup;
use App\Models\RequestOffer;
use App\Models\Shipment;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Envoi groupé : un point de collecte, plusieurs colis indépendants (prix depuis la collecte, mode de paiement, destinataire, code),
 * diffusés comme une seule offre et attribués d'un bloc au même livreur, qui fixe l'ordre des arrêts.
 */
class Groups
{
    /** Actions de collecte appliquées à tous les colis du groupe. */
    public const COLLECT_ACTIONS = ['start_pickup', 'arrive_pickup', 'collect'];

    public static function maxStops(): int
    {
        return max(2, (int) (Marketplace::cfg()['group_max_stops'] ?? 10));
    }

    /** Véhicules autorisés pour un envoi groupé (réglage super administrateur ; vide = tous). */
    public static function vehicles(): array
    {
        return array_values(array_filter((array) (Marketplace::cfg()['group_vehicles'] ?? [])));
    }

    public static function create(User $sender, string $ownerType, int $ownerId, array $common, array $parcels): RequestGroup
    {
        Marketplace::assertOpen();
        if (count($parcels) < 2 || count($parcels) > self::maxStops()) {
            throw DomainError::rule('group_size', 'Un envoi groupé compte de 2 à '.self::maxStops().' colis.');
        }
        $allowed = self::vehicles();
        if ($allowed && ! in_array($common['vehicle_type'] ?? null, $allowed, true)) {
            throw DomainError::rule('group_vehicle', 'Véhicule non autorisé pour un envoi groupé.');
        }
        $g = DB::transaction(function () use ($sender, $ownerType, $ownerId, $common, $parcels) {
            $g = RequestGroup::create(['reference' => Platform::reference('GRP', 'request_groups'), 'sender_user_id' => $sender->id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'status' => 'searching']);
            foreach (array_values($parcels) as $i => $p) {
                try {
                    Marketplace::create($sender, $ownerType, $ownerId, $common + $p + ['group_id' => $g->id, 'group_position' => $i + 1], false);
                } catch (DomainError $e) {
                    throw new DomainError($e->errorCode, 'Colis '.($i + 1).' : '.$e->getMessage(), $e->status);
                }
            }
            Platform::audit($sender, 'request_group.created', 'request_group', $g->public_id, after: ['count' => count($parcels)], role: '—');

            return $g;
        });
        Marketplace::advance(self::lead($g));

        return $g->fresh();
    }

    public static function lead(RequestGroup $g): DeliveryRequest
    {
        return DeliveryRequest::where(['group_id' => $g->id, 'group_position' => 1])->firstOrFail();
    }

    /**
     * Nouveau prix (total réparti au prorata des prix des colis, ou prix colis par colis : clé = identifiant public de la demande)
     * ou relance d'un envoi expiré.
     */
    public static function raise(RequestGroup $g, ?int $total, User $by, ?array $per = null): RequestGroup
    {
        DB::transaction(function () use ($g, $total, $by, $per) {
            $g = RequestGroup::lockForUpdate()->find($g->id);
            if (! in_array($g->status, ['searching', 'expired'], true)) {
                throw DomainError::conflict('request_closed', 'Envoi groupé déjà attribué ou annulé.');
            }
            $members = DeliveryRequest::where('group_id', $g->id)->whereIn('status', ['searching', 'expired'])->orderBy('group_position')->lockForUpdate()->get();
            $lead = $members->firstWhere('group_position', 1);
            if (! $lead) {
                throw DomainError::conflict('request_closed', 'Envoi groupé incomplet : créez un nouvel envoi.');
            }
            if ($g->status === 'searching' && Marketplace::pendingCounters($lead) > 0) {
                throw DomainError::conflict('counters_pending', 'Des propositions de livreurs sont affichées : acceptez-les, refusez-les ou attendez leur fin avant de changer votre prix.');
            }
            $before = (int) $members->sum('proposed_price_xof');
            if ($per !== null) { // prix fixé colis par colis : chacun au moins à son minimum
                if (count($per) !== $members->count() || array_diff($members->pluck('public_id')->all(), array_keys($per))) {
                    throw DomainError::rule('bad_prices', 'Indiquez un prix pour chaque colis de l\'envoi groupé.');
                }
                foreach ($members as $m) {
                    if ((int) $per[$m->public_id] < Marketplace::currentMin($m)) {
                        throw DomainError::rule('price_too_low', 'Prix minimum pour la livraison à '.($m->dropoff_commune ?: $m->dropoff_label).' : '.number_format(Marketplace::currentMin($m), 0, ',', ' ').' F CFA.');
                    }
                }
                if ($g->status === 'searching' && $members->every(fn ($m) => (int) $per[$m->public_id] === (int) $m->proposed_price_xof)) {
                    throw DomainError::rule('price_unchanged', 'Choisissez un prix différent du prix actuel.');
                }
                $total = (int) array_sum(array_map('intval', $per));
            }
            if ($total === $before && $g->status === 'searching') {
                throw DomainError::rule('price_unchanged', 'Choisissez un prix différent du prix actuel.');
            }
            $min = (int) $members->sum(fn ($m) => Marketplace::currentMin($m));
            if ($total < $min) {
                throw DomainError::rule('price_too_low', 'Prix minimum pour ces colis : '.number_format($min, 0, ',', ' ').' F CFA.');
            }
            if ($per !== null) {
                $prices = $members->mapWithKeys(fn ($m) => [$m->id => (int) $per[$m->public_id]])->all();
            } else {
                $prices = Marketplace::split($members->pluck('proposed_price_xof', 'id')->map(fn ($p) => (int) $p)->all(), $total);
                foreach ($members as $m) { // un colis ne descend jamais sous son minimum : l'écart est pris sur les autres
                    $prices[$m->id] = max($prices[$m->id], Marketplace::currentMin($m));
                }
                $over = array_sum($prices) - $total;
                foreach ($members->sortByDesc(fn ($m) => $prices[$m->id] - Marketplace::currentMin($m)) as $m) {
                    $take = min($over, $prices[$m->id] - Marketplace::currentMin($m));
                    $prices[$m->id] -= $take;
                    $over -= $take;
                }
            }
            $cfg = Marketplace::cfg();
            if ($g->status === 'expired') {
                if ($lead->mode === 'scheduled' && $lead->scheduled_at->lt(now()->addMinutes((int) $cfg['booking_min_minutes']))) {
                    throw DomainError::rule('too_soon', 'Heure programmée trop proche : créez un nouvel envoi.');
                }
                RequestOffer::where('request_id', $lead->id)->whereIn('status', ['declined', 'expired', 'withdrawn', 'rejected'])->delete();
                $exp = $lead->mode === 'scheduled' ? $lead->scheduled_at->copy()->subMinutes(30) : now()->addMinutes((int) $cfg['search_minutes']);
                DeliveryRequest::whereIn('id', $members->pluck('id'))->update(['status' => 'searching', 'expires_at' => $exp]);
                $lead->update(['wave' => 0]);
            } else {
                RequestOffer::where('request_id', $lead->id)->whereIn('status', ['declined', 'expired', 'rejected'])->delete();
            }
            foreach ($members as $m) {
                DeliveryRequest::whereKey($m->id)->update(['proposed_price_xof' => $prices[$m->id], 'version' => $m->version + 1] + ($m->id === $lead->id ? ['next_wave_at' => now()] : []));
            }
            $g->update(['status' => 'searching', 'version' => $g->version + 1]);
            Platform::audit($by, 'request_group.price_raised', 'request_group', $g->public_id, ['price' => $before], ['price' => $total], role: '—');
        });
        Marketplace::advance(self::lead($g));

        return $g->fresh();
    }

    /** Annule tous les colis encore annulables (en recherche, ou attribués et non collectés). */
    public static function cancel(RequestGroup $g, User $by, string $reason): RequestGroup
    {
        DB::transaction(function () use ($g, $by, $reason) {
            $g = RequestGroup::lockForUpdate()->find($g->id);
            $members = DeliveryRequest::where('group_id', $g->id)->orderBy('group_position')->lockForUpdate()->get();
            $done = 0;
            foreach ($members as $m) {
                if (in_array($m->status, ['searching', 'expired'], true)) {
                    RequestOffer::where('request_id', $m->id)->whereIn('status', Marketplace::OPEN_OFFER)->update(['status' => 'withdrawn']);
                    $m->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'version' => $m->version + 1]);
                    $done++;
                } elseif ($m->status === 'matched' && in_array(Shipment::whereKey($m->shipment_id)->value('status'), ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], true)) {
                    ShipmentFlow::cancel(Shipment::findOrFail($m->shipment_id), $by, $reason);
                    $m->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'version' => $m->version + 1]);
                    $done++;
                }
            }
            if (! $done) {
                throw DomainError::conflict('too_late', 'Les colis sont déjà collectés : annulation impossible, contactez l\'assistance.');
            }
            if (! DeliveryRequest::where('group_id', $g->id)->where('status', '!=', 'cancelled')->exists()) {
                $g->update(['status' => 'cancelled', 'version' => $g->version + 1]);
            }
            if ($g->matched_courier_id && ($c = CourierProfile::with('user')->find($g->matched_courier_id))?->user) {
                Tenant::notifyUser($c->user, 'mission', 'Envoi groupé '.$g->reference.' annulé par l\'expéditeur', null, $reason);
            }
            Platform::audit($by, 'request_group.cancelled', 'request_group', $g->public_id, reason: $reason, role: '—');
        });

        return $g->fresh();
    }

    /** Colis du groupe attribués à ce livreur, dans l'ordre des arrêts choisi par le livreur. */
    public static function shipments(RequestGroup $g): Collection
    {
        $rows = Shipment::where('request_group_id', $g->id)->get();
        $order = array_flip((array) ($g->stop_order ?? []));

        return $rows->sortBy(fn ($s) => $order[$s->public_id] ?? 1000 + $s->id)->values();
    }

    public static function assertCourier(RequestGroup $g, CourierProfile $c): void
    {
        if ((int) $g->matched_courier_id !== $c->id) {
            throw DomainError::forbidden('not_assigned', 'Envoi groupé non attribué à ce livreur.');
        }
    }

    /** Ordre des arrêts fixé par le livreur selon son itinéraire (colis non livrés uniquement, liste complète). */
    public static function setOrder(RequestGroup $g, CourierProfile $c, array $ids): RequestGroup
    {
        self::assertCourier($g, $c);
        $all = self::shipments($g)->pluck('public_id')->all();
        if (count($ids) !== count(array_unique($ids)) || array_diff($ids, $all) || array_diff($all, $ids)) {
            throw DomainError::rule('bad_order', 'Liste des arrêts incomplète ou invalide.');
        }
        $g->update(['stop_order' => array_values($ids), 'version' => $g->version + 1]);

        return $g;
    }

    /** Collecte groupée : même action sur tous les colis encore à collecter (code commun, une photo de l'ensemble des colis). */
    public static function collectAction(RequestGroup $g, CourierProfile $c, string $action, array $d): int
    {
        self::assertCourier($g, $c);
        if (! in_array($action, self::COLLECT_ACTIONS, true)) {
            throw DomainError::rule('unknown_action', 'Action inconnue.');
        }
        [$from] = ShipmentFlow::COURIER[$action];
        $targets = self::shipments($g)->filter(fn ($s) => in_array($s->status, $from, true));
        if ($targets->isEmpty()) {
            throw DomainError::conflict('invalid_transition', 'Action impossible dans l\'état actuel de l\'envoi groupé.');
        }

        return DB::transaction(function () use ($targets, $c, $action, $d) {
            foreach ($targets as $s) {
                $dd = $d;
                if (($d['photo'] ?? null) instanceof UploadedFile) {
                    $dd['photo'] = clone $d['photo']; // même photo enregistrée comme preuve de chaque colis
                }
                ShipmentFlow::courierAction($s, $c, $action, $dd);
            }

            return $targets->count();
        });
    }
}
