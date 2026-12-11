<?php

namespace App\Http\Controllers\Api\Courier;

use App\Domain\Dispatch;
use App\Domain\Marketplace;
use App\Http\Controllers\Controller;
use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\IntegrationConfig;
use App\Models\RequestOffer;
use App\Models\ShipmentEvent;
use App\Support\Platform;
use Illuminate\Http\Request;

/** Application Expéditeur (D25/D26) : demandes ouvertes, contre-offres, suivi du livreur attribué. */
class SenderController extends Controller
{
    private const PHONE = 'regex:/^\+225\s?\d{2}\s?\d{2}\s?\d{2}\s?\d{2}\s?\d{2}$/';

    private function owner(Request $r): array
    {
        return $r->attributes->get('sender_owner');
    }

    private function find(Request $r, string $id): DeliveryRequest
    {
        [$t, $o] = $this->owner($r);

        return DeliveryRequest::where(['public_id' => $id, 'owner_type' => $t, 'owner_id' => $o])->firstOrFail();
    }

    /** Paramètres utiles au formulaire : ouverture, prix minimum, modes de paiement disponibles. */
    public function config()
    {
        $cfg = Marketplace::cfg();

        return response()->json(['data' => [
            'open' => $cfg['enabled'] && $cfg['commission_bps'] !== null, 'min_price_xof' => $cfg['min_price_xof'], 'booking_min_minutes' => $cfg['booking_min_minutes'],
            'payment_modes' => [
                ['value' => 'cash_delivery', 'label' => 'Espèces à la livraison', 'available' => true],
                ['value' => 'cash_pickup', 'label' => 'Espèces à la collecte', 'available' => true],
                ['value' => 'prepaid', 'label' => 'Paiement avant expédition (mobile money)', 'available' => IntegrationConfig::where('key', 'payments.aggregator')->where('status', 'active')->exists()],
            ],
            'sizes' => [['value' => 'small', 'label' => 'Petit (enveloppe, sac à main)'], ['value' => 'medium', 'label' => 'Moyen (carton à chaussures)'], ['value' => 'large', 'label' => 'Grand (carton, sac de voyage)']],
        ]]);
    }

    public function store(Request $r)
    {
        $d = $r->validate([
            'pickup_label' => 'required|string|max:255', 'pickup_commune' => 'required|string|max:80', 'pickup_lat' => 'nullable|numeric|between:-90,90', 'pickup_lng' => 'nullable|numeric|between:-180,180|required_with:pickup_lat',
            'pickup_contact' => 'required|string|max:120', 'pickup_phone' => ['required', self::PHONE], 'pickup_notes' => 'nullable|string|max:500',
            'dropoff_label' => 'required|string|max:255', 'dropoff_commune' => 'required|string|max:80', 'dropoff_lat' => 'nullable|numeric|between:-90,90', 'dropoff_lng' => 'nullable|numeric|between:-180,180|required_with:dropoff_lat',
            'recipient_name' => 'required|string|max:120', 'recipient_phone' => ['required', self::PHONE], 'dropoff_notes' => 'nullable|string|max:500',
            'parcel_size' => 'required|in:small,medium,large', 'parcel_description' => 'required|string|max:200', 'weight_g' => 'nullable|integer|min:1|max:200000', 'fragile' => 'boolean',
            'proposed_price_xof' => 'required|integer|min:1|max:10000000', 'payment_mode' => 'required|in:cash_pickup,cash_delivery,prepaid',
            'scheduled_at' => 'nullable|date|after:now',
        ], ['pickup_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.', 'recipient_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.']);
        foreach (['pickup_phone', 'recipient_phone'] as $k) {
            $d[$k] = '+225'.preg_replace('/\D/', '', substr($d[$k], 4));
        }
        $d['fragile'] = (bool) ($d['fragile'] ?? false);
        [$t, $o] = $this->owner($r);
        $req = Marketplace::create($r->user(), $t, $o, $d);

        return response()->json(['data' => $this->detail($req)], 201);
    }

