<?php

namespace Tests\Feature;

use App\Domain\Couriers;
use App\Domain\Marketplace;
use App\Domain\Pricing;
use App\Domain\ShipmentFlow;
use App\Models\CourierDocument;
use App\Models\CourierPosition;
use App\Models\CourierProfile;
use App\Models\CustomerProfile;
use App\Models\DeliveryCompany;
use App\Models\Membership;
use App\Models\Role;
use App\Models\ServiceLevel;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Acteurs de test de la phase D : l'entreprise est créée et approuvée via l'API S réelle ; la configuration D via l'API D ;
 * les expéditeurs (B/C) et livreurs (L) passent par les services de domaine que leurs API exposeront.
 */
abstract class TenantTestCase extends PlatformTestCase
{
    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->platformUser('owner');
    }

    protected function company(): DeliveryCompany
    {
        return $this->approvedPartner($this->owner);
    }

    protected function member(DeliveryCompany $c, string $role = 'tenant_admin', array $attrs = []): User
    {
        $u = User::create($attrs + ['name' => ucfirst($role).' '.uniqid(), 'email' => $role.uniqid().'@test.local', 'password' => 'Tenant-Passw0rd!', 'status' => 'active']);
        Membership::create(['user_id' => $u->id, 'scope' => 'tenant', 'scope_id' => $c->id, 'role_id' => Role::where(['scope' => 'tenant', 'scope_id' => $c->id, 'key' => $role])->value('id'), 'status' => 'active']);

        return $u->refresh();
    }

    protected function asTenant(User $u, DeliveryCompany $c): static
    {
        return $this->actingAs($u, 'web')->withSession(['tenant_id' => $c->id, 'tenant_sv' => $u->session_version, 'tenant_seen' => time()]);
    }

    /** Zones Cocody et Marcory, service standard (+ express), tarif publié via l'API D. */
    protected function pricing(DeliveryCompany $c, User $admin, int $base = 1500): array
    {
        $areas = [];
        foreach (['Cocody', 'Marcory'] as $commune) {
            $areas[$commune] = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/areas', ['name' => $commune, 'city' => 'Abidjan', 'commune' => $commune])->assertCreated()->json('data.id');
        }
        $std = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/services', ['code' => 'standard', 'name' => 'Standard', 'delay_minutes' => 120])->assertCreated()->json('data.id');
        $exp = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/services', ['code' => 'express', 'name' => 'Express', 'delay_minutes' => 45])->assertCreated()->json('data.id');
        foreach ([$std, $exp] as $svc) {
            $this->asTenant($admin, $c)->postJson('/api/v1/tenant/tariffs', ['area' => $areas['Cocody'], 'service' => $svc, 'base_xof' => $base, 'per_km_xof' => 100, 'included_km' => 3, 'weight_threshold_g' => 5000,
                'per_kg_xof' => 200, 'urgency_xof' => 500, 'minimum_xof' => 1000, 'effective_at' => now()->subMinute()->toIso8601String(), 'confirm' => true])->assertCreated();
        }

        return ['areas' => $areas, 'standard' => $std, 'express' => $exp];
    }

    protected function customer(): CustomerProfile
    {
        $u = User::create(['name' => 'Client '.uniqid(), 'email' => 'c'.uniqid().'@test.local', 'password' => 'Secret-Passw0rd!', 'status' => 'active', 'phone' => '+2250102030405']);

        return CustomerProfile::create(['user_id' => $u->id, 'status' => 'active']);
    }

    /** Envoi confirmé par un expéditeur de test (service de domaine utilisé par B/C). */
    protected function shipment(DeliveryCompany $c, string $service = 'standard', array $over = [], string $ownerType = 'customer', ?int $ownerId = null, string $payment = 'paid'): Shipment
    {
        $level = ServiceLevel::where(['company_id' => $c->id, 'code' => $service])->firstOrFail();
        $q = Pricing::quote($c->id, $level, ($over['quote'] ?? []) + ['origin_commune' => 'Cocody', 'destination_commune' => 'Marcory', 'weight_g' => 2000, 'origin_lat' => null]);
        $ownerId ??= $this->customer()->id;

        return ShipmentFlow::createFromQuote($q, $ownerType, $ownerId, ($over['details'] ?? []) + ['origin_label' => 'Cocody Riviera 2', 'destination_label' => 'Marcory Zone 4', 'recipient_name' => 'Destinataire Test', 'recipient_phone' => '+2250707070707', 'sender_name' => 'Expéditeur Test'], $payment);
    }

    /** Réseau plateforme (livreurs sans entreprise), créé par l'API S. */
    protected function networkCompany(): DeliveryCompany
    {
        if (! Marketplace::network()) {
            $this->as($this->owner)->postJson('/api/v1/platform/marketplace/network', ['trade_name' => 'Réseau Donigo', 'legal_name' => 'Donigo SAS', 'city' => 'Abidjan', 'contact_email' => 'ops@test.local', 'contact_phone' => '+2250700000000'])->assertCreated();
        }

        return Marketplace::network();
    }

    /** D43 : livreur inscrit (réseau plateforme), pièces validées et dossier approuvé par la plateforme (API S). */
    protected function approvedCourier(string $vehicle = 'moto'): CourierProfile
    {
        $net = $this->networkCompany();
        $u = User::create(['name' => 'Livreur '.uniqid(), 'email' => 'l'.uniqid().'@test.local', 'phone' => '+22507'.random_int(10000000, 99999999), 'password' => 'Courier-Passw0rd!', 'status' => 'active', 'email_verified_at' => now()]);
        $cp = CourierProfile::create(['user_id' => $u->id, 'company_id' => $net->id, 'independent' => true, 'status' => 'pending', 'documents_status' => 'submitted', 'vehicle' => $vehicle, 'zone' => 'Cocody', 'plate_number' => Couriers::motorized($vehicle) ? '1234 AB 01' : null]);
        foreach (Couriers::requiredDocs($vehicle) as $t) {
            $path = 'private/couriers/'.$cp->public_id.'/'.$t.'.pdf';
            Storage::disk('local')->put($path, '%PDF-1.4 test');
            CourierDocument::create(['courier_id' => $cp->id, 'type' => $t, 'original_name' => $t.'.pdf', 'path' => $path, 'mime' => 'application/pdf', 'size' => 13, 'sha256' => hash('sha256', $t), 'status' => 'pending', 'source' => 'courier', 'uploaded_by' => $u->id]);
        }
        foreach (CourierDocument::where('courier_id', $cp->id)->get() as $doc) {
            $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/documents/{$doc->public_id}/review", ['decision' => 'approved'])->assertOk();
        }
        $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');

        return $cp->fresh();
    }

    /** Jeton porteur de l'application Livreur, sans session web résiduelle. */
    protected function courierCall(CourierProfile $cp, string $method, string $uri, array $data = [])
    {
        $this->flushSession();
        app('auth')->forgetGuards();
        $tok = User::find($cp->user_id)->createToken('l:test', ['courier'], now()->addHour())->plainTextToken;
        $keep = property_exists($this, 'bearer') ? $this->bearer : null;
        if (property_exists($this, 'bearer')) {
            $this->bearer = $tok;
        }
        $res = $this->withToken($tok)->json($method, $uri, $data);
        $this->withoutToken();
        if (property_exists($this, 'bearer')) {
            $this->bearer = $keep;
        }
        app('auth')->forgetGuards();

        return $res;
    }

    /** Livreur approuvé par la plateforme, invité par l'entreprise (API D), invitation acceptée dans l'application (API L). */
    protected function courier(DeliveryCompany $c, User $admin, string $vehicle = 'moto', bool $online = true): CourierProfile
    {
        $cp = $this->approvedCourier($vehicle);
        $inv = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/couriers/invitations', ['contact' => User::find($cp->user_id)->email])->assertCreated()->json('data.id');
        $this->courierCall($cp, 'POST', '/api/v1/courier/invitations/'.$inv, ['accept' => true])->assertOk()->assertJsonPath('me.independent', false);
        if ($online) {
            $this->online($cp);
        }

        return $cp->fresh();
    }

    protected function online(CourierProfile $cp, float $lat = 5.36, float $lng = -3.99): void
    {
        $cp->update(['available' => true]);
        CourierPosition::create(['courier_id' => $cp->id, 'lat' => $lat, 'lng' => $lng, 'accuracy_m' => 10, 'recorded_at' => now()]);
    }
}
