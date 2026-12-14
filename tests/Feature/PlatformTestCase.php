<?php

namespace Tests\Feature;

use App\Models\DeliveryCompany;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

abstract class PlatformTestCase extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    protected function platformUser(string $role = 'owner', array $attrs = []): User
    {
        $u = User::create($attrs + ['name' => ucfirst($role).' '.uniqid(), 'email' => $role.uniqid().'@test.local', 'password' => 'Secret-Passw0rd!', 'status' => 'active']);
        Membership::create(['user_id' => $u->id, 'scope' => 'platform', 'role_id' => Role::where(['scope' => 'platform', 'key' => $role])->value('id'), 'status' => 'active']);

        return $u->refresh();
    }

    protected function as(User $u): static
    {
        return $this->actingAs($u, 'web')->withSession(['platform_mfa' => true, 'sv' => $u->session_version]);
    }

    protected function partnerPayload(array $over = []): array
    {
        return $over + [
            'legal_name' => 'Rapide Logistique SARL', 'trade_name' => 'Rapide '.uniqid(), 'registration_number' => 'CI-ABJ-'.uniqid(), 'city' => 'Abidjan',
            'zones' => ['Cocody', 'Marcory'], 'contact_name' => 'Awa Koné', 'contact_email' => 'awa'.uniqid().'@test.local', 'contact_phone' => '+2250701020304', 'billing_mode' => 'subscription',
        ];
    }

    protected function plan(User $owner): string
    {
        return $this->as($owner)->postJson('/api/v1/platform/plans', ['name' => 'Offre test', 'price_xof' => 10000, 'period' => 'monthly', 'commission_pct' => 5, 'features' => ['Tableau de bord']])->assertCreated()->json('data.id');
    }

    /** Crée un partenaire approuvé via les vrais appels API. */
    protected function approvedPartner(User $owner, ?User $approver = null): DeliveryCompany
    {
        $planId = $this->plan($owner);
        $id = $this->as($owner)->postJson('/api/v1/platform/partners', $this->partnerPayload(['plan_version_id' => $planId]))->assertCreated()->json('data.id');
        foreach (['registry', 'manager_id'] as $type) {
            $this->as($owner)->post("/api/v1/platform/partners/$id/documents", ['type' => $type, 'file' => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
        }
        $this->as($owner)->postJson("/api/v1/platform/partners/$id/submit")->assertOk();
        $c = DeliveryCompany::where('public_id', $id)->first();
        $this->as($approver ?? $owner)->postJson("/api/v1/platform/partners/$id/decision", ['decision' => 'approve', 'version' => $c->version, 'checklist' => array_fill_keys(['registry_verified', 'manager_id_verified', 'coverage_confirmed', 'contract_signed'], true)])->assertOk();

        return $c->fresh();
    }
}
