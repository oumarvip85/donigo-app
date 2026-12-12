<?php

namespace Tests\Feature;

use App\Support\MobileToken;
use Laravel\Sanctum\PersonalAccessToken;

/** Applications mobiles : session persistante (365 j glissants), fin uniquement sur déconnexion ou révocation. */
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
        $this->assertTrue($tok->expires_at->gt(now()->addDays(MobileToken::DAYS - 1)));

        // 300 jours plus tard (bien au-delà de l'ancienne durée de 72 h) : toujours connecté, échéance repoussée
        $this->travel(300)->days();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($t))->assertOk();
        $this->assertTrue($tok->fresh()->expires_at->gt(now()->addDays(MobileToken::DAYS - 1)));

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
        $this->assertTrue($old->fresh()->expires_at->gt(now()->addDays(MobileToken::DAYS - 1)));

        $web = $u->createToken('b:web', ['sender'], now()->addHours(5))->accessToken;
        MobileToken::slide($web);
        $this->assertTrue($web->fresh()->expires_at->lt(now()->addHours(6)));

        $this->assertTrue(MobileToken::expiry('web', 12) < now()->addHours(13));
        $this->assertTrue(MobileToken::expiry('android', 12) > now()->addDays(300));
    }
}
