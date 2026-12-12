<?php

namespace Tests\Feature;

use App\Support\MobileToken;
use Laravel\Sanctum\PersonalAccessToken;

/** Applications mobiles : session persistante (sans expiration), fin uniquement sur déconnexion ou révocation. */
class PersistentSessionTest extends TenantTestCase
{
    private function bearer(string $t): array
    {
        return ['Authorization' => 'Bearer '.$t];
    }

    public function test_mobile_token_is_long_lived_sliding_and_ends_only_on_logout(): void
    {
        $a = $this->company();
        $this->member($a, 'tenant_admin', ['email' => 'persist@test.local']);
        $this->flushSession();
        app('auth')->forgetGuards();

        $r = $this->postJson('/api/v1/mobile/auth/tenant/token', ['email' => 'persist@test.local', 'password' => 'Tenant-Passw0rd!', 'device' => 'android'])->assertOk();
        $t = $r->json('token.value');
        $tok = PersonalAccessToken::findToken($t);
        $this->assertNull($tok->expires_at);

        // deux ans sans ouvrir l'application : toujours connecté
        $this->travel(730)->days();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($t))->assertOk();
        $this->assertNull($tok->fresh()->expires_at);

        // rotation : l'ancien jeton reste utilisable quelques minutes (réponse perdue), puis expire
        app('auth')->forgetGuards();
        $t2 = $this->postJson('/api/v1/mobile/tenant/token/refresh', [], $this->bearer($t))->assertOk()->json('token.value');
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($t))->assertOk();
        $this->assertNotNull($tok->fresh()->expires_at); // sursis non annulé par l'usage
        $this->travel(11)->minutes();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($t))->assertStatus(401);
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($t2))->assertOk();
        $t = $t2;

        // déconnexion volontaire : le jeton est révoqué
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/mobile/tenant/logout', [], $this->bearer($t))->assertOk();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($t))->assertStatus(401);
    }

    public function test_old_short_tokens_are_extended_and_web_tokens_stay_short(): void
    {
        $u = \App\Models\User::factory()->create(['status' => 'active']);
        $old = $u->createToken('l:android', ['courier'], now()->addHours(5))->accessToken;
        MobileToken::slide($old);
        $this->assertNull($old->fresh()->expires_at);

        $web = $u->createToken('b:web', ['sender'], now()->addHours(5))->accessToken;
        MobileToken::slide($web);
        $this->assertTrue($web->fresh()->expires_at->lt(now()->addHours(6)));

        $this->assertTrue(MobileToken::expiry('web', 12) < now()->addHours(13));
        $this->assertNull(MobileToken::expiry('android', 12));
    }
}
