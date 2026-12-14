<?php

namespace Tests\Feature;

use App\Models\User;

/** Preuve de la cause racine : l'identifiant seul (partie avant « | ») n'authentifie pas, d'où 401 et effacement de session. */
class SessionRootCauseTest extends TenantTestCase
{
    public function test_truncated_token_is_rejected_full_token_accepted(): void
    {
        $u = User::factory()->create(['status' => 'active', 'email_verified_at' => now()]);
        $plain = $u->createToken('b:android', ['onboarding', 'sender'])->plainTextToken;
        [$id] = explode('|', $plain);
        $this->getJson('/api/v1/sender/profile', ['Authorization' => 'Bearer '.$plain])->assertOk();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/sender/profile', ['Authorization' => 'Bearer '.$id])->assertStatus(401);
    }
}
