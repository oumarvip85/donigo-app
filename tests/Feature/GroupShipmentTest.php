<?php

namespace Tests\Feature;

use App\Domain\Marketplace;
use App\Models\DeliveryRequest;
use App\Models\Proof;
use App\Models\RequestGroup;
use App\Models\Shipment;
use Illuminate\Http\UploadedFile;

/** Envoi groupé : une collecte, plusieurs colis indépendants, un seul livreur qui fixe l'ordre des arrêts ; retours payants ou gratuits. */
class GroupShipmentTest extends TenantTestCase
{
    use MarketplaceSetup;

    private function group(array $over = [], ?array $parcels = null): array
    {
        $p = fn ($commune, $lat, $price, $pay, $code = false) => ['dropoff_label' => 'Rue '.$commune, 'dropoff_commune' => $commune, 'dropoff_lat' => $lat, 'dropoff_lng' => -3.98,
            'recipient_name' => 'Client '.$commune, 'recipient_phone' => '+225 07 08 09 08 07', 'parcel_description' => 'Colis '.$commune, 'proposed_price_xof' => $price, 'payment_mode' => $pay, 'require_delivery_code' => $code];

        return $over + ['pickup_label' => 'Riviera 2', 'pickup_commune' => 'Cocody', 'pickup_lat' => self::PICKUP['lat'], 'pickup_lng' => self::PICKUP['lng'],
            'pickup_contact' => 'Aya Traoré', 'pickup_phone' => '+225 01 02 03 04 05',
            'parcels' => $parcels ?? [$p('Marcory', 5.30, 2000, 'cash_pickup', true), $p('Treichville', 5.31, 1500, 'cash_delivery'), $p('Plateau', 5.32, 1500, 'cash_delivery')]];
    }

    private function act(string $tok, string $id, array $body, int $status = 200)
    {
        return $this->bt($tok)->post("/api/v1/courier/missions/$id/actions", $body, ['Accept' => 'application/json'])->assertStatus($status);
    }

    public function test_group_flow_one_courier_order_collect_deliver_and_returns(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [$cp, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);

        // validations : 2 colis minimum, prix minimum par colis signalé avec son numéro
        $this->bt($stok)->getJson('/api/v1/sender/config')->assertJsonPath('data.group.max_parcels', 10);
        $one = $this->group();
        $one['parcels'] = [$one['parcels'][0]];
        $this->bt($stok)->postJson('/api/v1/sender/groups', $one)->assertStatus(422)->assertJsonPath('error.fields.parcels.0', 'Ajoutez au moins 2 colis.');
        $low = $this->group();
        $low['parcels'][1]['proposed_price_xof'] = 100;
        $this->bt($stok)->postJson('/api/v1/sender/groups', $low)->assertStatus(422)->assertJsonPath('error.message', fn ($m) => str_starts_with($m, 'Colis 2 : Prix minimum'));
        $this->assertSame(0, RequestGroup::count());
        $this->assertSame(0, DeliveryRequest::count());

        $g = $this->bt($stok)->postJson('/api/v1/sender/groups', $this->group())->assertCreated()
            ->assertJsonPath('data.status', 'searching')->assertJsonPath('data.total_xof', 5000)->assertJsonPath('data.cash_pickup_xof', 2000)->assertJsonPath('data.cash_delivery_xof', 3000)
            ->assertJsonCount(3, 'data.parcels')->json('data');
        $this->assertNotNull($g['parcels'][0]['delivery_code']);
        // une seule offre pour tout le groupe, prix total, communes des arrêts
        $offers = $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertJsonCount(1, 'data')->assertJsonPath('data.0.price_xof', 5000)
            ->assertJsonPath('data.0.group.count', 3)->assertJsonPath('data.0.group.cash_pickup_xof', 2000)->assertJsonPath('data.0.group.stops.1.commune', 'Treichville')->json('data');
        // un colis d'un groupe ne se modifie ni ne s'annule seul pendant la recherche
        $this->bt($stok)->postJson("/api/v1/sender/requests/{$g['parcels'][1]['id']}/raise", ['price_xof' => 3000])->assertStatus(422)->assertJsonPath('error.code', 'group_request');
        $this->bt($stok)->postJson("/api/v1/sender/requests/{$g['parcels'][1]['id']}/cancel")->assertStatus(422)->assertJsonPath('error.code', 'group_request');

        // acceptation : 3 missions pour le même livreur (compte pour une seule mission), code de collecte commun
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offers[0]['id'], ['action' => 'accept'])->assertOk();
        $this->assertSame(3, Shipment::where('courier_id', $cp->id)->count());
        $this->assertSame(1, Shipment::distinct()->count('pickup_code'));
        $this->assertSame([$cp->id => 1], Marketplace::activeJobs($cp->id));
        $d = $this->bt($stok)->getJson("/api/v1/sender/groups/{$g['id']}")->assertJsonPath('data.status', 'matched')->assertJsonPath('data.parcels.2.stop', 3)->json('data');
        $code = $d['pickup_code'];
        $this->assertNotNull($code);
        $this->assertSame(['id' => $g['id'], 'reference' => $g['reference'], 'position' => 2, 'count' => 3], $this->bt($stok)->getJson("/api/v1/sender/requests/{$g['parcels'][1]['id']}")->json('data.group'));

