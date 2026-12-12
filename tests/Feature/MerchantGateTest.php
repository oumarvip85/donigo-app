<?php

namespace Tests\Feature;

use App\Domain\MerchantBilling;
use App\Domain\ShipmentFlow;
use App\Mail\VerificationCodeMail;
use App\Models\BatchLine;
use App\Models\CodCollection;
use App\Models\DeliveryCompany;
use App\Models\Invitation;
use App\Models\MerchantInvoice;
use App\Models\MerchantOrganization;
use App\Models\MerchantRelation;
use App\Models\PayoutAccount;
use App\Models\Shipment;
use App\Models\ShipmentBatch;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/** Phase B : application commerçant (API porteur). Tout passe par l'API réelle ; D approuve via l'API D. */
class MerchantGateTest extends TenantTestCase
{
    protected ?string $bearer = null;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // limites de débit HTTP neutralisées ici (couvertes par leurs propres assertions) ; les compteurs métier restent actifs
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function bt(?string $token): static
    {
        $this->bearer = $token;

        return $this;
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (str_starts_with($uri, '/api/v1/merchant')) {
            $this->app['auth']->forgetGuards();
            if ($this->bearer) {
                $server['HTTP_AUTHORIZATION'] = 'Bearer '.$this->bearer;
            }
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function lastCode(): string
    {
        return Mail::sent(VerificationCodeMail::class)->last()->code;
    }

    private function pickup(DeliveryCompany $c, User $admin, int $capacity = 1): void
    {
        $v = $this->asTenant($admin, $c)->getJson('/api/v1/tenant/settings')->assertOk()->json('data._version');
        $hours = collect(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])->mapWithKeys(fn ($d) => [$d => ['closed' => false, 'open' => '00:00', 'close' => '23:59']])->all();
        $v = $this->asTenant($admin, $c)->putJson('/api/v1/tenant/settings/hours', $hours + ['version' => $v])->assertOk()->json('data._version');
        $this->asTenant($admin, $c)->putJson('/api/v1/tenant/settings/pickup', ['windows' => [['start' => '09:00', 'end' => '12:00', 'capacity' => $capacity], ['start' => '14:00', 'end' => '17:00', 'capacity' => 5]],
            'days_ahead' => 7, 'lead_minutes' => 60, 'version' => $v])->assertOk();
    }

    /** Inscription B19 complète puis approbation par le transporteur (D34). @return array{0:string,1:MerchantOrganization,2:MerchantRelation,3:User} */
    private function onboard(DeliveryCompany $c, User $admin, string $billing = 'invoice', int $credit = 100000): array
    {
        $email = 'm'.uniqid().'@test.local';
        $r = $this->bt(null)->postJson('/api/v1/merchant/register', ['name' => 'Awa Commerce', 'email' => $email, 'phone' => '+2250101010101', 'password' => 'Merchant-Passw0rd!',
            'password_confirmation' => 'Merchant-Passw0rd!', 'accept_terms' => true])->assertCreated()->assertJsonPath('step', 'verify');
        $tok = $r->json('token.value');
        $this->bt($tok)->postJson('/api/v1/merchant/onboarding/verify', ['code' => $this->lastCode()])->assertOk()->assertJsonPath('step', 'personal');
        $org = $this->bt($tok)->postJson('/api/v1/merchant/onboarding/organization', ['name' => 'Boutique '.uniqid(), 'activity' => 'Mode', 'city' => 'Abidjan', 'address' => 'Cocody Riviera 2',
            'contact_name' => 'Awa', 'contact_email' => $email, 'contact_phone' => '+2250101010101', 'carriers' => [$c->public_id]])->assertCreated();
        $tok = $org->json('token.value');
        $this->bt($tok)->post('/api/v1/merchant/onboarding/documents', ['type' => 'registry', 'file' => UploadedFile::fake()->create('rccm.pdf', 40, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated();
        $this->bt($tok)->postJson('/api/v1/merchant/onboarding/submit')->assertOk();
        $m = MerchantOrganization::where('public_id', $org->json('organization.id'))->firstOrFail();
        $rel = MerchantRelation::where(['company_id' => $c->id, 'merchant_id' => $m->id])->firstOrFail();
        $this->assertSame('pending', $rel->status);
        $this->asTenant($admin, $c)->putJson("/api/v1/tenant/merchants/{$rel->public_id}", ['name' => $m->name, 'city' => 'Abidjan', 'contact_name' => 'Awa', 'contact_email' => $email, 'contact_phone' => '+2250101010101',
            'billing_mode' => $billing, 'credit_limit_xof' => $credit, 'services' => ['standard'], 'cod_enabled' => true, 'cod_limit_xof' => 50000, 'cod_fee_bps' => 100, 'payout_frequency' => 'weekly'])->assertOk();
        $this->asTenant($admin, $c)->postJson("/api/v1/tenant/merchants/{$rel->public_id}/decision", ['decision' => 'approve'])->assertOk();

        return [$tok, $m->fresh(), $rel->fresh(), User::where('email', $email)->first()];
    }

    private function setupCarrier(): array
    {
        $c = $this->company();
        $admin = $this->member($c);
        $this->pricing($c, $admin);
        $this->pickup($c, $admin);

        return [$c, $admin];
    }

    private function line(array $over = []): array
    {
        return $over + ['external_ref' => 'CMD-'.uniqid(), 'recipient_name' => 'Koffi', 'recipient_phone' => '0707070707', 'destination_label' => 'Marcory Zone 4 '.uniqid(), 'destination_commune' => 'Marcory', 'weight_g' => 1500];
    }

    private function batch(string $tok, DeliveryCompany $c): string
    {
        return $this->bt($tok)->postJson('/api/v1/merchant/batches', ['carrier' => $c->public_id, 'name' => 'Lot du jour', 'pickup_label' => 'Boutique Riviera', 'pickup_commune' => 'Cocody'])->assertCreated()->json('data.id');
    }

    // ---------- B01 / B19 ----------
    public function test_login_gates_onboarding_steps_and_otp(): void
    {
        [$c, $admin] = $this->setupCarrier();
        // client sans membership commerçant : refus générique
        $cust = $this->customer()->user;
        $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $cust->email, 'password' => 'Secret-Passw0rd!'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');
        // membre tenant : refus également
        $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $admin->email, 'password' => 'Tenant-Passw0rd!'])->assertStatus(422);

        $email = 'new'.uniqid().'@test.local';
        $tok = $this->bt(null)->postJson('/api/v1/merchant/register', ['name' => 'Nouveau', 'email' => $email, 'phone' => '+2250101010101', 'password' => 'Merchant-Passw0rd!',
            'password_confirmation' => 'Merchant-Passw0rd!', 'accept_terms' => true])->assertCreated()->json('token.value');
        Mail::assertSent(VerificationCodeMail::class, 1);
        $this->bt(null)->postJson('/api/v1/merchant/register', ['name' => 'Nouveau', 'email' => $email, 'phone' => '+2250101010101', 'password' => 'Merchant-Passw0rd!',
            'password_confirmation' => 'Merchant-Passw0rd!', 'accept_terms' => true])->assertStatus(409)->assertJsonPath('error.code', 'email_taken');
        // jeton d'inscription : aucune route applicative
        $this->bt($tok)->getJson('/api/v1/merchant/dashboard')->assertStatus(403)->assertJsonPath('error.code', 'onboarding_required');
        $this->bt($tok)->postJson('/api/v1/merchant/onboarding/resend')->assertStatus(429)->assertJsonPath('error.code', 'resend_too_soon');
        $this->bt($tok)->postJson('/api/v1/merchant/onboarding/organization', ['name' => 'X'])->assertStatus(403)->assertJsonPath('error.code', 'email_unverified');
        $good = $this->lastCode();
        $bad = $good === '000000' ? '111111' : '000000';
        $this->bt($tok)->postJson('/api/v1/merchant/onboarding/verify', ['code' => $bad])->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
        $this->bt($tok)->postJson('/api/v1/merchant/onboarding/verify', ['code' => $good])->assertOk();
        // connexion : étape organisation
        $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $email, 'password' => 'Merchant-Passw0rd!'])->assertOk()->assertJsonPath('step', 'personal');
        // D25 : compte personnel utilisable sans organisation (demandes ouvertes)

        // parcours complet : compte en attente puis approuvé
        [$tok2, $m, $rel, $u] = $this->onboard($c, $admin);
        $this->assertSame('active', $m->status);
        $this->bt($tok2)->getJson('/api/v1/merchant/onboarding/status')->assertOk()->assertJsonPath('step', 'approved');
        $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $u->email, 'password' => 'Merchant-Passw0rd!'])->assertOk()->assertJsonPath('step', 'ok')
            ->assertJsonPath('me.user.role_key', 'merchant_owner')->assertJsonPath('me.carriers.0.usable', true);
        // la notification d'approbation arrive côté commerçant, pas dans le flux tenant
        $this->bt($tok2)->getJson('/api/v1/merchant/notifications')->assertOk()->assertJsonFragment(['type' => 'relation']);
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/notifications')->assertOk()->assertJsonMissing(['link' => 'b:'.$m->id.':/']);

        // compte en attente : étape « pending » à la connexion
        $c2 = $this->company();
        $a2 = $this->member($c2);
        $e3 = 'p'.uniqid().'@test.local';
        $t3 = $this->bt(null)->postJson('/api/v1/merchant/register', ['name' => 'Attente', 'email' => $e3, 'phone' => '+2250101010101', 'password' => 'Merchant-Passw0rd!', 'password_confirmation' => 'Merchant-Passw0rd!', 'accept_terms' => true])->json('token.value');
        $this->bt($t3)->postJson('/api/v1/merchant/onboarding/verify', ['code' => $this->lastCode()])->assertOk();
        $this->bt($t3)->postJson('/api/v1/merchant/onboarding/organization', ['name' => 'Attente SARL', 'activity' => 'Mode', 'city' => 'Abidjan', 'address' => 'Plateau', 'contact_name' => 'A', 'contact_email' => $e3,
            'contact_phone' => '+2250101010101', 'carriers' => [$c2->public_id]])->assertCreated();
        $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $e3, 'password' => 'Merchant-Passw0rd!'])->assertOk()->assertJsonPath('step', 'pending');
    }

    public function test_revoked_and_expired_tokens_are_refused(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok, $m, , $u] = $this->onboard($c, $admin);
        $this->bt($tok)->getJson('/api/v1/merchant/me')->assertOk();
        $new = $this->bt($tok)->postJson('/api/v1/merchant/auth/refresh')->assertOk()->json('token.value');
        $this->bt($tok)->getJson('/api/v1/merchant/me')->assertOk(); // sursis de 10 min
        $this->travel(11)->minutes();
        $this->bt($tok)->getJson('/api/v1/merchant/me')->assertStatus(401);
        $this->bt($new)->getJson('/api/v1/merchant/me')->assertOk();
        $u->tokens()->update(['expires_at' => now()->subMinute()]);
        $this->bt($new)->getJson('/api/v1/merchant/me')->assertStatus(401);
        // session web tenant inutilisable sur l'API commerçant
        $this->bt(null)->asTenant($admin, $c)->getJson('/api/v1/merchant/me')->assertStatus(401);
    }

    // ---------- B03–B08 lots ----------
    public function test_csv_import_validation_quote_slot_and_idempotent_confirmation(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok, $m] = $this->onboard($c, $admin);
        $this->bt($tok)->get('/api/v1/merchant/batches/template')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $b = $this->batch($tok, $c);
        // mauvais en-tête
        $this->bt($tok)->post("/api/v1/merchant/batches/$b/import", ['file' => UploadedFile::fake()->createWithContent('x.csv', "a;b\n1;2\n")], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('error.code', 'csv_header');
        $csv = "\xEF\xBB\xBFreference_commande;destinataire;telephone;adresse;commune;gabarit;poids_g;contenu;valeur_declaree;montant_cod\n"
            ."CMD-1;Koffi;0707070707;Marcory Zone 4;Marcory;;1500;Robe;;5000\n"
            ."CMD-1;Ama;0505050505;Marcory Résidentiel;Marcory;;800;;;\n"
            ."CMD-3;Yao;12345;Yopougon;Yopougon;;abc;;;\n"
            ."CMD-4;Ama;0505050505;Marcory Résidentiel;Marcory;;900;;;\n";
        $r = $this->bt($tok)->post("/api/v1/merchant/batches/$b/import", ['file' => UploadedFile::fake()->createWithContent('lot.csv', $csv)], ['Accept' => 'application/json'])->assertCreated();
        $items = collect($r->json('data.items'));
        $this->assertSame(4, $items->count());
        $this->assertSame('+2250707070707', $items[0]['data']['recipient_phone']);
        $this->assertArrayHasKey('external_ref', $items[0]['errors']);  // doublon bloquant
        $this->assertArrayHasKey('recipient_phone', $items[2]['errors']);
        $this->assertArrayHasKey('destination_commune', $items[2]['errors']);
        $this->assertArrayHasKey('weight_g', $items[2]['errors']);
        $this->assertArrayHasKey('recipient_phone', $items[3]['warnings']); // doublon probable : simple avertissement
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/quote", ['service' => 'standard'])->assertStatus(422)->assertJsonPath('error.code', 'batch_invalid');
        // corrections
        $this->bt($tok)->deleteJson("/api/v1/merchant/batches/$b/lines/3")->assertOk();
        $this->bt($tok)->putJson("/api/v1/merchant/batches/$b/lines/2", $this->line(['external_ref' => 'CMD-2', 'destination_label' => 'Marcory Résidentiel', 'recipient_phone' => '0505050505', 'weight_g' => 800]))->assertOk();
        $q = $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/quote", ['service' => 'express'])->assertStatus(422)->assertJsonPath('error.code', 'service_not_allowed');
        $q = $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/quote", ['service' => 'standard'])->assertOk();
        $lines = collect($q->json('data.items'));
        $this->assertSame(3, $lines->where('status', 'ready')->count());
        $this->assertSame($lines->sum('price_xof'), $q->json('data.quote.total_xof'));
        $this->assertSame($q->json('data.total_xof'), $q->json('data.quote.total_xof'));
        $this->assertSame(5000, $q->json('data.quote.cod_total_xof'));
        $ver = $q->json('data.quote_version');

        // créneau : capacité 1 sur 09:00, déjà pris par un autre lot
        $date = now('Africa/Abidjan')->addDays(2)->toDateString();
        $slots = $this->bt($tok)->getJson("/api/v1/merchant/slots?carrier={$c->public_id}&date=$date")->assertOk();
        $this->assertTrue($slots->json('slots.0.available'));
        $other = $this->batch($tok, $c);
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$other/lines", ['lines' => [$this->line()]])->assertCreated();
        $ov = $this->bt($tok)->postJson("/api/v1/merchant/batches/$other/quote", ['service' => 'standard'])->assertOk()->json('data.quote_version');
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$other/confirm", ['quote_version' => $ov, 'slot_date' => $date, 'slot_start' => '09:00'])->assertOk();
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/confirm", ['quote_version' => $ver, 'slot_date' => $date, 'slot_start' => '09:00'])->assertStatus(409)->assertJsonPath('error.code', 'slot_full');
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/confirm", ['quote_version' => $ver + 1, 'slot_date' => $date, 'slot_start' => '14:00'])->assertStatus(409)->assertJsonPath('error.code', 'quote_changed');

        // devis expiré
        ShipmentBatch::where('public_id', $b)->update(['quote_expires_at' => now()->subMinute()]);
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/confirm", ['quote_version' => $ver, 'slot_date' => $date, 'slot_start' => '14:00'])->assertStatus(409)->assertJsonPath('error.code', 'quote_expired');
        $ver = $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/quote", ['service' => 'standard'])->assertOk()->json('data.quote_version');

        // confirmation puis rejeu (même clé et nouvelle clé) : mêmes colis
        $h = ['Idempotency-Key' => 'confirm-'.$b];
        $c1 = $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/confirm", ['quote_version' => $ver, 'slot_date' => $date, 'slot_start' => '14:00'], $h)->assertOk();
        $c2 = $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/confirm", ['quote_version' => $ver, 'slot_date' => $date, 'slot_start' => '14:00'], $h)->assertOk();
        $c3 = $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/confirm", ['quote_version' => $ver, 'slot_date' => $date, 'slot_start' => '14:00'])->assertOk();
        $refs = fn ($res) => collect($res->json('data.items'))->pluck('shipment.reference')->all();
        $this->assertSame($refs($c1), $refs($c2));
        $this->assertSame($refs($c1), $refs($c3));
        $this->assertSame(3, Shipment::where('batch_id', ShipmentBatch::where('public_id', $b)->value('id'))->count());
        $s = Shipment::where('batch_id', ShipmentBatch::where('public_id', $b)->value('id'))->first();
        $this->assertSame('CONFIRMED', $s->status);
        $this->assertSame('invoice', $s->payment_status);
        $this->assertNotNull($s->label_code);
        $this->assertSame('merchant', $s->owner_type);
        $this->assertSame($m->id, $s->owner_id);
        // lot verrouillé
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/lines", ['lines' => [$this->line()]])->assertStatus(409)->assertJsonPath('error.code', 'batch_locked');
        // étiquettes PDF
        $ids = collect($c1->json('data.items'))->pluck('shipment.id')->all();
        $this->bt($tok)->postJson('/api/v1/merchant/labels', ['shipments' => $ids])->assertOk()->assertHeader('content-type', 'application/pdf');
        // suivi
        $this->bt($tok)->getJson('/api/v1/merchant/shipments?status=waiting')->assertOk()->assertJsonPath('meta.total', 4);
        $this->bt($tok)->getJson('/api/v1/merchant/shipments/'.$s->public_id)->assertOk()->assertJsonPath('data.reference', $s->reference);
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/missions/'.$s->public_id)->assertOk();
    }

    public function test_prepaid_without_payment_provider_and_credit_limit(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok] = $this->onboard($c, $admin, 'prepaid', 0);
        $b = $this->batch($tok, $c);
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/lines", ['lines' => [$this->line()]])->assertCreated();
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/quote", ['service' => 'standard'])->assertStatus(422)->assertJsonPath('error.code', 'payment_unavailable');
        $q = $this->bt($tok)->postJson('/api/v1/merchant/shipments/quote', ['carrier' => $c->public_id, 'service' => 'standard', 'pickup_label' => 'Boutique', 'pickup_commune' => 'Cocody',
            'recipient_name' => 'Koffi', 'recipient_phone' => '0707070707', 'destination_label' => 'Marcory', 'destination_commune' => 'Marcory', 'weight_g' => 1000])->assertOk();
        $this->assertSame('payment_unavailable', $q->json('data.billing_error.code'));

        [$c2, $a2] = $this->setupCarrier();
        [$tok2] = $this->onboard($c2, $a2, 'invoice', 1000);
        $b2 = $this->batch($tok2, $c2);
        $this->bt($tok2)->postJson("/api/v1/merchant/batches/$b2/lines", ['lines' => [$this->line()]])->assertCreated();
        $this->bt($tok2)->postJson("/api/v1/merchant/batches/$b2/quote", ['service' => 'standard'])->assertStatus(422)->assertJsonPath('error.code', 'credit_limit');
    }

    public function test_single_shipment_quote_and_replay(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok] = $this->onboard($c, $admin);
        $body = ['carrier' => $c->public_id, 'service' => 'standard', 'pickup_label' => 'Boutique', 'pickup_commune' => 'Cocody', 'recipient_name' => 'Koffi', 'recipient_phone' => '0707070707',
            'destination_label' => 'Marcory Zone 4', 'destination_commune' => 'Marcory', 'weight_g' => 1000, 'cod_amount_xof' => 10000];
        $this->bt($tok)->postJson('/api/v1/merchant/shipments/quote', ['cod_amount_xof' => 90000] + $body)->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['cod_amount_xof']]]);
        $q = $this->bt($tok)->postJson('/api/v1/merchant/shipments/quote', $body)->assertOk()->assertJsonPath('data.billing_mode', 'invoice')->assertJsonPath('data.cod.fee_xof', 100);
        $qid = $q->json('data.quote_id');
        $s1 = $this->bt($tok)->postJson('/api/v1/merchant/shipments', $body + ['quote_id' => $qid])->assertCreated()->json('data.reference');
        $s2 = $this->bt($tok)->postJson('/api/v1/merchant/shipments', $body + ['quote_id' => $qid])->assertCreated()->json('data.reference');
        $this->assertSame($s1, $s2);
        $this->bt($tok)->postJson('/api/v1/merchant/shipments', ['weight_g' => 5000] + $body + ['quote_id' => $qid])->assertStatus(409)->assertJsonPath('error.code', 'quote_mismatch');
        $this->assertSame($q->json('data.total_xof'), (int) Shipment::where('reference', $s1)->value('price_xof'));
        // brouillon
        $d = $this->bt($tok)->postJson('/api/v1/merchant/drafts', ['data' => $body])->assertCreated()->json('data.id');
        $this->bt($tok)->getJson('/api/v1/merchant/drafts')->assertOk()->assertJsonCount(1, 'data');
        $this->bt($tok)->deleteJson("/api/v1/merchant/drafts/$d")->assertOk();
    }

    public function test_isolation_between_merchants(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$t1] = $this->onboard($c, $admin);
        [$t2] = $this->onboard($c, $admin);
        $b = $this->batch($t1, $c);
        $this->bt($t1)->postJson("/api/v1/merchant/batches/$b/lines", ['lines' => [$this->line()]])->assertCreated();
        $this->bt($t2)->getJson("/api/v1/merchant/batches/$b")->assertStatus(404);
        $this->bt($t2)->postJson("/api/v1/merchant/batches/$b/quote", ['service' => 'standard'])->assertStatus(404);
        $this->bt($t2)->deleteJson("/api/v1/merchant/batches/$b/lines/1")->assertStatus(404);
        $this->bt($t2)->getJson('/api/v1/merchant/batches')->assertOk()->assertJsonPath('meta.total', 0);
        $s = $this->shipment($c, 'standard', [], 'merchant', MerchantOrganization::latest('id')->skip(1)->value('id'), 'invoice');
        $this->bt($t2)->getJson('/api/v1/merchant/shipments/'.$s->public_id)->assertStatus(404);
        $this->bt($t2)->postJson('/api/v1/merchant/labels', ['shipments' => [$s->public_id]])->assertStatus(404);
        $this->bt($t1)->getJson('/api/v1/merchant/shipments/'.$s->public_id)->assertOk();
        // transporteur sans relation
        $c3 = $this->company();
        $this->bt($t1)->postJson('/api/v1/merchant/batches', ['carrier' => $c3->public_id, 'name' => 'x', 'pickup_label' => 'x', 'pickup_commune' => 'Cocody'])->assertStatus(404);
    }

    // ---------- B12 équipe et rôles ----------
    public function test_team_roles_invitations_and_permissions(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok, $m, , $owner] = $this->onboard($c, $admin);
        $link = $this->bt($tok)->postJson('/api/v1/merchant/team/invitations', ['email' => 'emp'.uniqid().'@test.local', 'name' => 'Employé', 'role' => 'merchant_shipper'])->assertCreated()->json('data.link');
        $this->bt(null)->getJson('/api/v1/invitations/'.basename($link))->assertOk()->assertJsonPath('scope', 'merchant');
        $this->bt(null)->postJson('/api/v1/invitations/'.basename($link).'/accept', ['name' => 'Employé', 'password' => 'Employe-Passw0rd!', 'password_confirmation' => 'Employe-Passw0rd!'])->assertOk()->assertJsonPath('scope', 'merchant');
        $emp = User::where('email', Invitation::latest('id')->value('email'))->first();
        $et = $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $emp->email, 'password' => 'Employe-Passw0rd!'])->assertOk()->assertJsonPath('step', 'ok')->json('token.value');
        // employé expédition : pas de fonds, pas de compte de versement, pas d'équipe
        $this->bt($et)->getJson('/api/v1/merchant/dashboard')->assertOk();
        $this->bt($et)->getJson('/api/v1/merchant/payouts')->assertStatus(403);
        $this->bt($et)->postJson('/api/v1/merchant/payout-account/code')->assertStatus(403);
        $this->bt($et)->putJson('/api/v1/merchant/payout-account', ['method' => 'wave', 'holder' => 'Pirate', 'account' => '+2250700000009', 'code' => '123456'])->assertStatus(403);
        $this->bt($et)->postJson('/api/v1/merchant/team/invitations', ['email' => 'x@test.local', 'role' => 'merchant_owner'])->assertStatus(403);
        $this->bt($et)->getJson('/api/v1/merchant/invoices')->assertStatus(403);
        $this->bt($et)->postJson('/api/v1/merchant/onboarding/organization', ['name' => 'Hack', 'activity' => 'x', 'city' => 'x', 'address' => 'x', 'contact_name' => 'x', 'contact_email' => 'x@test.local', 'contact_phone' => '+2250101010101', 'carriers' => [$c->public_id]])->assertStatus(403);
        $this->assertSame(0, PayoutAccount::where(['owner_type' => 'merchant', 'owner_id' => $m->id])->count());
        // propriétaire : dernier propriétaire protégé, pas d'auto-révocation
        $this->bt($tok)->deleteJson('/api/v1/merchant/team/members/'.$owner->public_id)->assertStatus(409)->assertJsonPath('error.code', 'self_revoke');
        $this->bt($tok)->putJson('/api/v1/merchant/team/members/'.$owner->public_id, ['role' => 'merchant_shipper'])->assertStatus(409)->assertJsonPath('error.code', 'last_owner');
        $this->bt($tok)->putJson('/api/v1/merchant/team/members/'.$emp->public_id, ['role' => 'merchant_accountant'])->assertOk();
        $this->bt($et)->getJson('/api/v1/merchant/payouts')->assertOk();
        $this->bt($et)->postJson('/api/v1/merchant/batches', ['carrier' => $c->public_id, 'name' => 'x', 'pickup_label' => 'x', 'pickup_commune' => 'Cocody'])->assertStatus(403);
        // révocation : jeton invalidé immédiatement
        $this->bt($tok)->deleteJson('/api/v1/merchant/team/members/'.$emp->public_id)->assertOk();
        $this->bt($et)->getJson('/api/v1/merchant/me')->assertStatus(401);
        // invitation expirée refusée
        $l2 = $this->bt($tok)->postJson('/api/v1/merchant/team/invitations', ['email' => 'late'.uniqid().'@test.local', 'role' => 'merchant_shipper'])->assertCreated()->json('data.link');
        Invitation::latest('id')->first()->update(['expires_at' => now()->subMinute()]);
        $this->bt(null)->postJson('/api/v1/invitations/'.basename($l2).'/accept', ['name' => 'Tard', 'password' => 'Employe-Passw0rd!', 'password_confirmation' => 'Employe-Passw0rd!'])->assertStatus(410);
        // propriétaire : changement de compte de versement par code
        $this->bt($tok)->postJson('/api/v1/merchant/payout-account/code')->assertOk();
        $this->bt($tok)->putJson('/api/v1/merchant/payout-account', ['method' => 'wave', 'holder' => 'Awa', 'account' => '+2250700000001', 'code' => $this->lastCode()])->assertOk();
        $this->assertNull(PayoutAccount::where(['owner_type' => 'merchant', 'owner_id' => $m->id, 'active' => true])->value('verified_at'));
    }

    // ---------- B13–B16 factures ----------
    public function test_invoice_snapshot_and_no_payment_without_provider(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok, $m] = $this->onboard($c, $admin);
        $b = $this->batch($tok, $c);
        $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/lines", ['lines' => [$this->line(), $this->line()]])->assertCreated();
        $v = $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/quote", ['service' => 'standard'])->assertOk()->json('data.quote_version');
        $total = $this->bt($tok)->postJson("/api/v1/merchant/batches/$b/confirm", ['quote_version' => $v, 'slot_date' => now('Africa/Abidjan')->addDays(2)->toDateString(), 'slot_start' => '14:00'])->assertOk()->json('data.total_xof');
        $bv = $this->bt($tok)->getJson('/api/v1/merchant/billing')->assertOk()->json('data.version');
        $this->bt($tok)->putJson('/api/v1/merchant/billing', ['billing_name' => 'Ancienne Raison', 'billing_address' => 'Plateau', 'billing_email' => 'compta@test.local', 'billing_contact' => 'Awa', 'billing_phone' => '+2250101010101', 'version' => $bv])->assertOk();
        $inv = MerchantBilling::issue($c->id, $m->id, now()->startOfMonth(), now()->endOfMonth());
        $this->assertSame($total, (int) $inv->amount_xof);
        $this->assertSame((int) $inv->amount_xof, (int) \App\Support\Ledger::balance(MerchantBilling::receivable($c->id, $m->id)));
        $bv = $this->bt($tok)->getJson('/api/v1/merchant/billing')->json('data.version');
        $this->bt($tok)->putJson('/api/v1/merchant/billing', ['billing_name' => 'Nouvelle Raison', 'billing_address' => 'Cocody', 'billing_email' => 'compta@test.local', 'billing_contact' => 'Awa', 'billing_phone' => '+2250101010101', 'version' => $bv])->assertOk();
        $this->bt($tok)->putJson('/api/v1/merchant/billing', ['billing_name' => 'Conflit', 'billing_address' => 'Cocody', 'billing_email' => 'compta@test.local', 'billing_contact' => 'Awa', 'billing_phone' => '+2250101010101', 'version' => $bv])->assertStatus(409);
        $show = $this->bt($tok)->getJson('/api/v1/merchant/invoices/'.$inv->public_id)->assertOk();
        $this->assertSame('Ancienne Raison', $show->json('data.billing.name'));
        $this->bt($tok)->get('/api/v1/merchant/invoices/'.$inv->public_id.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        // retour navigateur seul : la facture reste due
        $this->bt($tok)->postJson('/api/v1/merchant/invoices/'.$inv->public_id.'/pay', ['return' => 'success'])->assertStatus(409)->assertJsonPath('error.code', 'payment_unavailable');
        $this->assertSame('issued', $inv->fresh()->status);
        $this->bt($tok)->get('/api/v1/merchant/invoices/'.$inv->public_id.'/receipt')->assertStatus(409);
        // facture idempotente sur la période
        $this->assertSame(1, MerchantInvoice::where('merchant_id', $m->id)->count());
        MerchantBilling::issue($c->id, $m->id, now()->startOfMonth(), now()->endOfMonth());
        $this->assertSame(1, MerchantInvoice::where('merchant_id', $m->id)->count());
        // règlement enregistré par le transporteur
        $rel = (fn () => MerchantRelation::where(['company_id' => $c->id, 'merchant_id' => $m->id])->first())();
        $disp = $this->member($c, 'dispatcher');
        $this->asTenant($disp, $c)->post("/api/v1/tenant/merchants/{$rel->public_id}/invoices/{$inv->public_id}/payment", ['reference' => 'VIR-2026-001', 'proof' => UploadedFile::fake()->create('preuve.pdf', 20, 'application/pdf'), 'confirm' => true], ['Accept' => 'application/json'])->assertStatus(403);
        $this->asTenant($admin, $c)->getJson("/api/v1/tenant/merchants/{$rel->public_id}")->assertOk()->assertJsonPath('data.invoices.0.number', $inv->number)->assertJsonPath('data.documents.0.type', 'registry');
        $doc = $this->asTenant($admin, $c)->getJson("/api/v1/tenant/merchants/{$rel->public_id}")->json('data.documents.0.id');
        $this->asTenant($admin, $c)->get("/api/v1/tenant/merchants/{$rel->public_id}/documents/$doc")->assertOk();
        $this->asTenant($admin, $c)->get("/api/v1/tenant/merchants/{$rel->public_id}/invoices/{$inv->public_id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->asTenant($admin, $c)->post("/api/v1/tenant/merchants/{$rel->public_id}/invoices/{$inv->public_id}/payment", ['reference' => 'VIR-2026-001', 'proof' => UploadedFile::fake()->create('preuve.pdf', 20, 'application/pdf'), 'confirm' => true], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->asTenant($admin, $c)->post("/api/v1/tenant/merchants/{$rel->public_id}/invoices/{$inv->public_id}/payment", ['reference' => 'VIR-2026-002', 'proof' => UploadedFile::fake()->create('preuve.pdf', 20, 'application/pdf'), 'confirm' => true], ['Accept' => 'application/json'])->assertStatus(409);
        // une autre entreprise ne voit pas la facture
        $cx = $this->company();
        $this->asTenant($this->member($cx), $cx)->get("/api/v1/tenant/merchants/{$rel->public_id}/invoices/{$inv->public_id}/pdf")->assertStatus(404);
        $this->assertSame('paid', $inv->fresh()->status);
        $this->assertSame(0, (int) \App\Support\Ledger::balance(MerchantBilling::receivable($c->id, $m->id)));
        $this->bt($tok)->get('/api/v1/merchant/invoices/'.$inv->public_id.'/receipt')->assertOk();
        $this->bt($tok)->getJson('/api/v1/merchant/expenses')->assertOk();
    }

    // ---------- B21–B23 COD et reversements ----------
    public function test_cod_states_and_payout_request(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok, $m] = $this->onboard($c, $admin);
        $this->bt($tok)->postJson('/api/v1/merchant/payouts', ['carrier' => $c->public_id, 'confirm' => true])->assertStatus(422)->assertJsonPath('error.code', 'insufficient_funds');
        $s = $this->shipment($c, 'standard', ['details' => ['cod_amount_xof' => 10000]], 'merchant', $m->id, 'invoice');
        $this->bt($tok)->getJson('/api/v1/merchant/cod')->assertOk()->assertJsonPath('kpis.expected_xof', 10000);
        // collecte → livraison par le livreur, encaissement, remise et rapprochement via les services utilisés par L et D
        $cp = $this->courier($c, $admin);
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/missions/'.$s->public_id.'/assign', ['courier' => $cp->public_id, 'version' => $s->fresh()->version])->assertOk();
        $s = $s->fresh();
        foreach (['start_pickup', 'arrive_pickup'] as $a) {
            ShipmentFlow::courierAction($s, $cp, $a);
        }
        ShipmentFlow::courierAction($s, $cp, 'collect', ['code' => $s->reference, 'photo' => \Illuminate\Http\UploadedFile::fake()->image('colis.jpg')]);
        ShipmentFlow::courierAction($s, $cp, 'start_dropoff');
        ShipmentFlow::courierAction($s, $cp, 'deliver', ['photo' => UploadedFile::fake()->image('p.jpg'), 'cod_collected_xof' => 10000, 'cod_method' => 'cash']);
        $cod = CodCollection::where('shipment_id', $s->id)->firstOrFail();
        $this->bt($tok)->getJson('/api/v1/merchant/cod?tab=to_reconcile')->assertOk()->assertJsonFragment(['reference' => $s->reference]);
        $acc = $this->member($c, 'accountant');
        $this->asTenant($acc, $c)->postJson("/api/v1/tenant/cod/{$cod->public_id}/actions", ['action' => 'remit', 'amount_xof' => 10000, 'reference' => 'REM-001', 'confirm' => true])->assertOk();
        $this->asTenant($acc, $c)->postJson("/api/v1/tenant/cod/{$cod->public_id}/actions", ['action' => 'reconcile', 'confirm' => true])->assertOk();
        $this->bt($tok)->getJson('/api/v1/merchant/payouts')->assertOk()->assertJsonPath('carriers.0.requestable_xof', 10000)->assertJsonPath('carriers.0.fee_xof', 100);
        $this->bt($tok)->postJson('/api/v1/merchant/payouts', ['carrier' => $c->public_id, 'confirm' => true])->assertStatus(422)->assertJsonPath('error.code', 'account_missing');
        PayoutAccount::create(['owner_type' => 'merchant', 'owner_id' => $m->id, 'method' => 'wave', 'account_encrypted' => '+2250700000001', 'masked' => '+225 07•••••01', 'active' => true, 'verified_at' => now()]);
        $p = $this->bt($tok)->postJson('/api/v1/merchant/payouts', ['carrier' => $c->public_id, 'confirm' => true])->assertCreated()->assertJsonPath('data.net_xof', 9900);
        $this->bt($tok)->postJson('/api/v1/merchant/payouts', ['carrier' => $c->public_id, 'confirm' => true])->assertStatus(422)->assertJsonPath('error.code', 'insufficient_funds');
        $this->bt($tok)->getJson('/api/v1/merchant/payouts')->assertOk()->assertJsonPath('data.0.reference', $p->json('data.reference'));
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/payouts/merchants')->assertOk()->assertJsonFragment(['reference' => $p->json('data.reference')]);
    }

    // ---------- B24 assistance ----------
    public function test_support_ticket_roundtrip_without_internal_notes(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok, $m] = $this->onboard($c, $admin);
        $s = $this->shipment($c, 'standard', [], 'merchant', $m->id, 'invoice');
        $this->bt($tok)->postJson('/api/v1/merchant/tickets', ['category' => 'shipment', 'subject' => 'Colis en retard', 'body' => 'Où est mon colis ?'])->assertStatus(422);
        $t = $this->bt($tok)->postJson('/api/v1/merchant/tickets', ['category' => 'shipment', 'shipment' => $s->public_id, 'subject' => 'Colis en retard', 'body' => 'Où est mon colis ?'])->assertCreated()->json('data.id');
        $this->asTenant($admin, $c)->getJson('/api/v1/tenant/tickets/'.$t)->assertOk();
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/tickets/'.$t.'/messages', ['body' => 'Note interne secrète', 'internal' => true])->assertSuccessful();
        $this->travel(2)->seconds();
        $this->asTenant($admin, $c)->postJson('/api/v1/tenant/tickets/'.$t.'/messages', ['body' => 'Livraison prévue cet après-midi.'])->assertSuccessful();
        $this->travel(2)->seconds();
        // liste : réponse non lue signalée ; notification « support » créée pour le demandeur
        $this->bt($tok)->getJson('/api/v1/merchant/tickets')->assertOk()->assertJsonPath('data.0.unread', true);
        $this->bt($tok)->getJson('/api/v1/merchant/notifications?type=support')->assertOk()->assertJsonPath('data.0.link', '/assistance/'.$t);
        $show = $this->bt($tok)->getJson('/api/v1/merchant/tickets/'.$t)->assertOk()->assertJsonMissing(['body' => 'Note interne secrète']);
        $this->assertSame('Livraison prévue cet après-midi.', collect($show->json('data.messages'))->last()['body']);
        $this->bt($tok)->getJson('/api/v1/merchant/tickets')->assertOk()->assertJsonPath('data.0.unread', false);
        $this->bt($tok)->postJson('/api/v1/merchant/tickets/'.$t.'/close', ['confirm' => true])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->bt($tok)->postJson('/api/v1/merchant/tickets/'.$t.'/messages', ['body' => 'encore'])->assertStatus(409);
        [$t2] = $this->onboard($c, $admin);
        $this->bt($t2)->getJson('/api/v1/merchant/tickets/'.$t)->assertStatus(404);
    }

    public function test_suspended_merchant_is_read_only(): void
    {
        [$c, $admin] = $this->setupCarrier();
        [$tok, $m] = $this->onboard($c, $admin);
        $m->update(['status' => 'suspended']);
        $this->bt($tok)->getJson('/api/v1/merchant/shipments')->assertOk();
        $this->bt($tok)->postJson('/api/v1/merchant/batches', ['carrier' => $c->public_id, 'name' => 'x', 'pickup_label' => 'x', 'pickup_commune' => 'Cocody'])->assertStatus(403)->assertJsonPath('error.code', 'merchant_suspended');
        $this->bt($tok)->postJson('/api/v1/merchant/notifications/read')->assertOk();
    }
}
