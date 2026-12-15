<?php

namespace Tests\Feature;

use App\Models\InboxNotification;
use App\Models\Proof;
use App\Models\Shipment;
use Illuminate\Http\UploadedFile;

/** Envoi en gare routière : frais de car remis au livreur à la collecte, dépôt avec reçu, nouveau montant confirmé par l'expéditeur. */
class StationShipmentTest extends TenantTestCase
{
    use MarketplaceSetup;

    private function station(array $over = []): array
    {
        return $over + ['kind' => 'station', 'station_company' => 'Compagnie test', 'station_city' => 'Bouaké', 'station_place_id' => 'place-test', 'station_fare_xof' => 3000,
            'pickup_label' => 'Riviera 2', 'pickup_commune' => 'Cocody', 'pickup_lat' => self::PICKUP['lat'], 'pickup_lng' => self::PICKUP['lng'],
            'pickup_contact' => 'Aya Traoré', 'pickup_phone' => '+225 01 02 03 04 05', 'dropoff_label' => 'Gare routière, Adjamé', 'dropoff_commune' => 'Adjamé', 'dropoff_lat' => 5.36, 'dropoff_lng' => -4.02,
            'recipient_name' => 'Moussa Diallo', 'recipient_phone' => '+2250708090807', 'parcel_description' => 'Carton', 'proposed_price_xof' => 2000, 'payment_mode' => 'cash_delivery',
            'require_delivery_code' => true];
    }

    private function act(string $tok, Shipment $s, array $body, int $status = 200)
    {
        return $this->bt($tok)->post("/api/v1/courier/missions/{$s->public_id}/actions", $body, ['Accept' => 'application/json'])->assertStatus($status);
    }

