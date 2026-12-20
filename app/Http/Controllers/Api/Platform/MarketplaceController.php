<?php

namespace App\Http\Controllers\Api\Platform;

use App\Domain\Marketplace;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\DeliveryRequest;
use App\Models\Membership;
use App\Models\PushAttempt;
use App\Models\RequestOffer;
use App\Models\Role;
use App\Models\Shipment;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Push;
use App\Support\Rbac;
use App\Support\Rtdb;
use App\Support\Settings;
use App\Support\Tenant;
use App\Support\Tracking;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** S — supervision de la place de marché (D26/D27) : réglages, réseau plateforme, demandes. */
class MarketplaceController extends Controller
{
    /** A1 — supervision du suivi en direct : missions en cours, fraîcheur GPS, progression, écarts d'itinéraire. */
    public function live(Request $r)
    {
        $ships = Shipment::whereIn('status', array_keys(Tracking::LIVE))->whereNotNull('courier_id')
            ->with(['courier.user:id,name', 'company:id,trade_name'])->orderByDesc('updated_at')->limit(300)->get();
        $board = Tracking::board($ships->pluck('id')->all());
        $rows = $ships->map(fn ($s) => [
            'id' => $s->public_id, 'reference' => $s->reference, 'status' => $s->status, 'company' => $s->company?->trade_name,
            'courier' => $s->courier?->user?->name, 'vehicle' => $s->courier?->vehicle, 'updated_at' => $s->updated_at,
            'o' => $s->origin_lat !== null ? [(float) $s->origin_lat, (float) $s->origin_lng] : null, 'd' => $s->dest_lat !== null ? [(float) $s->dest_lat, (float) $s->dest_lng] : null,
            'gps' => $board[$s->id] ?? null,
        ])->values();
        $count = fn ($f) => $rows->filter(fn ($x) => ($x['gps']['freshness'] ?? 'none') === $f)->count();

        return response()->json(['data' => $rows, 'summary' => ['total' => $rows->count(), 'live' => $count('live'), 'delayed' => $count('delayed'), 'last_known' => $count('last_known'), 'lost' => $count('lost'),
            'none' => $count('none'), 'off_route' => $rows->filter(fn ($x) => $x['gps']['off_route'] ?? false)->count()],
            'realtime' => Rtdb::available(), 'synced_at' => now()]);
    }

    public function show(Request $r)
    {
        Marketplace::tick();
        $net = Marketplace::network();
        $counts = DeliveryRequest::where('created_at', '>=', now()->startOfDay())->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['data' => [
            'settings' => Settings::get('marketplace'), 'version' => Settings::version('marketplace'), 'vehicles' => \App\Support\Vehicles::labels(true),
            'network' => $net ? ['id' => $net->public_id, 'name' => $net->trade_name, 'status' => $net->status,
                'couriers' => CourierProfile::where('company_id', $net->id)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')] : null,
            'online' => CourierProfile::where('marketplace', true)->where('marketplace_opt_in', true)->where('available', true)->count(),
            'today' => $counts, 'can_manage_network' => $net ? Membership::where(['user_id' => $r->user()->id, 'scope' => 'tenant', 'scope_id' => $net->id, 'status' => 'active'])->exists() : false,
            'requests' => DeliveryRequest::latest('id')->limit(50)->with('shipment:id,public_id,status,cod_status')->get()->map(fn ($q) => [
                'id' => $q->public_id, 'reference' => $q->reference, 'status' => $q->status, 'mode' => $q->mode, 'route' => $q->pickup_commune.' → '.$q->dropoff_commune,
                'proposed_price_xof' => $q->proposed_price_xof, 'agreed_price_xof' => $q->agreed_price_xof, 'payment_mode' => $q->payment_mode, 'owner_type' => $q->owner_type,
                'offers' => $q->offers()->count(), 'shipment_status' => $q->shipment?->status, 'created_at' => $q->created_at,
                'article_xof' => $q->article_xof, 'article_status' => $q->article_xof ? ($q->shipment?->cod_status ?? 'expected') : null,
            ]),
            // article payé à la livraison : sommes encaissées par les livreurs et pas encore confirmées par les vendeurs
            'articles' => \App\Models\Shipment::whereIn('cod_status', \App\Domain\ArticleCod::OPEN)->where('cod_amount_xof', '>', 0)->whereNotNull('delivered_at')->orderBy('delivered_at')->limit(100)
                ->with('courier.user:id,name,phone')->get()->filter(fn ($s) => \App\Domain\ArticleCod::isMarketplace($s))->map(fn ($s) => [
                    'reference' => $s->reference, 'status' => $s->cod_status, 'amount_xof' => (int) ($s->snapshot['article']['collected_xof'] ?? $s->cod_amount_xof), 'delivered_at' => $s->delivered_at,
                    'courier' => $s->courier?->user?->name, 'courier_phone' => $s->courier?->user?->phone, 'seller' => $s->sender_name, 'seller_phone' => $s->sender_phone,
                    'handed_at' => $s->snapshot['article']['handed_at'] ?? null, 'disputed_at' => $s->snapshot['article']['disputed_at'] ?? null])->values(),
        ]]);
    }

