<?php

namespace App\Http\Controllers\Api\Courier;

use App\Support\AppConfig;
use App\Domain\ArticleCod;
use App\Domain\Dispatch;
use App\Domain\Groups;
use App\Domain\Marketplace;
use App\Domain\ShipmentFlow;
use App\Domain\Station;
use App\Http\Controllers\Controller;
use App\Models\Claim;
use App\Models\CourierProfile;
use App\Models\DeliveryRequest;
use App\Models\IntegrationConfig;
use App\Models\Proof;
use App\Models\RequestGroup;
use App\Models\RequestOffer;
use App\Models\Review;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\ShipmentMessage;
use App\Support\DomainError;
use App\Support\PdfDoc;
use App\Support\Platform;
use App\Support\ShipmentChat;
use App\Support\Tenant;
use App\Support\Tracking;
use App\Support\Vehicles;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Application Expéditeur (D25/D26) : demandes ouvertes, contre-offres, suivi du livreur attribué. */
class SenderController extends Controller
{
    /** Véhicules proposés à l'expéditeur (valeurs = véhicule déclaré par le livreur). */
    public const CATEGORIES = ['documents' => 'Documents', 'clothes' => 'Vêtements', 'electronics' => 'Électronique', 'food' => 'Alimentation', 'other' => 'Autre'];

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
    /** Mode de paiement en espèces désactivable depuis la console (le prépaiement dépend de l'intégration de paiement). */
    private static function requirePayment(string $mode): void
    {
        $key = ['cash_pickup' => 'pay_pickup', 'cash_delivery' => 'pay_delivery'][$mode] ?? null;
        if ($key) {
            AppConfig::require($key);
        }
    }

    public function config(Request $r)
    {
        $cfg = Marketplace::cfg();

        return response()->json(['data' => [
            'open' => $cfg['enabled'] && $cfg['commission_bps'] !== null, 'min_price_xof' => $cfg['min_price_xof'], 'booking_min_minutes' => $cfg['booking_min_minutes'],
            'payment_modes' => [
                ['value' => 'cash_delivery', 'label' => 'Espèces à la livraison', 'available' => AppConfig::on('pay_delivery')],
                ['value' => 'cash_pickup', 'label' => 'Espèces à la collecte', 'available' => AppConfig::on('pay_pickup')],
                ['value' => 'prepaid', 'label' => 'Paiement avant expédition (mobile money)', 'available' => IntegrationConfig::where('key', 'payments.aggregator')->where('status', 'active')->exists()],
            ],
            'categories' => collect(self::CATEGORIES)->map(fn ($l, $v) => ['value' => $v, 'label' => $l])->values(),
            'restrictions' => 'Interdits : armes, munitions, explosifs, produits inflammables, drogues et stupéfiants, médicaments sans ordonnance, animaux vivants, espèces et objets de valeur non déclarés, contrefaçons et tout objet illégal en Côte d\'Ivoire.',
            'delivery_code_available' => true,
            // article payé à la livraison : encaissé par le livreur auprès du destinataire et remis au vendeur
            'article_cod' => ['available' => ArticleCod::enabled($r->user()), 'help' => 'Le livreur encaisse ce montant auprès du destinataire et vous le remet ensuite (espèces ou mobile money). Vous confirmez la réception dans l\'application.'],
            'group' => ['max_parcels' => Groups::maxStops(), 'vehicles' => Groups::vehicles() ?: null, 'payment_modes' => array_values(array_filter(['cash_pickup', 'cash_delivery'], fn ($m) => AppConfig::on($m === 'cash_pickup' ? 'pay_pickup' : 'pay_delivery')))],
            'features' => AppConfig::forApp('expediteur', $r->user())['features'],
            'vehicles' => Vehicles::active(true),
            'sizes' => [['value' => 'small', 'label' => 'Petit (enveloppe, sac à main)'], ['value' => 'medium', 'label' => 'Moyen (carton à chaussures)'], ['value' => 'large', 'label' => 'Grand (carton, sac de voyage)']],
        ]]);
    }

    /** Devis avant envoi : distance du trajet et prix minimum du palier (D50) ; le champ prix est prérempli avec ce minimum. */
    public function quote(Request $r)
    {
        $v = $r->validate(['pickup_lat' => 'required|numeric|between:4.2,10.8', 'pickup_lng' => 'required|numeric|between:-8.7,-2.4', 'dropoff_lat' => 'required|numeric|between:4.2,10.8', 'dropoff_lng' => 'required|numeric|between:-8.7,-2.4', 'vehicle_type' => ['nullable', Rule::in(Vehicles::codes(true))]],
            array_fill_keys(['pickup_lat.between', 'pickup_lng.between', 'dropoff_lat.between', 'dropoff_lng.between'], 'Adresse hors de Côte d\'Ivoire : le service n\'est disponible qu\'en Côte d\'Ivoire.'));

        return response()->json(['data' => Marketplace::quote((float) $v['pickup_lat'], (float) $v['pickup_lng'], (float) $v['dropoff_lat'], (float) $v['dropoff_lng'], $v['vehicle_type'] ?? null)]);
    }

