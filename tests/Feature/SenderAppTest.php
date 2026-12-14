<?php

namespace Tests\Feature;

use App\Models\Claim;
use App\Models\InboxNotification;
use App\Models\Membership;
use App\Models\MerchantOrganization;
use App\Models\Proof;
use App\Models\Review;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\ShipmentMessage;
use App\Support\Rbac;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/** Phase C dans l'application Expéditeur : code de remise, messagerie, preuve, avis, reçu, relivraison, retour, réclamation, assistance, carnet, compte. */
class SenderAppTest extends TenantTestCase
{
    use MarketplaceSetup;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    /** Demande créée, acceptée par le livreur au prix proposé ; retourne [demande, envoi, jeton livreur, code de collecte, détail]. */
    private function matched(string $stok, array $over = []): array
    {
        if (! isset($this->net)) {
            $this->network();
            $this->settings();
        }
        [, $ctok] = $this->independent('Ibrahim'.random_int(100, 999), 5.3610, -3.9905);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload($over))->assertCreated()->json('data.id');
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->assertOk()->json('data.0.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.status', 'matched')->json('data');
        $s = Shipment::where('public_id', $d['shipment']['id'])->firstOrFail();

        return [$id, $s, $ctok, $d['shipment']['pickup_code'], $d];
    }

    private function act(string $ctok, Shipment $s, string $a, array $extra = [])
    {
        return $this->bt($ctok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => $a] + $extra, ['Accept' => 'application/json']);
    }

    private function toDropoff(string $ctok, Shipment $s, string $code): void
    {
        $this->act($ctok, $s, 'start_pickup')->assertOk();
        $this->act($ctok, $s, 'collect', ['code' => $code])->assertStatus(422)->assertJsonPath('error.code', 'pickup_photo_required');
        $this->act($ctok, $s, 'collect', ['code' => $code, 'photo' => UploadedFile::fake()->image('colis.jpg')])->assertOk();
        $this->act($ctok, $s, 'start_dropoff')->assertOk();
    }

    public function test_delivery_code_chat_proof_review_receipt(): void
    {
        [$stok, $su] = $this->sender();
        $this->bt($stok)->getJson('/api/v1/sender/config')->assertOk()->assertJsonPath('data.categories.0.value', 'documents');
        [$id, $s, $ctok, $code, $d] = $this->matched($stok, ['require_delivery_code' => true, 'content_category' => 'electronics', 'declared_value_xof' => 150000]);
        $dc = $d['delivery_code'];
        $this->assertMatchesRegularExpression('/^\d{6}$/', $dc);
        $this->assertSame(['electronics', 150000, true], [$d['content']['category'], $d['content']['declared_value_xof'], $d['delivery_code_required']]);
        // code de remise jamais exposé au livreur
        $m = $this->bt($ctok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertOk()->assertJsonPath('data.proof_policy', ['photo', 'otp'])->json('data');
        $this->assertStringNotContainsString($dc, json_encode($m));
        // coordonnées numériques (une chaîne bloquait « Suivre l'itinéraire » dans l'application livreur)
        $this->assertIsFloat($m['pickup']['lat']);
        $this->assertIsFloat($m['dropoff']['lng']);

        // messagerie : expéditeur ↔ livreur, idempotence, lu, notification
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/messages", [])->assertStatus(422)->assertJsonPath('error.code', 'empty_message');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/messages", ['body' => 'Le portail est bleu'], ['Idempotency-Key' => 'msg-key-0001'])->assertCreated();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/messages", ['body' => 'Le portail est bleu'], ['Idempotency-Key' => 'msg-key-0001'])->assertCreated();
        $this->assertSame(1, ShipmentMessage::count());
        $this->bt($ctok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertJsonPath('data.unread_messages', 1);
        $this->bt($ctok)->getJson("/api/v1/courier/missions/{$s->public_id}/messages")->assertOk()->assertJsonPath('data.0.body', 'Le portail est bleu')->assertJsonPath('data.0.mine', false);
        $this->bt($ctok)->post("/api/v1/courier/missions/{$s->public_id}/messages", ['photo' => UploadedFile::fake()->image('repere.jpg')], ['Accept' => 'application/json'])->assertCreated();
        $msgs = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/messages")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.read_at', fn ($v) => $v !== null)->json('data');
        $this->bt($stok)->get("/api/v1/sender/requests/$id/messages/{$msgs[1]['id']}/attachment")->assertOk();
        $this->assertTrue(InboxNotification::where(['user_id' => $su->id, 'type' => 'message', 'link' => 's:/demandes/'.$id])->exists());
        // un autre expéditeur ne lit pas la conversation
        [$other] = $this->sender();
        $this->bt($other)->getJson("/api/v1/sender/requests/$id/messages")->assertNotFound();

        // remise : code exigé
        $this->toDropoff($ctok, $s, $code);
        $this->act($ctok, $s, 'deliver', ['photo' => UploadedFile::fake()->image('r.jpg'), 'otp' => '000000'])->assertStatus(422)->assertJsonPath('error.code', 'bad_otp');
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id/receipt")->assertStatus(422)->assertJsonPath('error.code', 'not_paid');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/review", ['rating' => 5])->assertStatus(422)->assertJsonPath('error.code', 'not_delivered');
        $this->act($ctok, $s, 'deliver', ['photo' => UploadedFile::fake()->image('r.jpg'), 'otp' => $dc])->assertOk()->assertJsonPath('data.status', 'DELIVERED');

        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.delivery_code', null)->assertJsonPath('data.after_sale.can_review', true)
            ->assertJsonPath('data.after_sale.receipt_available', true)->json('data');
        $photo = collect($d['after_sale']['proofs'])->first(fn ($p) => $p['type'] === 'photo' && $p['stage'] === 'delivery');
        $this->assertNotNull($photo);
        // photo du colis prise à la collecte : visible par l'expéditeur
        $pk = collect($d['after_sale']['proofs'])->first(fn ($p) => $p['type'] === 'photo' && $p['stage'] === 'pickup');
        $this->assertTrue($pk['has_file']);
        $this->bt($stok)->get("/api/v1/sender/requests/$id/proofs/{$pk['id']}")->assertOk();
        $this->assertTrue(collect($d['after_sale']['proofs'])->contains('type', 'otp'));
        $this->bt($stok)->get("/api/v1/sender/requests/$id/proofs/{$photo['id']}")->assertOk();
        $pickupProof = Proof::where(['shipment_id' => $s->id, 'stage' => 'pickup', 'type' => 'code'])->first();
        $this->bt($stok)->get("/api/v1/sender/requests/$id/proofs/{$pickupProof->public_id}")->assertNotFound();

        // avis unique, note du livreur recalculée
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/review", ['rating' => 4, 'tags' => ['punctuality', 'care'], 'comment' => 'Rapide'])->assertCreated();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/review", ['rating' => 1])->assertStatus(409)->assertJsonPath('error.code', 'already_reviewed');
        $this->assertSame('Ponctualité · Soin'."\n".'Rapide', Review::first()->comment);
        $this->assertSame(400, $s->courier->fresh()->rating_x100);

        // reçu PDF réel
        $pdf = $this->bt($stok)->get("/api/v1/sender/requests/$id/receipt")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // historique : onglets et recherche
        $this->bt($stok)->getJson('/api/v1/sender/requests?tab=done')->assertJsonCount(1, 'data')->assertJsonPath('data.0.shipment_reference', $s->reference);
        $this->bt($stok)->getJson('/api/v1/sender/requests?tab=active')->assertJsonCount(0, 'data');
        $this->bt($stok)->getJson('/api/v1/sender/requests?q='.$s->reference)->assertJsonCount(1, 'data');
        $this->bt($stok)->getJson('/api/v1/sender/requests?q=introuvable')->assertJsonCount(0, 'data');
    }

    public function test_failed_attempt_retry_then_return_claim_and_support(): void
    {
        [$stok, $su] = $this->sender();
        [$id, $s, $ctok, $code] = $this->matched($stok);
        $this->toDropoff($ctok, $s, $code);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/attempt", ['decision' => 'return'])->assertStatus(409);
        $this->act($ctok, $s, 'fail_attempt', ['reason' => 'Destinataire absent'])->assertOk()->assertJsonPath('data.status', 'FAILED_ATTEMPT');
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.after_sale.failed_attempt.reason', 'Destinataire absent')->json('data');
        $this->assertTrue(InboxNotification::where(['user_id' => $su->id, 'type' => 'incident'])->where('title', 'like', '%échec%')->exists());
        // relivraison : créneau obligatoire et futur
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/attempt", ['decision' => 'retry'])->assertStatus(422);
        $slot = now()->addDay()->setTime(10, 0)->toIso8601String();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/attempt", ['decision' => 'retry', 'slot' => $slot, 'note' => 'Appeler avant'])->assertOk()->assertJsonPath('data.shipment.status', 'RESCHEDULED');
        $this->bt($ctok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertJsonPath('data.actions', ['start_dropoff']);
        // deuxième échec puis retour à l'expéditeur avec preuve
        $this->act($ctok, $s, 'start_dropoff')->assertOk();
        $this->act($ctok, $s, 'fail_attempt', ['reason' => 'Adresse inaccessible'])->assertOk();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/attempt", ['decision' => 'return'])->assertOk()->assertJsonPath('data.shipment.status', 'RETURN_PENDING');
        $this->bt($ctok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertJsonPath('data.returning', true)->assertJsonPath('data.actions', ['start_return']);
        $this->act($ctok, $s, 'start_return')->assertOk();
        $this->act($ctok, $s, 'complete_return')->assertStatus(422)->assertJsonPath('error.code', 'proof_required');
        $this->act($ctok, $s, 'complete_return', ['photo' => UploadedFile::fake()->image('retour.jpg')])->assertOk()->assertJsonPath('data.status', 'RETURNED')->assertJsonPath('data.active', false);
        $this->assertTrue(Proof::where(['shipment_id' => $s->id, 'stage' => 'return'])->exists());
        $this->bt($stok)->getJson('/api/v1/sender/requests?tab=done')->assertJsonCount(1, 'data');

        // réclamation : une seule, pièces privées, décision visible
        $this->bt($stok)->post('/api/v1/sender/claims', ['request' => $id, 'reason' => 'damaged', 'description' => 'Carton écrasé au retour', 'amount_requested_xof' => 5000,
            'files' => [UploadedFile::fake()->image('carton.jpg')]], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'open');
        $this->bt($stok)->postJson('/api/v1/sender/claims', ['request' => $id, 'reason' => 'lost', 'description' => 'Deuxième essai de réclamation', 'amount_requested_xof' => 1])->assertStatus(409);
        $c = Claim::firstOrFail();
        $this->assertSame([$this->net->id, 'customer', $su->id], [$c->company_id, $c->owner_type, $c->owner_id]);
        $this->bt($stok)->get("/api/v1/sender/files/claim/{$c->public_id}/0")->assertOk();
        $this->asTenant($this->owner, $this->net)->getJson('/api/v1/tenant/claims')->assertOk()->assertJsonPath('data.0.reference', $c->reference);
        $this->asTenant($this->owner, $this->net)->postJson("/api/v1/tenant/claims/{$c->public_id}/actions", ['action' => 'request_info', 'body' => 'Merci de joindre une photo du contenu'])->assertOk();
        $this->bt($stok)->getJson("/api/v1/sender/claims/{$c->public_id}")->assertJsonPath('data.status', 'awaiting_info')->assertJsonPath('data.events.1.body', 'Merci de joindre une photo du contenu');
        $this->assertTrue(InboxNotification::where(['user_id' => $su->id, 'type' => 'claim', 'link' => 's:/reclamations/'.$c->public_id])->exists());
        $this->bt($stok)->post("/api/v1/sender/claims/{$c->public_id}/info", ['body' => 'Voici', 'files' => [UploadedFile::fake()->image('contenu.jpg')]], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'open');
        [$other] = $this->sender();
        $this->bt($other)->getJson("/api/v1/sender/claims/{$c->public_id}")->assertNotFound();

        // assistance : ticket lié au colis, réponse plateforme notifiée, clôture
        $t = $this->bt($stok)->postJson('/api/v1/sender/tickets', ['subject' => 'Retour du colis', 'body' => 'Quand puis-je récupérer mon colis ?', 'request' => $id], ['Idempotency-Key' => 'ticket-key-0001'])->assertCreated()->json('data');
        $this->bt($stok)->postJson('/api/v1/sender/tickets', ['subject' => 'Retour du colis', 'body' => 'Quand puis-je récupérer mon colis ?', 'request' => $id], ['Idempotency-Key' => 'ticket-key-0001'])->assertCreated()->assertJsonPath('data.id', $t['id']);
        $this->as($this->owner)->postJson("/api/v1/platform/tickets/{$t['id']}/messages", ['body' => 'Le livreur vous a remis le colis.'])->assertOk();
        $this->as($this->owner)->postJson("/api/v1/platform/tickets/{$t['id']}/messages", ['body' => 'Note interne', 'internal' => true])->assertOk();
        $this->bt($stok)->getJson("/api/v1/sender/tickets/{$t['id']}")->assertOk()->assertJsonCount(2, 'data.messages')->assertJsonPath('data.messages.1.side', 'agent');
        $this->assertTrue(InboxNotification::where(['user_id' => $su->id, 'type' => 'ticket', 'link' => 's:/aide/discussions/'.$t['id']])->exists());
        $this->bt($stok)->postJson("/api/v1/sender/tickets/{$t['id']}/close")->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->bt($other)->getJson("/api/v1/sender/tickets/{$t['id']}")->assertNotFound();

        // notifications : filtres, lecture, suppression
        $n = $this->bt($stok)->getJson('/api/v1/sender/notifications?filter=deliveries')->assertOk()->json();
        $this->assertGreaterThan(0, $n['unread']);
        $this->bt($stok)->postJson('/api/v1/sender/notifications/read')->assertOk();
        $this->bt($stok)->getJson('/api/v1/sender/notifications')->assertJsonPath('unread', 0);
        $this->bt($stok)->deleteJson('/api/v1/sender/notifications/'.$n['data'][0]['id'])->assertOk();
    }

    public function test_sender_space_login_ignores_organizations_and_gives_long_token(): void
    {
        [, $u] = $this->sender();
        $org = MerchantOrganization::create(['name' => 'Boutique test', 'status' => 'approved', 'city' => 'Abidjan']);
        Rbac::syncMerchant($org->id);
        Membership::create(['user_id' => $u->id, 'scope' => 'merchant', 'scope_id' => $org->id, 'status' => 'active',
            'role_id' => Role::where(['scope' => 'merchant', 'scope_id' => $org->id, 'key' => 'merchant_owner'])->value('id')]);
        // sans espace : l'organisation est proposée ; avec space=sender : espace personnel
        $this->assertNotSame('personal', $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $u->email, 'password' => 'Sender-Passw0rd1'])->assertOk()->json('step'));
        $r = $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $u->email, 'password' => 'Sender-Passw0rd1', 'space' => 'sender'])->assertOk()->assertJsonPath('step', 'personal');
        // application mobile : fenêtre d'inactivité glissante (90 j par défaut), renouvelée à l'usage
        $this->assertTrue(Carbon::parse($r->json('token.expires_at'))->gt(now()->addDays(80)));
        $this->bt($r->json('token.value'))->getJson('/api/v1/sender/profile')->assertOk()->assertJsonPath('data.email', $u->email);
        $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $u->email, 'password' => 'Sender-Passw0rd1', 'space' => 'admin'])->assertStatus(422);
    }

    public function test_address_book_recipients_and_account(): void
    {
        [$stok, $su] = $this->sender();
        $a1 = $this->bt($stok)->postJson('/api/v1/sender/addresses', ['label' => 'Domicile', 'commune' => 'Cocody', 'address' => 'Riviera 2', 'phone' => '+225 01 02 03 04 05'])->assertCreated()->assertJsonPath('data.is_default', true)->json('data.id');
        $this->bt($stok)->postJson('/api/v1/sender/addresses', ['label' => 'Travail', 'commune' => 'Plateau', 'address' => 'Avenue Chardy', 'phone' => '0102'])->assertStatus(422);
        $a2 = $this->bt($stok)->postJson('/api/v1/sender/addresses', ['label' => 'Travail', 'commune' => 'Plateau', 'address' => 'Avenue Chardy', 'is_default' => true])->assertCreated()->json('data.id');
        $this->bt($stok)->getJson('/api/v1/sender/addresses')->assertJsonPath('data.0.id', $a2)->assertJsonPath('data.1.is_default', false);
        $this->bt($stok)->deleteJson("/api/v1/sender/addresses/$a2")->assertOk();
        $this->bt($stok)->getJson('/api/v1/sender/addresses')->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_default', true);
        $r1 = $this->bt($stok)->postJson('/api/v1/sender/recipients', ['first_name' => 'Moussa', 'last_name' => 'Diallo', 'phone' => '+2250708090807', 'commune' => 'Marcory'])->assertCreated()
            ->assertJsonPath('data.phone_masked', '+22507 •• •• 07')->json('data.id');
        $this->bt($stok)->putJson("/api/v1/sender/recipients/$r1", ['first_name' => 'Moussa', 'phone' => '+2250708090808'])->assertOk()->assertJsonPath('data.phone', '+2250708090808');
        $this->bt($stok)->getJson('/api/v1/sender/recipients?q=mous')->assertJsonCount(1, 'data');
        [$other] = $this->sender();
        $this->bt($other)->getJson('/api/v1/sender/recipients')->assertJsonCount(0, 'data');
        $this->bt($other)->putJson("/api/v1/sender/recipients/$r1", ['first_name' => 'X', 'phone' => '+2250708090808'])->assertNotFound();
        $this->bt($other)->deleteJson("/api/v1/sender/addresses/$a1")->assertNotFound();

        // profil : changement de numéro confirmé par le mot de passe
        $this->bt($stok)->getJson('/api/v1/sender/profile')->assertOk()->assertJsonPath('data.first_name', 'Aya')->assertJsonPath('data.counts.addresses', 1);
        $this->bt($stok)->putJson('/api/v1/sender/profile', ['first_name' => 'Aya', 'last_name' => 'Kouamé', 'phone' => '+2250102030499'])->assertStatus(422)->assertJsonPath('error.fields.current_password.0', 'Confirmez le changement de numéro avec votre mot de passe.');
        $this->bt($stok)->putJson('/api/v1/sender/profile', ['first_name' => 'Aya', 'last_name' => 'Kouamé', 'phone' => '+2250102030499', 'current_password' => 'Sender-Passw0rd1'])->assertOk()->assertJsonPath('data.name', 'Aya Kouamé');
        $this->bt($stok)->putJson('/api/v1/sender/preferences', ['email_updates' => false])->assertOk()->assertJsonPath('data.preferences.email_updates', false);
        // mot de passe : autres sessions révoquées
        $second = $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $su->email, 'password' => 'Sender-Passw0rd1'])->assertOk()->json('token.value');
        $this->bt($stok)->postJson('/api/v1/sender/password', ['current_password' => 'mauvais', 'password' => 'Nouveau-Passw0rd2', 'password_confirmation' => 'Nouveau-Passw0rd2'])->assertStatus(422);
        $this->bt($stok)->postJson('/api/v1/sender/password', ['current_password' => 'Sender-Passw0rd1', 'password' => 'Nouveau-Passw0rd2', 'password_confirmation' => 'Nouveau-Passw0rd2'])->assertOk();
        $this->bt($second)->getJson('/api/v1/sender/profile')->assertStatus(401);
        $this->bt($stok)->getJson('/api/v1/sender/profile')->assertOk();
        // suppression : demande traitée par l'assistance, une seule fois
        $this->bt($stok)->postJson('/api/v1/sender/account/delete', ['current_password' => 'Sender-Passw0rd1'])->assertStatus(422);
        $ref = $this->bt($stok)->postJson('/api/v1/sender/account/delete', ['current_password' => 'Nouveau-Passw0rd2'])->assertOk()->json('data.ticket');
        $this->bt($stok)->postJson('/api/v1/sender/account/delete', ['current_password' => 'Nouveau-Passw0rd2'])->assertOk()->assertJsonPath('data.ticket', $ref);
    }
}
