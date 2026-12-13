<?php

namespace Tests\Feature;

use App\Models\CourierPosition;
use App\Models\CourierProfile;
use App\Models\DeviceToken;
use Illuminate\Support\Facades\DB;

/** D52 — un livreur connecté, alertes actives, reçoit les demandes de sa zone même application fermée ou « hors ligne ». */
class OfferAlertsTest extends TenantTestCase
{
    use MarketplaceSetup;

    /** Livreur validé, puis hors ligne, position périmée, appareil enregistré. */
    private function offline(string $name, array $zones = ['Cocody'], bool $device = true): array
    {
        [$cp, $tok] = $this->independent($name.random_int(100, 999), 5.3610, -3.9905);
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => false])->assertOk()->assertJsonPath('me.available', false);
        CourierPosition::where('courier_id', $cp->id)->update(['recorded_at' => now()->subHours(3)]);
        $this->bt($tok)->postJson('/api/v1/courier/dispatch-preferences', ['work_zones' => $zones])->assertOk();
        if ($device) {
            DeviceToken::create(['user_id' => $cp->user_id, 'app' => 'courier', 'token' => 'fcm-'.uniqid(), 'platform' => 'android', 'last_seen_at' => now()]);
        }

        return [$cp->fresh(), $tok];
    }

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
        $this->assertSame(0, \App\Models\RequestOffer::where('courier_id', $out->id)->count());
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
        $this->assertTrue((bool) CourierProfile::where('user_id', \App\Models\User::where('first_name', 'like', 'Pref%')->value('id'))->value('receives_offers'));
    }
}
