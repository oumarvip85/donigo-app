<?php

namespace App\Http\Controllers\Api\Platform;

use App\Domain\Marketplace;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\DeliveryRequest;
use App\Models\Membership;
use App\Models\Role;
use App\Support\DomainError;
use App\Support\Platform;
use App\Support\Rbac;
use App\Support\Settings;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** S — supervision de la place de marché (D26/D27) : réglages, réseau plateforme, demandes. */
class MarketplaceController extends Controller
{
    public function show(Request $r)
    {
        Marketplace::tick();
        $net = Marketplace::network();
        $counts = DeliveryRequest::where('created_at', '>=', now()->startOfDay())->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['data' => [
            'settings' => Settings::get('marketplace'), 'version' => Settings::version('marketplace'),
            'network' => $net ? ['id' => $net->public_id, 'name' => $net->trade_name, 'status' => $net->status,
                'couriers' => CourierProfile::where('company_id', $net->id)->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')] : null,
            'online' => CourierProfile::where('marketplace', true)->where('marketplace_opt_in', true)->where('available', true)->count(),
            'today' => $counts, 'can_manage_network' => $net ? Membership::where(['user_id' => $r->user()->id, 'scope' => 'tenant', 'scope_id' => $net->id, 'status' => 'active'])->exists() : false,
            'requests' => DeliveryRequest::latest('id')->limit(50)->with('shipment:id,public_id,status')->get()->map(fn ($q) => [
                'id' => $q->public_id, 'reference' => $q->reference, 'status' => $q->status, 'mode' => $q->mode, 'route' => $q->pickup_commune.' → '.$q->dropoff_commune,
                'proposed_price_xof' => $q->proposed_price_xof, 'agreed_price_xof' => $q->agreed_price_xof, 'payment_mode' => $q->payment_mode, 'owner_type' => $q->owner_type,
                'offers' => $q->offers()->count(), 'shipment_status' => $q->shipment?->status, 'created_at' => $q->created_at,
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