    public function index(Request $r)
    {
        [$t, $o] = $this->owner($r);
        Marketplace::tick();
        $page = DeliveryRequest::where(['owner_type' => $t, 'owner_id' => $o])->when($r->query('status'), fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->with('shipment:id,public_id,status')->latest('id')->paginate(20);

        return response()->json(['data' => collect($page->items())->map(fn ($q) => [
            'id' => $q->public_id, 'reference' => $q->reference, 'status' => $q->status, 'mode' => $q->mode, 'scheduled_at' => $q->scheduled_at,
            'route' => $q->pickup_commune.' → '.$q->dropoff_commune, 'price_xof' => $q->agreed_price_xof ?? $q->proposed_price_xof,
            'shipment_status' => $q->shipment?->status, 'created_at' => $q->created_at,
        ]), 'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function show(Request $r, string $id)
    {
        $req = Marketplace::advance($this->find($r, $id));

        return response()->json(['data' => $this->detail($req)]);
    }

    public function raise(Request $r, string $id)
    {
        $d = $r->validate(['price_xof' => 'required|integer|min:1|max:10000000']);

        return response()->json(['data' => $this->detail(Marketplace::raise($this->find($r, $id), $d['price_xof'], $r->user()))]);
    }

    public function acceptCounter(Request $r, string $id, string $offer)
    {
        $req = $this->find($r, $id);
        $o = RequestOffer::where(['public_id' => $offer, 'request_id' => $req->id])->firstOrFail();

        return response()->json(['data' => $this->detail(Marketplace::acceptCounter($req, $o, $r->user()))]);
    }

    public function cancel(Request $r, string $id)
    {
        $d = $r->validate(['reason' => 'required|string|min:3|max:500']);

        return response()->json(['data' => $this->detail(Marketplace::cancel($this->find($r, $id), $r->user(), $d['reason']))]);
    }

    private function detail(DeliveryRequest $q): array
    {
        $q->refresh();
        $offers = RequestOffer::where('request_id', $q->id)->get();
        $counters = $q->status === 'searching' ? $offers->where('status', 'countered')->filter(fn ($o) => $o->expires_at->isFuture())->map(function ($o) {
            $c = CourierProfile::with('user:id,first_name,name')->find($o->courier_id);

            return ['id' => $o->public_id, 'price_xof' => $o->counter_price_xof, 'expires_at' => $o->expires_at, 'distance_m' => $o->distance_m,
                'courier' => ['name' => $c->user->first_name ?: explode(' ', $c->user->name)[0], 'vehicle' => $c->vehicle, 'rating' => $c->rating_x100 ? round($c->rating_x100 / 100, 2) : null, 'missions' => $c->missions_count]];
        })->sortBy('price_xof')->values() : [];
        $s = $q->shipment;
        $courier = null;
        if ($s && $q->matched_courier_id) {
            $c = CourierProfile::with('user:id,name,phone')->find($q->matched_courier_id);
            $live = in_array($s->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF'], true);
            $pos = $live ? Dispatch::lastPosition($c->id) : null;
            $courier = ['name' => $c->user->name, 'phone' => $live ? $c->user->phone : null, 'vehicle' => $c->vehicle, 'rating' => $c->rating_x100 ? round($c->rating_x100 / 100, 2) : null,
                'position' => $pos ? ['lat' => (float) $pos->lat, 'lng' => (float) $pos->lng, 'accuracy_m' => $pos->accuracy_m, 'recorded_at' => $pos->recorded_at] : null,
                'distance_to_pickup_m' => $pos && $q->pickup_lat !== null && in_array($s->status, ['ASSIGNED', 'EN_ROUTE_PICKUP'], true) ? Dispatch::haversine((float) $pos->lat, (float) $pos->lng, (float) $q->pickup_lat, (float) $q->pickup_lng) : null];
        }

        return [
            'id' => $q->public_id, 'reference' => $q->reference, 'status' => $q->status, 'mode' => $q->mode, 'scheduled_at' => $q->scheduled_at, 'version' => $q->version,
            'pickup' => ['label' => $q->pickup_label, 'commune' => $q->pickup_commune, 'contact' => $q->pickup_contact, 'phone' => $q->pickup_phone, 'notes' => $q->pickup_notes, 'lat' => $q->pickup_lat, 'lng' => $q->pickup_lng],
            'dropoff' => ['label' => $q->dropoff_label, 'commune' => $q->dropoff_commune, 'recipient' => $q->recipient_name, 'phone' => $q->recipient_phone, 'notes' => $q->dropoff_notes],
            'parcel' => ['size' => $q->parcel_size, 'description' => $q->parcel_description, 'weight_g' => $q->weight_g, 'fragile' => $q->fragile],
            'proposed_price_xof' => $q->proposed_price_xof, 'agreed_price_xof' => $q->agreed_price_xof, 'payment_mode' => $q->payment_mode,
            'search' => $q->status === 'searching' ? ['wave' => $q->wave, 'couriers_contacted' => $offers->count(), 'declined' => $offers->where('status', 'declined')->count(), 'expires_at' => $q->expires_at] : null,
            'counters' => $counters, 'courier' => $courier, 'cancel_reason' => $q->cancel_reason,
            'shipment' => $s ? ['id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'pickup_code' => in_array($s->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], true) ? ($s->pickup_code ?: $s->reference) : null,
                'payment_status' => $s->payment_status, 'delivered_at' => $s->delivered_at,
                'events' => ShipmentEvent::where('shipment_id', $s->id)->orderBy('occurred_at')->get(['type', 'to_status', 'occurred_at'])] : null,
            'created_at' => $q->created_at,
        ];
    }
}
