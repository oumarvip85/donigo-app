<?php

namespace Tests\Feature;

use App\Models\MinPriceRule;
use App\Models\VehicleType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** D51 : véhicules (image) et prix minimum gérés par le super administrateur, appliqués immédiatement aux applications. */
class CatalogTest extends TenantTestCase
{
    use MarketplaceSetup;

    public function test_catalog_is_owner_only(): void
    {
        $admin = $this->platformUser('platform_admin');
        $this->as($admin)->getJson('/api/v1/platform/catalog')->assertStatus(403);
        $this->as($admin)->postJson('/api/v1/platform/catalog/min-prices', ['from_km' => 1, 'to_km' => 2, 'price_xof' => 500, 'vehicles' => ['moto']])->assertStatus(403);
        $this->as($admin)->getJson('/api/v1/platform/me')->assertJsonMissing(['catalog.manage']);
        $this->as($this->owner)->getJson('/api/v1/platform/me')->assertJsonFragment(['catalog.manage']);
        $this->as($this->owner)->getJson('/api/v1/platform/catalog')->assertOk()
            ->assertJsonPath('data.vehicles.2.code', 'moto')->assertJsonCount(4, 'data.rules')->assertJsonPath('data.rules.0.price_xof', 800);
    }

    public function test_vehicle_crud_with_image_and_public_list(): void
    {
        Storage::fake('local');
        $o = $this->as($this->owner);
        $o->post('/api/v1/platform/catalog/vehicles', ['code' => 'tricycle', 'label' => 'Tricycle', 'parcel_size' => 'large', 'required_docs' => ['identity', 'license'], 'shipper_visible' => '1', 'active' => '1'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error.fields.image.0', 'Ajoutez une image du véhicule.');
        $id = $o->post('/api/v1/platform/catalog/vehicles', ['code' => 'tricycle', 'label' => 'Tricycle', 'parcel_size' => 'large', 'required_docs' => ['identity', 'license'], 'shipper_visible' => '1', 'active' => '1',
            'image' => UploadedFile::fake()->image('tri.png', 256, 256)], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $list = $this->getJson('/api/v1/vehicle-types')->assertOk()->json();
        $tri = collect($list['data'])->firstWhere('value', 'tricycle');
        $this->assertSame('Tricycle', $tri['label']);
        $this->assertStringContainsString('/api/v1/vehicle-types/tricycle/image?v=1', $tri['image_url']);
        $this->assertContains('tricycle', $list['shipper']);
        $this->assertNotContains('foot', $list['shipper']);
        $this->get('/api/v1/vehicle-types/tricycle/image')->assertOk()->assertHeader('Content-Type', 'image/png');

        // nouvelle image : nouvelle version d'URL, ancien fichier supprimé
        $o->post("/api/v1/platform/catalog/vehicles/$id", ['label' => 'Tricycle cargo', 'parcel_size' => 'large', 'required_docs' => ['identity'], 'shipper_visible' => '1', 'active' => '1',
            'image' => UploadedFile::fake()->image('tri2.jpg', 300, 300)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.label', 'Tricycle cargo');
        Storage::disk('local')->assertMissing('vehicle-types/tricycle-1.png');
        Storage::disk('local')->assertExists('vehicle-types/tricycle-2.jpg');
        $this->assertStringContainsString('?v=2', collect($this->getJson('/api/v1/vehicle-types')->json('data'))->firstWhere('value', 'tricycle')['image_url']);
        $o->post("/api/v1/platform/catalog/vehicles/$id", ['code' => 'x', 'label' => 'T', 'parcel_size' => 'large', 'required_docs' => ['identity'], 'shipper_visible' => '1', 'active' => '1'], ['Accept' => 'application/json'])->assertStatus(422);

        // désactivé : disparaît des applications
        $o->post("/api/v1/platform/catalog/vehicles/$id", ['label' => 'Tricycle cargo', 'parcel_size' => 'large', 'required_docs' => ['identity'], 'shipper_visible' => '1', 'active' => '0'], ['Accept' => 'application/json'])->assertOk();
        $this->assertNull(collect($this->getJson('/api/v1/vehicle-types')->json('data'))->firstWhere('value', 'tricycle'));

        // jamais utilisé : suppression définitive, retiré des règles
        $rule = $o->postJson('/api/v1/platform/catalog/min-prices', ['from_km' => 1, 'to_km' => 3, 'price_xof' => 900, 'vehicles' => ['tricycle']])->assertCreated()->json('data.id');
        $o->deleteJson("/api/v1/platform/catalog/vehicles/$id")->assertOk()->assertJsonPath('data.result', 'deleted');
        $this->assertNull(VehicleType::find($id));
        $this->assertNull(MinPriceRule::find($rule));
    }

    public function test_min_price_rules_apply_immediately_per_vehicle(): void
    {
        $this->network();
        $this->settings(['min_price_xof' => null]);
        [$stok] = $this->sender();
        $p = self::PICKUP;
        $q = fn (?string $veh) => $this->bt($stok)->getJson('/api/v1/sender/quote?'.http_build_query(['pickup_lat' => $p['lat'], 'pickup_lng' => $p['lng'], 'dropoff_lat' => $p['lat'] - 0.036, 'dropoff_lng' => $p['lng']] + ($veh ? ['vehicle_type' => $veh] : [])))->assertOk()->json('data.min_price_xof');
        $this->assertSame(800, $q('moto'));
        $this->assertSame(800, $q(null));

        // ~4 km : règle propre aux voitures, la moto garde 800
        $first = MinPriceRule::orderBy('from_km')->first();
        $this->as($this->owner)->putJson("/api/v1/platform/catalog/min-prices/{$first->id}", ['from_km' => 1, 'to_km' => 5, 'price_xof' => 800, 'vehicles' => ['foot', 'bike', 'moto', 'van']])->assertOk();
        $car = $this->as($this->owner)->postJson('/api/v1/platform/catalog/min-prices', ['from_km' => 1, 'to_km' => 5, 'price_xof' => 1200, 'vehicles' => ['car']])->assertCreated()->json('data.id');
        $this->assertSame(1200, $q('car'));
        $this->assertSame(800, $q('moto'));
        $this->assertSame(800, $q(null));

        // chevauchement refusé pour un même véhicule ; pas de 100 ; au moins un véhicule
        $this->as($this->owner)->postJson('/api/v1/platform/catalog/min-prices', ['from_km' => 4, 'to_km' => 8, 'price_xof' => 1300, 'vehicles' => ['car', 'moto']])->assertStatus(422)->assertJsonPath('error.fields.from_km.0', fn ($m) => str_contains($m, 'Chevauche'));
        $this->as($this->owner)->postJson('/api/v1/platform/catalog/min-prices', ['from_km' => 30, 'to_km' => null, 'price_xof' => 1250, 'vehicles' => ['car']])->assertStatus(422);
        $this->as($this->owner)->postJson('/api/v1/platform/catalog/min-prices', ['from_km' => 30, 'to_km' => 40, 'price_xof' => 1300, 'vehicles' => []])->assertStatus(422);
        $this->as($this->owner)->postJson('/api/v1/platform/catalog/min-prices', ['from_km' => 9, 'to_km' => 4, 'price_xof' => 1300, 'vehicles' => ['car']])->assertStatus(422);

        // demande voiture créée à 1 200 ; le super admin relève à 1 500 : la baisse sous 1 500 est refusée aussitôt
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['dropoff_lat' => $p['lat'] - 0.036, 'dropoff_lng' => $p['lng'], 'vehicle_type' => 'car', 'proposed_price_xof' => 1100]))->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['dropoff_lat' => $p['lat'] - 0.036, 'dropoff_lng' => $p['lng'], 'vehicle_type' => 'car', 'proposed_price_xof' => 1300]))->assertCreated()->json('data.id');
        $this->as($this->owner)->putJson("/api/v1/platform/catalog/min-prices/$car", ['from_km' => 1, 'to_km' => 5, 'price_xof' => 1500, 'vehicles' => ['car']])->assertOk();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.min_price_xof', 1500);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 1400])->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 1500])->assertOk();

        // suppression : plus de minimum pour la voiture sur cette tranche
        $this->as($this->owner)->deleteJson("/api/v1/platform/catalog/min-prices/$car")->assertOk();
        $this->assertSame(0, $q('car'));

        // configuration expéditeur : véhicules du catalogue avec image
        $veh = $this->bt($stok)->getJson('/api/v1/sender/config')->json('data.vehicles');
        $this->assertSame(['bike', 'moto', 'car', 'van'], array_column($veh, 'value'));
        $this->assertStringContainsString('/api/v1/vehicle-types/moto/image?v=1', $veh[1]['image_url']);
    }

    public function test_used_vehicle_is_deactivated_not_deleted(): void
    {
        $this->network();
        $this->settings();
        [$cp] = $this->independent('Fatou', 5.3602, -3.9903);
        $moto = VehicleType::where('code', $cp->vehicle)->first();
        $this->as($this->owner)->deleteJson("/api/v1/platform/catalog/vehicles/{$moto->id}")->assertOk()->assertJsonPath('data.result', 'deactivated');
        $this->assertFalse($moto->fresh()->active);
        $this->assertNotContains($moto->code, array_column($this->getJson('/api/v1/vehicle-types')->json('data'), 'value'));
    }
}
