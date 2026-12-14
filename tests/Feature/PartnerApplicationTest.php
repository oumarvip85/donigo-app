<?php

namespace Tests\Feature;

use App\Mail\VerificationCodeMail;
use App\Models\DeliveryCompany;
use App\Models\InboxNotification;
use App\Models\Membership;
use App\Models\PlanVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;

/** W06 / S26 — candidature en ligne d'une entreprise de livraison, jusqu'à l'accès à la gestion (D). */
class PartnerApplicationTest extends PlatformTestCase
{
    private const PW = 'Candidat-Passw0rd';

    private function payload(array $over = []): array
    {
        return $over + [
            'trade_name' => 'Express Lagune', 'legal_name' => 'Express Lagune SARL', 'registration_number' => 'CI-ABJ-2026-B-1', 'city' => 'Abidjan',
            'zones' => ['Cocody', ' Yopougon ', ''], 'name' => 'Koffi Yao', 'email' => 'Koffi@Lagune.test', 'contact_phone' => '+225 07 11 22 33 44',
            'password' => self::PW, 'password_confirmation' => self::PW, 'accept_terms' => true,
        ];
    }

    private function code(): string
    {
        return Mail::sent(VerificationCodeMail::class)->last()->code;
    }

    private function doc(string $type)
    {
        return $this->post('/api/v1/partner-application/documents', ['type' => $type, 'file' => UploadedFile::fake()->create($type.'.pdf', 80, 'application/pdf')], ['Accept' => 'application/json']);
    }

    public function test_self_application_review_and_access(): void
    {
        Mail::fake();
        $owner = $this->platformUser();
        $this->postJson('/api/v1/auth/partner/register', $this->payload(['accept_terms' => false, 'password_confirmation' => 'x']))->assertStatus(422)
            ->assertJsonStructure(['error' => ['fields' => ['accept_terms', 'password']]]);
        $r = $this->postJson('/api/v1/auth/partner/register', $this->payload())->assertCreated()->assertJsonPath('step', 'verify')
            ->assertJsonPath('application.status', 'draft')->assertJsonPath('application.applicant.email_verified', false);
        $this->assertSame(['Cocody', 'Yopougon'], $r->json('application.zones'));
        $c = DeliveryCompany::where('trade_name', 'Express Lagune')->firstOrFail();
        $this->assertSame(['self', 'koffi@lagune.test', '+2250711223344'], [$c->source, $c->contact_email, $c->contact_phone]);
        $user = User::where('email', 'koffi@lagune.test')->firstOrFail();
        // la session ouverte à l'inscription reste valide une fois l'utilisateur relu en base
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/partner-application')->assertOk()->assertJsonPath('data.status', 'draft');

        // aucune gestion logistique avant approbation
        $this->getJson('/api/v1/tenant/me')->assertStatus(401);
        // pièces et soumission refusées tant que l'e-mail n'est pas vérifié
        $this->doc('registry')->assertStatus(422)->assertJsonPath('error.code', 'email_unverified');
        $this->postJson('/api/v1/partner-application/verify', ['code' => '000000'])->assertStatus(422);
        $this->postJson('/api/v1/partner-application/verify', ['code' => $this->code()])->assertOk()->assertJsonPath('data.applicant.email_verified', true);

        $v = $this->getJson('/api/v1/partner-application')->json('data.version');
        $this->postJson('/api/v1/partner-application/submit', ['version' => $v])->assertStatus(422)->assertJsonPath('error.code', 'incomplete');
        $this->doc('registry')->assertCreated();
        $id = $this->doc('manager_id')->assertCreated()->json('data.documents.1.id');
        $this->get('/api/v1/partner-application/documents/'.$id)->assertOk();
        $this->putJson('/api/v1/partner-application', ['legal_name' => 'Express Lagune SA', 'trade_name' => 'Express Lagune', 'city' => 'Abidjan', 'contact_phone' => '+2250711223344', 'version' => $v - 1])->assertStatus(409);
        $v = $this->putJson('/api/v1/partner-application', ['legal_name' => 'Express Lagune SA', 'trade_name' => 'Express Lagune', 'city' => 'Abidjan', 'zones' => ['Cocody'], 'contact_phone' => '+2250711223344', 'version' => $v])
            ->assertOk()->assertJsonPath('data.legal_name', 'Express Lagune SA')->json('data.version');
        $this->postJson('/api/v1/partner-application/submit', ['version' => $v])->assertOk()->assertJsonPath('data.status', 'pending');
        $this->putJson('/api/v1/partner-application', ['legal_name' => 'X', 'trade_name' => 'Express Lagune', 'city' => 'Abidjan', 'contact_phone' => '+2250711223344', 'version' => $v + 1])->assertStatus(422)->assertJsonPath('error.code', 'not_editable');
        $this->assertTrue(InboxNotification::where(['user_id' => $owner->id, 'link' => '/admin/partenaires/'.$c->public_id.'/approbation'])->exists());

        // connexion D : renvoie vers l'espace candidature, jamais vers la gestion
        $this->postJson('/api/v1/partner-application/logout')->assertOk();
        $this->postJson('/api/v1/auth/tenant/login', ['email' => 'koffi@lagune.test', 'password' => self::PW])->assertOk()->assertJsonPath('step', 'application')->assertJsonPath('status', 'pending');
        $this->getJson('/api/v1/tenant/me')->assertStatus(401);

        // demande de compléments puis approbation par l'administration
        $c->refresh();
        $all = array_fill_keys(['registry_verified', 'manager_id_verified', 'coverage_confirmed', 'contract_signed'], true);
        $this->as($owner)->postJson("/api/v1/platform/partners/{$c->public_id}/decision", ['decision' => 'needs_info', 'reason' => 'RCCM illisible', 'version' => $c->version])->assertOk();
        $this->as($owner)->getJson('/api/v1/platform/partners')->assertJsonFragment(['source' => 'self', 'status' => 'needs_info']);

        // le demandeur voit le motif, complète et resoumet (nouvelle session)
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/api/v1/auth/tenant/login', ['email' => 'koffi@lagune.test', 'password' => self::PW])->assertJsonPath('step', 'application');
        $d = $this->getJson('/api/v1/partner-application')->assertJsonPath('data.reason', 'RCCM illisible')->json('data');
        $this->doc('registry')->assertCreated();
        $this->postJson('/api/v1/partner-application/submit', ['version' => $d['version']])->assertOk()->assertJsonPath('data.status', 'pending');

        $c->refresh();
        $c->update(['plan_version_id' => PlanVersion::whereHas('plan', fn ($q) => $q->where('public_id', $this->plan($owner)))->value('id')]);
        $c->refresh();
        $this->as($owner)->postJson("/api/v1/platform/partners/{$c->public_id}/decision", ['decision' => 'approve', 'version' => $c->version, 'checklist' => $all])->assertOk()->assertJsonPath('data.status', 'approved');
        $m = Membership::where(['user_id' => $user->id, 'scope' => 'tenant', 'scope_id' => $c->id, 'status' => 'active'])->with('role')->first();
        $this->assertSame('tenant_admin', $m?->role?->key);

        // accès D ouvert ; l'espace candidature est fermé
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/api/v1/auth/tenant/login', ['email' => 'koffi@lagune.test', 'password' => self::PW])->assertOk()->assertJsonPath('user.company.status', 'approved');
        $this->getJson('/api/v1/tenant/me')->assertOk()->assertJsonPath('user.role_key', 'tenant_admin');
        $this->getJson('/api/v1/partner-application')->assertStatus(401);
    }