    public function store(Request $r)
    {
        $d = $r->validate([
            'pickup_label' => 'required|string|max:255', 'pickup_commune' => 'required|string|max:80', 'pickup_lat' => 'nullable|numeric|between:4.2,10.8', 'pickup_lng' => 'nullable|numeric|between:-8.7,-2.4|required_with:pickup_lat',
            'pickup_contact' => 'required|string|max:120', 'pickup_phone' => ['required', self::PHONE], 'pickup_notes' => 'nullable|string|max:500',
            'dropoff_label' => 'required|string|max:255', 'dropoff_commune' => 'required|string|max:80', 'dropoff_lat' => 'nullable|numeric|between:4.2,10.8', 'dropoff_lng' => 'nullable|numeric|between:-8.7,-2.4|required_with:dropoff_lat',
            'recipient_name' => 'required_if:kind,station|nullable|string|max:120', 'vehicle_type' => ['nullable', Rule::in(Vehicles::codes(true))], 'recipient_phone' => ['required', self::PHONE], 'dropoff_notes' => 'nullable|string|max:500',
            'parcel_size' => 'nullable|in:small,medium,large', 'parcel_description' => 'required|string|max:200', 'weight_g' => 'nullable|integer|min:1|max:200000', 'fragile' => 'boolean',
            'content_category' => 'nullable|in:'.implode(',', array_keys(self::CATEGORIES)), 'declared_value_xof' => 'nullable|integer|min:0|max:100000000', 'require_delivery_code' => 'boolean',
            'proposed_price_xof' => 'required|integer|min:1|max:10000000', 'payment_mode' => 'required|in:cash_pickup,cash_delivery,prepaid',
            'article_xof' => 'nullable|integer|min:1|max:100000000',
            'scheduled_at' => 'nullable|date|after:now',
            // envoi en gare routière : compagnie (recherche Google Maps ou saisie), ville de destination, frais de car remis au livreur
            'kind' => 'nullable|in:standard,station', 'station_company' => 'required_if:kind,station|nullable|string|min:2|max:120', 'station_city' => 'required_if:kind,station|nullable|string|min:2|max:80',
            'station_place_id' => 'nullable|string|max:300', 'station_fare_xof' => 'required_if:kind,station|nullable|integer|min:100|max:1000000',
        ], ['recipient_name.required_if' => 'Nom du destinataire obligatoire pour une expédition en gare.', 'station_company.required_if' => 'Nom de la compagnie de car obligatoire.', 'station_city.required_if' => 'Ville de destination obligatoire.',
            'station_fare_xof.required_if' => 'Montant à remettre pour la compagnie obligatoire.', 'station_fare_xof.min' => 'Montant minimum : 100 F CFA.','pickup_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.', 'recipient_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.']
            + array_fill_keys(['pickup_lat.between', 'pickup_lng.between', 'dropoff_lat.between', 'dropoff_lng.between'], 'Adresse hors de Côte d\'Ivoire : le service n\'est disponible qu\'en Côte d\'Ivoire.'));
        // fonctions réglées par le super administrateur
        AppConfig::require(empty($d['scheduled_at']) ? 'immediate' : 'scheduled');
        if (! empty($d['article_xof'])) {
            if (($d['kind'] ?? null) === 'station') {
                throw DomainError::rule('article_station', 'Article payé à la livraison indisponible pour une expédition en gare.');
            }
            AppConfig::require('article_cod');
        } else {
            unset($d['article_xof']);
        }
        if (($d['kind'] ?? null) === 'station') {
            AppConfig::require('station');
        } else {
            self::requirePayment($d['payment_mode']);
        }
        foreach (['pickup_phone', 'recipient_phone'] as $k) {
            $d[$k] = '+225'.preg_replace('/\D/', '', substr($d[$k], 4));
        }
        $d['fragile'] = (bool) ($d['fragile'] ?? false);
        // Taille déduite du véhicule quand l'expéditeur ne la précise pas.
        $d['parcel_size'] ??= Vehicles::parcelSize($d['vehicle_type'] ?? null) ?? 'small';
        if ($d['require_delivery_code'] ?? false) {
            $d['delivery_code'] = Crypt::encryptString((string) random_int(100000, 999999)); // à transmettre au destinataire par l'expéditeur
        }
        unset($d['require_delivery_code']);
        if (($d['kind'] ?? null) === 'station') {
            // course et frais de car remis en espèces au livreur à la collecte ; reçu de la compagnie à la place du code de remise
            $d['station'] = ['company' => trim($d['station_company']), 'city' => trim($d['station_city']), 'place_id' => $d['station_place_id'] ?? null, 'fare_xof' => (int) $d['station_fare_xof']];
            $d['payment_mode'] = 'cash_pickup';
            unset($d['delivery_code']);
        }
        unset($d['kind'], $d['station_company'], $d['station_city'], $d['station_place_id'], $d['station_fare_xof']);
        [$t, $o] = $this->owner($r);
        $req = Marketplace::create($r->user(), $t, $o, $d);

        return response()->json(['data' => $this->detail($req)], 201);
    }