    /**
     * D52 — diagnostic d'une demande : livreurs éligibles maintenant, offres envoyées (base gps/zone) et envois push par téléphone.
     * « fcm_accepted » = accepté par Firebase, pas une preuve d'affichage sur le téléphone.
     */
    public function dispatch(Request $r, string $id)
    {
        $q = DeliveryRequest::where('public_id', $id)->firstOrFail();
        $offers = RequestOffer::where('request_id', $q->id)->with('courier.user:id,name')->orderBy('id')->get();
        $attempts = PushAttempt::whereIn('request_offer_id', $offers->pluck('id'))->with('token:id,app_version,notifications_allowed,last_seen_at')->orderBy('id')->get()->groupBy('request_offer_id');
        $eligible = $q->status === 'searching' ? Marketplace::eligible($q, Marketplace::cfg()) : [];
        $byStatus = PushAttempt::whereIn('request_offer_id', $offers->pluck('id'))->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['data' => [
            'id' => $q->public_id, 'reference' => $q->reference, 'status' => $q->status, 'mode' => $q->mode, 'route' => $q->pickup_commune.' → '.$q->dropoff_commune,
            'vehicle_type' => $q->vehicle_type, 'created_at' => $q->created_at, 'push_enabled' => Push::enabled(),
            'ring' => $q->status === 'searching' ? Marketplace::ring($q, Marketplace::cfg(), max(1, (int) $q->wave)) + ['wave' => (int) $q->wave] : null,
            'eligible_now' => count($eligible), 'eligible_by_basis' => collect($eligible)->countBy('basis'),
            'offers_count' => $offers->count(), 'push_by_status' => $byStatus,
            'offers' => $offers->map(fn ($o) => [
                'id' => $o->public_id, 'courier' => $o->courier?->user?->name, 'wave' => $o->wave, 'basis' => $o->match_basis, 'distance_m' => $o->distance_m,
                'status' => $o->status, 'created_at' => $o->created_at, 'expires_at' => $o->expires_at, 'responded_at' => $o->responded_at,
                'pushes' => ($attempts[$o->id] ?? collect())->map(fn ($a) => [
                    'status' => $a->status, 'retry_count' => $a->retry_count, 'error_code' => $a->error_code, 'http_status' => $a->http_status,
                    'fcm_accepted_at' => $a->fcm_accepted_at, 'opened_at' => $a->opened_at, 'created_at' => $a->created_at,
                    'received_at' => $a->received_at, 'rang_at' => $a->rang_at, 'ring_state' => $a->ring_state,
                    'device' => $a->token ? ['app_version' => $a->token->app_version, 'notifications_allowed' => $a->token->notifications_allowed, 'synced_at' => $a->token->last_seen_at,
                        'ring' => $a->token->ring, 'channel_state' => $a->token->channel_state] : null,
                ])->values(),
            ]),
        ]]);
    }

    /** Crée l'entreprise « réseau plateforme » qui accueille les livreurs indépendants ; l'auteur en devient administrateur. */
    public function createNetwork(Request $r)
    {
        $d = $r->validate(['trade_name' => ['required', 'string', 'max:120', Rule::unique('delivery_companies', 'trade_name')], 'legal_name' => 'required|string|max:160', 'city' => 'required|string|max:80',
            'contact_email' => 'required|email|max:190', 'contact_phone' => ['required', 'regex:/^\+225\d{10}$/']], ['contact_phone.regex' => 'Format attendu : +225 suivi de 10 chiffres.']);
        if (Marketplace::network()) {
            throw DomainError::conflict('network_exists', 'Le réseau plateforme existe déjà.');
        }
        $c = DB::transaction(function () use ($d, $r) {
            $c = DeliveryCompany::create($d + ['contact_name' => $r->user()->name, 'zones' => [$d['city']], 'status' => 'approved', 'approved_at' => now(), 'source' => 'platform',
                'billing_mode' => 'commission', 'created_by' => $r->user()->id]);
            Rbac::syncTenant($c->id);
            // indépendants : photo du visage exigée en plus des pièces du véhicule (modifiable ensuite dans les paramètres du réseau)
            $req = array_map(fn ($l) => array_values(array_unique([...$l, 'selfie'])), Tenant::DEFAULTS['courier_requirements']);
            CompanySetting::create(['company_id' => $c->id, 'value' => ['courier_requirements' => $req], 'version' => 1]);
            $role = Role::where(['scope' => 'tenant', 'scope_id' => $c->id, 'key' => 'tenant_admin'])->firstOrFail();
            Membership::create(['user_id' => $r->user()->id, 'scope' => 'tenant', 'scope_id' => $c->id, 'role_id' => $role->id, 'status' => 'active', 'granted_by' => $r->user()->id]);
            $c->decisions()->create(['decision' => 'approved', 'reason' => 'Réseau plateforme (livreurs indépendants)', 'actor_id' => $r->user()->id]);
            Platform::audit($r->user(), 'marketplace.network_created', 'delivery_company', $c->public_id, after: $c->only(['trade_name', 'city']), companyId: $c->id);

            return $c;
        });

        return response()->json(['data' => ['id' => $c->public_id, 'name' => $c->trade_name]], 201);
    }
}