    public function test_duplicates_isolation_and_rejection(): void
    {
        Mail::fake();
        $owner = $this->platformUser();
        $this->postJson('/api/v1/auth/partner/register', $this->payload())->assertCreated();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        // e-mail déjà utilisé, nom commercial et RCCM déjà pris
        $this->postJson('/api/v1/auth/partner/register', $this->payload(['trade_name' => 'Autre', 'registration_number' => 'CI-9']))->assertStatus(422)->assertJsonPath('error.code', 'email_taken');
        $this->postJson('/api/v1/auth/partner/register', $this->payload(['email' => 'b@lagune.test']))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['trade_name', 'registration_number']]]);
        $this->assertFalse(User::where('email', 'b@lagune.test')->exists());
        $this->assertSame(1, DeliveryCompany::where('source', 'self')->count());

        // un second demandeur ne voit ni ne modifie le dossier du premier
        $this->postJson('/api/v1/auth/partner/register', $this->payload(['email' => 'c@other.test', 'trade_name' => 'Autre', 'registration_number' => 'CI-2']))->assertCreated();
        $first = DeliveryCompany::where('trade_name', 'Express Lagune')->first();
        $doc = $first->documents()->create(['type' => 'registry', 'original_name' => 'a.pdf', 'path' => 'private/x.pdf', 'mime' => 'application/pdf', 'size' => 1, 'sha256' => 'x']);
        $this->get('/api/v1/partner-application/documents/'.$doc->public_id)->assertNotFound();
        $this->deleteJson('/api/v1/partner-application/documents/'.$doc->public_id)->assertNotFound();
        $this->assertSame('Autre', $this->getJson('/api/v1/partner-application')->json('data.trade_name'));
        // session plateforme impossible avec un compte candidat
        $this->getJson('/api/v1/platform/me')->assertStatus(401);

        // refus : motif visible, dossier figé
        $first->update(['status' => 'pending']);
        $first->refresh();
        $this->as($owner)->postJson("/api/v1/platform/partners/{$first->public_id}/decision", ['decision' => 'reject', 'version' => $first->version])->assertStatus(422);
        $this->as($owner)->postJson("/api/v1/platform/partners/{$first->public_id}/decision", ['decision' => 'reject', 'reason' => 'Activité hors périmètre', 'version' => $first->version])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->postJson('/api/v1/auth/tenant/login', ['email' => 'koffi@lagune.test', 'password' => self::PW])->assertJsonPath('step', 'application')->assertJsonPath('status', 'rejected');
        $this->getJson('/api/v1/partner-application')->assertJsonPath('data.reason', 'Activité hors périmètre')->assertJsonPath('data.missing', []);
        $this->doc('registry')->assertStatus(422)->assertJsonPath('error.code', 'not_editable');
    }
}
