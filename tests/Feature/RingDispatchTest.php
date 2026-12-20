<?php

namespace Tests\Feature;

use App\Domain\Marketplace;
use App\Models\RequestOffer;

/** Diffusion par cercles : 1 km d'abord, puis élargissement toutes les 30 s ; les plus proches gardent l'offre ouverte. */
class RingDispatchTest extends TenantTestCase
{
    use MarketplaceSetup;

    public function test_offers_widen_by_rings_and_nearest_keep_ringing(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings(['ring_enabled' => true, 'ring_start_km' => 1, 'ring_step_km' => 1, 'ring_seconds' => 30, 'offer_ttl_seconds' => 60, 'max_radius_km' => 4]);
        $lat = self::PICKUP['lat'];
        $lng = self::PICKUP['lng'];
        [, $near] = $this->independent('Proche', $lat + 0.0045, $lng);   // ≈ 0,5 km
        [, $mid] = $this->independent('Moyen', $lat + 0.0135, $lng);     // ≈ 1,5 km
        [, $far] = $this->independent('Loin', $lat + 0.0250, $lng);      // ≈ 2,8 km
        [, $out] = $this->independent('Dehors', $lat + 0.0450, $lng);    // ≈ 5 km : hors rayon maximum
        foreach ([$near, $mid] as $i => $tok) {
            $this->bt($tok)->postJson('/api/v1/courier/devices', ['token' => 'fcm-native-token-'.$i.'-0123456789', 'app_version' => '165', 'notifications_allowed' => true, 'ring' => 'native'])->assertOk();
        }
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->json('data.id');
        $count = fn (string $tok) => count($this->bt($tok)->getJson('/api/v1/courier/offers')->json('data'));

        // cercle 1 km : seul le plus proche sonne
        $this->assertSame([1, 0, 0, 0], [$count($near), $count($mid), $count($far), $count($out)]);
        $this->as($this->owner)->getJson("/api/v1/platform/marketplace/requests/$id/dispatch")->assertJsonPath('data.ring.radius_m', 1000)->assertJsonPath('data.ring.final', false);

        // 30 s plus tard : 2 km ; l'offre du plus proche reste ouverte
        $this->travel(31)->seconds();
        Marketplace::tick(true);
        $this->assertSame([1, 1, 0, 0], [$count($near), $count($mid), $count($far), $count($out)]);

        // 60 s : 3 km ; l'offre initiale (60 s) a été prolongée
        $this->travel(31)->seconds();
        Marketplace::tick(true);
        $this->assertSame([1, 1, 1, 0], [$count($near), $count($mid), $count($far), $count($out)]);
        $this->assertSame(0, RequestOffer::where('status', 'expired')->count());

        // relance de sonnerie à chaque étape (sonnerie de 60 s, étape de 30 s) pour ceux qui n'ont pas répondu
        $nearOffer = RequestOffer::where('wave', 1)->firstOrFail();
        $this->assertSame([0, 2, 3], \App\Models\PushAttempt::where('request_offer_id', $nearOffer->id)->orderBy('ring_seq')->pluck('ring_seq')->all());
        $midOffer = RequestOffer::where('wave', 2)->firstOrFail();
        $this->assertSame([0, 3], \App\Models\PushAttempt::where('request_offer_id', $midOffer->id)->orderBy('ring_seq')->pluck('ring_seq')->all());
        // demande ouverte par le livreur moyen : plus de relance pour lui
        $this->bt($mid)->postJson('/api/v1/courier/push-opened', ['offer_id' => $midOffer->public_id])->assertOk();
        $this->travel(31)->seconds();
        Marketplace::tick(true);
        $this->assertSame(2, \App\Models\PushAttempt::where('request_offer_id', $midOffer->id)->count());
        $this->assertSame([0, 2, 3, 4], \App\Models\PushAttempt::where('request_offer_id', $nearOffer->id)->orderBy('ring_seq')->pluck('ring_seq')->all());
        // rayon maximum (4 km) atteint : plus de relance
        $this->travel(31)->seconds();
        Marketplace::tick(true);
        $this->assertSame(4, \App\Models\PushAttempt::where('request_offer_id', $nearOffer->id)->count());

        // le plus proche accepte, même après l'élargissement
        $o = $this->bt($near)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($near)->postJson('/api/v1/courier/offers/'.$o, ['action' => 'accept'])->assertOk();
        $this->assertSame(0, $count($mid));
    }

    public function test_disabled_ring_sends_whole_radius_at_once(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings(['max_radius_km' => 3]);
        [, $near] = $this->independent('Proche', self::PICKUP['lat'] + 0.0045, self::PICKUP['lng']);
        [, $far] = $this->independent('Loin', self::PICKUP['lat'] + 0.0250, self::PICKUP['lng']);
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated();
        $this->assertCount(1, $this->bt($near)->getJson('/api/v1/courier/offers')->json('data'));
        $this->assertCount(1, $this->bt($far)->getJson('/api/v1/courier/offers')->json('data'));
    }
}
