<?php

namespace Tests\Feature;

use App\Domain\Marketplace;
use App\Models\DeliveryRequest;
use App\Models\InboxNotification;
use App\Models\RequestOffer;
use App\Models\Shipment;
use Illuminate\Http\UploadedFile;

/** D25–D30 : place de marché (expéditeur particulier, livreurs indépendants et salariés autorisés). */
class MarketplaceTest extends TenantTestCase
{
    use MarketplaceSetup;

    public function test_on_demand_negotiation_single_winner_tracking_and_settlement(): void
    {
        [$stok, $su] = $this->sender();
        // fermé tant que l'administration n'a pas ouvert la place de marché
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertStatus(409)->assertJsonPath('error.code', 'marketplace_closed');
        $this->bt(null)->postJson('/api/v1/courier/register', ['first_name' => 'X', 'last_name' => 'Y', 'email' => 'x@test.local', 'phone' => '+2250700000001', 'password' => 'Livreur-Passw0rd1',
            'password_confirmation' => 'Livreur-Passw0rd1', 'accept_terms' => true])->assertStatus(409)->assertJsonPath('error.code', 'network_closed');
        $this->network();
        $this->settings();
        [$near, $ntok] = $this->independent('Ibrahim', 5.3610, -3.9905); // ~120 m
        [$far, $ftok] = $this->independent('Kouadio', 5.3900, -3.9900);  // ~3,3 km

        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['proposed_price_xof' => 300]))->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['payment_mode' => 'prepaid']))->assertStatus(422)->assertJsonPath('error.code', 'payment_unavailable');
        // un seul mode de paiement : les deux espèces à la fois sont refusées
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['payment_mode' => ['cash_pickup', 'cash_delivery']]))->assertStatus(422);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->assertJsonPath('data.status', 'searching')->assertJsonPath('data.search.couriers_contacted', 2)->json('data.id');

        // D49 : diffusion immédiate à tous les livreurs disponibles du rayon, du plus proche au plus éloigné ; aucune adresse ni contact avant attribution
        $this->assertSame([$near->id, $far->id], RequestOffer::orderBy('id')->pluck('courier_id')->all());
        $offer = $this->bt($ntok)->getJson('/api/v1/courier/offers')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['Cocody', 'Marcory', 2000, 1800], [$offer['pickup_commune'], $offer['dropoff_commune'], $offer['price_xof'], $offer['net_xof']]);
        $this->assertArrayNotHasKey('pickup_label', $offer);
        $this->assertStringNotContainsString('0102030405', json_encode($offer));
        $this->assertLessThan(300, $offer['distance_to_pickup_m']);
        $foffer = $this->bt($ftok)->getJson('/api/v1/courier/offers')->assertJsonCount(1, 'data')->json('data.0.id');

        // contre-offre du plus proche : affichée 20 s chez l'expéditeur, prix verrouillé pendant l'affichage
        $this->bt($ntok)->postJson('/api/v1/courier/offers/'.$offer['id'], ['action' => 'counter', 'price_xof' => 1500])->assertStatus(422)->assertJsonPath('error.code', 'counter_too_low');
        $this->bt($ntok)->postJson('/api/v1/courier/offers/'.$offer['id'], ['action' => 'counter', 'price_xof' => 2500])->assertOk();
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.counters.0.price_xof', 2500)->assertJsonPath('data.counters.0.courier.name', 'Ibrahim')
            ->assertJsonPath('data.counters.0.ttl_seconds', 20)->assertJsonPath('data.price_locked', true)->assertJsonPath('data.price_step_xof', 100)->json('data');
        $counter = $d['counters'][0]['id'];
        $this->assertTrue($d['counters'][0]['seconds_left'] > 0 && $d['counters'][0]['seconds_left'] <= 20);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 2100])->assertStatus(409)->assertJsonPath('error.code', 'counters_pending');
        $this->travel(21)->seconds();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonCount(0, 'data.counters')->assertJsonPath('data.price_locked', false);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/counters/$counter/accept")->assertStatus(409)->assertJsonPath('error.code', 'offer_expired');
        // prix modifiable de nouveau : baisse de 100 acceptée, pas sous le minimum ni identique
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 400])->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 1900])->assertOk()->assertJsonPath('data.proposed_price_xof', 1900);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 1900])->assertStatus(422)->assertJsonPath('error.code', 'price_unchanged');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 2000])->assertOk();
        // le livreur dont la contre-offre a expiré est sollicité de nouveau au nouveau prix ; nouvelle contre-offre refusée par l'expéditeur
        $offer = $this->bt($ntok)->getJson('/api/v1/courier/offers')->assertJsonCount(1, 'data')->json('data.0');
        $this->bt($ntok)->postJson('/api/v1/courier/offers/'.$offer['id'], ['action' => 'counter', 'price_xof' => 2600])->assertOk();
        $c2 = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data.counters.0.id');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/counters/$c2/reject")->assertOk()->assertJsonCount(0, 'data.counters')->assertJsonPath('data.price_locked', false);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/counters/$c2/accept")->assertStatus(409);
        $this->bt($ntok)->getJson('/api/v1/courier/offers')->assertJsonCount(0, 'data');
        // nouvelle contre-offre du plus proche, puis acceptation directe par l'autre livreur : un seul gagnant
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 2100])->assertOk();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 2000])->assertOk();
        $offer = $this->bt($ntok)->getJson('/api/v1/courier/offers')->json('data.0');
        $this->bt($ntok)->postJson('/api/v1/courier/offers/'.$offer['id'], ['action' => 'counter', 'price_xof' => 2500])->assertOk();
        $counter = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data.counters.0.id');
        $foffer = $this->bt($ftok)->getJson('/api/v1/courier/offers')->assertJsonCount(1, 'data')->json('data.0.id');
        $this->bt($ftok)->postJson('/api/v1/courier/offers/'.$foffer, ['action' => 'accept'])->assertOk()->assertJsonPath('status', 'matched');
        // un seul gagnant : la contre-offre ne peut plus être acceptée, ni l'offre reprise
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/counters/$counter/accept")->assertStatus(409);
        $this->bt($ntok)->postJson('/api/v1/courier/offers/'.$offer['id'], ['action' => 'accept'])->assertStatus(409);
        $this->assertSame(1, Shipment::count());

        // suivi : livreur, téléphone, position ; code de collecte
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.status', 'matched')->assertJsonPath('data.agreed_price_xof', 2000)
            ->assertJsonPath('data.courier.name', 'Kouadio Koné')->json('data');
        $this->assertNotNull($d['courier']['phone']);
        $this->assertNotNull($d['courier']['position']);
        $code = $d['shipment']['pickup_code'];
        $s = Shipment::firstOrFail();
        $this->assertSame([$this->net->id, $far->id, 'ASSIGNED'], [$s->company_id, $s->courier_id, $s->status]);

        // mission : contacts visibles du livreur attribué, autres livreurs exclus
        $this->bt($ntok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertNotFound();
        $m = $this->bt($ftok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertOk()->assertJsonPath('data.pickup.phone', '+2250102030405')->json('data');
        $this->assertStringContainsString('google.com/maps/dir', $m['pickup']['navigation_url']);
        // le code de collecte (6 chiffres) n'est connu que de l'expéditeur
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertStringNotContainsString($code, json_encode($m));
        $this->assertNotSame($s->reference, $code);
        $this->bt($ftok)->postJson('/api/v1/courier/availability', ['available' => false])->assertOk()->assertJsonPath('me.available', false);
        foreach (['start_pickup' => [], 'collect' => ['code' => $s->reference]] as $a => $extra) {
            $resp = $this->bt($ftok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => $a] + $extra);
            $a === 'collect' ? $resp->assertStatus(422) : $resp->assertOk();
        }
        $this->bt($ftok)->postJson('/api/v1/courier/position', ['lat' => 5.355, 'lng' => -3.989])->assertOk();
        $this->bt($ftok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'collect', 'code' => $code, 'photo' => UploadedFile::fake()->image('colis.jpg')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'COLLECTED');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/cancel", ['reason' => 'Changement'])->assertStatus(409)->assertJsonPath('error.code', 'too_late');
        $this->bt($ftok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'start_dropoff'])->assertOk();
        $this->bt($ftok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'deliver'])->assertStatus(422)->assertJsonPath('error.code', 'proof_required');
        $this->bt($ftok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'deliver', 'photo' => UploadedFile::fake()->image('remise.jpg')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'DELIVERED')
            ->assertJsonPath('data.payment_status', 'paid');
        $e = $this->bt($ftok)->getJson('/api/v1/courier/earnings')->assertOk()->json('data');
        $this->assertSame([1, 2000, 200, 1800, 200], [$e['today']['missions'], $e['today']['gross_xof'], $e['today']['commission_xof'], $e['today']['net_xof'], $e['commission_due_xof']]);
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.shipment.status', 'DELIVERED')->assertJsonPath('data.courier.phone', null);
        $this->assertTrue(InboxNotification::where(['user_id' => $su->id, 'title' => 'Colis '.$s->reference.' livré', 'link' => 's:/demandes/'.$id])->exists());
        // isolation : un autre expéditeur ne voit pas la demande
        [$other] = $this->sender();
        $this->bt($other)->getJson("/api/v1/sender/requests/$id")->assertNotFound();
        $this->bt($other)->getJson('/api/v1/sender/requests')->assertJsonCount(0, 'data');
    }

    public function test_counter_accepted_raise_expiry_and_salaried_authorization(): void
    {
        $this->network();
        $this->settings();
        [$stok] = $this->sender();
        [$ind, $itok] = $this->independent('Awa', 5.3605, -3.9902);
        // salarié d'une entreprise partenaire : pas d'offre sans autorisation de son entreprise
        $co = $this->company();
        $admin = $this->member($co);
        $emp = $this->courier($co, $admin, 'moto');
        $this->online($emp, 5.3601, -3.9901);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->json('data.id');
        $this->assertSame([$ind->id], RequestOffer::pluck('courier_id')->all());

        $this->asTenant($admin, $co)->postJson("/api/v1/tenant/couriers/{$emp->public_id}/marketplace", ['allowed' => true])->assertOk()->assertJsonPath('data.marketplace', true);
        $this->assertContains($emp->id, collect(Marketplace::eligible(DeliveryRequest::where('public_id', $id)->first(), Marketplace::cfg()))->pluck('courier.id')->all()); // accord du livreur donné d'office à l'approbation
        $this->courierCall($emp, 'POST', '/api/v1/courier/requests-preference', ['enabled' => true])->assertOk()->assertJsonPath('me.receives_requests', true);
        $this->online($emp->fresh(), 5.3601, -3.9901);
        $this->travel(31)->seconds();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertOk();
        $this->assertEqualsCanonicalizing([$ind->id, $emp->id], RequestOffer::pluck('courier_id')->all());

        // contre-offre acceptée par l'expéditeur : mission dans l'entreprise du livreur salarié
        $eu = $emp->user;
        $etok = $eu->createToken('t', ['courier'], now()->addHour())->plainTextToken;
        $o = $this->bt($etok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($etok)->postJson("/api/v1/courier/offers/$o", ['action' => 'counter', 'price_xof' => 3000])->assertOk();
        $this->bt($itok)->postJson('/api/v1/courier/offers/'.$this->bt($itok)->getJson('/api/v1/courier/offers')->json('data.0.id'), ['action' => 'decline'])->assertOk();
        $c = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data.counters.0.id');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/counters/$c/accept")->assertOk()->assertJsonPath('data.status', 'matched')->assertJsonPath('data.agreed_price_xof', 3000);
        $s = Shipment::firstOrFail();
        $this->assertSame([$co->id, $emp->id, 3000], [$s->company_id, $s->courier_id, $s->price_xof]);
        $this->asTenant($admin, $co)->getJson("/api/v1/tenant/missions/{$s->public_id}")->assertOk();
        $this->asTenant($this->owner, $this->net)->getJson("/api/v1/tenant/missions/{$s->public_id}")->assertNotFound();

        // demande sans preneur : expiration, puis relance avec un prix supérieur
        $id2 = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['pickup_lat' => 6.80, 'pickup_lng' => -5.27, 'pickup_commune' => 'Yamoussoukro']))->assertCreated()
            ->assertJsonPath('data.search.couriers_contacted', 0)->json('data.id');
        $this->travel(21)->minutes();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id2")->assertJsonPath('data.status', 'expired');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id2/raise", ['price_xof' => 2500])->assertOk()->assertJsonPath('data.status', 'searching')->assertJsonPath('data.proposed_price_xof', 2500);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id2/cancel", [])->assertOk()->assertJsonPath('data.status', 'cancelled'); // motif facultatif
        $this->assertSame('Annulée par l\'expéditeur (sans motif)', DeliveryRequest::where('public_id', $id2)->value('cancel_reason'));
    }

    /** D50 : prix minimum par palier de distance (1–5 km : 800, 6–10 : 1000, 11–20 : 1500, 21 et plus : 2000), contrôlé à l'envoi et au changement de prix. */
    public function test_distance_minimum_price_tiers(): void
    {
        $this->network();
        $this->settings(['min_price_xof' => null]);
        [$stok] = $this->sender();
        $p = self::PICKUP;
        // sans service cartographique configuré : distance à vol d'oiseau
        $q = fn (float $lat, float $lng) => $this->bt($stok)->getJson('/api/v1/sender/quote?'.http_build_query(['pickup_lat' => $p['lat'], 'pickup_lng' => $p['lng'], 'dropoff_lat' => $lat, 'dropoff_lng' => $lng]))->assertOk()->json('data');
        foreach ([[0.003, 800], [0.036, 800], [0.063, 1000], [0.13, 1500], [0.25, 2000]] as [$dLat, $min]) {
            $d = $q($p['lat'] - $dLat, $p['lng']);
            $this->assertSame($min, $d['min_price_xof'], round($d['distance_m'] / 1000, 1).' km');
            $this->assertSame('crow', $d['distance_source']);
        }
        $this->bt($stok)->getJson('/api/v1/sender/quote?pickup_lat=48.8&pickup_lng=2.3&dropoff_lat=5.3&dropoff_lng=-4')->assertStatus(422);

        // ~14 km : minimum 1 500 F CFA à l'envoi, mémorisé sur la demande, appliqué aux baisses
        $far = ['dropoff_lat' => $p['lat'] - 0.13, 'dropoff_lng' => $p['lng']];
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload($far + ['proposed_price_xof' => 1400]))->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload($far + ['proposed_price_xof' => 1500]))->assertCreated()
            ->assertJsonPath('data.min_price_xof', 1500)->assertJsonPath('data.trip_distance_source', 'crow')->json('data.id');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 1700])->assertOk();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 1400])->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/raise", ['price_xof' => 1500])->assertOk()->assertJsonPath('data.proposed_price_xof', 1500);
    }

    public function test_scheduled_booking_and_reminders(): void
    {
        $this->network();
        $this->settings();
        [$stok, $su] = $this->sender();
        [$cp, $tok] = $this->independent('Fatou', 5.3602, -3.9903);
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => false])->assertOk();
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['scheduled_at' => now()->addMinutes(30)->toIso8601String()]))->assertStatus(422)->assertJsonPath('error.code', 'too_soon');
        $at = now()->addHours(3)->startOfMinute();
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['scheduled_at' => $at->toIso8601String()]))->assertCreated()->assertJsonPath('data.mode', 'scheduled')->json('data.id');
        // réservation proposée même hors ligne (accepte les réservations)
        $o = $this->bt($tok)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.mode', 'scheduled')->json('data.0.id');
        $this->bt($tok)->postJson("/api/v1/courier/offers/$o", ['action' => 'accept'])->assertOk();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.status', 'matched');
        $this->travelTo($at->copy()->subMinutes(59));
        Marketplace::tick(true);
        Marketplace::tick(true);
        $this->assertSame(1, InboxNotification::where('user_id', $su->id)->where('title', 'like', 'Rappel%')->count());
        $this->assertSame(1, InboxNotification::where('user_id', $cp->user_id)->where('title', 'like', 'Rappel%')->count());
        $this->travelTo($at->copy()->subMinutes(14));
        Marketplace::tick(true);
        $this->assertSame(2, InboxNotification::where('user_id', $su->id)->where('title', 'like', 'Rappel%')->count());
        $this->assertSame([60, 15], DeliveryRequest::firstOrFail()->reminders_sent);
    }

    /** Course programmée attribuée mais pas commencée : le livreur reçoit encore des demandes ; plus aucune dès son départ vers la collecte. */
    public function test_scheduled_mission_keeps_courier_free_until_started(): void
    {
        $this->network();
        $this->settings();
        [$stok] = $this->sender();
        [, $tok] = $this->independent('Fatou', 5.3602, -3.9903);
        $at = now()->addHours(3)->startOfMinute();
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['scheduled_at' => $at->toIso8601String()]))->assertCreated();
        $o = $this->bt($tok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $m = $this->bt($tok)->postJson("/api/v1/courier/offers/$o", ['action' => 'accept'])->assertOk()->json('mission');
        // demande immédiate : proposée au livreur malgré la réservation à venir
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();
        $o2 = $this->bt($tok)->getJson('/api/v1/courier/offers')->assertJsonCount(1, 'data')->assertJsonPath('data.0.mode', 'now')->json('data.0.id');
        $this->bt($tok)->postJson("/api/v1/courier/offers/$o2", ['action' => 'decline'])->assertOk();
        // départ vers la collecte de la course programmée : plus de nouvelle demande
        $this->bt($tok)->postJson("/api/v1/courier/missions/$m/actions", ['action' => 'start_pickup'])->assertOk();
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();
        $this->bt($tok)->getJson('/api/v1/courier/offers')->assertJsonCount(0, 'data');
    }
}
