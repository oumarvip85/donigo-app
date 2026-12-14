<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\CourierProfile;
use App\Models\RequestOffer;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** D52 — un livreur connecté, alertes actives, reçoit les demandes de sa zone même application fermée ou « hors ligne ». */
class OfferAlertsTest extends TenantTestCase
{
    use MarketplaceSetup;

    public function test_offline_courier_with_alerts_gets_zone_offer_and_can_accept(): void
    {
        $this->network();
        $this->settings();
        [, $ctok] = $this->offline('Zone', ['Port-Bouët', 'cocody']);
        [$stok] = $this->sender();
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();

        $o = $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertOk()->json('data.0');
        $this->assertNotNull($o, 'offre attendue par zone déclarée');
        $this->assertSame('zone', $o['match_basis']);
        $this->assertNull($o['distance_to_pickup_m'], 'jamais une ancienne position présentée comme actuelle');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$o['id'], ['action' => 'accept'])->assertOk();
    }

    public function test_fresh_gps_gives_gps_basis_with_distance(): void
    {
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Gps'.random_int(100, 999), 5.3610, -3.9905);
        [$stok] = $this->sender();
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();
        $o = $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertOk()->json('data.0');
        $this->assertSame('gps', $o['match_basis']);
        $this->assertIsInt($o['distance_to_pickup_m']);
    }

    public function test_no_offer_when_alerts_paused_no_device_other_zone_or_signed_out(): void
    {
        $this->network();
        $this->settings();
        [, $paused] = $this->offline('Pause');
        $this->bt($paused)->postJson('/api/v1/courier/dispatch-preferences', ['receives_offers' => false])->assertOk()->assertJsonPath('me.receives_offers', false);
        [, $nodev] = $this->offline('Nodev', ['Cocody'], false);
        [$farCp, $far] = $this->offline('Loin', ['Yopougon']);
        $farCp->update(['zone' => 'Yopougon']); // zone principale comprise dans les zones de travail
        [$out, $outTok] = $this->offline('Sortie');
        DB::table('personal_access_tokens')->where('tokenable_id', $out->user_id)->where('name', 'like', 'l:%')->update(['expires_at' => now()->subMinute()]);

        [$stok] = $this->sender();
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();
        foreach ([$paused, $nodev, $far] as $tok) {
            $this->assertSame([], $this->bt($tok)->getJson('/api/v1/courier/offers')->assertOk()->json('data'));
        }
        $this->assertSame(0, RequestOffer::where('courier_id', $out->id)->count());
        $this->bt($outTok)->getJson('/api/v1/courier/offers')->assertStatus(401);
    }

    public function test_dispatch_preferences_validates_and_dedupes(): void
    {
        $this->network();
        $this->settings();
        [, $tok] = $this->independent('Pref'.random_int(100, 999), 5.3610, -3.9905);
        $me = $this->bt($tok)->getJson('/api/v1/courier/me')->assertOk();
        $this->assertTrue($me->json('me.receives_offers') ?? $me->json('data.receives_offers'));
        $r = $this->bt($tok)->postJson('/api/v1/courier/dispatch-preferences', ['work_zones' => ['Cocody', 'cocody ', 'Port-Bouët', 'port bouet']])->assertOk();
        $this->assertSame(['Cocody', 'Port-Bouët'], $r->json('me.work_zones'));
        $this->assertContains('Yopougon', $r->json('me.zone_catalog'));
        $this->bt($tok)->postJson('/api/v1/courier/dispatch-preferences', ['work_zones' => array_fill(0, 13, 'Abobo')])->assertStatus(422);
        $this->bt($tok)->postJson('/api/v1/courier/dispatch-preferences', ['receives_offers' => 'peut-être'])->assertStatus(422);
        $this->assertTrue((bool) CourierProfile::where('user_id', User::where('first_name', 'like', 'Pref%')->value('id'))->value('receives_offers'));
    }

    /** T26/T30 : deux livreurs hors ligne de la même zone sont alertés ; un seul gagne, l'autre est refusé. */
    public function test_two_couriers_same_zone_single_winner(): void
    {
        $this->network();
        $this->settings();
        [, $a] = $this->offline('Une');
        [, $b] = $this->offline('Deux');
        [$stok] = $this->sender();
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();
        $oa = $this->bt($a)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $ob = $this->bt($b)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->assertNotNull($oa);
        $this->assertNotNull($ob);
        $this->bt($a)->postJson('/api/v1/courier/offers/'.$oa, ['action' => 'accept'])->assertOk();
        $r = $this->bt($b)->postJson('/api/v1/courier/offers/'.$ob, ['action' => 'accept']);
        $r->assertStatus(409)->assertJsonPath('error.code', 'request_closed');
        $this->assertSame([], $this->bt($b)->getJson('/api/v1/courier/offers')->json('data'));
        // répétition par le gagnant (délai réseau) : même mission, aucune seconde affectation
        $m = Shipment::latest('id')->value('public_id');
        $this->bt($a)->postJson('/api/v1/courier/offers/'.$oa, ['action' => 'accept'])->assertOk()->assertJsonPath('mission', $m);
        $this->assertSame(1, Assignment::whereNotNull('active_shipment_id')->count());
    }
}
