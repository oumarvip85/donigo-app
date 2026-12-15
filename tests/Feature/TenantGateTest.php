<?php

namespace Tests\Feature;

use App\Domain\Pricing;
use App\Domain\ShipmentFlow;
use App\Domain\TenantFinance;
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\CodCollection;
use App\Models\CompanySetting;
use App\Models\CourierDocument;
use App\Models\CourierProfile;
use App\Models\CustomerProfile;
use App\Models\Dispute;
use App\Models\LedgerPosting;
use App\Models\Membership;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\PayoutAccount;
use App\Models\Refund;
use App\Models\Review;
use App\Models\Role;
use App\Models\User;
use App\Support\DomainError;
use App\Support\Ledger;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TenantGateTest extends TenantTestCase
{
    // ---------- D01 ----------
    public function test_tenant_login_single_and_multi_membership_and_scope_isolation(): void
    {
        $a = $this->company();
        $b = $this->company();
        $u = $this->member($a, 'tenant_admin', ['email' => 'multi@test.local']);
        $this->postJson('/api/v1/auth/tenant/login', ['email' => 'multi@test.local', 'password' => 'bad'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');
        $this->postJson('/api/v1/auth/tenant/login', ['email' => 'multi@test.local', 'password' => 'Tenant-Passw0rd!'])->assertOk()->assertJsonPath('user.company.id', $a->public_id);
        $this->getJson('/api/v1/tenant/me')->assertOk()->assertJsonPath('user.role_key', 'tenant_admin');
        // pas d'accès à la super administration avec une session tenant
        $this->getJson('/api/v1/platform/me')->assertStatus(401);
        $this->postJson('/api/v1/tenant/logout')->assertOk();

        // deuxième membership : choix obligatoire, entreprise non autorisée refusée
        Membership::create(['user_id' => $u->id, 'scope' => 'tenant', 'scope_id' => $b->id, 'role_id' => Role::where(['scope' => 'tenant', 'scope_id' => $b->id, 'key' => 'dispatcher'])->value('id'), 'status' => 'active']);
        $r = $this->postJson('/api/v1/auth/tenant/login', ['email' => 'multi@test.local', 'password' => 'Tenant-Passw0rd!'])->assertOk()->assertJsonPath('step', 'select');
        $this->assertCount(2, $r->json('companies'));
        $this->getJson('/api/v1/tenant/me')->assertStatus(401);
        $c = $this->company();
        $this->postJson('/api/v1/auth/tenant/select', ['company' => $c->public_id])->assertStatus(403);
        $this->postJson('/api/v1/auth/tenant/select', ['company' => $b->public_id])->assertOk()->assertJsonPath('user.role_key', 'dispatcher');

        // compte plateforme sans membership tenant refusé
        $this->postJson('/api/v1/auth/tenant/login', ['email' => $this->owner->email, 'password' => 'Secret-Passw0rd!'])->assertStatus(422);
    }

    public function test_cross_tenant_access_is_404_and_dashboard_counts_only_own_missions(): void
    {
        $a = $this->company();
        $b = $this->company();
        $ua = $this->member($a);
        $ub = $this->member($b);
        $this->pricing($a, $ua);
        $this->pricing($b, $ub);
        $sa = $this->shipment($a);
        $this->asTenant($ua, $a)->getJson('/api/v1/tenant/dashboard')->assertOk()->assertJsonPath('kpis.missions_today', 1)->assertJsonPath('todo.unassigned', 1);
        $this->asTenant($ub, $b)->getJson('/api/v1/tenant/dashboard')->assertOk()->assertJsonPath('kpis.missions_today', 0);
        $this->asTenant($ub, $b)->getJson('/api/v1/tenant/missions/'.$sa->public_id)->assertStatus(404);
        $this->asTenant($ub, $b)->getJson('/api/v1/tenant/missions/'.$sa->reference)->assertStatus(404);
        $this->asTenant($ub, $b)->postJson('/api/v1/tenant/missions/'.$sa->public_id.'/actions', ['action' => 'cancel', 'reason' => 'tentative'])->assertStatus(404);
        $cb = $this->courier($b, $ub);
        $this->asTenant($ua, $a)->postJson('/api/v1/tenant/missions/'.$sa->public_id.'/assign', ['courier' => $cb->public_id, 'version' => $sa->version])->assertStatus(404);
        $this->asTenant($ua, $a)->getJson('/api/v1/tenant/couriers/'.$cb->public_id)->assertStatus(404);
        $this->asTenant($ua, $a)->getJson('/api/v1/tenant/missions')->assertOk()->assertJsonPath('meta.total', 1);
        $this->asTenant($ub, $b)->getJson('/api/v1/tenant/missions')->assertOk()->assertJsonPath('meta.total', 0);
        // journal : aucune entrée d'un autre tenant
        $this->asTenant($ub, $b)->getJson('/api/v1/tenant/audit?per_page=100')->assertOk()->assertJsonMissing(['object_id' => $a->public_id]);
        foreach ($this->asTenant($ub, $b)->getJson('/api/v1/tenant/audit?per_page=100')->json('data') as $row) {
            $this->assertNotSame('area.created', $row['action'] === 'area.created' && AuditLog::where('public_id', $row['id'])->value('company_id') !== $b->id ? 'area.created' : 'ok');
        }
    }

    public function test_dispatcher_cannot_change_tariffs_or_read_funds(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $p = $this->pricing($c, $admin);
        $d = $this->member($c, 'dispatcher');
        $this->asTenant($d, $c)->postJson('/api/v1/tenant/tariffs', ['area' => $p['areas']['Cocody'], 'service' => $p['standard'], 'base_xof' => 1, 'per_km_xof' => 0, 'included_km' => 0, 'weight_threshold_g' => 0, 'per_kg_xof' => 0, 'urgency_xof' => 0, 'minimum_xof' => 0, 'effective_at' => now()->toIso8601String(), 'confirm' => true])->assertStatus(403);
        $this->asTenant($d, $c)->getJson('/api/v1/tenant/payouts/couriers')->assertStatus(403);
        $this->asTenant($d, $c)->getJson('/api/v1/tenant/cod')->assertStatus(403);
        $this->asTenant($d, $c)->getJson('/api/v1/tenant/team')->assertStatus(403);
        $this->asTenant($d, $c)->getJson('/api/v1/tenant/missions')->assertOk();
        $v = $this->member($c, 'courier_verifier');
        $this->asTenant($v, $c)->getJson('/api/v1/tenant/refunds')->assertStatus(403);
    }

    // ---------- D11–D13 ----------
    public function test_tariff_versions_keep_confirmed_quotes_and_coverage_service_toggles(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $p = $this->pricing($c, $admin, 1500);
        $old = $this->shipment($c);
        $this->assertSame(1500, (int) $old->price_xof);
        // simulation : 1500 + (8-3)*100 + 1 kg*200 = 2200
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/tariffs/simulate', ['service' => $p['standard'], 'base_xof' => 1500, 'per_km_xof' => 100, 'included_km' => 3, 'weight_threshold_g' => 5000, 'per_kg_xof' => 200, 'urgency_xof' => 0, 'minimum_xof' => 0, 'test_distance_km' => 8, 'test_weight_g' => 6000])
            ->assertOk()->assertJsonPath('data.total_xof', 2200)->assertJsonPath('data.distance_source', 'test_input');
        // nouvelle version effective
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/tariffs', ['area' => $p['areas']['Cocody'], 'service' => $p['standard'], 'base_xof' => 2000, 'per_km_xof' => 100, 'included_km' => 3, 'weight_threshold_g' => 5000, 'per_kg_xof' => 200, 'urgency_xof' => 0, 'minimum_xof' => 0, 'effective_at' => now()->toIso8601String(), 'confirm' => true])
            ->assertCreated()->assertJsonPath('data.version', 2);
        $this->assertSame(1500, (int) $old->fresh()->price_xof);
        $this->assertSame(2000, (int) $this->shipment($c)->price_xof);
        // version future non effective
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/tariffs', ['area' => $p['areas']['Cocody'], 'service' => $p['standard'], 'base_xof' => 9000, 'per_km_xof' => 0, 'included_km' => 0, 'weight_threshold_g' => 0, 'per_kg_xof' => 0, 'urgency_xof' => 0, 'minimum_xof' => 0, 'effective_at' => now()->addDay()->toIso8601String(), 'confirm' => true])->assertCreated();
        $this->assertSame(2000, (int) $this->shipment($c)->price_xof);
        // express : supplément urgence
        $this->assertSame(2000, (int) $this->shipment($c, 'express')->price_xof);
        // zone désactivée → hors couverture ; réactivée → devis possible
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/areas/'.$p['areas']['Marcory'].'/coverage', ['active' => false, 'confirm' => true])->assertOk();
        try {
            $this->shipment($c);
            $this->fail('hors couverture attendu');
        } catch (DomainError $e) {
            $this->assertSame('out_of_coverage', $e->errorCode);
        }
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/areas/'.$p['areas']['Marcory'].'/coverage', ['active' => true, 'confirm' => true])->assertOk();
        $this->shipment($c);
        // service désactivé : nouvelles réservations refusées, anciennes inchangées
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/services/'.$p['standard'].'/toggle', ['active' => false, 'confirm' => true])->assertOk();
        $this->expectException(DomainError::class);
        $this->shipment($c);
    }

    public function test_area_polygon_validation(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/areas', ['name' => 'X', 'city' => 'Abidjan', 'commune' => 'Plateau', 'polygon' => [[5.3, -4.0], [5.3, -4.0], [5.3, -4.0]]])->assertStatus(422)->assertJsonPath('error.code', 'polygon_invalid');
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/areas', ['name' => 'Plateau', 'city' => 'Abidjan', 'commune' => 'Plateau', 'polygon' => [[5.31, -4.03], [5.33, -4.03], [5.33, -4.01], [5.31, -4.01]]])->assertCreated();
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/areas', ['name' => 'Plateau bis', 'city' => 'Abidjan', 'commune' => 'Plateau'])->assertStatus(409);
        $this->assertTrue(Pricing::inPolygon(5.32, -4.02, [[5.31, -4.03], [5.33, -4.03], [5.33, -4.01], [5.31, -4.01]]));
        $this->assertFalse(Pricing::inPolygon(5.40, -4.02, [[5.31, -4.03], [5.33, -4.03], [5.33, -4.01], [5.31, -4.01]]));
    }

    // ---------- D08–D10, D43–D44 ----------
    public function test_courier_verification_flow_and_eligibility(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $this->pricing($c, $admin);
        $net = $this->networkCompany();
        $u = User::create(['name' => 'Nouveau Livreur', 'email' => 'newl@test.local', 'phone' => '+2250711223344', 'password' => 'Courier-Passw0rd!', 'status' => 'active', 'email_verified_at' => now()]);
        $cp = CourierProfile::create(['user_id' => $u->id, 'company_id' => $net->id, 'independent' => true, 'status' => 'pending', 'documents_status' => 'missing']);
        // l'entreprise ne voit pas les inscrits non approuvés et ne peut ni les inviter ni les vérifier
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/couriers')->assertOk()->assertJsonPath('kpis.pending', 0)->assertJsonCount(0, 'data');
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/couriers/invitations', ['contact' => '+225 07 11 22 33 44'])->assertStatus(422)->assertJsonPath('error.fields.contact.0', fn ($m) => str_contains($m, 'approuvé'));
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/couriers/invitations', ['email' => 'newl@test.local', 'name' => 'X'])->assertStatus(422);
        foreach (['decision', 'suspension', 'documents'] as $old) {
            $this->assertContains($this->asTenant($admin, $c)->postJson("/api/v1/tenant/couriers/{$cp->public_id}/$old", [])->status(), [404, 405]);
        }
        // plateforme : approbation sans pièces refusée, refus sans motif refusé
        $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/decision", ['decision' => 'approve', 'vehicle' => 'foot'])->assertStatus(422)->assertJsonPath('error.code', 'documents_incomplete');
        $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/decision", ['decision' => 'reject'])->assertStatus(422);
        $docs = [];
        foreach (['identity', 'selfie'] as $t) {
            Storage::disk('local')->put("private/couriers/$t.pdf", '%PDF-1.4');
            $docs[$t] = CourierDocument::create(['courier_id' => $cp->id, 'type' => $t, 'original_name' => "$t.pdf", 'path' => "private/couriers/$t.pdf", 'mime' => 'application/pdf', 'size' => 8, 'sha256' => hash('sha256', $t), 'status' => 'pending', 'source' => 'courier', 'uploaded_by' => $u->id])->public_id;
        }
        $support = $this->platformUser('support');
        $this->as($support)->postJson("/api/v1/platform/couriers/{$cp->public_id}/documents/{$docs['identity']}/review", ['decision' => 'approved'])->assertForbidden();
        $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/documents/{$docs['identity']}/review", ['decision' => 'correction'])->assertStatus(422);
        $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/documents/{$docs['identity']}/review", ['decision' => 'correction', 'note' => 'Photo illisible'])->assertOk();
        $this->as($this->owner)->get("/api/v1/platform/couriers/{$cp->public_id}/documents/{$docs['identity']}")->assertOk();
        foreach ($docs as $id) {
            $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/documents/$id/review", ['decision' => 'approved'])->assertOk();
        }
        $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/decision", ['decision' => 'approve', 'vehicle' => 'foot'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->as($this->owner)->getJson("/api/v1/platform/couriers/{$cp->public_id}")->assertOk()->assertJsonPath('data.company', null)->assertJsonCount(2, 'data.documents');
        // invitation par numéro ; deux entreprises peuvent inviter, le livreur choisit
        $inv = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/couriers/invitations', ['contact' => '+225 07 11 22 33 44'])->assertCreated()->json('data.id');
        $c2 = $this->company();
        $admin2 = $this->member($c2);
        $this->asTenant($admin2, $c2)->postJson('/api/v1/tenant/couriers/invitations', ['contact' => 'newl@test.local'])->assertCreated();
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/couriers')->assertOk()->assertJsonCount(1, 'invitations')->assertJsonCount(0, 'data');
        $this->courierCall($cp, 'GET', '/api/v1/courier/me')->assertOk()->assertJsonCount(2, 'me.invitations');
        $this->courierCall($cp, 'POST', '/api/v1/courier/invitations/'.$inv, ['accept' => true])->assertOk()->assertJsonPath('me.company', $c->trade_name)->assertJsonCount(0, 'me.invitations')->assertJsonPath('me.receives_requests', false);
        $this->asTenant($admin2, $c2)->postJson('/api/v1/tenant/couriers/invitations', ['contact' => 'newl@test.local'])->assertStatus(422);
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/couriers/invitations', ['contact' => 'newl@test.local'])->assertStatus(409)->assertJsonPath('error.code', 'already_member');
        // mission de l'entreprise ; retrait impossible avec une mission en cours
        $s = $this->shipment($c);
        $this->online($cp);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $cp->public_id, 'version' => $s->version])->assertOk();
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/couriers/{$cp->public_id}/release", ['reason' => 'Fin de collaboration'])->assertStatus(409)->assertJsonPath('error.code', 'active_mission');
        // D44 : colis des particuliers = autorisation entreprise + accord du livreur
        $this->courierCall($cp, 'POST', '/api/v1/courier/requests-preference', ['enabled' => true])->assertStatus(422)->assertJsonPath('error.code', 'marketplace_not_allowed');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/couriers/{$cp->public_id}/marketplace", ['allowed' => true])->assertOk()->assertJsonPath('data.marketplace_opt_in', true); // accord du livreur donné d'office à l'approbation
        $this->courierCall($cp, 'POST', '/api/v1/courier/requests-preference', ['enabled' => true])->assertOk()->assertJsonPath('me.receives_requests', true);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/couriers/{$cp->public_id}/marketplace", ['allowed' => false])->assertOk();
        $this->courierCall($cp, 'GET', '/api/v1/courier/me')->assertOk()->assertJsonPath('me.receives_requests', false);
        $this->as($this->owner)->getJson("/api/v1/platform/couriers/{$cp->public_id}")->assertOk()->assertJsonPath('data.plate_number', null);
        $cp->update(['plate_number' => '5678 CD 01']);
        $this->as($this->owner)->getJson("/api/v1/platform/couriers/{$cp->public_id}")->assertOk()->assertJsonPath('data.plate_number', '5678 CD 01');
        // suspension par la plateforme : plus d'attribution, historique conservé
        $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/suspension", ['action' => 'suspend', 'reason' => 'Contrôle qualité en cours'])->assertOk();
        $s2 = $this->shipment($c);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s2->public_id}/assign", ['courier' => $cp->public_id, 'version' => $s2->version])->assertStatus(422);
        $this->asTenant($admin, $c)->getJson("/api/v1/tenant/couriers/{$cp->public_id}")->assertOk()->assertJsonPath('data.active_missions', 1)->assertJsonCount(1, 'data.recent');
        $this->assertTrue(AuditLog::where(['action' => 'courier.approve'])->exists());
        // retrait par l'entreprise et départ du livreur : retour au réseau plateforme
        $free = $this->courier($c, $admin, 'moto', false);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/couriers/{$free->public_id}/release", ['reason' => 'court'])->assertStatus(422);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/couriers/{$free->public_id}/release", ['reason' => 'Fin de collaboration'])->assertOk();
        $this->assertTrue($free->fresh()->independent && $free->fresh()->company_id === $net->id && $free->fresh()->status === 'approved');
        $this->asTenant($admin, $c)->getJson("/api/v1/tenant/couriers/{$free->public_id}")->assertNotFound();
        $other = $this->courier($c2, $admin2, 'moto', false);
        $this->courierCall($other, 'POST', '/api/v1/courier/company/leave', ['confirm' => true])->assertOk()->assertJsonPath('me.independent', true)->assertJsonPath('me.company', null);
    }

    // ---------- D06 ----------
    public function test_concurrent_assignment_has_single_winner_and_reassign_needs_reason(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $this->pricing($c, $admin);
        $d1 = $this->member($c, 'dispatcher');
        $d2 = $this->member($c, 'dispatcher');
        CompanySetting::create(['company_id' => $c->id, 'value' => ['dispatch' => ['max_active_per_courier' => 3]], 'version' => 1]);
        $l1 = $this->courier($c, $admin);
        $l2 = $this->courier($c, $admin);
        $s = $this->shipment($c);
        $v = $s->version;
        $this->asTenant($d1, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l1->public_id, 'version' => $v])->assertOk();
        $this->asTenant($d2, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l2->public_id, 'version' => $v])->assertStatus(409);
        $this->assertSame(1, DB::table('assignments')->where('active_shipment_id', $s->id)->count());
        // course au niveau base : l'index unique empêche une seconde attribution active
        try {
            DB::table('assignments')->insert(['shipment_id' => $s->id, 'company_id' => $c->id, 'courier_id' => $l2->id, 'status' => 'active', 'active_shipment_id' => $s->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->fail('index unique attendu');
        } catch (QueryException) {
        }
        $v = $s->fresh()->version;
        $this->asTenant($d2, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l2->public_id, 'version' => $v])->assertStatus(422)->assertJsonPath('error.code', 'reason_required');
        $this->asTenant($d2, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l2->public_id, 'version' => $v, 'reason' => 'Livreur plus proche'])->assertOk();
        $this->assertSame($l2->id, $s->fresh()->courier_id);
        $this->assertSame(1, DB::table('assignments')->where('active_shipment_id', $s->id)->count());
        // candidats : l2 « déjà attribué », hors ligne signalé
        $l1->update(['available' => false]);
        $cands = collect($this->asTenant($d1, $c)->getJson("/api/v1/tenant/missions/{$s->public_id}/candidates")->assertOk()->json('data'));
        $this->assertFalse($cands->firstWhere('id', $l1->public_id)['eligible']);
        $this->assertContains('Hors ligne', $cands->firstWhere('id', $l1->public_id)['reasons']);
    }

    // ---------- D04/D05 cycle complet ----------
    public function test_full_delivery_cycle_with_proofs_earnings_and_no_cancel_after_pickup(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $this->pricing($c, $admin);
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/settings/courier_pay', ['mode' => 'percent', 'value' => 6000, 'version' => 0, 'confirm' => true])->assertOk();
        $l = $this->courier($c, $admin);
        $s = $this->shipment($c);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l->public_id, 'version' => $s->version])->assertOk()->assertJsonPath('data.status', 'ASSIGNED');
        ShipmentFlow::courierAction($s, $l, 'start_pickup');
        ShipmentFlow::courierAction($s, $l, 'arrive_pickup');
        try {
            ShipmentFlow::courierAction($s, $l, 'collect', ['code' => 'LIV-0000-00000', 'photo' => UploadedFile::fake()->image('colis.jpg')]);
            $this->fail();
        } catch (DomainError $e) {
            $this->assertSame('bad_pickup_code', $e->errorCode);
        }
        ShipmentFlow::courierAction($s, $l, 'collect', ['code' => $s->reference, 'photo' => UploadedFile::fake()->image('colis.jpg')]);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/actions", ['action' => 'cancel', 'reason' => 'Client injoignable'])->assertStatus(422)->assertJsonPath('error.code', 'cancel_after_pickup');
        ShipmentFlow::courierAction($s, $l, 'start_dropoff');
        try {
            ShipmentFlow::courierAction($s, $l, 'deliver');
            $this->fail();
        } catch (DomainError $e) {
            $this->assertSame('proof_required', $e->errorCode);
        }
        ShipmentFlow::courierAction($s, $l, 'deliver', ['photo' => UploadedFile::fake()->image('remise.jpg')]);
        $s->refresh();
        $this->assertSame('DELIVERED', $s->status);
        // gain 60 % une seule fois
        $this->assertSame(intdiv((int) $s->price_xof * 6000, 10000), TenantFinance::courierDue($l->id));
        ShipmentFlow::postCourierEarning($s, $l);
        $this->assertSame(intdiv((int) $s->price_xof * 6000, 10000), TenantFinance::courierDue($l->id));
        $d = $this->asTenant($admin, $c)->getJson("/api/v1/tenant/missions/{$s->public_id}")->assertOk();
        $this->assertGreaterThanOrEqual(7, count($d->json('data.timeline')));
        $this->assertCount(3, $d->json('data.proofs')); // code + photo de collecte + photo de remise
        $proof = collect($d->json('data.proofs'))->firstWhere('has_file', true)['id'];
        $this->asTenant($admin, $c)->get("/api/v1/tenant/missions/{$s->public_id}/proofs/$proof")->assertOk();
        $this->assertSame(0, (int) LedgerPosting::sum('amount'));
        // annulation avant collecte autorisée avec motif
        $s2 = $this->shipment($c);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s2->public_id}/actions", ['action' => 'cancel'])->assertStatus(422);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s2->public_id}/actions", ['action' => 'cancel', 'reason' => 'Demande expéditeur'])->assertOk()->assertJsonPath('data.status', 'CANCELLED');
    }

    // ---------- D07 / D29 ----------
    public function test_failed_attempt_incident_reschedule_and_return_with_proof(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $this->pricing($c, $admin);
        $l = $this->courier($c, $admin);
        $s = $this->shipment($c);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l->public_id, 'version' => $s->version])->assertOk();
        foreach (['start_pickup', 'arrive_pickup'] as $a) {
            ShipmentFlow::courierAction($s, $l, $a);
        }
        ShipmentFlow::courierAction($s, $l, 'collect', ['code' => $s->reference, 'photo' => UploadedFile::fake()->image('colis.jpg')]);
        ShipmentFlow::courierAction($s, $l, 'start_dropoff');
        ShipmentFlow::courierAction($s, $l, 'fail_attempt', ['reason' => 'Destinataire absent']);
        $inc = $this->asTenant($admin, $c)->getJson('/api/v1/tenant/incidents')->assertOk()->assertJsonPath('kpis.open', 1)->json('data.0');
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/incidents/'.$inc['id'].'/actions', ['action' => 'take'])->assertOk()->assertJsonPath('data.status', 'in_progress');
        // réattribution impossible après collecte (garde du colis)
        $l2 = $this->courier($c, $admin);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l2->public_id, 'version' => $s->fresh()->version, 'reason' => 'essai'])->assertStatus(409);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/actions", ['action' => 'reschedule', 'slot' => now()->addDay()->toIso8601String()])->assertOk()->assertJsonPath('data.status', 'RESCHEDULED');
        ShipmentFlow::courierAction($s, $l, 'start_dropoff');
        ShipmentFlow::courierAction($s, $l, 'fail_attempt', ['reason' => 'Toujours absent']);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/actions", ['action' => 'return', 'reason' => 'Deux tentatives échouées'])->assertOk()->assertJsonPath('data.status', 'RETURN_PENDING');
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/returns')->assertOk()->assertJsonPath('kpis.pending', 1);
        ShipmentFlow::courierAction($s, $l, 'start_return');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/actions", ['action' => 'confirm_return'])->assertStatus(422)->assertJsonPath('error.code', 'proof_required');
        $this->asTenant($admin, $c)->post("/api/v1/tenant/missions/{$s->public_id}/actions", ['action' => 'confirm_return', 'proof' => UploadedFile::fake()->image('retour.jpg')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'RETURNED');
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/incidents')->assertJsonPath('kpis.open', 0);
        $this->assertSame(0, DB::table('assignments')->where('active_shipment_id', $s->id)->count());
    }

    // ---------- D18/D19/D34 + D32/D33 ----------
    private function merchant($c, $admin, bool $cod = true): array
    {
        $id = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/merchants', ['name' => 'Boutique Test '.uniqid(), 'activity' => 'Mode', 'city' => 'Abidjan', 'contact_name' => 'Fatou', 'contact_email' => 'f'.uniqid().'@test.local', 'contact_phone' => '+2250102030405',
            'billing_mode' => 'invoice', 'credit_limit_xof' => 100000, 'services' => ['standard'], 'cod_enabled' => $cod, 'cod_limit_xof' => 50000, 'cod_fee_bps' => 100, 'payout_frequency' => 'weekly'])->assertCreated()->json('data.id');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/merchants/$id/submit")->assertOk();
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/merchants/$id/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.terms_version', 1);

        return [$id, MerchantRelation::where('public_id', $id)->first()->merchant_id];
    }

    public function test_cod_collection_reconciliation_and_merchant_payout_with_separation(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $acc = $this->member($c, 'accountant');
        $this->pricing($c, $admin);
        [$relId, $mid] = $this->merchant($c, $admin);
        // COD sur un commerçant sans relation refusé ; plafond respecté
        try {
            $this->shipment($c, 'standard', ['details' => ['cod_amount_xof' => 10000]]);
            $this->fail();
        } catch (DomainError $e) {
            $this->assertSame('cod_not_allowed', $e->errorCode);
        }
        try {
            $this->shipment($c, 'standard', ['details' => ['cod_amount_xof' => 60000]], 'merchant', $mid, 'invoice');
            $this->fail();
        } catch (DomainError $e) {
            $this->assertSame('cod_limit', $e->errorCode);
        }
        $s = $this->shipment($c, 'standard', ['details' => ['cod_amount_xof' => 10000]], 'merchant', $mid, 'invoice');
        $l = $this->courier($c, $admin);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l->public_id, 'version' => $s->version])->assertOk();
        foreach (['start_pickup', 'arrive_pickup'] as $a) {
            ShipmentFlow::courierAction($s, $l, $a);
        }
        ShipmentFlow::courierAction($s, $l, 'collect', ['code' => $s->reference, 'photo' => UploadedFile::fake()->image('colis.jpg')]);
        ShipmentFlow::courierAction($s, $l, 'start_dropoff');
        try {
            ShipmentFlow::courierAction($s, $l, 'deliver', ['photo' => UploadedFile::fake()->image('p.jpg')]);
            $this->fail();
        } catch (DomainError $e) {
            $this->assertSame('cod_required', $e->errorCode);
        }
        ShipmentFlow::courierAction($s, $l, 'deliver', ['photo' => UploadedFile::fake()->image('p.jpg'), 'cod_collected_xof' => 10000, 'cod_method' => 'cash']);
        $cod = CodCollection::where('shipment_id', $s->id)->first();
        $this->assertSame('collected', $cod->status);
        // aucun solde disponible avant rapprochement
        $this->asTenant($acc, $c)->postJson('/api/v1/tenant/payouts/merchants', ['merchant' => MerchantOrganization::find($mid)->public_id, 'cods' => [$cod->public_id], 'confirm' => true])->assertStatus(409);
        $this->asTenant($acc, $c)->postJson("/api/v1/tenant/cod/{$cod->public_id}/actions", ['action' => 'remit', 'amount_xof' => 9000, 'reference' => 'REM-001', 'confirm' => true])->assertOk()->assertJsonPath('data.status', 'remitted');
        $this->asTenant($acc, $c)->postJson("/api/v1/tenant/cod/{$cod->public_id}/actions", ['action' => 'reconcile', 'confirm' => true])->assertStatus(422)->assertJsonPath('error.code', 'note_required');
        $this->asTenant($acc, $c)->postJson("/api/v1/tenant/cod/{$cod->public_id}/actions", ['action' => 'reconcile', 'note' => 'Manque 1000 F constaté, dette livreur conservée', 'confirm' => true])->assertOk()->assertJsonPath('data.status', 'reconciled')->assertJsonPath('data.debt', true);
        $this->assertSame(1000, Ledger::balance("courier:{$l->id}:cod_held"));
        // compte de versement requis et vérifié
        $merchantPid = MerchantOrganization::find($mid)->public_id;
        $this->asTenant($acc, $c)->postJson('/api/v1/tenant/payouts/merchants', ['merchant' => $merchantPid, 'cods' => [$cod->public_id], 'confirm' => true])->assertStatus(422)->assertJsonPath('error.code', 'account_missing');
        PayoutAccount::create(['owner_type' => 'merchant', 'owner_id' => $mid, 'method' => 'mobile_money', 'account_encrypted' => '+2250700000001', 'masked' => '+225 07•••••01']);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/merchants/$relId/payout-account/verify", ['confirm' => true])->assertOk();
        $p = $this->asTenant($acc, $c)->postJson('/api/v1/tenant/payouts/merchants', ['merchant' => $merchantPid, 'cods' => [$cod->public_id], 'confirm' => true])->assertCreated()->assertJsonPath('data.gross_xof', 9000)->assertJsonPath('data.fees_xof', 90)->json('data.id');
        // double inclusion refusée
        $this->asTenant($acc, $c)->postJson('/api/v1/tenant/payouts/merchants', ['merchant' => $merchantPid, 'cods' => [$cod->public_id], 'confirm' => true])->assertStatus(409);
        $this->asTenant($acc, $c)->postJson("/api/v1/tenant/payouts/$p/actions", ['action' => 'approve', 'confirm' => true])->assertStatus(403)->assertJsonPath('error.code', 'same_person');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/payouts/$p/actions", ['action' => 'approve', 'confirm' => true])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->asTenant($admin, $c)->post("/api/v1/tenant/payouts/$p/actions", ['action' => 'confirm', 'reference' => 'VIR-123', 'proof' => UploadedFile::fake()->create('preuve.pdf', 10, 'application/pdf'), 'confirm' => true], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame('settled', $cod->fresh()->status);
        $this->assertSame(0, -1 * Ledger::balance(TenantFinance::codAvailable($c->id, $mid)));
        $this->assertSame(0, (int) LedgerPosting::sum('amount'));
        // D34 : nouvelle version de conditions sans activation implicite
        $this->asTenant($admin, $c)->putJson("/api/v1/tenant/merchants/$relId", ['name' => 'Boutique Test', 'city' => 'Abidjan', 'contact_name' => 'Fatou', 'contact_email' => 'fatou@test.local', 'contact_phone' => '+2250102030405',
            'billing_mode' => 'invoice', 'credit_limit_xof' => 200000, 'cod_enabled' => true, 'cod_limit_xof' => 80000, 'cod_fee_bps' => 100])->assertOk();
        $m = $this->asTenant($admin, $c)->getJson("/api/v1/tenant/merchants/$relId")->assertOk();
        $this->assertSame(1, $m->json('data.current_terms.version'));
        $this->assertSame(2, $m->json('data.draft_terms.version'));
        // un autre tenant n'accède pas au commerçant
        $c2 = $this->company();
        $this->asTenant($this->member($c2), $c2)->getJson("/api/v1/tenant/merchants/$relId")->assertStatus(404);
    }

    public function test_courier_payout_requires_verified_account_distinct_approver_and_unique_reference(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $acc = $this->member($c, 'accountant');
        $this->pricing($c, $admin);
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/settings/courier_pay', ['mode' => 'fixed', 'value' => 800, 'version' => 0, 'confirm' => true])->assertOk();
        $l = $this->courier($c, $admin);
        $s = $this->shipment($c);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/assign", ['courier' => $l->public_id, 'version' => $s->version])->assertOk();
        foreach (['start_pickup', 'arrive_pickup'] as $a) {
            ShipmentFlow::courierAction($s, $l, $a);
        }
        ShipmentFlow::courierAction($s, $l, 'collect', ['code' => $s->reference, 'photo' => UploadedFile::fake()->image('colis.jpg')]);
        ShipmentFlow::courierAction($s, $l, 'start_dropoff');
        ShipmentFlow::courierAction($s, $l, 'deliver', ['photo' => UploadedFile::fake()->image('p.jpg')]);
        $this->asTenant($acc, $c)->getJson('/api/v1/tenant/payouts/couriers')->assertOk()->assertJsonPath('kpis.due_xof', 800);
        $this->asTenant($acc, $c)->postJson('/api/v1/tenant/payouts/couriers', ['couriers' => [$l->public_id], 'confirm' => true])->assertStatus(422)->assertJsonPath('error.code', 'account_missing');
        PayoutAccount::create(['owner_type' => 'courier', 'owner_id' => $l->id, 'method' => 'mobile_money', 'account_encrypted' => '+2250700000002', 'masked' => '+225 07•••••02', 'verified_at' => now()]);
        $p = $this->asTenant($acc, $c)->postJson('/api/v1/tenant/payouts/couriers', ['couriers' => [$l->public_id], 'confirm' => true])->assertCreated()->json('data.id');
        $this->assertSame(0, TenantFinance::courierDue($l->id));
        $this->asTenant($acc, $c)->postJson("/api/v1/tenant/payouts/$p/actions", ['action' => 'approve', 'confirm' => true])->assertStatus(403);
        // refus : réservation libérée
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/payouts/$p/actions", ['action' => 'reject', 'reason' => 'Montant à vérifier avec le livreur', 'confirm' => true])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame(800, TenantFinance::courierDue($l->id));
        $p = $this->asTenant($acc, $c)->postJson('/api/v1/tenant/payouts/couriers', ['couriers' => [$l->public_id], 'confirm' => true])->assertCreated()->json('data.id');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/payouts/$p/actions", ['action' => 'approve', 'confirm' => true])->assertOk();
        // « versé » uniquement avec référence et preuve
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/payouts/$p/actions", ['action' => 'confirm', 'confirm' => true])->assertStatus(422);
        $this->asTenant($admin, $c)->post("/api/v1/tenant/payouts/$p/actions", ['action' => 'confirm', 'reference' => 'MM-777', 'proof' => UploadedFile::fake()->create('p.pdf', 5, 'application/pdf'), 'confirm' => true], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame(0, Ledger::balance("courier:{$l->id}:reserved"));
        $this->asTenant($acc, $c)->postJson('/api/v1/tenant/payouts/couriers', ['couriers' => [$l->public_id], 'confirm' => true])->assertStatus(422)->assertJsonPath('error.code', 'nothing_due');
        $this->assertSame(0, (int) LedgerPosting::sum('amount'));
    }

    // ---------- D14–D17 ----------
    public function test_claims_and_refunds_are_capped_separated_and_not_implicit(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $support = $this->member($c, 'support');
        $acc = $this->member($c, 'accountant');
        $this->pricing($c, $admin);
        $s = $this->shipment($c);
        $claim = Claim::create(['reference' => 'REC-TEST-1', 'company_id' => $c->id, 'shipment_id' => $s->id, 'owner_type' => 'customer', 'owner_id' => $s->owner_id, 'reason' => 'damaged', 'description' => 'Colis abîmé', 'amount_requested_xof' => 1000, 'status' => 'open']);
        $this->asTenant($support, $c)->getJson('/api/v1/tenant/claims')->assertOk()->assertJsonPath('data.0.reference', 'REC-TEST-1');
        $this->asTenant($support, $c)->postJson("/api/v1/tenant/claims/{$claim->public_id}/actions", ['action' => 'approve', 'amount_xof' => 5000, 'body' => 'Dommage constaté sur photo'])->assertStatus(422);
        $this->asTenant($support, $c)->postJson("/api/v1/tenant/claims/{$claim->public_id}/actions", ['action' => 'approve', 'amount_xof' => 800, 'body' => 'Dommage constaté sur photo'])->assertOk()->assertJsonPath('data.status', 'approved');
        // approuver ne rembourse pas ; le support ne peut pas créer de remboursement
        $this->assertSame(0, Refund::count());
        $this->asTenant($support, $c)->postJson('/api/v1/tenant/refunds', ['shipment' => $s->public_id, 'amount_xof' => 800, 'reason' => 'claim', 'method' => 'mobile_money'])->assertStatus(403);
        $this->asTenant($acc, $c)->postJson('/api/v1/tenant/refunds', ['shipment' => $s->public_id, 'claim' => $claim->public_id, 'amount_xof' => 900, 'reason' => 'claim', 'method' => 'mobile_money'])->assertStatus(422)->assertJsonPath('error.code', 'over_claim');
        $f = $this->asTenant($acc, $c)->postJson('/api/v1/tenant/refunds', ['shipment' => $s->public_id, 'claim' => $claim->public_id, 'amount_xof' => 800, 'reason' => 'claim', 'method' => 'mobile_money'])->assertCreated()->json('data.id');
        // sur-remboursement global refusé (payé 1500, 800 en cours)
        $this->asTenant($acc, $c)->postJson('/api/v1/tenant/refunds', ['shipment' => $s->public_id, 'amount_xof' => 800, 'reason' => 'goodwill', 'method' => 'mobile_money'])->assertStatus(422)->assertJsonPath('error.code', 'over_refund');
        $this->asTenant($acc, $c)->postJson("/api/v1/tenant/refunds/$f/actions", ['action' => 'approve'])->assertStatus(403);
        $this->asTenant($admin, $c)->post("/api/v1/tenant/refunds/$f/actions", ['action' => 'confirm', 'reference' => 'X', 'proof' => UploadedFile::fake()->create('p.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(409);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/refunds/$f/actions", ['action' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->asTenant($acc, $c)->getJson('/api/v1/tenant/refunds')->assertJsonPath('kpis.approved_xof', 800)->assertJsonPath('kpis.paid_xof', 0);
        $this->asTenant($acc, $c)->post("/api/v1/tenant/refunds/$f/actions", ['action' => 'confirm', 'reference' => 'WAVE-REF-1', 'proof' => UploadedFile::fake()->create('p.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame('partial_refund', $s->fresh()->payment_status);
        // escalade crée un litige S07
        $claim2 = Claim::create(['reference' => 'REC-TEST-2', 'company_id' => $c->id, 'shipment_id' => $s->id, 'owner_type' => 'customer', 'owner_id' => $s->owner_id, 'reason' => 'late', 'description' => 'Retard', 'amount_requested_xof' => 500, 'status' => 'open']);
        $this->asTenant($support, $c)->postJson("/api/v1/tenant/claims/{$claim2->public_id}/actions", ['action' => 'escalate', 'body' => 'Désaccord persistant avec le client'])->assertOk()->assertJsonPath('data.status', 'escalated');
        $this->assertTrue(Dispute::where('company_id', $c->id)->exists());
    }

    // ---------- D26 / D28 / D25 ----------
    public function test_team_last_admin_custom_roles_settings_versions_and_templates(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $team = $this->asTenant($admin, $c)->getJson('/api/v1/tenant/team')->assertOk();
        $mine = collect($team->json('members'))->firstWhere('me', true);
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/team/members/'.$mine['id'], ['status' => 'revoked', 'confirm' => true])->assertStatus(409)->assertJsonPath('error.code', 'last_admin');
        $disp = $this->member($c, 'dispatcher');
        $this->asTenant($disp, $c)->postJson('/api/v1/tenant/team/roles', ['name' => 'X', 'permissions' => ['missions.read']])->assertStatus(403);
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/team/roles', ['name' => 'Lecture', 'permissions' => ['missions.read', 'dashboard.read']])->assertOk();
        $inv = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/team/invitations', ['email' => 'new@test.local', 'name' => 'Nouveau', 'role_id' => collect($team->json('roles'))->firstWhere('key', 'support')['id']])->assertCreated()->json('data.link');
        $this->postJson('/api/v1/invitations/'.basename($inv).'/accept', ['name' => 'Nouveau', 'password' => 'Tenant-Passw0rd!', 'password_confirmation' => 'Tenant-Passw0rd!'])->assertOk()->assertJsonPath('scope', 'tenant');
        // révocation : sessions invalidées
        $m = Membership::where(['scope' => 'tenant', 'scope_id' => $c->id, 'user_id' => $disp->id])->first();
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/team/members/'.$m->id, ['status' => 'revoked', 'confirm' => true])->assertOk();
        $this->actingAs($disp->fresh(), 'web')->withSession(['tenant_id' => $c->id, 'tenant_sv' => $disp->session_version, 'tenant_seen' => time()])->getJson('/api/v1/tenant/me')->assertStatus(401);
        // paramètres versionnés, changements sensibles confirmés
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/settings/dispatch', ['max_active_per_courier' => 2, 'gps_stale_minutes' => 5, 'late_after_minutes' => 10, 'require_available' => true, 'claim_due_hours' => 48, 'version' => 0])->assertOk();
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/settings/dispatch', ['max_active_per_courier' => 3, 'gps_stale_minutes' => 5, 'late_after_minutes' => 10, 'require_available' => true, 'claim_due_hours' => 48, 'version' => 0])->assertStatus(409);
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/settings/courier_pay', ['mode' => 'fixed', 'value' => 500, 'version' => 1])->assertStatus(422)->assertJsonPath('error.code', 'confirm_required');
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/settings/proof', ['delivery' => ['otp'], 'version' => 1, 'confirm' => true])->assertStatus(422)->assertJsonPath('error.code', 'channel_not_ready');
        // modèles : variable inconnue refusée, SMS non activable sans canal
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/templates', ['name' => 'Livré', 'channel' => 'sms', 'locale' => 'fr-CI', 'trigger' => 'shipment.delivered', 'body' => 'Colis {{reference}} {{iban}}'])->assertStatus(422)->assertJsonPath('error.code', 'unknown_variable');
        $t = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/templates', ['name' => 'Livré', 'channel' => 'sms', 'locale' => 'fr-CI', 'trigger' => 'shipment.delivered', 'body' => 'Colis {{reference}} livré le {{date}}'])->assertCreated()->json('data.id');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/templates/$t/toggle")->assertStatus(422)->assertJsonPath('error.code', 'channel_not_ready');
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/templates/preview', ['body' => 'Colis {{reference}}'])->assertOk()->assertJsonPath('data.body', 'Colis LIV-EXEMPLE');
        $t2 = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/templates', ['name' => 'In-app', 'channel' => 'in_app', 'locale' => 'fr-CI', 'trigger' => 'shipment.assigned', 'body' => 'Livreur attribué à {{reference}}'])->assertCreated()->json('data.id');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/templates/$t2/toggle")->assertOk()->assertJsonPath('data.active', true);
    }

    // ---------- D04 export / D23 / D27 ----------
    public function test_exports_match_filters_and_reports_match_missions(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $this->pricing($c, $admin);
        $this->shipment($c);
        $this->shipment($c);
        $s3 = $this->shipment($c, 'express');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s3->public_id}/actions", ['action' => 'cancel', 'reason' => 'Test export'])->assertOk();
        $list = $this->asTenant($admin, $c)->getJson('/api/v1/tenant/missions?service=standard')->assertOk()->json('meta.total');
        $csv = $this->asTenant($admin, $c)->get('/api/v1/tenant/missions?service=standard&format=csv')->assertOk()->streamedContent();
        $this->assertSame($list + 1, count(array_filter(explode("\n", trim($csv)))));
        $rep = $this->asTenant($admin, $c)->getJson('/api/v1/tenant/reports?from='.now()->subDay()->toDateString().'&to='.now()->toDateString())->assertOk();
        $this->assertSame(3, $rep->json('kpis.orders'));
        $this->assertSame(0, $rep->json('kpis.revenue_xof'));
        $pdf = $this->asTenant($admin, $c)->get('/api/v1/tenant/reports?format=pdf')->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertTrue(AuditLog::where(['company_id' => $c->id, 'action' => 'missions.exported'])->exists());
        $this->asTenant($admin, $c)->get('/api/v1/tenant/audit?format=csv')->assertOk();
        // dispatcher : export autorisé ; support : refus
        $this->asTenant($this->member($c, 'support'), $c)->get('/api/v1/tenant/missions?format=csv', ['Accept' => 'application/json'])->assertStatus(403);
    }

    // ---------- D30 / D31 / D20 ----------
    public function test_tours_reviews_and_local_shipper_restriction(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $this->pricing($c, $admin);
        CompanySetting::create(['company_id' => $c->id, 'value' => ['dispatch' => ['max_active_per_courier' => 5]], 'version' => 1]);
        $s1 = $this->shipment($c);
        $s2 = $this->shipment($c);
        $l = $this->courier($c, $admin);
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/tours', ['day' => now()->toDateString(), 'stops' => [['shipment' => $s1->public_id, 'kind' => 'dropoff'], ['shipment' => $s1->public_id, 'kind' => 'pickup']]])->assertStatus(422)->assertJsonPath('error.code', 'order_invalid');
        $t = $this->asTenant($admin, $c)->postJson('/api/v1/tenant/tours', ['day' => now()->toDateString(), 'stops' => [['shipment' => $s1->public_id, 'kind' => 'pickup'], ['shipment' => $s2->public_id, 'kind' => 'pickup'], ['shipment' => $s1->public_id, 'kind' => 'dropoff'], ['shipment' => $s2->public_id, 'kind' => 'dropoff']]])->assertCreated()->json('data');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/tours/{$t['id']}/assign", ['courier' => $l->public_id, 'version' => $t['version']])->assertOk()->assertJsonPath('assigned', 2);
        ShipmentFlow::courierAction($s1->fresh(), $l, 'start_pickup');
        ShipmentFlow::courierAction($s1->fresh(), $l, 'collect', ['code' => $s1->reference, 'photo' => UploadedFile::fake()->image('colis.jpg')]);
        $t = $this->asTenant($admin, $c)->getJson('/api/v1/tenant/tours')->json('data.0');
        // arrêt terminé non déplaçable
        $this->asTenant($admin, $c)->putJson("/api/v1/tenant/tours/{$t['id']}", ['day' => now()->toDateString(), 'version' => $t['version'], 'stops' => [['shipment' => $s2->public_id, 'kind' => 'pickup'], ['shipment' => $s1->public_id, 'kind' => 'pickup'], ['shipment' => $s1->public_id, 'kind' => 'dropoff'], ['shipment' => $s2->public_id, 'kind' => 'dropoff']]])->assertStatus(422);
        $this->asTenant($admin, $c)->putJson("/api/v1/tenant/tours/{$t['id']}", ['day' => now()->toDateString(), 'version' => $t['version'], 'stops' => [['shipment' => $s1->public_id, 'kind' => 'pickup'], ['shipment' => $s2->public_id, 'kind' => 'pickup'], ['shipment' => $s2->public_id, 'kind' => 'dropoff'], ['shipment' => $s1->public_id, 'kind' => 'dropoff']]])->assertOk()->assertJsonPath('data.version', $t['version'] + 1);

        // avis : masquage motivé, agrégat recalculé
        $rv = Review::create(['company_id' => $c->id, 'shipment_id' => $s1->id, 'courier_id' => $l->id, 'rating' => 1, 'comment' => 'Contenu inapproprié']);
        Review::create(['company_id' => $c->id, 'shipment_id' => $s2->id, 'courier_id' => $l->id, 'rating' => 5]);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/reviews/{$rv->public_id}/moderation", ['action' => 'hide'])->assertStatus(422);
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/reviews/{$rv->public_id}/moderation", ['action' => 'hide', 'reason' => 'Propos injurieux signalés'])->assertOk();
        $this->assertSame(500, $l->fresh()->rating_x100);
        $this->assertTrue(AuditLog::where(['company_id' => $c->id, 'action' => 'review.hide'])->exists());

        // restriction locale d'un expéditeur : bloque ce tenant seulement
        $cust = CustomerProfile::find($s1->owner_id);
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/shippers/'.$cust->user->public_id.'/restriction', ['action' => 'restrict', 'reason' => 'Fraude au paiement suspectée'])->assertOk();
        try {
            $this->shipment($c, 'standard', [], 'customer', $cust->id);
            $this->fail();
        } catch (DomainError $e) {
            $this->assertSame('shipper_restricted', $e->errorCode);
        }
        $this->assertSame('active', $cust->fresh()->status);
        $c2 = $this->company();
        $a2 = $this->member($c2);
        $this->pricing($c2, $a2);
        $this->shipment($c2, 'standard', [], 'customer', $cust->id);
        $this->asTenant($a2, $c2)->getJson('/api/v1/tenant/shippers/'.$cust->user->public_id)->assertOk()->assertJsonCount(0, 'data.restrictions');
    }

    // ---------- S24 continuité ----------
    public function test_suspended_company_keeps_continuity_but_blocks_new_configuration(): void
    {
        $c = $this->company();
        $admin = $this->member($c);
        $p = $this->pricing($c, $admin);
        $s = $this->shipment($c);
        $c->update(['status' => 'suspended']);
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/missions')->assertOk();
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/areas', ['name' => 'Y', 'city' => 'Abidjan', 'commune' => 'Yopougon'])->assertStatus(403)->assertJsonPath('error.code', 'company_suspended');
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/missions/{$s->public_id}/actions", ['action' => 'cancel', 'reason' => 'Continuité de service'])->assertOk();
        $this->expectException(DomainError::class);
        $this->shipment($c);
    }
}
