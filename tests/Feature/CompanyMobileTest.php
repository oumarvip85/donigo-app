<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Role;
use App\Models\User;

/** Application mobile Entreprise : jeton porteur, isolation tenant, permissions et révocation. */
class CompanyMobileTest extends TenantTestCase
{
    private function bearer(string $t): array
    {
        return ['Authorization' => 'Bearer '.$t];
    }

    public function test_token_login_select_scope_refresh_and_revocation(): void
    {
        $a = $this->company();
        $b = $this->company();
        $u = $this->member($a, 'tenant_admin', ['email' => 'mob@test.local']);
        $this->pricing($a, $u);
        $sa = $this->shipment($a);
        // la préparation ouvre une session web : on repart sans cookie ni utilisateur
        $this->flushSession();
        app('auth')->forgetGuards();

        $this->postJson('/api/v1/mobile/auth/tenant/token', ['email' => 'mob@test.local', 'password' => 'bad'])->assertStatus(422);
        $r = $this->postJson('/api/v1/mobile/auth/tenant/token', ['email' => 'mob@test.local', 'password' => 'Tenant-Passw0rd!', 'device' => 'Pixel'])
            ->assertOk()->assertJsonPath('user.company.id', $a->public_id);
        $t = $r->json('token.value');
        $this->assertNotEmpty($t);
        // aucune session/cookie : le jeton seul donne accès
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($t))->assertOk()->assertJsonPath('user.role_key', 'tenant_admin');
        $this->getJson('/api/v1/mobile/tenant/dashboard', $this->bearer($t))->assertOk()->assertJsonPath('kpis.missions_today', 1);
        $this->getJson('/api/v1/mobile/tenant/missions/'.$sa->public_id, $this->bearer($t))->assertOk();
        // fond de carte : indisponible tant que la cartographie n'est pas configurée, mais la route répond
        $this->getJson('/api/v1/mobile/tenant/geo/config?platform=android', $this->bearer($t))->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.country', 'CI');
        // le jeton n'ouvre ni la console web ni l'espace d'un autre tenant
        $this->getJson('/api/v1/tenant/me', $this->bearer($t))->assertStatus(401);
        $this->getJson('/api/v1/platform/me', $this->bearer($t))->assertStatus(401);
        $this->getJson('/api/v1/mobile/tenant/me')->assertStatus(401);
        // un jeton livreur/expéditeur n'ouvre pas l'espace entreprise
        $other = User::factory()->create(['status' => 'active']);
        $ct = $other->createToken('l:x', ['courier'], now()->addHour())->plainTextToken;
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($ct))->assertStatus(401);

        // rotation : l'ancien jeton expire 10 min plus tard (réponse perdue sans déconnexion)
        $n = $this->postJson('/api/v1/mobile/tenant/token/refresh', [], $this->bearer($t))->assertOk()->json('token.value');
        $this->travel(11)->minutes();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($t))->assertStatus(401);
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($n))->assertOk();

        // changement de version de session (mot de passe changé, accès retiré) : jeton refusé
        $u->increment('session_version');
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($n))->assertStatus(401)->assertJsonPath('error.code', 'session_revoked');

        // plusieurs entreprises : choix par ticket chiffré
        Membership::create(['user_id' => $u->id, 'scope' => 'tenant', 'scope_id' => $b->id, 'role_id' => Role::where(['scope' => 'tenant', 'scope_id' => $b->id, 'key' => 'dispatcher'])->value('id'), 'status' => 'active']);
        app('auth')->forgetGuards();
        $s = $this->postJson('/api/v1/mobile/auth/tenant/token', ['email' => 'mob@test.local', 'password' => 'Tenant-Passw0rd!'])->assertOk()->assertJsonPath('step', 'select');
        $this->postJson('/api/v1/mobile/auth/tenant/token/select', ['ticket' => 'forged', 'company' => $b->public_id])->assertStatus(422);
        $this->postJson('/api/v1/mobile/auth/tenant/token/select', ['ticket' => $s->json('ticket'), 'company' => $this->company()->public_id])->assertStatus(403);
        $tb = $this->postJson('/api/v1/mobile/auth/tenant/token/select', ['ticket' => $s->json('ticket'), 'company' => $b->public_id])
            ->assertOk()->assertJsonPath('user.role_key', 'dispatcher')->json('token.value');
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/missions/'.$sa->public_id, $this->bearer($tb))->assertStatus(404);
        // permission : répartiteur sans accès aux fonds
        $this->getJson('/api/v1/mobile/tenant/payouts/couriers', $this->bearer($tb))->assertStatus(403);

        // déconnexion : jeton supprimé
        $this->postJson('/api/v1/mobile/tenant/logout', [], $this->bearer($tb))->assertOk();
        app('auth')->forgetGuards();
        $this->getJson('/api/v1/mobile/tenant/me', $this->bearer($tb))->assertStatus(401);
    }
}
