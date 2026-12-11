<?php

namespace Tests\Feature;

use App\Domain\Pricing;
use App\Domain\ShipmentFlow;
use App\Models\CourierPosition;
use App\Models\CourierProfile;
use App\Models\CustomerProfile;
use App\Models\DeliveryCompany;
use App\Models\Membership;
use App\Models\Role;
use App\Models\ServiceLevel;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Http\UploadedFile;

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

    /** Livreur invité par l'API D, dossier vérifié par l'API D, puis disponible avec une position réelle (action L). */
    protected function courier(DeliveryCompany $c, User $admin, string $vehicle = 'moto', bool $online = true): CourierProfile
    {
        $email = 'l'.uniqid().'@test.local';
        $link = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/couriers/invitations', ['email' => $email, 'name' => 'Livreur Test'])->assertCreated()->json('data.link');
        $this->postJson('/api/v1/invitations/'.basename($link).'/accept', ['name' => 'Livreur '.uniqid(), 'password' => 'Courier-Passw0rd!', 'password_confirmation' => 'Courier-Passw0rd!'])->assertOk()->assertJsonPath('scope', 'courier');
        $cp = CourierProfile::whereHas('user', fn ($w) => $w->where('email', $email))->firstOrFail();
        $types = $vehicle === 'foot' || $vehicle === 'bike' ? ['identity'] : ['identity', 'license', 'insurance', 'vehicle'];
        foreach ($types as $t) {
            $doc = $this->asTenant($admin, $c)->post("/api/v1/tenant/couriers/{$cp->public_id}/documents", ['type' => $t, 'file' => UploadedFile::fake()->create("$t.pdf", 50, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
            $this->asTenant($admin, $c)->postJson("/api/v1/tenant/couriers/{$cp->public_id}/documents/$doc/review", ['decision' => 'approved'])->assertOk();
        }
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/couriers/{$cp->public_id}/decision", ['decision' => 'approve', 'vehicle' => $vehicle, 'zone' => 'Cocody'])->assertOk()->assertJsonPath('data.status', 'approved');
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
