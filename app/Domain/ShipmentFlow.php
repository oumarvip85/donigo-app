<?php

namespace App\Domain;

use App\Models\Assignment;
use App\Models\CodCollection;
use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\DeliveryRequest;
use App\Models\Incident;
use App\Models\IncidentEvent;
use App\Models\MerchantRelation;
use App\Models\MerchantTerms;
use App\Models\Proof;
use App\Models\Quote;
use App\Models\ServiceArea;
use App\Models\ServiceLevel;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\ShipperRestriction;
use App\Models\TourStop;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use App\Support\Merchant;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * Machine d'états des envois. Transitions explicites (aucun « PATCH status » générique),
 * acteur autorisé, préconditions, horodatage serveur, événement et version.
 */
class ShipmentFlow
{
    public const BEFORE_COLLECTION = ['DRAFT', 'QUOTED', 'AWAITING_PAYMENT', 'CONFIRMED', 'SEARCHING', 'ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'];

    public const ACTIVE = ['CONFIRMED', 'SEARCHING', 'ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'FAILED_ATTEMPT', 'RESCHEDULED', 'RETURN_PENDING', 'RETURNING'];

    /** Actions livreur : action => [états de départ, état d'arrivée]. */
    public const COURIER = [
        'start_pickup' => [['ASSIGNED'], 'EN_ROUTE_PICKUP'],
        'arrive_pickup' => [['EN_ROUTE_PICKUP'], 'ARRIVED_PICKUP'],
        'collect' => [['EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], 'COLLECTED'],
        'start_dropoff' => [['COLLECTED', 'RESCHEDULED'], 'EN_ROUTE_DROPOFF'],
        'arrive_dropoff' => [['EN_ROUTE_DROPOFF'], 'ARRIVED_DROPOFF'],
        'deliver' => [['EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'], 'DELIVERED'],
        'fail_attempt' => [['EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'], 'FAILED_ATTEMPT'],
        'start_return' => [['RETURN_PENDING'], 'RETURNING'],
        'complete_return' => [['RETURNING'], 'RETURNED'],
    ];

    /** Création d'un envoi confirmé à partir d'un devis figé (utilisé par B/C et les jeux de test hors production). */
    public static function createFromQuote(Quote $quote, string $ownerType, int $ownerId, array $d, string $payment = 'awaiting'): Shipment
    {
        return DB::transaction(function () use ($quote, $ownerType, $ownerId, $d, $payment) {
            $q = Quote::whereKey($quote->id)->lockForUpdate()->first();
            if ($q->status !== 'open' || $q->expires_at->isPast()) {
                throw DomainError::conflict('quote_expired', 'Devis expiré ou déjà utilisé : un nouveau devis est nécessaire.');
            }
            $in = $q->inputs;
            $level = ServiceLevel::findOrFail($in['service_level_id']);
            if (! $level->active) {
                throw DomainError::rule('service_unavailable', 'Service désactivé.');
            }
            $company = $q->company_id;
            if (DeliveryCompany::whereKey($company)->value('status') !== 'approved') {
                throw DomainError::rule('carrier_unavailable', 'Transporteur indisponible.');
            }
            if (ShipperRestriction::where(['company_id' => $company, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'active' => true])->exists()) {
                throw DomainError::forbidden('shipper_restricted', 'Ce transporteur n\'accepte pas de nouvel envoi de ce compte.');
            }
            $cod = (int) ($d['cod_amount_xof'] ?? 0);
            $terms = null;
            if ($cod > 0) {
                $rel = $ownerType === 'merchant' ? MerchantRelation::where(['company_id' => $company, 'merchant_id' => $ownerId, 'status' => 'approved'])->first() : null;
                $terms = $rel ? MerchantTerms::where(['relation_id' => $rel->id, 'version' => $rel->current_terms_version, 'status' => 'approved'])->first() : null;
                if (! $terms || ! $terms->cod_enabled) {
                    throw DomainError::rule('cod_not_allowed', 'Encaissement à la livraison non autorisé par les conditions approuvées.');
                }
                if ($terms->cod_limit_xof && $cod > $terms->cod_limit_xof) {
                    throw DomainError::rule('cod_limit', 'Montant COD supérieur au plafond contractuel.');
                }
            }
            $proof = Tenant::setting($company, 'proof', 'delivery', ['photo']);
            $otp = null;
            if (in_array('otp', $proof, true)) {
                $otp = (string) random_int(100000, 999999);
            }
            $s = Shipment::create([
                'reference' => Platform::reference('LIV', 'shipments'),
                'owner_type' => $ownerType, 'owner_id' => $ownerId, 'company_id' => $company,
                'status' => $payment === 'awaiting' ? 'AWAITING_PAYMENT' : 'CONFIRMED',
                'service' => $level->code, 'service_level_id' => $level->id, 'area_id' => $in['area_id'], 'quote_id' => $q->id, 'tariff_version_id' => $q->tariff_version_id,
                'origin_label' => $d['origin_label'], 'destination_label' => $d['destination_label'],
                'origin_commune' => $in['origin_commune'], 'destination_commune' => $in['destination_commune'],
                'origin_lat' => $in['origin_lat'] ?? null, 'origin_lng' => $in['origin_lng'] ?? null, 'dest_lat' => $in['dest_lat'] ?? null, 'dest_lng' => $in['dest_lng'] ?? null,
                'zone' => ServiceArea::whereKey($in['area_id'])->value('name'),
                'sender_name' => $d['sender_name'] ?? null, 'sender_phone' => $d['sender_phone'] ?? null,
                'recipient_name' => $d['recipient_name'] ?? null, 'recipient_phone' => $d['recipient_phone'] ?? null,
                'weight_g' => $in['weight_g'] ?? null, 'declared_value_xof' => $d['declared_value_xof'] ?? null,
                'price_xof' => $q->total_xof, 'payment_status' => $payment, 'paid_xof' => $payment === 'paid' ? $q->total_xof : 0,
                'cod_amount_xof' => $cod, 'cod_status' => $cod > 0 ? 'expected' : 'none',
                'delivery_otp_hash' => $otp ? Hash::make($otp) : null,
                'due_at' => $d['due_at'] ?? now()->addMinutes($level->delay_minutes),
                'snapshot' => ['quote' => $q->breakdown, 'proof_policy' => $proof, 'service' => ['code' => $level->code, 'name' => $level->name, 'delay_minutes' => $level->delay_minutes], 'cod_terms_version' => $terms?->version],
            ]);
            $q->update(['status' => 'confirmed']);
            if ($cod > 0) {
                CodCollection::create(['shipment_id' => $s->id, 'company_id' => $company, 'merchant_id' => $ownerId, 'expected_xof' => $cod, 'status' => 'expected']);
            }
            self::event($s, 'created', null, $s->status, $ownerType, $ownerId);
            Platform::emit('shipment.created', 'shipment', $s->public_id, $company);
            Tenant::notify($company, 'missions.assign', 'shipment', 'Nouvelle mission '.$s->reference.' à attribuer', '/pro/missions/'.$s->public_id, 'ship-new:'.$s->id);
            $s->refresh();
            $s->setAttribute('delivery_otp_plain', $otp); // transmis au destinataire par canal autorisé, jamais au livreur

            return $s;
        });
    }

    public static function event(Shipment $s, string $type, ?string $from, ?string $to, ?string $actorType, $actorId, ?string $note = null): void
    {
        ShipmentEvent::create(['shipment_id' => $s->id, 'type' => $type, 'from_status' => $from, 'to_status' => $to, 'actor_type' => $actorType, 'actor_id' => $actorId, 'note' => $note, 'occurred_at' => now()]);
        \App\Support\SmsEvents::onTransition($s, $from, $to);
        ArticleCod::onTransition($s, $to);
        $notify = ['COLLECTED' => 'collecté', 'DELIVERED' => 'livré', 'FAILED_ATTEMPT' => 'en échec de livraison', 'CANCELLED' => 'annulé', 'RETURNING' => 'en retour', 'RETURNED' => 'retourné'];
        if ($s->owner_type === 'merchant' && $to && $to !== $from && isset($notify[$to]) && $actorType !== 'merchant') {
            $kind = in_array($to, ['FAILED_ATTEMPT', 'CANCELLED', 'RETURNING'], true) ? 'incident' : 'shipment';
            Merchant::notify((int) $s->owner_id, 'shipments.read', $kind, 'Colis '.$s->reference.' '.$notify[$to], '/colis/'.$s->public_id, 'ship:'.$s->id.':'.$to);
        }
        // Expéditeur de la place de marché (particulier ou membre d'organisation) : notification personnelle vers sa demande.
        $notifyMk = $notify + ['ASSIGNED' => 'attribué', 'EN_ROUTE_PICKUP' => 'pris en charge : le livreur arrive', 'ARRIVED_PICKUP' => 'livreur arrivé au point de collecte', 'RESCHEDULED' => 'relivraison programmée', 'RETURN_PENDING' => 'retour demandé'];
        if (isset($s->snapshot['station'])) {
            $notifyMk['DELIVERED'] = 'déposé en gare ('.$s->snapshot['station']['company'].') : reçu disponible';
        }
        if (($s->snapshot['marketplace'] ?? false) && $to && $to !== $from && isset($notifyMk[$to]) && $actorType !== 'sender' && $type !== 'created') {
            $req = DeliveryRequest::where('shipment_id', $s->id)->with('sender')->first();
            if ($req?->sender && ! ((int) $req->sender_user_id === (int) $actorId && in_array($actorType, ['staff', 'sender'], true))) {
                Tenant::notifyUser($req->sender, in_array($to, ['FAILED_ATTEMPT', 'CANCELLED', 'RETURNING'], true) ? 'incident' : 'shipment',
                    'Colis '.$s->reference.' '.$notifyMk[$to], 's:/demandes/'.$req->public_id, $note && in_array($to, ['FAILED_ATTEMPT', 'DELIVERED'], true) ? ($to === 'DELIVERED' ? $note : 'Motif : '.$note) : null);
            }
        }
    }

    /** Verrouille l'envoi et vérifie la version attendue (concurrence optimiste + verrou). */
    public static function lock(Shipment $s, ?int $expectedVersion = null): Shipment
    {
        $l = Shipment::whereKey($s->id)->lockForUpdate()->firstOrFail();
        if ($expectedVersion !== null && (int) $l->version !== $expectedVersion) {
            throw DomainError::conflict('stale_version', 'La mission a été modifiée entre-temps.');
        }

        return $l;
    }

    public static function move(Shipment $s, string $to, string $type, ?string $actorType, $actorId, ?string $note = null, array $extra = []): Shipment
    {
        $from = $s->status;
        $s->fill($extra + ['status' => $to]);
        $s->version++;
        $s->save();
        self::event($s, $type, $from, $to, $actorType, $actorId, $note);
        Platform::emit('shipment.'.strtolower($to), 'shipment', $s->public_id, $s->company_id, ['from' => $from]);

        return $s;
    }

    /** Annulation par l'exploitation : uniquement avant collecte, motif obligatoire. */
    public static function cancel(Shipment $s, User $by, string $reason, ?int $version = null): Shipment
    {
        return DB::transaction(function () use ($s, $by, $reason, $version) {
            $s = self::lock($s, $version);
            if (! in_array($s->status, self::BEFORE_COLLECTION, true)) {
                throw DomainError::rule('cancel_after_pickup', 'Annulation impossible après la collecte : ouvrez un incident ou un retour.');
            }
            self::releaseActive($s, 'Mission annulée');
            CodCollection::where('shipment_id', $s->id)->where('status', 'expected')->update(['status' => 'cancelled']);

            return self::move($s, 'CANCELLED', 'cancelled', 'staff', $by->id, $reason, ['cancel_reason' => $reason, 'courier_id' => null, 'cod_status' => $s->cod_amount_xof ? 'cancelled' : 'none']);
        });
    }

    public static function releaseActive(Shipment $s, string $why, string $status = 'released'): void
    {
        Assignment::where('active_shipment_id', $s->id)->update(['status' => $status, 'active_shipment_id' => null, 'released_at' => now(), 'reason' => $why]);
    }

    /** Actions livreur (exposées en phase L ; utilisées par les tests de bout en bout). */
    public static function courierAction(Shipment $s, CourierProfile $c, string $action, array $d = []): Shipment
    {
        if (! isset(self::COURIER[$action])) {
            throw DomainError::rule('unknown_action', 'Action inconnue.');
        }
        [$fromStates, $to] = self::COURIER[$action];

        return DB::transaction(function () use ($s, $c, $action, $d, $fromStates, $to) {
            $s = self::lock($s);
            if ((int) $s->courier_id !== $c->id || ! Assignment::where(['active_shipment_id' => $s->id, 'courier_id' => $c->id])->exists()) {
                throw DomainError::forbidden('not_assigned', 'Mission non attribuée à ce livreur.');
            }
            if (! in_array($s->status, $fromStates, true)) {
                throw DomainError::conflict('invalid_transition', 'Action impossible dans l\'état actuel de la mission.');
            }
            $extra = [];
            $note = $d['note'] ?? null;
            // envoi groupé : un seul déplacement à la fois (arrêt ou retour en cours)
            if (in_array($action, ['start_dropoff', 'start_return'], true) && $s->request_group_id
                && Shipment::where('request_group_id', $s->request_group_id)->where('id', '!=', $s->id)->whereIn('status', ['EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'RETURNING'])->exists()) {
                throw DomainError::conflict('stop_in_progress', 'Terminez l\'arrêt en cours avant de partir vers le suivant.');
            }
            if ($action === 'collect') {
                if (! hash_equals((string) ($s->pickup_code ?: $s->reference), trim((string) ($d['code'] ?? '')))) {
                    throw DomainError::rule('bad_pickup_code', 'Code de collecte incorrect.');
                }
                // photo du colis prise à la collecte (appareil photo dans l'application) : preuve de l'état du colis remis
                $photo = $d['photo'] ?? null;
                if (! $photo instanceof UploadedFile) {
                    throw DomainError::rule('pickup_photo_required', 'Photo du colis exigée à la collecte.');
                }
                $extra['collected_at'] = now();
                if (Station::of($s)) {
                    $stationPatch = Station::onCollect($s, $d);
                }
                Proof::create(['shipment_id' => $s->id, 'stage' => 'pickup', 'type' => 'code', 'meta' => ['matched' => true], 'actor_type' => 'courier', 'actor_id' => $c->id, 'created_at' => now()]);
                self::storeProof($s, 'pickup', 'photo', $photo, 'courier', $c->id);
                TourStop::where(['shipment_id' => $s->id, 'kind' => 'pickup'])->update(['status' => 'done']);
            }
            if ($action === 'deliver') {
                $policy = $s->snapshot['proof_policy'] ?? ['photo'];
                if (Station::of($s)) {
                    $stationPatch = Station::onDeposit($s, $c, $d); // reçu de la compagnie à la place de la photo de remise
                    $policy = [];
                }
                if (in_array('otp', $policy, true)) {
                    if (! $s->delivery_otp_hash || ! Hash::check((string) ($d['otp'] ?? ''), $s->delivery_otp_hash)) {
                        throw DomainError::rule('bad_otp', 'Code de remise incorrect.');
                    }
                    Proof::create(['shipment_id' => $s->id, 'stage' => 'delivery', 'type' => 'otp', 'meta' => ['verified' => true], 'actor_type' => 'courier', 'actor_id' => $c->id, 'created_at' => now()]);
                    $extra['delivery_otp_hash'] = null; // non réutilisable
                }
                if (in_array('photo', $policy, true)) {
                    $photo = $d['photo'] ?? null;
                    if (! $photo instanceof UploadedFile) {
                        throw DomainError::rule('proof_required', 'Photo de remise exigée.');
                    }
                    self::storeProof($s, 'delivery', 'photo', $photo, 'courier', $c->id);
                }
                if ($s->cod_amount_xof > 0) {
                    $amt = $d['cod_collected_xof'] ?? null;
                    $method = $d['cod_method'] ?? null;
                    if (! is_int($amt) || $amt < 0 || ! in_array($method, ['cash', 'mobile_money'], true)) {
                        throw DomainError::rule('cod_required', 'Encaissement à la livraison exigé : montant et mode.');
                    }
                    if (ArticleCod::isMarketplace($s)) {
                        $extra += ArticleCod::collectPatch($s, $amt, $method); // somme de l'article remise ensuite au vendeur par le livreur
                    } else {
                        self::recordCodCollected($s, $c, $amt, $method);
                        $extra['cod_status'] = 'collected';
                    }
                }
                $extra['delivered_at'] = now();
                self::releaseActive($s, 'Livrée', 'completed');
                TourStop::where(['shipment_id' => $s->id, 'kind' => 'dropoff'])->update(['status' => 'done']);
                $c->increment('missions_count');
                self::postCourierEarning($s, $c);
            }
            if ($action === 'start_return') {
                $ret = $s->snapshot['return'] ?? null;
                if (($ret['mode'] ?? 'later') === 'now' && empty($ret['accepted_at'])) {
                    throw DomainError::rule('return_price_pending', 'Retour immédiat : fixez votre prix et attendez l\'accord de l\'expéditeur.');
                }
            }
            if ($action === 'complete_return') {
                $ret = $s->snapshot['return'] ?? null;
                if (($ret['mode'] ?? null) === 'now' && ($ret['price_xof'] ?? 0) > 0) {
                    // frais de retour payés en espèces par l'expéditeur à la remise du colis, sans commission
                    $extra['snapshot'] = ['return' => $ret + ['paid_xof' => (int) $ret['price_xof'], 'paid_at' => now()->toIso8601String()]] + $s->snapshot;
                    $note = 'Colis rendu à l\'expéditeur, frais de retour '.number_format((int) $ret['price_xof'], 0, ',', ' ').' F CFA payés en espèces';
                }
                $photo = $d['photo'] ?? null;
                if (! $photo instanceof UploadedFile) {
                    throw DomainError::rule('proof_required', 'Photo de remise à l\'expéditeur exigée.');
                }
                self::storeProof($s, 'return', 'photo', $photo, 'courier', $c->id);
                $extra['incident_open'] = false;
                self::releaseActive($s, 'Retour effectué', 'completed');
            }
            if ($action === 'fail_attempt') {
                if (empty($d['reason'])) {
                    throw DomainError::rule('reason_required', 'Motif de l\'échec obligatoire.');
                }
                $extra['attempts'] = $s->attempts + 1;
                $extra['incident_open'] = true;
                $note = $d['reason'];
                self::openIncident($s, 'failed_attempt', 'high', $d['reason'], 'courier', $c->id);
            }
            $mode = $s->snapshot['payment_mode'] ?? null;
            if (($action === 'collect' && $mode === 'cash_pickup') || ($action === 'deliver' && $mode === 'cash_delivery')) {
                $extra += ['payment_status' => 'paid', 'paid_xof' => $s->price_xof]; // espèces remises au livreur
            }
            if (isset($stationPatch)) {
                $extra['snapshot'] = ['station' => $stationPatch] + $s->snapshot;
                if ($action === 'deliver') {
                    $note = 'Déposé en gare : '.$stationPatch['company'].', reçu n° '.$stationPatch['ticket'].', '.number_format($stationPatch['paid_xof'], 0, ',', ' ').' F CFA payés';
                }
            }
            $s = self::move($s, $to, $action, 'courier', $c->id, $note, $extra);
            if ($action === 'deliver') {
                Platform::emit('shipment.delivered', 'shipment', $s->public_id, $s->company_id);
            }

            return $s;
        });
    }

    /** Retour immédiat : prix fixé par le livreur selon sa position (colis en attente de retour, mode « now »). */
    public static function proposeReturnPrice(Shipment $s, CourierProfile $c, int $price): Shipment
    {
        return DB::transaction(function () use ($s, $c, $price) {
            $s = self::lock($s);
            $ret = $s->snapshot['return'] ?? null;
            if ((int) $s->courier_id !== $c->id || $s->status !== 'RETURN_PENDING' || ($ret['mode'] ?? null) !== 'now' || ! empty($ret['accepted_at'])) {
                throw DomainError::conflict('invalid_transition', 'Aucun prix de retour à fixer pour ce colis.');
            }
            $ret['price_xof'] = $price;
            $ret['proposed_at'] = now()->toIso8601String();
            $s->update(['snapshot' => ['return' => $ret] + $s->snapshot, 'version' => $s->version + 1]);
            self::event($s, 'return_price_proposed', $s->status, $s->status, 'courier', $c->id, 'Prix du retour proposé : '.number_format($price, 0, ',', ' ').' F CFA');
            if ($u = self::senderUser($s)) {
                Tenant::notifyUser($u, 'request', 'Prix du retour à confirmer : '.$s->reference, 's:/demandes/'.($s->snapshot['request'] ?? ''), number_format($price, 0, ',', ' ').' F CFA proposés par le livreur');
            }

            return $s;
        });
    }

    public static function decideReturnPrice(Shipment $s, User $by, bool $accept): Shipment
    {
        $s = DB::transaction(function () use ($s, $by, $accept) {
            $s = self::lock($s);
            $ret = $s->snapshot['return'] ?? null;
            if ($s->status !== 'RETURN_PENDING' || ($ret['mode'] ?? null) !== 'now' || empty($ret['price_xof']) || ! empty($ret['accepted_at'])) {
                throw DomainError::conflict('no_return_price', 'Aucun prix de retour en attente.');
            }
            if ($accept) {
                $ret['accepted_at'] = now()->toIso8601String();
                $note = 'Prix du retour accepté : '.number_format((int) $ret['price_xof'], 0, ',', ' ').' F CFA';
            } else {
                $ret = ['mode' => 'later', 'price_xof' => null, 'proposed_at' => null, 'accepted_at' => null, 'refused_xof' => (int) $ret['price_xof']] + $ret;
                $note = 'Prix du retour refusé : retour gratuit au prochain passage du livreur';
            }
            $s->update(['snapshot' => ['return' => $ret] + $s->snapshot, 'version' => $s->version + 1]);
            self::event($s, $accept ? 'return_price_accepted' : 'return_price_refused', $s->status, $s->status, 'sender', $by->id, $note);

            return $s;
        });
        if ($c = CourierProfile::with('user')->find($s->courier_id)) {
            $c->user && Tenant::notifyUser($c->user, 'mission', ($accept ? 'Retour accepté — ' : 'Prix de retour refusé, retour au prochain passage — ').$s->reference, 'l:/missions/'.$s->public_id);
        }

        return $s;
    }

    private static function senderUser(Shipment $s): ?User
    {
        $req = isset($s->snapshot['request']) ? DeliveryRequest::where('public_id', $s->snapshot['request'])->first() : null;

        return $req?->sender;
    }

    public static function storeProof(Shipment $s, string $stage, string $type, UploadedFile $f, string $actorType, $actorId): Proof
    {
        $path = $f->store('proofs/'.$s->company_id, 'local');

        return Proof::create(['shipment_id' => $s->id, 'stage' => $stage, 'type' => $type, 'path' => $path, 'sha256' => hash_file('sha256', Storage::disk('local')->path($path)), 'meta' => ['mime' => $f->getMimeType(), 'size' => $f->getSize()], 'actor_type' => $actorType, 'actor_id' => $actorId, 'created_at' => now()]);
    }

    public static function openIncident(Shipment $s, string $type, string $priority, ?string $desc, string $byType, $byId): Incident
    {
        $i = Incident::create([
            'reference' => Platform::reference('INC', 'incidents'), 'company_id' => $s->company_id, 'shipment_id' => $s->id, 'type' => $type, 'priority' => $priority,
            'status' => 'open', 'description' => $desc, 'opened_by_type' => $byType, 'opened_by_id' => $byId,
        ]);
        IncidentEvent::create(['incident_id' => $i->id, 'type' => 'opened', 'body' => $desc, 'actor_id' => $byType === 'staff' ? $byId : null]);
        if (! $s->incident_open) {
            Shipment::whereKey($s->id)->update(['incident_open' => true]);
        }
        Platform::emit('incident.opened', 'incident', $i->public_id, $s->company_id);
        Tenant::notify($s->company_id, 'incidents.manage', 'incident', 'Incident '.$i->reference.' sur '.$s->reference, '/pro/incidents?ref='.$i->reference, 'inc:'.$i->id);
        if ($s->owner_type === 'merchant') {
            Merchant::notify((int) $s->owner_id, 'shipments.read', 'incident', 'Incident signalé sur le colis '.$s->reference, '/colis/'.$s->public_id, 'inc:'.$i->id);
        }

        return $i;
    }

    public static function recordCodCollected(Shipment $s, CourierProfile $c, int $amount, string $method): void
    {
        $cod = CodCollection::where('shipment_id', $s->id)->lockForUpdate()->firstOrFail();
        if ($cod->status !== 'expected') {
            throw DomainError::conflict('cod_already_recorded', 'Encaissement déjà enregistré.');
        }
        $cod->update(['courier_id' => $c->id, 'collected_xof' => $amount, 'method' => $method, 'collected_at' => now(), 'status' => 'collected']);
        if ($amount > 0) {
            $cid = $s->company_id;
            Ledger::post('cod_collected', $s->reference, 'cod_collected:'.$cod->id, [
                [Ledger::account("courier:{$c->id}:cod_held", 'receivable', 'courier', $c->id), $amount],
                [Ledger::account("company:$cid:merchant:{$cod->merchant_id}:cod_pending", 'payable', 'merchant', $cod->merchant_id), -$amount],
            ], $cid, null, 'COD encaissé par le livreur, non rapproché');
        }
        Platform::emit('cod.collected', 'cod', $cod->public_id, $s->company_id);
    }

    /** Gains livreur selon la règle configurée en D28 (aucune écriture si non configurée). Une seule fois par mission. */
    public static function postCourierEarning(Shipment $s, CourierProfile $c): void
    {
        if ($s->snapshot['marketplace'] ?? false) {
            Marketplace::settle($s, $c); // course négociée : le livreur encaisse, la commission devient son dû

            return;
        }
        $rule = Tenant::settings($s->company_id)['courier_pay'];
        $amt = match ($rule['mode']) {
            'fixed' => (int) $rule['value'],
            'percent' => intdiv((int) $s->price_xof * (int) $rule['value'], 10000),
            default => 0,
        };
        if ($amt <= 0) {
            return;
        }
        $cid = $s->company_id;
        Ledger::post('courier_earning', $s->reference, 'courier_earning:'.$s->id, [
            [Ledger::account("company:$cid:courier_expense", 'expense', 'company', $cid), $amt],
            [Ledger::account("courier:{$c->id}:payable", 'payable', 'courier', $c->id), -$amt],
        ], $cid, null, 'Gain livreur mission '.$s->reference);
    }
}
