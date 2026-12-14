<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MobileToken;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sessions mobiles durables (recette T09, T14, T16, T17, T20-T22, T26 côté serveur) : jeton opaque révocable,
 * fenêtre d'inactivité glissante renouvelée à l'usage, fin uniquement sur déconnexion, révocation ou inactivité.
 */
class PersistentSessionTest extends TenantTestCase
{
    use MarketplaceSetup;

    private function hdr(string $t): array
    {
        return ['Authorization' => 'Bearer '.$t];
    }

    private function companyToken(): string
    {
        $a = $this->company();
        $this->member($a, 'tenant_admin', ['email' => 'persist'.uniqid().'@test.local']);
        $email = User::latest('id')->value('email');
        $this->flushSession();
        app('auth')->forgetGuards();

        return $this->postJson('/api/v1/mobile/auth/tenant/token', ['email' => $email, 'password' => 'Tenant-Passw0rd!', 'device' => 'android'])->assertOk()->json('token.value');
    }

    public function test_active_user_stays_connected_idle_window_slides_and_logout_ends_it(): void
    {
        $t = $this->companyToken();
        $tok = PersonalAccessToken::findToken($t);
        $this->assertTrue($tok->expires_at->between(now()->addDays(MobileToken::idleDays() - 1), now()->addDays(MobileToken::idleDays() + 1)));

        // usage régulier pendant 2 ans (une ouverture tous les 60 jours) : jamais déconnecté (T09)
        for ($i = 0; $i < 12; $i++) {
            $this->travel(60)->days();
            app('auth')->forgetGuards();
            $this->getJson('/api/v1/mobile/tenant/me', $this->hdr($t))->assertOk();
        }
        $this->assertTrue($tok->fresh()->expires_at->gt(now()->addDays(MobileToken::idleDays() - 2)));

        // déconnexion volontaire : jeton révoqué côté serveur (T16)
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/mobile/tenant/logout', [], $this->hdr($t))->assertOk();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->hdr($t))->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_real_inactivity_beyond_window_requires_login(): void
    {
        $t = $this->companyToken();
        $this->travel(MobileToken::idleDays() + 1)->days();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->hdr($t))->assertStatus(401); // T26
    }

    public function test_sender_session_survives_server_restart_device_token_changes_and_ends_on_revocation(): void
    {
        [$tok, $u] = $this->sender();
        $this->assertNotNull(PersonalAccessToken::findToken($tok)->expires_at);
        // T14 : « redémarrage » serveur = nouveaux guards, caches vidés ; le jeton est en base, rien n'est perdu
        app('auth')->forgetGuards();
        Cache::flush();
        $this->bt($tok)->getJson('/api/v1/sender/profile')->assertOk();
        // T21 : enregistrement puis changement de jeton FCM : session inchangée
        $this->bt($tok)->postJson('/api/v1/sender/devices', ['token' => str_repeat('a', 140), 'platform' => 'android'])->assertSuccessful();
        $this->bt($tok)->postJson('/api/v1/sender/devices', ['token' => str_repeat('b', 140), 'platform' => 'android'])->assertSuccessful();
        $this->bt($tok)->getJson('/api/v1/sender/profile')->assertOk();
        // T17 : compte suspendu -> accès refusé (401 confirmé, l'application revient à la connexion)
        $u->forceFill(['status' => 'suspended'])->save();
        $this->bt($tok)->getJson('/api/v1/sender/profile')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_courier_offline_online_and_gps_do_not_touch_session(): void
    {
        $this->network();
        $this->settings();
        [$c, $tok] = $this->independent('Persist', 5.36, -3.99);
        // T22 : en ligne -> hors ligne -> en ligne, positions : la session reste valide
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => false])->assertOk();
        $this->travel(3)->days();
        $this->bt($tok)->getJson('/api/v1/courier/me')->assertOk();
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => true, 'lat' => 5.36, 'lng' => -3.99, 'accuracy_m' => 10])->assertOk();
        $this->bt($tok)->getJson('/api/v1/courier/me')->assertOk();
        // T20 : le jeton livreur n'ouvre ni l'espace expéditeur ni l'espace entreprise
        $this->bt($tok)->getJson('/api/v1/sender/profile')->assertStatus(403);
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->hdr($tok))->assertStatus(401);
    }

    public function test_legacy_permanent_tokens_get_window_and_web_tokens_stay_short(): void
    {
        $u = User::factory()->create(['status' => 'active']);
        $old = $u->createToken('l:android', ['courier'])->accessToken; // sans échéance (version précédente)
        MobileToken::slide($old);
        $this->assertTrue($old->fresh()->expires_at->gt(now()->addDays(MobileToken::idleDays() - 1)));
        $web = $u->createToken('b:web', ['sender'], now()->addHours(5))->accessToken;
        MobileToken::slide($web);
        $this->assertTrue($web->fresh()->expires_at->lt(now()->addHours(6)));
        $this->assertTrue(MobileToken::expiry('web', 12) < now()->addHours(13));
    }
}