    /** Envoi groupé : une collecte, 2 à N colis indépendants (prix depuis la collecte, paiement, destinataire, code). */
    public function storeGroup(Request $r)
    {
        $max = Groups::maxStops();
        $msg = ['pickup_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.', 'parcels.*.recipient_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.',
            'parcels.min' => 'Ajoutez au moins 2 colis.', 'parcels.max' => 'Maximum '.$max.' colis par envoi groupé.', 'parcels.*.recipient_phone.required' => 'Téléphone du destinataire obligatoire.',
            'parcels.*.dropoff_label.required' => 'Adresse de livraison obligatoire.', 'parcels.*.parcel_description.required' => 'Description du colis obligatoire.']
            + array_fill_keys(['pickup_lat.between', 'pickup_lng.between', 'parcels.*.dropoff_lat.between', 'parcels.*.dropoff_lng.between'], 'Adresse hors de Côte d\'Ivoire : le service n\'est disponible qu\'en Côte d\'Ivoire.');
        $d = $r->validate([
            'pickup_label' => 'required|string|max:255', 'pickup_commune' => 'required|string|max:80', 'pickup_lat' => 'nullable|numeric|between:4.2,10.8', 'pickup_lng' => 'nullable|numeric|between:-8.7,-2.4|required_with:pickup_lat',
            'pickup_contact' => 'required|string|max:120', 'pickup_phone' => ['required', self::PHONE], 'pickup_notes' => 'nullable|string|max:500',
            'vehicle_type' => ['nullable', Rule::in(Vehicles::codes(true))], 'scheduled_at' => 'nullable|date|after:now',
            'parcels' => 'required|array|min:2|max:'.$max,
            'parcels.*.dropoff_label' => 'required|string|max:255', 'parcels.*.dropoff_commune' => 'required|string|max:80', 'parcels.*.dropoff_lat' => 'nullable|numeric|between:4.2,10.8', 'parcels.*.dropoff_lng' => 'nullable|numeric|between:-8.7,-2.4',
            'parcels.*.recipient_name' => 'nullable|string|max:120', 'parcels.*.recipient_phone' => ['required', self::PHONE], 'parcels.*.dropoff_notes' => 'nullable|string|max:500',
            'parcels.*.parcel_size' => 'nullable|in:small,medium,large', 'parcels.*.parcel_description' => 'required|string|max:200', 'parcels.*.weight_g' => 'nullable|integer|min:1|max:200000', 'parcels.*.fragile' => 'boolean',
            'parcels.*.content_category' => 'nullable|in:'.implode(',', array_keys(self::CATEGORIES)), 'parcels.*.declared_value_xof' => 'nullable|integer|min:0|max:100000000', 'parcels.*.require_delivery_code' => 'boolean',
            'parcels.*.proposed_price_xof' => 'required|integer|min:1|max:10000000', 'parcels.*.payment_mode' => 'required|in:cash_pickup,cash_delivery',
            'parcels.*.article_xof' => 'nullable|integer|min:1|max:100000000',
        ], $msg);
        AppConfig::require(empty($d['scheduled_at']) ? 'immediate' : 'scheduled');
        foreach ($d['parcels'] as $p) {
            self::requirePayment($p['payment_mode']);
            ! empty($p['article_xof']) && AppConfig::require('article_cod');
        }
        $d['pickup_phone'] = '+225'.preg_replace('/\D/', '', substr($d['pickup_phone'], 4));
        $parcels = array_map(function ($p) use ($d) {
            $p['recipient_phone'] = '+225'.preg_replace('/\D/', '', substr($p['recipient_phone'], 4));
            $p['fragile'] = (bool) ($p['fragile'] ?? false);
            $p['parcel_size'] ??= Vehicles::parcelSize($d['vehicle_type'] ?? null) ?? 'small';
            if ($p['require_delivery_code'] ?? false) {
                $p['delivery_code'] = Crypt::encryptString((string) random_int(100000, 999999));
            }
            unset($p['require_delivery_code']);
            if (empty($p['article_xof'])) {
                unset($p['article_xof']);
            }

            return $p;
        }, $d['parcels']);
        unset($d['parcels']);
        [$t, $o] = $this->owner($r);
        $g = Groups::create($r->user(), $t, $o, $d, $parcels);

        return response()->json(['data' => $this->groupDetail($g)], 201);
    }

    private function findGroup(Request $r, string $id): RequestGroup
    {
        [$t, $o] = $this->owner($r);

        return RequestGroup::where(['public_id' => $id, 'owner_type' => $t, 'owner_id' => $o])->firstOrFail();
    }

    public function showGroup(Request $r, string $id)
    {
        $g = $this->findGroup($r, $id);
        Marketplace::advance(Groups::lead($g));

        return response()->json(['data' => $this->groupDetail($g->fresh())]);
    }

    public function raiseGroup(Request $r, string $id)
    {
        $d = $r->validate(['price_xof' => 'required_without:prices|integer|min:1|max:100000000', 'prices' => 'required_without:price_xof|array|max:50', 'prices.*' => 'integer|min:1|max:10000000']);

        return response()->json(['data' => $this->groupDetail(Groups::raise($this->findGroup($r, $id), isset($d['prices']) ? null : $d['price_xof'], $r->user(), $d['prices'] ?? null))]);
    }

    public function groupCounter(Request $r, string $id, string $offer, string $decision)
    {
        $g = $this->findGroup($r, $id);
        $lead = Groups::lead($g);
        $o = RequestOffer::where(['public_id' => $offer, 'request_id' => $lead->id])->firstOrFail();
        $decision === 'accept' ? Marketplace::acceptCounter($lead, $o, $r->user()) : Marketplace::rejectCounter($lead, $o, $r->user());

        return response()->json(['data' => $this->groupDetail($g->fresh())]);
    }

    public function cancelGroup(Request $r, string $id)
    {
        $d = $r->validate(['reason' => 'nullable|string|max:500']);
        $reason = trim((string) ($d['reason'] ?? '')) ?: 'Annulée par l\'expéditeur (sans motif)';

        return response()->json(['data' => $this->groupDetail(Groups::cancel($this->findGroup($r, $id), $r->user(), $reason))]);
    }

    private function groupDetail(RequestGroup $g): array
    {
        $g->refresh();
        $members = DeliveryRequest::where('group_id', $g->id)->orderBy('group_position')->with('shipment')->get();
        $lead = $members->firstWhere('group_position', 1);
        $ld = $this->detail($lead);
        $order = array_flip((array) ($g->stop_order ?? []));
        $open = $members->filter(fn ($m) => ! in_array($m->status, ['cancelled'], true));
        $price = fn ($m) => (int) ($m->agreed_price_xof ?? $m->proposed_price_xof);
        $preCollect = $members->contains(fn ($m) => $m->shipment && in_array($m->shipment->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], true));