    public function test_station_flow_fare_adjust_and_receipt(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);

        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->station(['station_company' => '', 'station_fare_xof' => 50]))->assertStatus(422)
            ->assertJsonPath('error.fields.station_company.0', 'Nom de la compagnie de car obligatoire.')->assertJsonPath('error.fields.station_fare_xof.0', 'Montant minimum : 100 F CFA.');
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->station(['recipient_name' => '']))->assertStatus(422)
            ->assertJsonPath('error.fields.recipient_name.0', 'Nom du destinataire obligatoire pour une expédition en gare.');
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->station())->assertCreated()
            ->assertJsonPath('data.payment_mode', 'cash_pickup')->assertJsonPath('data.delivery_code_required', false)
            ->assertJsonPath('data.station.company', 'Compagnie test')->assertJsonPath('data.station.fare_xof', 3000)->json('data.id');
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.station.city', 'Bouaké')->assertJsonPath('data.0.station.fare_xof', 3000)->json('data.0.id');
        // le livreur sait avant d'accepter qu'il s'agit d'une expédition en gare (notification et push)
        $this->assertStringContainsString('Expédition du colis en gare : Cocody → gare Compagnie test (vers Bouaké)', json_encode($this->bt($ctok)->getJson('/api/v1/courier/notifications')->json(), JSON_UNESCAPED_UNICODE));
        $ro = \App\Models\RequestOffer::where('public_id', $offer)->firstOrFail();
        $pa = new \App\Models\PushAttempt;
        $pa->forceFill(['request_offer_id' => $ro->id, 'user_id' => $ro->courier->user_id])->save();
        $msg = \App\Support\OfferPush::offerMessage($pa, new \App\Models\DeviceToken(['token' => 'x', 'ring' => 'native']));
        $this->assertSame('Expédition du colis en gare', $msg['data']['title']);
        $this->assertStringContainsString('gare Compagnie test (vers Bouaké)', $msg['data']['body']);
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();
        $s = Shipment::firstOrFail();
        $this->bt($ctok)->getJson('/api/v1/courier/missions')->assertJsonPath('data.0.station.city', 'Bouaké');
        $this->bt($ctok)->getJson('/api/v1/courier/active-mission')->assertJsonPath('data.station.company', 'Compagnie test');
        $code = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data.shipment.pickup_code');
        $this->bt($ctok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertJsonPath('data.proof_policy', ['station_receipt'])->assertJsonPath('data.station.fare_xof', 3000);

        // collecte : confirmation des frais de car reçus obligatoire ; course encaissée à la collecte
        $this->act($ctok, $s, ['action' => 'start_pickup']);
        $this->act($ctok, $s, ['action' => 'collect', 'code' => $code, 'photo' => UploadedFile::fake()->image('c.jpg')], 422)->assertJsonPath('error.code', 'station_fare_required');
        $this->assertSame(0, Proof::where('shipment_id', $s->id)->count());
        $this->act($ctok, $s, ['action' => 'collect', 'code' => $code, 'photo' => UploadedFile::fake()->image('c.jpg'), 'station_fare_received' => 1])
            ->assertJsonPath('data.status', 'COLLECTED')->assertJsonPath('data.payment_status', 'paid');
        $this->assertNotNull($s->fresh()->snapshot['station']['fare_received_at']);
        $this->act($ctok, $s, ['action' => 'start_dropoff']);

        // la compagnie demande plus : montant différent refusé tant que l'expéditeur n'a pas confirmé
        $dep = ['action' => 'deliver', 'photo' => UploadedFile::fake()->image('recu.jpg'), 'station_ticket' => 'B-1234', 'station_fare_paid_xof' => 3500];
        $this->act($ctok, $s, $dep, 422)->assertJsonPath('error.code', 'fare_mismatch');
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/station-fare", ['amount_xof' => 3500])->assertOk()->assertJsonPath('data.station.pending.amount_xof', 3500);
        $this->assertTrue(InboxNotification::where('title', 'like', 'Frais de car à confirmer%')->exists());
        $this->act($ctok, $s, $dep, 422)->assertJsonPath('error.code', 'fare_pending');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/station-fare/reject")->assertOk()->assertJsonPath('data.station.fare_xof', 3000)->assertJsonPath('data.station.pending', null);
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/station-fare", ['amount_xof' => 3500])->assertOk();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/station-fare/accept")->assertOk()->assertJsonPath('data.station.fare_xof', 3500)
            ->assertJsonPath('data.station.extra_due_xof', 500)->assertJsonPath('data.station.change_due_xof', 0);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/station-fare/accept")->assertStatus(409);

        // dépôt : complément confirmé, numéro de reçu et photo exigés
        $this->act($ctok, $s, $dep, 422)->assertJsonPath('error.code', 'extra_required');
        $this->act($ctok, $s, ['station_extra_received' => 1, 'station_ticket' => ''] + $dep, 422)->assertJsonPath('error.code', 'ticket_required');
        $this->act($ctok, $s, ['station_extra_received' => 1] + $dep)->assertJsonPath('data.status', 'DELIVERED')->assertJsonPath('data.station.ticket', 'B-1234');

        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.station.paid_xof', 3500)->json('data');
        $receipt = collect($d['after_sale']['proofs'])->firstWhere('type', 'station_receipt');
        $this->assertNotNull($receipt);
        $this->bt($stok)->get("/api/v1/sender/requests/$id/proofs/{$receipt['id']}")->assertOk();
        $this->assertTrue(InboxNotification::where('title', 'like', '%déposé en gare (Compagnie test)%')->where('body', 'like', '%reçu n° B-1234%')->exists());
        $this->assertContains('fare_adjusted', array_column($d['shipment']['events'], 'type'));
        // récupération signalée par l'expéditeur (sans SMS) ; une seule fois
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/station-picked-up")->assertOk()->assertJsonPath('data.station.picked_up_at', fn ($v) => $v !== null);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/station-picked-up")->assertStatus(409)->assertJsonPath('error.code', 'already_picked_up');
        // gares favorites : la gare utilisée est proposée, sans doublon
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->station())->assertCreated();
        $this->bt($stok)->getJson('/api/v1/sender/stations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.company', 'Compagnie test')->assertJsonPath('data.0.city', 'Bouaké')->assertJsonPath('data.0.label', 'Gare routière, Adjamé');
        // console super admin : liste filtrée et fiche avec reçu
        $this->bt(null);
        $this->as($this->owner)->getJson('/api/v1/platform/shipments?kind=station')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.station_label', 'Compagnie test → Bouaké');
        $this->as($this->owner)->getJson("/api/v1/platform/shipments/{$s->public_id}")->assertOk()->assertJsonPath('data.station.ticket', 'B-1234')->assertJsonPath('data.station.paid_xof', 3500);
        // aucune commission DoniGo sur les frais de car : seule la course compte
        $this->assertSame(2000, $s->fresh()->price_xof);
    }

    public function test_lower_fare_gives_change_back(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->station())->assertCreated()->json('data.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id'), ['action' => 'accept'])->assertOk();
        $s = Shipment::firstOrFail();
        // pas de récupération signalée avant le dépôt
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/station-picked-up")->assertStatus(409)->assertJsonPath('error.code', 'not_deposited');
        // pas de changement de montant avant la collecte
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/station-fare", ['amount_xof' => 2500])->assertStatus(409);
        $code = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data.shipment.pickup_code');
        $this->act($ctok, $s, ['action' => 'start_pickup']);
        $this->act($ctok, $s, ['action' => 'collect', 'code' => $code, 'photo' => UploadedFile::fake()->image('c.jpg'), 'station_fare_received' => 1]);
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/station-fare", ['amount_xof' => 2500])->assertOk();
        $this->act($ctok, $s, ['action' => 'start_dropoff']);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/station-fare/accept")->assertOk()->assertJsonPath('data.station.change_due_xof', 500)->assertJsonPath('data.station.extra_due_xof', 0);
        $this->act($ctok, $s, ['action' => 'deliver', 'photo' => UploadedFile::fake()->image('r.jpg'), 'station_ticket' => 'X9', 'station_fare_paid_xof' => 2500])->assertJsonPath('data.status', 'DELIVERED');
    }
}
