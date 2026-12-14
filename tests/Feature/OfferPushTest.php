<?php

namespace Tests\Feature;

use App\Models\DeliveryRequest;
use App\Models\DeviceToken;
use App\Models\IntegrationConfig;
use App\Models\PushAttempt;
use App\Support\OfferPush;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** D52 — push d'offre visible application fermée, journal push_attempts, reprises bornées, push de test, diagnostic admin. */
class OfferPushTest extends TenantTestCase
{
    use MarketplaceSetup;

    private function enablePush(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        IntegrationConfig::where('key', 'push')->firstOrFail()->update(['provider' => 'firebase', 'status' => 'active', 'public_config' => ['project_id' => 'donigo-test'],
            'secret' => json_encode(['service_account' => json_encode(['type' => 'service_account', 'project_id' => 'donigo-test', 'client_email' => 'sa@donigo-test.iam.gserviceaccount.com', 'private_key' => $pem])])]);
        Cache::forget('push:enabled');
        Cache::forget('push:access');
    }

    private function fcm(array $responses): void
    {
        Http::swap(new Factory(app('events'))); // nouvelles réponses, sans les anciennes
        $seq = Http::sequence();
        foreach ($responses as [$body, $status, $headers]) {
            $seq->push($body, $status, $headers ?? []);
        }
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3599]), 'fcm.googleapis.com/*' => $seq]);
    }

    /** Livreur hors ligne joignable par zone + demande créée. Retourne [jeton livreur, jeton expéditeur, demande]. */
    private function scenario(): array
    {
        $this->network();
        $this->settings();
        [, $ctok] = $this->offline('Push');
        [$stok] = $this->sender();
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->json('data.id');

        return [$ctok, $stok, DeliveryRequest::where('public_id', $id)->firstOrFail()];
    }

    public function test_offer_push_is_visible_notification_and_logged(): void
    {
        $this->enablePush();
        $this->fcm([[['name' => 'projects/donigo-test/messages/77'], 200, null]]);
        [$ctok, , $req] = $this->scenario(); // envoi après la réponse HTTP de création de la demande
        $a = PushAttempt::firstOrFail();
        $this->assertSame('fcm_accepted', $a->status, (string) $a->error_code);
        $this->assertSame('projects/donigo-test/messages/77', $a->fcm_message_id);
        $offer = $req->offers()->firstOrFail();
        Http::assertSent(function ($r) use ($offer) {
            if (! str_contains($r->url(), 'fcm.googleapis.com')) {
                return false;
            }
            $m = $r['message'];
            $ttl = (int) rtrim($m['android']['ttl'], 's');

            return $m['notification']['title'] === 'Nouvelle demande de livraison' && str_contains($m['notification']['body'], 'Cocody → Marcory')
                && $m['data']['type'] === 'delivery_offer' && $m['data']['offer_id'] === $offer->public_id && $m['data']['match_basis'] === 'zone'
                && $m['android']['priority'] === 'HIGH' && $ttl > 60 && $ttl <= 120
                && $m['android']['notification']['channel_id'] === 'donigo_appel' && $m['android']['notification']['sound'] === 'donigo_sonnerie'
                && $m['android']['notification']['tag'] === 'offer_'.$offer->public_id && $m['android']['notification']['visibility'] === 'PRIVATE';
        });
        // second traitement : aucun renvoi
        OfferPush::drain();
        Http::assertSentCount(2); // jeton OAuth + 1 message
        // ouverture signalée par l'application
        $this->bt($ctok)->postJson('/api/v1/courier/push-opened', ['offer_id' => $offer->public_id])->assertOk();
        $this->assertNotNull($a->fresh()->opened_at);
        $this->bt($ctok)->getJson('/api/v1/courier/me')->assertOk()->assertJsonPath('me.push_devices.0.last_push.status', 'fcm_accepted');

        // diagnostic administrateur
        $d = $this->as($this->owner)->getJson('/api/v1/platform/marketplace/requests/'.$req->public_id.'/dispatch')->assertOk();
        $d->assertJsonPath('data.offers_count', 1)->assertJsonPath('data.offers.0.basis', 'zone')->assertJsonPath('data.offers.0.pushes.0.status', 'fcm_accepted')
            ->assertJsonPath('data.push_by_status.fcm_accepted', 1)->assertJsonPath('data.push_enabled', true);
        $this->assertNotNull($d->json('data.offers.0.pushes.0.opened_at'));
    }

    public function test_native_ring_device_gets_data_only_message_and_acknowledges_ring(): void
    {
        $this->enablePush();
        $this->fcm([[['name' => 'projects/donigo-test/messages/78'], 200, null]]);
        $this->network();
        $this->settings();
        [$cp, $ctok] = $this->offline('Natif');
        // l'application déclare la sonnerie native à l'inscription du téléphone
        $this->bt($ctok)->postJson('/api/v1/courier/devices', ['token' => 'fcm-native-token-0123456789', 'app_version' => '121', 'notifications_allowed' => true, 'ring' => 'native',
            'channel_state' => 'ringer=normal vol=5/15 perm=1 ch=4'])->assertOk();
        DeviceToken::where('user_id', $cp->user_id)->where('token', '!=', 'fcm-native-token-0123456789')->delete();
        [$stok] = $this->sender();
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->json('data.id');
        $offer = DeliveryRequest::where('public_id', $id)->firstOrFail()->offers()->firstOrFail();
        $a = PushAttempt::firstOrFail();
        $this->assertSame('fcm_accepted', $a->status, (string) $a->error_code);
        $sent = null;
        Http::assertSent(function ($r) use (&$sent) {
            if (str_contains($r->url(), 'fcm.googleapis.com')) {
                $sent = $r['message'];
            }

            return true;
        });
        // message « données » seul : pas de notification système (affichée et sonnée par l'application), priorité haute
        $this->assertArrayNotHasKey('notification', $sent);
        $this->assertArrayNotHasKey('notification', $sent['android']);
        $this->assertSame('HIGH', $sent['android']['priority']);
        $this->assertSame('delivery_offer', $sent['data']['type']);
        $this->assertSame($offer->public_id, $sent['data']['offer_id']);
        $this->assertSame((string) $a->id, $sent['data']['attempt']);
        $this->assertSame(OfferPush::ackKey($a->id), $sent['data']['ack']);
        $this->assertStringEndsWith('/api/v1/push/ack', $sent['data']['ack_url']);
        foreach ($sent['data'] as $v) {
            $this->assertIsString($v); // FCM : valeurs de données en texte uniquement
        }
        // accusé : mauvaise clé refusée, bonne clé enregistrée (reçu puis sonné), sans session
        $this->postJson('/api/v1/push/ack', ['attempt' => $a->id, 'ack' => str_repeat('0', 32), 'state' => 'rang'])->assertNotFound();
        $this->postJson('/api/v1/push/ack', ['attempt' => $a->id, 'ack' => $sent['data']['ack'], 'state' => 'received'])->assertOk();
        $a->refresh();
        $this->assertNotNull($a->received_at);
        $this->assertNull($a->rang_at);
        $this->postJson('/api/v1/push/ack', ['attempt' => $a->id, 'ack' => $sent['data']['ack'], 'state' => 'rang ringer=normal vol=9/15 perm=1 ch=4'])->assertOk();
        $a->refresh();
        $this->assertNotNull($a->rang_at);
        $this->assertSame('ringer=normal vol=9/15 perm=1 ch=4', $a->token->channel_state);
        $this->bt($ctok)->getJson('/api/v1/courier/me')->assertOk()->assertJsonPath('me.push_devices.0.ring', 'native')
            ->assertJsonPath('me.push_devices.0.last_push.ring_state', 'rang ringer=normal vol=9/15 perm=1 ch=4');
        // diagnostic lecture seule
        $this->artisan('push:diagnose')->assertSuccessful();
    }

    public function test_retry_with_backoff_then_accepted_and_retry_after_beyond_ttl_expires(): void
    {
        $this->enablePush();
        $this->fcm([[['error' => ['status' => 'UNAVAILABLE']], 503, null], [['name' => 'projects/donigo-test/messages/2'], 200, null]]);
        $this->scenario();
        $a = PushAttempt::firstOrFail();
        $this->assertSame('retry_wait', $a->status);
        $this->assertSame(1, $a->retry_count);
        $this->assertTrue($a->next_attempt_at->gt(now()) && $a->next_attempt_at->lte(now()->addSeconds(4)));
        OfferPush::drain(); // pas encore dû
        $this->assertSame('retry_wait', $a->fresh()->status);
        $this->travel(4)->seconds();
        OfferPush::drain();
        $this->assertSame('fcm_accepted', $a->fresh()->status);

        // 429 avec Retry-After au-delà de la validité de l'offre : expiré, jamais « reçu »
        $a->update(['status' => 'queued', 'retry_count' => 0, 'next_attempt_at' => now()]);
        $this->fcm([[['error' => ['status' => 'RESOURCE_EXHAUSTED', 'details' => [['errorCode' => 'QUOTA_EXCEEDED']]]], 429, ['Retry-After' => '120']]]);
        OfferPush::drain();
        $this->assertSame('expired', $a->fresh()->status);
        $this->assertSame('QUOTA_EXCEEDED', $a->fresh()->error_code);
    }

    public function test_error_mapping_unregistered_invalid_argument_sender_mismatch(): void
    {
        $this->enablePush();
        $this->fcm([[['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'bad', 'details' => [['errorCode' => 'INVALID_ARGUMENT']]]], 400, null]]);
        [$ctok] = $this->scenario();
        $a = PushAttempt::firstOrFail();
        $tokenId = $a->device_token_id;
        $this->assertSame('failed_permanent', $a->fresh()->status);
        $this->assertTrue(DeviceToken::whereKey($tokenId)->exists(), 'INVALID_ARGUMENT : jeton conservé');

        Log::spy();
        $a->refresh()->update(['status' => 'queued', 'next_attempt_at' => now()]);
        $this->fcm([[['error' => ['status' => 'PERMISSION_DENIED', 'details' => [['errorCode' => 'SENDER_ID_MISMATCH']]]], 403, null]]);
        OfferPush::drain();
        $this->assertSame('SENDER_ID_MISMATCH', $a->fresh()->error_code);
        Log::shouldHaveReceived('critical')->withArgs(fn ($m) => $m === 'push.sender_id_mismatch')->once();

        $a->refresh()->update(['status' => 'queued', 'next_attempt_at' => now()]);
        $this->fcm([[['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404, null]]);
        OfferPush::drain();
        $a->refresh();
        $this->assertSame(['failed_permanent', 'UNREGISTERED', null], [$a->status, $a->error_code, $a->device_token_id]);
        $this->assertFalse(DeviceToken::whereKey($tokenId)->exists());
        $this->bt($ctok)->getJson('/api/v1/courier/me')->assertOk(); // session conservée
    }

    public function test_closed_offer_expires_pending_push_and_not_configured_is_logged(): void
    {
        [$ctok, , $req] = $this->scenario(); // push non configuré
        OfferPush::drain();
        $this->assertSame(['failed_permanent', 'push_not_configured'], [PushAttempt::first()->status, PushAttempt::first()->error_code]);

        $this->enablePush();
        PushAttempt::query()->update(['status' => 'queued', 'next_attempt_at' => now()->addSeconds(5)]);
        $offer = $req->offers()->firstOrFail();
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer->public_id, ['action' => 'accept'])->assertOk();
        Http::fake();
        $this->travel(6)->seconds();
        OfferPush::drain();
        $this->assertSame(['expired', 'offer_closed'], [PushAttempt::first()->status, PushAttempt::first()->error_code]);
        Http::assertNothingSent();
    }

    public function test_courier_push_test_endpoint_rate_limited(): void
    {
        $this->network();
        $this->settings();
        [, $ctok] = $this->offline('Essai');
        $this->withMiddleware(ThrottleRequests::class); // limitation réelle pour ce scénario
        $this->bt($ctok)->postJson('/api/v1/courier/push-test')->assertStatus(422)->assertJsonPath('error.code', 'push_not_configured');
        $this->enablePush();
        $this->fcm([[['name' => 'm/1'], 200, null], [['name' => 'm/2'], 200, null]]);
        $this->bt($ctok)->postJson('/api/v1/courier/push-test')->assertOk()->assertJsonPath('data.0.status', 'fcm_accepted');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'fcm') && $r['message']['data']['type'] === 'push_test');
        $this->bt($ctok)->postJson('/api/v1/courier/push-test')->assertOk();
        $this->bt($ctok)->postJson('/api/v1/courier/push-test')->assertStatus(429); // 3 essais / 10 min
    }
}
