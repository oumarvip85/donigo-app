<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Platform\SupportController;
use App\Models\AuditLog;
use App\Models\DeliveryCompany;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\MerchantOrganization;
use App\Models\Permission;
use App\Models\Plan;
use App\Models\ReconciliationRecord;
use App\Models\Role;
use App\Models\TicketMessage;
use App\Models\User;
use App\Support\Ledger;
use App\Support\Platform;
use Illuminate\Http\UploadedFile;
use PragmaRX\Google2FA\Google2FA;

class PlatformGateTest extends PlatformTestCase
{
    // ---------- S01 ----------
    public function test_login_requires_totp_enrollment_then_code(): void
    {
        $this->platformUser('owner', ['email' => 'boss@test.local']);
        $r = $this->postJson('/api/v1/auth/platform/login', ['email' => 'boss@test.local', 'password' => 'Secret-Passw0rd!'])->assertOk()->assertJsonPath('step', 'mfa_setup');
        $secret = $r->json('secret');
        $this->getJson('/api/v1/platform/me')->assertStatus(401);
        $this->postJson('/api/v1/auth/platform/mfa', ['code' => '000000'])->assertStatus(422);
        $code = (new Google2FA)->getCurrentOtp($secret);
        $ok = $this->postJson('/api/v1/auth/platform/mfa', ['code' => $code])->assertOk();
        $this->assertCount(8, $ok->json('recovery_codes'));
        $this->getJson('/api/v1/platform/me')->assertOk()->assertJsonPath('user.role_key', 'owner');
        $this->assertNotNull(User::where('email', 'boss@test.local')->value('totp_confirmed_at'));
    }