        return [
            'id' => $g->public_id, 'reference' => $g->reference, 'status' => $g->status, 'version' => $g->version, 'mode' => $lead->mode, 'scheduled_at' => $lead->scheduled_at,
            'pickup' => $ld['pickup'], 'vehicle_type' => $lead->vehicle_type, 'vehicle_label' => $ld['vehicle_label'],
            'total_xof' => (int) $open->sum($price), 'min_total_xof' => (int) $members->whereIn('status', ['searching', 'expired'])->sum(fn ($m) => Marketplace::currentMin($m)) ?: null, 'price_step_xof' => 100,
            'cash_pickup_xof' => (int) $open->where('payment_mode', 'cash_pickup')->sum($price), 'cash_delivery_xof' => (int) $open->where('payment_mode', 'cash_delivery')->sum($price),
            'article_xof' => (int) $open->sum('article_xof'),
            'search' => $g->status === 'searching' ? $ld['search'] : null, 'counters' => $g->status === 'searching' ? $ld['counters'] : [], 'price_locked' => $g->status === 'searching' && $ld['price_locked'],
            'courier' => collect($members)->map(fn ($m) => $m->shipment ? $this->detail($m)['courier'] : null)->filter()->first(),
            'pickup_code' => $preCollect ? $members->first(fn ($m) => $m->shipment)?->shipment->pickup_code : null,
            'can_cancel' => $members->contains(fn ($m) => in_array($m->status, ['searching', 'expired'], true) || ($m->shipment && in_array($m->shipment->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], true))),
            'parcels' => $members->map(fn ($m) => [
                'id' => $m->public_id, 'reference' => $m->reference, 'position' => $m->group_position, 'status' => $m->status,
                'stop' => $m->shipment && isset($order[$m->shipment->public_id]) ? $order[$m->shipment->public_id] + 1 : null,
                'dropoff' => ['label' => $m->dropoff_label, 'commune' => $m->dropoff_commune, 'recipient' => $m->recipient_name, 'phone' => $m->recipient_phone],
                'description' => $m->parcel_description, 'price_xof' => $price($m), 'payment_mode' => $m->payment_mode, 'article' => ArticleCod::forRequest($m),
                'delivery_code' => $m->delivery_code && (! $m->shipment || ! in_array($m->shipment->status, ['DELIVERED', 'CANCELLED', 'RETURNED'], true)) ? Crypt::decryptString($m->delivery_code) : null,
                'shipment' => $m->shipment ? ['id' => $m->shipment->public_id, 'reference' => $m->shipment->reference, 'status' => $m->shipment->status] : null,
            ])->sortBy(fn ($p) => $p['stop'] ?? 100 + $p['position'])->values(),
            'created_at' => $g->created_at,
        ];
    }

    public function index(Request $r)
    {
        [$t, $o] = $this->owner($r);
        Marketplace::tick();
        $tabs = ['active' => fn ($q) => $q->where(fn ($w) => $w->where('status', 'searching')->orWhereHas('shipment', fn ($x) => $x->whereIn('status', ShipmentChat::OPEN))),
            'done' => fn ($q) => $q->whereHas('shipment', fn ($x) => $x->whereIn('status', ['DELIVERED', 'RETURNED'])),
            'cancelled' => fn ($q) => $q->where(fn ($w) => $w->whereIn('status', ['cancelled', 'expired'])->orWhereHas('shipment', fn ($x) => $x->where('status', 'CANCELLED')))];
        $page = DeliveryRequest::where(['owner_type' => $t, 'owner_id' => $o])->when($r->query('status'), fn ($q, $s) => $q->whereIn('status', (array) $s))
            ->when(isset($tabs[$r->query('tab')]), fn ($q) => $tabs[$r->query('tab')]($q))
            ->when(trim((string) $r->query('q')), function ($q, $term) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
                $q->where(fn ($w) => $w->where('reference', 'like', $like)->orWhere('recipient_name', 'like', $like)->orWhere('dropoff_commune', 'like', $like)
                    ->orWhereHas('shipment', fn ($x) => $x->where('reference', 'like', $like)));
            })
            ->with('shipment:id,public_id,reference,status')->latest('id')->paginate(20);
        $groups = RequestGroup::whereIn('id', collect($page->items())->pluck('group_id')->filter()->unique())->get()->keyBy('id');
        $counts = DeliveryRequest::whereIn('group_id', $groups->keys())->selectRaw('group_id, count(*) n')->groupBy('group_id')->pluck('n', 'group_id');

        return response()->json(['data' => collect($page->items())->map(fn ($q) => [
            'id' => $q->public_id, 'reference' => $q->reference, 'status' => $q->status, 'mode' => $q->mode, 'scheduled_at' => $q->scheduled_at,
            'route' => $q->pickup_commune.' – '.$q->dropoff_commune, 'dropoff_label' => $q->dropoff_label, 'dropoff_commune' => $q->dropoff_commune, 'recipient' => $q->recipient_name, 'price_xof' => $q->agreed_price_xof ?? $q->proposed_price_xof,
            'shipment_reference' => $q->shipment?->reference, 'shipment_status' => $q->shipment?->status, 'created_at' => $q->created_at,
            'group' => $q->group_id && isset($groups[$q->group_id]) ? ['id' => $groups[$q->group_id]->public_id, 'reference' => $groups[$q->group_id]->reference, 'status' => $groups[$q->group_id]->status,
                'position' => $q->group_position, 'count' => (int) ($counts[$q->group_id] ?? 0)] : null,
        ]), 'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function show(Request $r, string $id)
    {
        $req = Marketplace::advance($this->find($r, $id));

        return response()->json(['data' => $this->detail($req)]);
    }

    /** Lien de suivi pour le destinataire (créé à la demande, partagé par l'expéditeur). */
    public function share(Request $r, string $id)
    {
        AppConfig::require('track_link');
        $q = $this->find($r, $id);
        if (in_array($q->status, ['cancelled', 'expired'], true)) {
            throw DomainError::rule('not_shareable', 'Envoi annulé : aucun suivi à partager.');
        }
        \App\Support\PublicTracking::token($q);

        return response()->json(['data' => ['url' => \App\Support\PublicTracking::url($q)]]);
    }

    /** Désactive le lien (nouveau lien différent si l'expéditeur le partage à nouveau). */
    public function unshare(Request $r, string $id)
    {
        $this->find($r, $id)->forceFill(['track_token' => null])->save();

        return response()->json(['data' => ['url' => null]]);
    }

    /** Premier colis d'un envoi groupé encore en recherche (ou expiré) : il porte la recherche de tout le groupe. */
    private function searchingGroup(DeliveryRequest $q): ?RequestGroup
    {
        return $q->group_id && (int) $q->group_position === 1 && in_array($q->status, ['searching', 'expired'], true) ? RequestGroup::find($q->group_id) : null;
    }

    public function raise(Request $r, string $id)
    {
        $q = $this->find($r, $id);
        if ($g = $this->searchingGroup($q)) { // envoi groupé : nouveau total réparti sur les colis, ou prix colis par colis
            $d = $r->validate(['price_xof' => 'required_without:prices|integer|min:1|max:10000000', 'prices' => 'required_without:price_xof|array|max:50', 'prices.*' => 'integer|min:1|max:10000000']);
            Groups::raise($g, isset($d['prices']) ? null : $d['price_xof'], $r->user(), $d['prices'] ?? null);

            return response()->json(['data' => $this->detail($q->fresh())]);
        }
        $d = $r->validate(['price_xof' => 'required|integer|min:1|max:10000000']);

        return response()->json(['data' => $this->detail(Marketplace::raise($q, $d['price_xof'], $r->user()))]);
    }

    public function acceptCounter(Request $r, string $id, string $offer)
    {
        $req = $this->find($r, $id);
        $o = RequestOffer::where(['public_id' => $offer, 'request_id' => $req->id])->firstOrFail();

        return response()->json(['data' => $this->detail(Marketplace::acceptCounter($req, $o, $r->user()))]);
    }

    public function rejectCounter(Request $r, string $id, string $offer)
    {
        $req = $this->find($r, $id);
        $o = RequestOffer::where(['public_id' => $offer, 'request_id' => $req->id])->firstOrFail();

        return response()->json(['data' => $this->detail(Marketplace::rejectCounter($req, $o, $r->user()))]);
    }

    public function cancel(Request $r, string $id)
    {
        // motif facultatif : sans motif, la raison enregistrée l'indique simplement
        $d = $r->validate(['reason' => 'nullable|string|max:500']);
        $reason = trim((string) ($d['reason'] ?? '')) ?: 'Annulée par l\'expéditeur (sans motif)';
        $q = $this->find($r, $id);
        if ($g = $this->searchingGroup($q)) { // envoi groupé en recherche : tous les colis sont annulés
            Groups::cancel($g, $r->user(), $reason);

            return response()->json(['data' => $this->detail($q->fresh())]);
        }

        return response()->json(['data' => $this->detail(Marketplace::cancel($q, $r->user(), $reason))]);
    }

    private function shipment(Request $r, string $id): Shipment
    {
        $q = $this->find($r, $id);
        if (! $q->shipment) {
            throw DomainError::rule('no_shipment', 'Aucun livreur n\'est encore attribué à cette demande.');
        }

        return $q->shipment;
    }

    // ---------- C19 messagerie ----------
    public function messages(Request $r, string $id)
    {
        $s = $this->shipment($r, $id);

        return response()->json(['data' => ShipmentChat::list($s, 'sender'), 'writable' => ShipmentChat::writable($s)]);
    }

    public function sendMessage(Request $r, string $id)
    {
        $d = $r->validate(['body' => 'nullable|string|max:2000', 'photo' => 'nullable|file|max:5120|mimes:jpg,jpeg,png']);
        $m = ShipmentChat::send($this->shipment($r, $id), $r->user(), 'sender', $d['body'] ?? null, $r->file('photo'), $r->header('Idempotency-Key'));

        return response()->json(['data' => ['id' => $m->public_id]], 201);
    }

    public function messageAttachment(Request $r, string $id, string $msg)
    {
        return ShipmentChat::attachment($this->shipment($r, $id), $msg);
    }

    /** Envoi en gare : l'expéditeur confirme ou refuse le nouveau montant demandé par la compagnie. */
    public function stationFare(Request $r, string $id, string $decision)
    {
        Station::decideFare($this->shipment($r, $id), $r->user(), $decision === 'accept');

        return response()->json(['data' => $this->detail($this->find($r, $id))]);
    }

    /** Envoi en gare : le destinataire a récupéré le colis (signalé par l'expéditeur, sans SMS). */
    public function stationPickedUp(Request $r, string $id)
    {
        Station::pickedUp($this->shipment($r, $id), $r->user());

        return response()->json(['data' => $this->detail($this->find($r, $id))]);
    }

    /** Gares favorites : gares déjà utilisées, proposées en premier dans le formulaire. */
    public function stations(Request $r)
    {
        [$t, $o] = $this->owner($r);

        return response()->json(['data' => Station::favorites($t, $o)]);
    }

    // ---------- C21 preuve ----------
    public function proof(Request $r, string $id, string $proof)
    {
        $s = $this->shipment($r, $id);
        $p = Proof::where('shipment_id', $s->id)->where('public_id', $proof)->whereIn('stage', ['pickup', 'delivery', 'attempt', 'return'])->whereNotNull('path')->firstOrFail();

        return Storage::disk('local')->response($p->path, null, ['Cache-Control' => 'private, no-store']);
    }

    // ---------- C22 évaluation ----------
    public function review(Request $r, string $id)
    {
        $d = $r->validate(['rating' => 'required|integer|between:1,5', 'tags' => 'array|max:3', 'tags.*' => 'in:punctuality,care,communication', 'comment' => 'nullable|string|max:1000']);
        $s = $this->shipment($r, $id);
        if ($s->status !== 'DELIVERED') {
            throw DomainError::rule('not_delivered', 'Vous pourrez noter le livreur après la livraison.');
        }
        $v = DB::transaction(function () use ($s, $d) {
            if (Review::where('shipment_id', $s->id)->lockForUpdate()->exists()) {
                throw DomainError::conflict('already_reviewed', 'Vous avez déjà noté cette livraison.');
            }
            $tags = ['punctuality' => 'Ponctualité', 'care' => 'Soin', 'communication' => 'Communication'];
            $comment = trim(implode(' · ', array_map(fn ($t) => $tags[$t], $d['tags'] ?? [])).(! empty($d['comment']) ? "\n".$d['comment'] : ''));
            $v = Review::create(['company_id' => $s->company_id, 'shipment_id' => $s->id, 'courier_id' => $s->courier_id, 'rating' => $d['rating'], 'comment' => $comment ?: null]);
            if ($s->courier_id) {
                $avg = Review::where(['courier_id' => $s->courier_id, 'status' => 'visible'])->avg('rating');
                CourierProfile::whereKey($s->courier_id)->update(['rating_x100' => $avg ? (int) round($avg * 100) : null]);
            }

            return $v;
        });

        return response()->json(['data' => ['id' => $v->public_id, 'rating' => $v->rating]], 201);
    }

    // ---------- C23 reçu ----------
    public function receipt(Request $r, string $id)
    {
        $q = $this->find($r, $id);
        $s = $this->shipment($r, $id);
        if ($s->payment_status !== 'paid') {
            throw DomainError::rule('not_paid', 'Le reçu est disponible une fois la course réglée.');
        }
        $c = CourierProfile::with('user:id,name', 'company:id,trade_name,legal_name,source')->find($s->courier_id);

        return PdfDoc::download('pdf.sender-receipt', ['q' => $q, 's' => $s, 'c' => $c, 'payer' => $r->user()], 'recu-'.$s->reference.'.pdf');
    }

    // ---------- C34–C36, C39 après une tentative échouée ----------
    public function attempt(Request $r, string $id)
    {
        // retour : « now » = déplacement dédié, prix fixé par le livreur selon sa position puis accepté par l'expéditeur ;
        // « later » = remise gratuite lors d'un prochain passage du livreur dans la zone
        $d = $r->validate(['decision' => 'required|in:retry,return', 'slot' => 'required_if:decision,retry|nullable|date|after:now|before:+14 days', 'note' => 'nullable|string|max:500',
            'return_mode' => 'nullable|in:now,later']);
        $s = $this->shipment($r, $id);
        $s = DB::transaction(function () use ($s, $d, $r) {
            $s = ShipmentFlow::lock($s);
            if ($s->status !== 'FAILED_ATTEMPT') {
                throw DomainError::conflict('invalid_transition', 'Action possible uniquement après une tentative de livraison échouée.');
            }
            if ($d['decision'] === 'retry') {
                $slot = Carbon::parse($d['slot']);

                return ShipmentFlow::move($s, 'RESCHEDULED', 'rescheduled', 'sender', $r->user()->id, 'Nouvelle tentative le '.$slot->timezone('Africa/Abidjan')->format('d/m/Y H:i').(! empty($d['note']) ? ' — '.$d['note'] : ''), ['due_at' => $slot]);
            }

            $mode = $d['return_mode'] ?? 'later';
            if ($mode === 'now') {
                AppConfig::require('return_now');
            }
            $note = ($mode === 'now' ? 'Retour immédiat demandé (prix à fixer par le livreur)' : 'Retour gratuit au prochain passage du livreur').(! empty($d['note']) ? ' — '.$d['note'] : '');

            return ShipmentFlow::move($s, 'RETURN_PENDING', 'return_requested', 'sender', $r->user()->id, $note, ['return_reason' => $d['note'] ?? 'Demande de l\'expéditeur', 'return_address' => $s->origin_label,
                'snapshot' => ['return' => ['mode' => $mode, 'price_xof' => null, 'proposed_at' => null, 'accepted_at' => null, 'requested_at' => now()->toIso8601String()]] + $s->snapshot]);
        });
        $cu = CourierProfile::with('user')->find($s->courier_id)?->user;
        $cu && Tenant::notifyUser($cu, 'mission', ($s->status === 'RESCHEDULED' ? 'Nouvelle tentative programmée — ' : 'Retour à l\'expéditeur demandé — ').$s->reference, 'l:/missions/'.$s->public_id);
        Platform::audit($r->user(), 'shipment.'.$d['decision'], 'shipment', $s->public_id, companyId: $s->company_id, role: '—');

        return response()->json(['data' => $this->detail($this->find($r, $id))]);
    }

    /** Retour immédiat : l'expéditeur accepte ou refuse le prix du livreur (refus : retour gratuit au prochain passage). */
    public function returnPrice(Request $r, string $id, string $decision)
    {
        ShipmentFlow::decideReturnPrice($this->shipment($r, $id), $r->user(), $decision === 'accept');

        return response()->json(['data' => $this->detail($this->find($r, $id))]);
    }

    /** Suivi en direct de la demande : instantané + accès temps réel (jeton propre à la mission), sans donnée d'un ancien livreur. */
    /** Article payé à la livraison : le vendeur confirme avoir reçu (ou non) la somme remise par le livreur. */
    public function articleReceived(Request $r, string $id)
    {
        $d = $r->validate(['received' => 'required|boolean']);
        $q = $this->find($r, $id);
        abort_unless($q->shipment, 404);
        $s = ArticleCod::confirm($q->shipment, $r->user(), (bool) $d['received']);
        Platform::audit($r->user(), $d['received'] ? 'article.received' : 'article.not_received', 'shipment', $s->public_id, role: '—');

        return response()->json(['data' => $this->detail($q)]);
    }

    public function tracking(Request $r, string $id)
    {
        $q = $this->find($r, $id);
        $s = $q->shipment;
        if (! $s || ! $s->courier_id || (int) $q->matched_courier_id !== (int) $s->courier_id) {
            return response()->json(['data' => null, 'realtime' => null]);
        }
        $t = Tracking::state($s);
        $snap = Tracking::snapshot($s, $t);
        $c = CourierProfile::with('user:id,name,first_name,phone')->find($s->courier_id);
        $snap['courier'] = $c ? ['name' => $c->user->first_name ?: explode(' ', $c->user->name)[0], 'vehicle' => $c->vehicle, 'rating' => $c->rating_x100 ? round($c->rating_x100 / 100, 2) : null,
            'phone' => $snap['live'] ? $c->user->phone : null] : null;

        return response()->json(['data' => $snap, 'realtime' => $snap['live'] ? Tracking::access($t, $r->user()->id) : null]);
    }

    private function detail(DeliveryRequest $q): array
    {
        $q->refresh();
        $offers = RequestOffer::where('request_id', $q->id)->get();
        // contre-offres affichées 20 s chacune à partir de leur envoi (D49) ; seconds_left calculé par le serveur (horloges des téléphones non fiables)
        $counters = $q->status === 'searching' ? $offers->where('status', 'countered')->filter(fn ($o) => $o->expires_at->isFuture())->map(function ($o) use ($q) {
            $c = CourierProfile::with('user:id,first_name,name')->find($o->courier_id);
            $pos = Dispatch::lastPosition($c->id);
            $dist = $pos && $q->pickup_lat !== null ? Dispatch::haversine((float) $pos->lat, (float) $pos->lng, (float) $q->pickup_lat, (float) $q->pickup_lng) : $o->distance_m;

            return ['id' => $o->public_id, 'price_xof' => $o->counter_price_xof, 'prices' => $this->counterPrices($o), 'expires_at' => $o->expires_at, 'sent_at' => $o->responded_at, 'distance_m' => $dist,
                'seconds_left' => max(0, (int) ceil(now()->diffInMilliseconds($o->expires_at, false) / 1000)), 'ttl_seconds' => Marketplace::COUNTER_TTL,
                'courier' => ['name' => $c->user->first_name ?: explode(' ', $c->user->name)[0], 'vehicle' => $c->vehicle, 'rating' => $c->rating_x100 ? round($c->rating_x100 / 100, 2) : null, 'missions' => $c->missions_count]];
        })->sortBy('sent_at')->values() : [];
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

        $grp = $this->searchingGroup($q);
        $grpMembers = $grp ? DeliveryRequest::where('group_id', $q->group_id)->where('status', $q->status)->get() : collect();

        return [
            'id' => $q->public_id, 'reference' => $q->reference, 'status' => $q->status, 'mode' => $q->mode, 'scheduled_at' => $q->scheduled_at, 'version' => $q->version,
            'pickup' => ['label' => $q->pickup_label, 'commune' => $q->pickup_commune, 'contact' => $q->pickup_contact, 'phone' => $q->pickup_phone, 'notes' => $q->pickup_notes, 'lat' => $q->pickup_lat, 'lng' => $q->pickup_lng],
            'dropoff' => ['label' => $q->dropoff_label, 'commune' => $q->dropoff_commune, 'recipient' => $q->recipient_name, 'phone' => $q->recipient_phone, 'notes' => $q->dropoff_notes,
                'lat' => $q->dropoff_lat !== null ? (float) $q->dropoff_lat : null, 'lng' => $q->dropoff_lng !== null ? (float) $q->dropoff_lng : null],
            'vehicle_type' => $q->vehicle_type, 'vehicle_label' => Vehicles::label($q->vehicle_type),
            'parcel' => ['size' => $q->parcel_size, 'description' => $q->parcel_description, 'weight_g' => $q->weight_g, 'fragile' => $q->fragile],
            'proposed_price_xof' => $grp ? (int) $grpMembers->sum('proposed_price_xof') : $q->proposed_price_xof, 'agreed_price_xof' => $q->agreed_price_xof, 'payment_mode' => $q->payment_mode,
            'search' => $q->status === 'searching' ? ['wave' => $q->wave, 'couriers_contacted' => $offers->count(), 'declined' => $offers->where('status', 'declined')->count(), 'expires_at' => $q->expires_at, 'started_at' => $q->created_at] : null,
            'counters' => $counters, 'price_locked' => count($counters) > 0, 'price_step_xof' => 100, 'min_price_xof' => ($grp ? (int) $grpMembers->sum(fn ($x) => Marketplace::currentMin($x)) : Marketplace::currentMin($q)) ?: null,
            'trip_distance_m' => $q->trip_distance_m, 'trip_distance_source' => $q->trip_distance_source, 'courier' => $courier, 'cancel_reason' => $q->cancel_reason,
            'content' => ['category' => $q->content_category, 'category_label' => self::CATEGORIES[$q->content_category] ?? null, 'declared_value_xof' => $q->declared_value_xof],
            'delivery_code' => $q->delivery_code && (! $s || ! in_array($s->status, ['DELIVERED', 'CANCELLED', 'RETURNED'], true)) ? Crypt::decryptString($q->delivery_code) : null,
            'delivery_code_required' => (bool) $q->delivery_code,
            'article' => ArticleCod::forRequest($q),
            'track_url' => \App\Support\PublicTracking::url($q),
            'station' => $s && Station::of($s) ? Station::view(Station::of($s)) : ($q->station ? Station::view(['company' => $q->station['company'], 'city' => $q->station['city'], 'fare_initial_xof' => (int) $q->station['fare_xof'], 'fare_xof' => (int) $q->station['fare_xof'], 'pending' => null, 'paid_xof' => null, 'ticket' => null, 'deposited_at' => null, 'fare_received_at' => null, 'picked_up_at' => null]) : null),
            'after_sale' => $s ? $this->afterSale($s) : null,
            'group' => $q->group_id ? (fn ($g) => ['id' => $g->public_id, 'reference' => $g->reference, 'position' => $q->group_position, 'count' => DeliveryRequest::where('group_id', $g->id)->count()] + $this->groupSearch($q))(RequestGroup::find($q->group_id)) : null,
            'shipment' => $s ? ['id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'pickup_code' => in_array($s->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], true) ? ($s->pickup_code ?: $s->reference) : null,
                'payment_status' => $s->payment_status, 'delivered_at' => $s->delivered_at, 'due_at' => $s->due_at, 'attempts' => $s->attempts,
                'events' => ShipmentEvent::where('shipment_id', $s->id)->orderBy('occurred_at')->get(['type', 'to_status', 'note', 'occurred_at'])->map(fn ($e) => ['type' => $e->type, 'to_status' => $e->to_status,
                    'note' => in_array($e->type, ['fail_attempt', 'rescheduled', 'return_requested', 'cancelled', 'fare_requested', 'fare_adjusted', 'fare_refused', 'station_picked_up', 'return_price_proposed', 'return_price_accepted', 'return_price_refused'], true) ? $e->note : null, 'occurred_at' => $e->occurred_at])] : null,
            'created_at' => $q->created_at,
        ];
    }

    /** Contre-offre colis par colis (envoi groupé) : prix de l'expéditeur et prix demandé par le livreur pour chaque adresse. */
    private function counterPrices(RequestOffer $o): ?array
    {
        $per = (array) ($o->counter_prices ?? []);
        if (! $per) {
            return null;
        }

        return DeliveryRequest::whereIn('public_id', array_keys($per))->orderBy('group_position')->get()->map(fn ($m) => ['id' => $m->public_id, 'label' => $m->dropoff_label,
            'commune' => $m->dropoff_commune, 'proposed_xof' => (int) $m->proposed_price_xof, 'price_xof' => (int) $per[$m->public_id]])->values()->all();
    }

    /** Recherche d'un envoi groupé affichée sur son premier colis : colis concernés, adresses et montants par mode de paiement. */
    private function groupSearch(DeliveryRequest $q): array
    {
        if (! $this->searchingGroup($q)) {
            return [];
        }
        $m = DeliveryRequest::where('group_id', $q->group_id)->where('status', $q->status)->orderBy('group_position')->get();

        return ['searching' => true, 'parcels' => $m->count(), 'dropoffs' => $m->map(fn ($x) => ['id' => $x->public_id, 'min_xof' => Marketplace::currentMin($x), 'label' => $x->dropoff_label, 'commune' => $x->dropoff_commune, 'price_xof' => (int) $x->proposed_price_xof, 'payment_mode' => $x->payment_mode])->values(),
            'cash_pickup_xof' => (int) $m->where('payment_mode', 'cash_pickup')->sum('proposed_price_xof'), 'cash_delivery_xof' => (int) $m->where('payment_mode', 'cash_delivery')->sum('proposed_price_xof')];
    }

    /** Preuves, évaluation, reçu, messagerie, réclamation et décision après échec : tout ce que l'expéditeur peut voir ou faire une fois la course attribuée. */
    private function afterSale(Shipment $s): array
    {
        $proofs = Proof::where('shipment_id', $s->id)->whereIn('stage', ['pickup', 'delivery', 'attempt', 'return'])->orderBy('id')->get();
        $review = Review::where('shipment_id', $s->id)->first();
        $claim = Claim::where('shipment_id', $s->id)->latest('id')->first();
        $fail = $s->status === 'FAILED_ATTEMPT' ? ShipmentEvent::where(['shipment_id' => $s->id, 'type' => 'fail_attempt'])->latest('id')->first() : null;

        return [
            'proofs' => $proofs->map(fn ($p) => ['id' => $p->public_id, 'stage' => $p->stage, 'type' => $p->type, 'has_file' => (bool) $p->path, 'created_at' => $p->created_at])->values(),
            'review' => $review ? ['rating' => $review->rating, 'comment' => $review->comment, 'created_at' => $review->created_at] : null,
            'can_review' => $s->status === 'DELIVERED' && ! $review,
            'receipt_available' => $s->payment_status === 'paid',
            'chat' => ['available' => (bool) $s->courier_id && ShipmentChat::writable($s), 'unread' => ShipmentMessage::where(['shipment_id' => $s->id, 'author_side' => 'courier'])->whereNull('read_at')->count()],
            'claim' => $claim ? ['id' => $claim->public_id, 'reference' => $claim->reference, 'status' => $claim->status] : null,
            'can_claim' => ! $claim && in_array($s->status, ['DELIVERED', 'RETURNED', 'FAILED_ATTEMPT', 'COLLECTED', 'EN_ROUTE_DROPOFF', 'ARRIVED_DROPOFF', 'RESCHEDULED', 'RETURN_PENDING', 'RETURNING'], true),
            'failed_attempt' => $fail ? ['reason' => $fail->note, 'at' => $fail->occurred_at, 'decisions' => ['retry', 'return']] : null,
            'can_cancel' => in_array($s->status, ['ASSIGNED', 'EN_ROUTE_PICKUP', 'ARRIVED_PICKUP'], true),
            'return' => isset($s->snapshot['return']) && in_array($s->status, ['RETURN_PENDING', 'RETURNING', 'RETURNED'], true) ? $s->snapshot['return'] : null,
            'return_modes' => $fail ? ['now', 'later'] : null,
        ];
    }
}
