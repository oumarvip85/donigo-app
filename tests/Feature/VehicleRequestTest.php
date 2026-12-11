<?php

namespace Tests\Feature;

/** Type de véhicule demandé : seuls les livreurs de ce véhicule sont sollicités ; nom du destinataire facultatif. */
class VehicleRequestTest extends TenantTestCase
{
    use MarketplaceSetup;

    public function test_search_restricted_to_requested_vehicle(): void
    {
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Velo'.random_int(100, 999), 5.3610, -3.9905); // vélo
        [$stok] = $this->sender();
        $this->bt($stok)->getJson('/api/v1/sender/config')->assertJsonPath('data.vehicles.1.value', 'moto');

        $moto = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['vehicle_type' => 'moto', 'recipient_name' => null, 'parcel_size' => null]))->assertCreated();
        $moto->assertJsonPath('data.vehicle_type', 'moto')->assertJsonPath('data.vehicle_label', 'Moto')->assertJsonPath('data.parcel.size', 'small')->assertJsonPath('data.dropoff.recipient', null);
        $this->assertSame([], $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertOk()->json('data'));
        $this->bt($stok)->postJson('/api/v1/sender/requests/'.$moto->json('data.id').'/cancel', ['reason' => 'test'])->assertOk();

        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['vehicle_type' => 'bike', 'recipient_name' => null]))->assertCreated();
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertOk()->json('data.0.id');
        $this->assertNotNull($offer);
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();

        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['vehicle_type' => 'plane']))->assertStatus(422);
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['dropoff_lat' => 48.85, 'dropoff_lng' => 2.35]))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
}
