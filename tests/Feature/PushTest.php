<?php

namespace Tests\Feature;

use App\Jobs\SendPush;
use App\Models\DeviceToken;
use App\Models\InboxNotification;
use App\Models\IntegrationConfig;
use App\Models\User;
use App\Support\Push;
use App\Support\Tenant;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Notifications push : enregistrement des téléphones, routage par application, envoi FCM v1, purge des jetons morts. */
class PushTest extends TenantTestCase
{
    use MarketplaceSetup;

    public function test_devices_routing_and_fcm_send(): void
    {
        $this->network();
        $this->settings();
        [$prof, $tok] = $this->independent('Awa', 5.36, -3.99);
        $user = User::findOrFail($prof->user_id);
        $t1 = str_repeat('a', 40);
        $this->bt($tok)->postJson('/api/v1/courier/devices', ['token' => $t1])->assertOk()->assertJsonPath('push', false);
        $this->bt($tok)->postJson('/api/v1/courier/devices', ['token' => 'court'])->assertStatus(422);
        $this->assertSame('courier', DeviceToken::where('token', $t1)->value('app'));

        // Routage : lien s: → expéditeur, l: → livreur, /… → entreprise, b:/admin → aucune application.
        $this->assertSame(['sender'], Push::appsFor('s:/demandes/X', 'request'));
        $this->assertSame(['courier'], Push::appsFor('l:/missions/X', 'message'));
        $this->assertSame(['courier'], Push::appsFor(null, 'offer'));
        $this->assertSame(['company'], Push::appsFor('/pro/livreurs', 'courier'));
        $this->assertSame([], Push::appsFor('/admin/livreurs/X', 'courier'));
        $this->assertSame([], Push::appsFor('b:1:/x', 'support'));

        // Push non configuré : aucun envoi.
        Bus::fake([SendPush::class]);
        Tenant::notifyUser($user, 'offer', 'Nouvelle mission');
        Bus::assertNotDispatched(SendPush::class);

        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        IntegrationConfig::where('key', 'push')->firstOrFail()->update(['provider' => 'firebase', 'status' => 'active', 'public_config' => ['project_id' => 'donigo-test'],
            'secret' => json_encode(['service_account' => json_encode(['type' => 'service_account', 'project_id' => 'donigo-test', 'client_email' => 'sa@donigo-test.iam.gserviceaccount.com', 'private_key' => $pem])])]);
        Cache::forget('push:enabled');
        // Offres : jamais par la boîte de réception (push dédié journalisé, D52).
        Tenant::notifyUser($user, 'offer', 'Nouvelle demande DEM-0');
        Bus::assertNotDispatched(SendPush::class);
        Tenant::notifyUser($user, 'mission', 'Nouvelle mission DEM-1', null, 'Cocody → Plateau');
        Bus::assertDispatchedAfterResponse(SendPush::class);
        // Notification de l'application expéditeur : pas de téléphone expéditeur enregistré → rien.
        Bus::fake([SendPush::class]);
        Tenant::notifyUser($user, 'request', 'Livreur trouvé', 's:/demandes/X');
        Bus::assertNotDispatched(SendPush::class);

        $t2 = str_repeat('b', 40);
        $this->bt($tok)->postJson('/api/v1/courier/devices', ['token' => $t2])->assertOk()->assertJsonPath('push', true);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3599]),
            'fcm.googleapis.com/*' => Http::sequence()->push(['name' => 'projects/donigo-test/messages/1'])->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);
        $n = InboxNotification::where('title', 'Nouvelle mission DEM-1')->firstOrFail();
        $this->assertSame(1, Push::send($n));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/projects/donigo-test/messages:send') && $r['message']['notification']['title'] === 'Nouvelle mission DEM-1'
            && $r['message']['android']['priority'] === 'HIGH' && $r->hasHeader('Authorization', 'Bearer ya29.test'));
        $other = InboxNotification::create(['user_id' => $user->id, 'type' => 'mission', 'title' => 'Course annulée']);
        $msg = Push::message($other, DeviceToken::firstOrFail());
        $this->assertSame('Course annulée', $msg['notification']['title']);
        $this->assertSame('donigo', $msg['android']['notification']['channel_id']);
        $this->assertSame(1, DeviceToken::count()); // jeton désinstallé supprimé

        $left = DeviceToken::value('token');
        $this->bt($tok)->deleteJson('/api/v1/courier/devices', ['token' => $left])->assertOk();
        $this->assertSame(0, DeviceToken::count());
    }
}