        // le livreur fixe l'ordre des arrêts selon son itinéraire
        $cg = $this->bt($ctok)->getJson("/api/v1/courier/groups/{$g['id']}")->assertOk()->assertJsonPath('data.to_collect_xof', 2000)->assertJsonPath('data.collect_actions', ['start_pickup'])->json('data');
        $ids = array_column($cg['stops'], 'id');
        $this->bt($ctok)->postJson("/api/v1/courier/groups/{$g['id']}/order", ['order' => [$ids[0]]])->assertStatus(422)->assertJsonPath('error.code', 'bad_order');
        $cg = $this->bt($ctok)->postJson("/api/v1/courier/groups/{$g['id']}/order", ['order' => [$ids[2], $ids[0], $ids[1]]])->assertOk()->json('data');
        $this->assertSame([$ids[2], $ids[0], $ids[1]], array_column($cg['stops'], 'id'));
        $this->assertSame('Plateau', $cg['stops'][0]['dropoff']['commune']);
        [$plateau, $marcory, $treich] = [$ids[2], $ids[0], $ids[1]];

        // collecte groupée : code commun + une photo ; colis payés à la collecte encaissés
        $this->bt($ctok)->post("/api/v1/courier/groups/{$g['id']}/actions", ['action' => 'start_pickup'], ['Accept' => 'application/json'])->assertOk();
        $this->bt($ctok)->post("/api/v1/courier/groups/{$g['id']}/actions", ['action' => 'collect', 'code' => '000000', 'photo' => UploadedFile::fake()->image('c.jpg')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error.code', 'bad_pickup_code');
        $this->assertSame(0, Shipment::where('status', 'COLLECTED')->count());
        $cg = $this->bt($ctok)->post("/api/v1/courier/groups/{$g['id']}/actions", ['action' => 'collect', 'code' => $code, 'photo' => UploadedFile::fake()->image('c.jpg')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.collect_actions', [])->json('data');
        $this->assertSame(3, Shipment::where('status', 'COLLECTED')->count());
        $this->assertSame('paid', Shipment::where('public_id', $marcory)->value('payment_status'));
        $this->assertSame(3, Proof::where(['stage' => 'pickup', 'type' => 'photo'])->count());

        // un arrêt à la fois
        $this->act($ctok, $plateau, ['action' => 'start_dropoff']);
        $this->act($ctok, $marcory, ['action' => 'start_dropoff'], 409)->assertJsonPath('error.code', 'stop_in_progress');
        $this->act($ctok, $plateau, ['action' => 'deliver', 'photo' => UploadedFile::fake()->image('d.jpg')])->assertJsonPath('data.status', 'DELIVERED')->assertJsonPath('data.payment_status', 'paid');

        // arrêt 2 en échec → retour immédiat : prix du livreur, accord de l'expéditeur, frais payés à la remise
        $this->act($ctok, $marcory, ['action' => 'start_dropoff']);
        $this->act($ctok, $marcory, ['action' => 'fail_attempt', 'reason' => 'Destinataire absent']);
        $mReq = $g['parcels'][0]['id'];
        $this->bt($stok)->getJson("/api/v1/sender/requests/$mReq")->assertJsonPath('data.after_sale.return_modes', ['now', 'later']);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$mReq/attempt", ['decision' => 'return', 'return_mode' => 'now'])->assertOk()->assertJsonPath('data.after_sale.return.mode', 'now');
        $this->act($ctok, $marcory, ['action' => 'start_return'], 422)->assertJsonPath('error.code', 'return_price_pending');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$mReq/return-price/accept")->assertStatus(409);
        $this->bt($ctok)->postJson("/api/v1/courier/missions/$marcory/return-price", ['price_xof' => 1000])->assertOk()->assertJsonPath('data.return.price_xof', 1000);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$mReq/return-price/accept")->assertOk()->assertJsonPath('data.after_sale.return.accepted_at', fn ($v) => $v !== null);
        $this->act($ctok, $marcory, ['action' => 'start_return']);

        // arrêt 3 en échec → retour gratuit au prochain passage : le livreur redevient libre pour d'autres courses
        $this->act($ctok, $treich, ['action' => 'start_dropoff'], 409); // retour en cours (arrêt) : un déplacement à la fois
        $this->act($ctok, $marcory, ['action' => 'complete_return', 'photo' => UploadedFile::fake()->image('r.jpg')])->assertJsonPath('data.status', 'RETURNED');
        $this->assertSame(1000, Shipment::where('public_id', $marcory)->first()->snapshot['return']['paid_xof']);
        $this->act($ctok, $treich, ['action' => 'start_dropoff']);
        $this->act($ctok, $treich, ['action' => 'fail_attempt', 'reason' => 'Refus']);
        $tReq = $g['parcels'][1]['id'];
        $this->bt($stok)->postJson("/api/v1/sender/requests/$tReq/attempt", ['decision' => 'return', 'return_mode' => 'now'])->assertOk();
        $this->bt($ctok)->postJson("/api/v1/courier/missions/$treich/return-price", ['price_xof' => 1500])->assertOk();
        // refus du prix : retour gratuit au prochain passage
        $this->bt($stok)->postJson("/api/v1/sender/requests/$tReq/return-price/reject")->assertOk()->assertJsonPath('data.after_sale.return.mode', 'later')->assertJsonPath('data.after_sale.return.refused_xof', 1500);
        $this->assertSame([], Marketplace::activeJobs($cp->id));
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();
        $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertJsonCount(1, 'data')->assertJsonPath('data.0.group', null);
        $this->act($ctok, $treich, ['action' => 'start_return']);
        $this->act($ctok, $treich, ['action' => 'complete_return', 'photo' => UploadedFile::fake()->image('r2.jpg')])->assertJsonPath('data.status', 'RETURNED');
        $this->assertArrayNotHasKey('paid_xof', Shipment::where('public_id', $treich)->first()->snapshot['return']);
    }

    public function test_group_counter_raise_cancel_and_settings(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);
        [, $ctok2] = $this->independent('Yao', 5.3612, -3.9906);
        $g = $this->bt($stok)->postJson('/api/v1/sender/groups', $this->group())->assertCreated()->json('data');

        // contre-offre sur le total, répartie au prorata des prix des colis
        $o = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($ctok)->postJson("/api/v1/courier/offers/$o", ['action' => 'counter', 'price_xof' => 5000])->assertStatus(422)->assertJsonPath('error.code', 'counter_too_low');
        $this->bt($ctok)->postJson("/api/v1/courier/offers/$o", ['action' => 'counter', 'price_xof' => 6000])->assertOk();
        $c = $this->bt($stok)->getJson("/api/v1/sender/groups/{$g['id']}")->assertJsonPath('data.price_locked', true)->assertJsonPath('data.counters.0.price_xof', 6000)->json('data.counters.0.id');
        $this->bt($stok)->postJson("/api/v1/sender/groups/{$g['id']}/raise", ['price_xof' => 5500])->assertStatus(409)->assertJsonPath('error.code', 'counters_pending');
        $this->bt($stok)->postJson("/api/v1/sender/groups/{$g['id']}/counters/$c/reject")->assertOk();
        // nouveau total : jamais sous la somme des minimums ; répartition au prorata
        $this->bt($stok)->postJson("/api/v1/sender/groups/{$g['id']}/raise", ['price_xof' => 600])->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $this->bt($stok)->postJson("/api/v1/sender/groups/{$g['id']}/raise", ['price_xof' => 6000])->assertOk()->assertJsonPath('data.total_xof', 6000)
            ->assertJsonPath('data.parcels.0.price_xof', 2400)->assertJsonPath('data.parcels.1.price_xof', 1800);
        $o2 = $this->bt($ctok2)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.price_xof', 6000)->json('data.0.id');
        $this->bt($ctok2)->postJson("/api/v1/courier/offers/$o2", ['action' => 'counter', 'price_xof' => 7000])->assertOk();
        $c2 = $this->bt($stok)->getJson("/api/v1/sender/groups/{$g['id']}")->json('data.counters.0.id');
        $d = $this->bt($stok)->postJson("/api/v1/sender/groups/{$g['id']}/counters/$c2/accept")->assertOk()->assertJsonPath('data.status', 'matched')->assertJsonPath('data.total_xof', 7000)->json('data');
        $this->assertSame([2800, 2100, 2100], array_column($d['parcels'], 'price_xof'));
        // console super admin : filtre « Envois groupés » et libellé du groupe
        $this->bt(null);
        $this->as($this->owner)->getJson('/api/v1/platform/shipments?kind=group')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.group_label', fn ($l) => str_starts_with($l, $g['reference'].' · colis '));
        $this->as($this->owner)->getJson('/api/v1/platform/marketplace')->assertOk()->assertJsonPath('data.settings.group_max_stops', 10)->assertJsonPath('data.vehicles.moto', fn ($v) => is_string($v));

        // annulation avant collecte : tous les colis
        $this->bt($stok)->postJson("/api/v1/sender/groups/{$g['id']}/cancel", ['reason' => 'Changement'])->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.can_cancel', false);
        $this->assertSame(3, Shipment::where('status', 'CANCELLED')->count());

        // réglages super admin : nombre maximum de colis et véhicules autorisés
        $this->settings(['group_max_stops' => 2, 'group_vehicles' => ['moto']]);
        $this->bt($stok)->postJson('/api/v1/sender/groups', $this->group())->assertStatus(422)->assertJsonPath('error.fields.parcels.0', 'Maximum 2 colis par envoi groupé.');
        $two = $this->group(['vehicle_type' => null]);
        array_pop($two['parcels']);
        $this->bt($stok)->postJson('/api/v1/sender/groups', $two)->assertStatus(422)->assertJsonPath('error.code', 'group_vehicle');
        $this->bt(null);
        $this->as($this->owner)->getJson('/api/v1/platform/settings')->assertJsonPath('sections.marketplace.value.group_max_stops', 2);
    }

    /** Recherche d'un envoi groupé affichée comme une demande normale : la fiche du premier colis porte le total, la hausse et l'annulation. */
    public function test_group_search_through_lead_request(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);
        $g = $this->bt($stok)->postJson('/api/v1/sender/groups', $this->group())->assertCreated()->json('data');
        $lead = collect($g['parcels'])->firstWhere('position', 1)['id'];
        $this->bt($stok)->getJson("/api/v1/sender/requests/$lead")->assertOk()->assertJsonPath('data.status', 'searching')
            ->assertJsonPath('data.proposed_price_xof', 5000)->assertJsonPath('data.group.searching', true)->assertJsonPath('data.group.parcels', 3)
            ->assertJsonPath('data.group.cash_pickup_xof', 2000)->assertJsonPath('data.group.cash_delivery_xof', 3000)->assertJsonCount(3, 'data.group.dropoffs');
        $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.price_xof', 5000);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$lead/raise", ['price_xof' => 6000])->assertOk()->assertJsonPath('data.proposed_price_xof', 6000);
        $this->bt($stok)->getJson("/api/v1/sender/groups/{$g['id']}")->assertJsonPath('data.total_xof', 6000);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$lead/cancel", ['reason' => 'Test'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->bt($stok)->getJson("/api/v1/sender/groups/{$g['id']}")->assertJsonPath('data.status', 'cancelled');
    }

    /** Contre-offre colis par colis : certains colis augmentés, d'autres laissés au prix de l'expéditeur ; l'expéditeur voit chaque prix. */
    public function test_group_counter_per_parcel(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);
        $g = $this->bt($stok)->postJson('/api/v1/sender/groups', $this->group())->assertCreated()->json('data');
        $lead = collect($g['parcels'])->firstWhere('position', 1)['id'];
        $o = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0');
        $ids = array_column($o['group']['stops'], 'id');
        $this->assertCount(3, $ids);
        // un colis sous le prix de l'expéditeur : refusé ; liste incomplète : refusée
        $this->bt($ctok)->postJson("/api/v1/courier/offers/{$o['id']}", ['action' => 'counter', 'prices' => [$ids[0] => 1500, $ids[1] => 2000, $ids[2] => 1500]])->assertStatus(422)->assertJsonPath('error.code', 'counter_too_low');
        $this->bt($ctok)->postJson("/api/v1/courier/offers/{$o['id']}", ['action' => 'counter', 'prices' => [$ids[0] => 2500]])->assertStatus(422)->assertJsonPath('error.code', 'bad_prices');
        $this->bt($ctok)->postJson("/api/v1/courier/offers/{$o['id']}", ['action' => 'counter', 'prices' => [$ids[0] => 2000, $ids[1] => 2500, $ids[2] => 1500]])->assertOk();
        $c = $this->bt($stok)->getJson("/api/v1/sender/requests/$lead")->assertJsonPath('data.counters.0.price_xof', 6000)
            ->assertJsonPath('data.counters.0.prices.1.proposed_xof', 1500)->assertJsonPath('data.counters.0.prices.1.price_xof', 2500)->assertJsonPath('data.counters.0.prices.0.price_xof', 2000)->json('data.counters.0.id');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$lead/counters/$c/accept")->assertOk()->assertJsonPath('data.status', 'matched');
        $d = $this->bt($stok)->getJson("/api/v1/sender/groups/{$g['id']}")->assertJsonPath('data.total_xof', 6000)->json('data.parcels');
        $this->assertSame([2000, 2500, 1500], collect($d)->sortBy('position')->pluck('price_xof')->values()->all());
    }