    public function test_non_platform_account_is_refused_with_generic_message(): void
    {
        User::create(['name' => 'Client', 'email' => 'client@test.local', 'password' => 'Secret-Passw0rd!', 'status' => 'active']);
        $this->postJson('/api/v1/auth/platform/login', ['email' => 'client@test.local', 'password' => 'Secret-Passw0rd!'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');
    }

    public function test_expired_mfa_step_is_refused_and_lockout_after_failures(): void
    {
        $u = $this->platformUser('owner', ['email' => 'lock@test.local']);
        $this->withSession(['mfa_pending' => ['uid' => $u->id, 'at' => now()->subMinutes(10)->timestamp]])->postJson('/api/v1/auth/platform/mfa', ['code' => '123456'])->assertStatus(422)->assertJsonPath('error.code', 'mfa_expired');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/platform/login', ['email' => 'lock@test.local', 'password' => 'bad']);
        }
        $this->postJson('/api/v1/auth/platform/login', ['email' => 'lock@test.local', 'password' => 'Secret-Passw0rd!'])->assertStatus(423);
    }

    public function test_revoked_session_version_logs_out(): void
    {
        $u = $this->platformUser('owner');
        $this->as($u)->getJson('/api/v1/platform/me')->assertOk();
        $u->increment('session_version');
        $this->actingAs($u, 'web')->withSession(['platform_mfa' => true, 'sv' => 1])->getJson('/api/v1/platform/me')->assertStatus(401)->assertJsonPath('error.code', 'session_revoked');
    }

    // ---------- S03 / S04 / S26 / S14 ----------
    public function test_partner_lifecycle_to_tenant_access(): void
    {
        $owner = $this->platformUser('owner');
        $payload = $this->partnerPayload();
        $id = $this->as($owner)->postJson('/api/v1/platform/partners', $payload)->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        // doublon refusé
        $this->as($owner)->postJson('/api/v1/platform/partners', $this->partnerPayload(['trade_name' => $payload['trade_name']]))->assertStatus(422);
        // dossier incomplet non soumissible
        $this->as($owner)->postJson("/api/v1/platform/partners/$id/submit")->assertStatus(422)->assertJsonPath('error.code', 'incomplete');
        // fichier exécutable refusé
        $this->as($owner)->post("/api/v1/platform/partners/$id/documents", ['type' => 'registry', 'file' => UploadedFile::fake()->create('x.php', 10, 'text/x-php')], ['Accept' => 'application/json'])->assertStatus(422);
        foreach (['registry', 'manager_id'] as $t) {
            $this->as($owner)->post("/api/v1/platform/partners/$id/documents", ['type' => $t, 'file' => UploadedFile::fake()->create('p.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
        }
        $this->as($owner)->postJson("/api/v1/platform/partners/$id/submit")->assertOk()->assertJsonPath('data.status', 'pending');
        $c = DeliveryCompany::where('public_id', $id)->first();
        // approbation sans checklist complète refusée, sans offre refusée
        $this->as($owner)->postJson("/api/v1/platform/partners/$id/decision", ['decision' => 'approve', 'version' => $c->version, 'checklist' => ['registry_verified' => true]])->assertStatus(422)->assertJsonPath('error.code', 'checklist_incomplete');
        $all = array_fill_keys(['registry_verified', 'manager_id_verified', 'coverage_confirmed', 'contract_signed'], true);
        $this->as($owner)->postJson("/api/v1/platform/partners/$id/decision", ['decision' => 'approve', 'version' => $c->version, 'checklist' => $all])->assertStatus(422)->assertJsonPath('error.code', 'plan_required');
        // invitation impossible avant approbation
        $this->as($owner)->postJson("/api/v1/platform/partners/$id/invite")->assertStatus(422);
        $planId = $this->plan($owner);
        $v = $this->as($owner)->putJson("/api/v1/platform/partners/$id", $payload + ['plan_version_id' => $planId, 'version' => $c->version])->assertOk()->json('data.version');
        // conflit de version
        $this->as($owner)->postJson("/api/v1/platform/partners/$id/decision", ['decision' => 'approve', 'version' => $v - 1, 'checklist' => $all])->assertStatus(409);
        $this->as($owner)->postJson("/api/v1/platform/partners/$id/decision", ['decision' => 'approve', 'version' => $v, 'checklist' => $all])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame(5, Role::where(['scope' => 'tenant', 'scope_id' => $c->id])->count());
        $link = $this->as($owner)->postJson("/api/v1/platform/partners/$id/invite")->assertCreated()->json('data.link');
        $token = basename($link);
        $this->getJson("/api/v1/invitations/$token")->assertOk();
        $this->postJson("/api/v1/invitations/$token/accept", ['name' => 'Awa Koné', 'password' => 'Tenant-Passw0rd!', 'password_confirmation' => 'Tenant-Passw0rd!'])->assertOk();
        // lien à usage unique
        $this->postJson("/api/v1/invitations/$token/accept", ['name' => 'X', 'password' => 'Tenant-Passw0rd!', 'password_confirmation' => 'Tenant-Passw0rd!'])->assertStatus(410);
        $tenantUser = User::where('email', $payload['contact_email'])->first();
        $this->assertTrue(Membership::where(['user_id' => $tenantUser->id, 'scope' => 'tenant', 'scope_id' => $c->id, 'status' => 'active'])->exists());
        // le compte tenant n'accède pas à la super administration
        $this->postJson('/api/v1/auth/platform/login', ['email' => $payload['contact_email'], 'password' => 'Tenant-Passw0rd!'])->assertStatus(422);
        $this->assertTrue(AuditLog::where('action', 'partner.approved')->where('object_id', $id)->exists());
    }

    public function test_two_tenants_are_isolated_and_decisions_listed(): void
    {
        $owner = $this->platformUser('owner');
        $a = $this->approvedPartner($owner);
        $b = $this->approvedPartner($owner);
        $this->assertNotEquals($a->id, $b->id);
        $this->assertSame(0, Role::where(['scope' => 'tenant', 'scope_id' => $a->id])->whereIn('id', Role::where(['scope' => 'tenant', 'scope_id' => $b->id])->pluck('id'))->count());
        $this->as($owner)->getJson('/api/v1/platform/partners?status=approved')->assertOk()->assertJsonPath('kpis.approved', 2);
    }

    public function test_suspension_immediate_scheduled_and_reactivation(): void
    {
        $owner = $this->platformUser('owner');
        $c = $this->approvedPartner($owner);
        $base = ['reason' => 'Non-respect répété des délais', 'continuity_plan' => 'Les missions en cours sont terminées par le partenaire.', 'notify' => false, 'confirm' => true];
        $this->as($owner)->postJson("/api/v1/platform/partners/{$c->public_id}/suspend", $base + ['effective_at' => now()->addDay()->toIso8601String(), 'version' => $c->version])->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.scheduled_suspension', true);
        $c->refresh();
        $this->as($owner)->postJson("/api/v1/platform/partners/{$c->public_id}/reactivate", ['reason' => 'Annulation', 'version' => $c->version])->assertOk();
        $c->refresh();
        $this->as($owner)->postJson("/api/v1/platform/partners/{$c->public_id}/suspend", $base + ['effective_at' => now()->toIso8601String(), 'version' => $c->version])->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->as($owner)->postJson("/api/v1/platform/partners/{$c->public_id}/suspend", $base + ['effective_at' => now()->toIso8601String(), 'version' => $c->fresh()->version])->assertStatus(409);
    }

    // ---------- S05 / S20 ----------
    public function test_plan_versioning_and_archive(): void
    {
        $owner = $this->platformUser('owner');
        $id = $this->plan($owner);
        $this->as($owner)->putJson("/api/v1/platform/plans/$id", ['name' => 'Offre test', 'price_xof' => 12000, 'period' => 'monthly', 'commission_pct' => 4])->assertOk()->assertJsonPath('data.version', 2);
        $this->as($owner)->postJson("/api/v1/platform/plans/$id/archive", ['confirm' => true])->assertOk();
        $this->as($owner)->putJson("/api/v1/platform/plans/$id", ['name' => 'X', 'price_xof' => 1, 'period' => 'monthly', 'commission_pct' => 1])->assertStatus(422);
        $this->as($owner)->getJson('/api/v1/platform/plans')->assertOk()->assertJsonCount(0, 'data');
    }

    // ---------- S06 / S21 / S25 ----------
    public function test_payout_reserve_four_eyes_and_proof(): void
    {
        $owner = $this->platformUser('owner');
        $fin = $this->platformUser('finance');
        $fin2 = $this->platformUser('finance');
        $c = $this->approvedPartner($owner);
        // Droit acquis au partenaire (écriture de test équilibrée : encaissement plateforme → dû partenaire)
        Ledger::post('transport_fee_settlement', 'TEST-1', 'test-1', [[Ledger::platformClearing(), 10000], [Ledger::companyPayable($c->id), -9500], [Ledger::platformCommission(), -500]], $c->id);
        $this->assertSame(9500, Ledger::companyAvailable($c->id));
        $body = ['company_id' => $c->public_id, 'amount_xof' => 9500, 'period_start' => '2026-12-01', 'period_end' => '2026-12-10'];
        $batch = $this->as($fin)->postJson('/api/v1/platform/payouts', $body)->assertCreated()->json('data.id');
        // seconde préparation : solde déjà réservé
        $this->as($fin)->postJson('/api/v1/platform/payouts', $body)->assertStatus(409)->assertJsonPath('error.code', 'insufficient_balance');
        $this->assertSame(0, Ledger::companyAvailable($c->id));
        $this->assertSame(9500, Ledger::companyReservedAmount($c->id));
        // même personne : refusé
        $this->as($fin)->postJson("/api/v1/platform/payouts/$batch/approve")->assertStatus(403)->assertJsonPath('error.code', 'four_eyes');
        $this->as($fin2)->postJson("/api/v1/platform/payouts/$batch/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->as($fin2)->postJson("/api/v1/platform/payouts/$batch/confirm", ['proof_reference' => 'BANK-123'])->assertStatus(422);
        $this->as($fin2)->postJson("/api/v1/platform/payouts/$batch/confirm", ['proof_reference' => 'BANK-123', 'proof_verified' => true])->assertOk()->assertJsonPath('data.status', 'paid');
        // rejouer la confirmation ne double pas le règlement
        $this->as($fin2)->postJson("/api/v1/platform/payouts/$batch/confirm", ['proof_reference' => 'BANK-123', 'proof_verified' => true])->assertStatus(409);
        $this->assertSame(0, Ledger::companyReservedAmount($c->id));
        $this->assertSame(500, -1 * Ledger::balance('platform:commission'));
        $this->assertSame(0, (int) \DB::table('ledger_postings')->sum('amount'));
    }

    public function test_discrepancy_blocks_payout_and_cancel_releases(): void
    {
        $owner = $this->platformUser('owner');
        $c = $this->approvedPartner($owner);
        Ledger::post('transport_fee_settlement', 'T2', 't2', [[Ledger::platformClearing(), 5000], [Ledger::companyPayable($c->id), -5000]], $c->id);
        $b = $this->as($owner)->postJson('/api/v1/platform/payouts', ['company_id' => $c->public_id, 'amount_xof' => 3000, 'period_start' => '2026-12-01', 'period_end' => '2026-12-02'])->assertCreated()->json('data.id');
        $this->as($owner)->postJson("/api/v1/platform/payouts/$b/cancel", ['reason' => 'Erreur de période'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(5000, Ledger::companyAvailable($c->id));
        $rec = ReconciliationRecord::create(['kind' => 'transport_fee', 'reference' => 'T2', 'company_id' => $c->id, 'gross_xof' => 5000, 'net_xof' => 5000]);
        $this->as($owner)->postJson("/api/v1/platform/reconciliation/{$rec->public_id}/reconcile", ['received_xof' => 4800, 'provider_reference' => 'PRV-1'])->assertOk()->assertJsonPath('data.status', 'discrepancy');
        $this->as($owner)->postJson('/api/v1/platform/payouts', ['company_id' => $c->public_id, 'amount_xof' => 1000, 'period_start' => '2026-12-01', 'period_end' => '2026-12-02'])->assertStatus(422)->assertJsonPath('error.code', 'discrepancy_open');
    }

    // ---------- RBAC / S10 ----------
    public function test_permissions_enforced_server_side(): void
    {
        $support = $this->platformUser('support');
        $this->as($support)->getJson('/api/v1/platform/payouts')->assertStatus(403);
        $this->as($support)->getJson('/api/v1/platform/tickets')->assertOk();
        $auditor = $this->platformUser('auditor');
        $this->as($auditor)->postJson('/api/v1/platform/plans', ['name' => 'x'])->assertStatus(403);
    }

    public function test_no_escalation_and_last_owner_protected(): void
    {
        $owner = $this->platformUser('owner');
        $admin = $this->platformUser('platform_admin');
        Role::where('key', 'platform_admin')->first()->permissions()->attach(Permission::where('key', 'team.manage')->value('id'));
        $ownerRole = Role::where(['scope' => 'platform', 'key' => 'owner'])->value('id');
        $this->as($admin)->postJson('/api/v1/platform/team/invitations', ['email' => 'new@test.local', 'role_id' => $ownerRole])->assertStatus(403)->assertJsonPath('error.code', 'escalation');
        $this->as($admin)->postJson('/api/v1/platform/team/roles', ['name' => 'Super', 'permissions' => ['payouts.approve']])->assertStatus(403);
        $own = Membership::where('user_id', $owner->id)->first();
        $this->as($admin)->putJson("/api/v1/platform/team/members/{$own->id}", ['action' => 'revoke'])->assertStatus(403);
        $owner2 = $this->platformUser('owner');
        $this->as($owner2)->putJson("/api/v1/platform/team/members/{$own->id}", ['action' => 'revoke'])->assertOk();
        $own2 = Membership::where('user_id', $owner2->id)->first();
        $this->as($owner)->putJson("/api/v1/platform/team/members/{$own2->id}", ['action' => 'revoke'])->assertStatus(401); // owner révoqué : session invalidée
        $this->assertSame(1, Membership::where('role_id', $ownerRole)->where('status', 'active')->count());
    }

    // ---------- S11 ----------
    public function test_audit_log_is_immutable(): void
    {
        $log = Platform::audit(null, 'test.action', 'x', 1);
        $this->expectException(\LogicException::class);
        $log->action = 'changed';
        $log->save();
    }

    // ---------- Idempotence ----------
    public function test_idempotency_key_replays_response(): void
    {
        $owner = $this->platformUser('owner');
        $h = ['Idempotency-Key' => 'abcd-efgh-1234'];
        $a = $this->as($owner)->postJson('/api/v1/platform/plans', ['name' => 'Idem', 'price_xof' => 1, 'period' => 'monthly', 'commission_pct' => 1], $h)->assertCreated()->json('data.id');
        $b = $this->as($owner)->postJson('/api/v1/platform/plans', ['name' => 'Idem', 'price_xof' => 1, 'period' => 'monthly', 'commission_pct' => 1], $h)->assertCreated()->json('data.id');
        $this->assertSame($a, $b);
        $this->assertSame(1, Plan::count());
        $this->as($owner)->postJson('/api/v1/platform/plans', ['name' => 'Autre', 'price_xof' => 1, 'period' => 'monthly', 'commission_pct' => 1], $h)->assertStatus(409);
    }

    // ---------- S09 ----------
    public function test_broadcast_confirm_exact_audience_and_no_duplicates(): void
    {
        $owner = $this->platformUser('owner');
        $c = $this->approvedPartner($owner);
        $tu = User::create(['name' => 'Tenant', 'email' => 't@test.local', 'password' => 'x', 'status' => 'active']);
        Membership::create(['user_id' => $tu->id, 'scope' => 'tenant', 'scope_id' => $c->id, 'role_id' => Role::where(['scope' => 'tenant', 'scope_id' => $c->id, 'key' => 'tenant_admin'])->value('id'), 'status' => 'active']);
        $this->as($owner)->postJson('/api/v1/platform/broadcasts/estimate', ['audiences' => ['partners']])->assertOk()->assertJsonPath('estimated_count', 1);
        $id = $this->as($owner)->postJson('/api/v1/platform/broadcasts', ['title' => 'Info', 'body' => 'Maintenance', 'audiences' => ['partners'], 'channel' => 'in_app'])->assertCreated()->json('data.id');
        $this->as($owner)->postJson("/api/v1/platform/broadcasts/$id/send", ['confirm_count' => 5])->assertStatus(409);
        $this->as($owner)->postJson("/api/v1/platform/broadcasts/$id/send", ['confirm_count' => 1])->assertOk()->assertJsonPath('data.status', 'scheduled');
        SupportController::dispatchDue();
        SupportController::dispatchDue();
        $this->assertSame(1, \DB::table('notifications_inbox')->where('user_id', $tu->id)->count());
        $this->as($owner)->postJson('/api/v1/platform/broadcasts', ['title' => 'SMS', 'body' => 'x', 'audiences' => ['partners'], 'channel' => 'sms'])->assertCreated();
    }

    // ---------- S19 ----------
    public function test_ticket_internal_note_and_assignment(): void
    {
        $support = $this->platformUser('support');
        $t = $this->as($support)->postJson('/api/v1/platform/tickets', ['subject' => 'Colis non reçu', 'body' => 'Bonjour', 'priority' => 'high', 'requester_role' => 'customer', 'requester_label' => 'Client test'])->assertCreated()->json('data.id');
        $this->as($support)->postJson("/api/v1/platform/tickets/$t/messages", ['body' => 'Note interne', 'internal' => true])->assertOk();
        $this->as($support)->postJson("/api/v1/platform/tickets/$t/actions", ['action' => 'assign', 'assignee_id' => $support->public_id])->assertOk()->assertJsonPath('data.assignee', $support->name);
        $this->assertSame(1, TicketMessage::where('internal', true)->count());
        $this->as($support)->postJson("/api/v1/platform/tickets/$t/actions", ['action' => 'resolve'])->assertOk()->assertJsonPath('data.status', 'resolved');
    }

    // ---------- S13 ----------
    public function test_settings_versioned_and_secrets_never_returned(): void
    {
        $owner = $this->platformUser('owner');
        $this->as($owner)->putJson('/api/v1/platform/settings/identity', ['brand_name' => 'Donigo', 'version' => 0])->assertOk();
        $this->as($owner)->putJson('/api/v1/platform/settings/identity', ['brand_name' => 'Autre', 'version' => 0])->assertStatus(409);
        $this->as($owner)->putJson('/api/v1/platform/settings/finance', ['payout_min_xof' => 0, 'payout_requires_two_people' => true, 'invoice_due_days' => 15, 'version' => 0])->assertStatus(422);
        $res = $this->as($owner)->postJson('/api/v1/platform/integrations/sms', ['action' => 'save', 'provider' => 'infobip', 'public' => ['sender' => 'DONIGO', 'account' => 'acc-1'], 'secret' => ['api_key' => 'super-secret-key-9876'], 'password' => 'Secret-Passw0rd!'])->assertOk();
        $this->assertStringNotContainsString('super-secret', $res->getContent());
        $this->as($owner)->postJson('/api/v1/platform/integrations/sms', ['action' => 'test'])->assertOk();
        $this->assertSame('configured', collect($this->as($owner)->getJson('/api/v1/platform/settings')->json('integrations'))->firstWhere('key', 'sms')['status']);
    }

    // ---------- S22 / S23 ----------
    public function test_templates_and_promotions(): void
    {
        $owner = $this->platformUser('owner');
        $id = $this->as($owner)->postJson('/api/v1/platform/templates', ['code' => 'medium', 'name' => 'Moyen', 'illustration' => 'medium', 'max_length_cm' => 40, 'max_width_cm' => 30, 'max_height_cm' => 30, 'max_weight_kg' => 5, 'surcharge_xof' => 0])->assertCreated()->json('data.id');
        $this->as($owner)->putJson("/api/v1/platform/templates/$id", ['code' => 'medium', 'name' => 'Moyen', 'illustration' => 'medium', 'max_length_cm' => 45, 'max_width_cm' => 30, 'max_height_cm' => 30, 'max_weight_kg' => 5, 'surcharge_xof' => 0, 'active' => true])->assertOk()->assertJsonPath('data.version', 2);
        $p = $this->as($owner)->postJson('/api/v1/platform/promotions', ['code' => 'NOEL-10', 'type' => 'percent', 'value' => 10, 'max_discount_xof' => 200, 'starts_at' => now()->toDateString(), 'max_uses' => 100])->assertCreated();
        $this->assertSame(200, $p->json('data.example_on_2500'));
        $this->as($owner)->postJson('/api/v1/platform/promotions', ['code' => 'NOEL-10', 'type' => 'fixed', 'value' => 100, 'starts_at' => now()->toDateString()])->assertStatus(422);
        $this->as($owner)->postJson('/api/v1/platform/promotions/'.$p->json('data.id').'/toggle', ['active' => false, 'confirm' => true])->assertOk()->assertJsonPath('data.state', 'disabled');
    }

    // ---------- S12 ----------
    public function test_health_reports_measured_or_unknown(): void
    {
        $owner = $this->platformUser('owner');
        $r = $this->as($owner)->postJson('/api/v1/platform/system/run')->assertOk();
        $services = collect($r->json('services'))->keyBy('key');
        $this->assertSame('ok', $services['database']['status']);
        $this->assertSame('unknown', $services['payments']['status']);
        $this->assertNotNull($r->json('last_check'));
    }

    // ---------- S16 ----------
    public function test_shipper_suspension(): void
    {
        $owner = $this->platformUser('owner');
        $m = MerchantOrganization::create(['name' => 'Boutique M1', 'status' => 'active']);
        $this->as($owner)->postJson("/api/v1/platform/shippers/merchant/{$m->public_id}/suspension", ['suspend' => true, 'reason' => 'Fraude suspectée'])->assertOk()->assertJsonPath('status', 'suspended');
        $this->as($owner)->getJson('/api/v1/platform/shippers?type=merchant&format=csv')->assertOk();
    }
}