    /** L'expéditeur fixe un nouveau prix colis par colis ; titre de notification « Envoi groupé : 3 livraisons ». */
    public function test_group_raise_per_parcel(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Kouadio', 5.3610, -3.9905);
        $g = $this->bt($stok)->postJson('/api/v1/sender/groups', $this->group())->assertCreated()->json('data');
        $lead = collect($g['parcels'])->firstWhere('position', 1)['id'];
        $drops = $this->bt($stok)->getJson("/api/v1/sender/requests/$lead")->json('data.group.dropoffs');
        $ids = array_column($drops, 'id');
        $this->assertCount(3, $ids);
        $this->assertGreaterThan(0, $drops[0]['min_xof']);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$lead/raise", ['prices' => [$ids[0] => 2000]])->assertStatus(422)->assertJsonPath('error.code', 'bad_prices');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$lead/raise", ['prices' => [$ids[0] => 2000, $ids[1] => 1, $ids[2] => 1500]])->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$lead/raise", ['prices' => array_combine($ids, array_column($drops, 'price_xof'))])->assertStatus(422)->assertJsonPath('error.code', 'price_unchanged');
        $new = [$ids[0] => $drops[0]['price_xof'], $ids[1] => $drops[1]['price_xof'] + 700, $ids[2] => $drops[2]['price_xof']];
        $this->bt($stok)->postJson("/api/v1/sender/requests/$lead/raise", ['prices' => $new])->assertOk()->assertJsonPath('data.proposed_price_xof', 5700)
            ->assertJsonPath('data.group.dropoffs.1.price_xof', $drops[1]['price_xof'] + 700)->assertJsonPath('data.group.dropoffs.0.price_xof', $drops[0]['price_xof']);
        $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.price_xof', 5700);
        $offer = \App\Models\RequestOffer::whereIn('status', \App\Domain\Marketplace::OPEN_OFFER)->latest('id')->firstOrFail();
        $a = new \App\Models\PushAttempt;
        $a->forceFill(['request_offer_id' => $offer->id, 'user_id' => $offer->courier->user_id])->save();
        $m = \App\Support\OfferPush::offerMessage($a, new \App\Models\DeviceToken(['token' => 'x', 'ring' => 'native']));
        $this->assertSame('Envoi groupé : 3 livraisons', $m['data']['title']);
        $this->assertSame('3 livraisons', explode(',', \App\Domain\Marketplace::offerSummary(\App\Models\DeliveryRequest::where('public_id', $lead)->first())[0])[0]);
    }
}
