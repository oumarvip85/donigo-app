<?php

namespace Tests\Feature;

use App\Mail\VerificationCodeMail;
use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\DeliveryRequest;
use App\Models\InboxNotification;
use App\Models\RequestOffer;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/** D25–D30 : place de marché (expéditeur particulier, livreurs indépendants et salariés autorisés). */
class MarketplaceTest extends TenantTestCase
{
    private ?string $bearer = null;

    private DeliveryCompany $net;

    private const PICKUP = ['lat' => 5.3600, 'lng' => -3.9900]; // Cocody

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function bt(?string $t): static
    {
        $this->bearer = $t;

        return $this;
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (preg_match('#^/api/v1/(merchant|courier|sender)#', $uri)) {
            $this->app['auth']->forgetGuards();
            if ($this->bearer) {
                $server['HTTP_AUTHORIZATION'] = 'Bearer '.$this->bearer;
            }
        }
        Cache::forget('marketplace:tick');

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    private function code(): string
    {
        return Mail::sent(VerificationCodeMail::class)->last()->code;
    }

    private function settings(array $over = []): void
    {
        $v = $this->as($this->owner)->getJson('/api/v1/platform/settings')->json('sections.marketplace.version');
        $this->as($this->owner)->putJson('/api/v1/platform/settings/marketplace', $over + ['enabled' => true, 'commission_bps' => 1000, 'min_price_xof' => 500, 'wave_size' => 1, 'wave_seconds' => 30,
            'radius_km' => 3, 'radius_step_km' => 5, 'max_radius_km' => 20, 'offer_ttl_seconds' => 60, 'counter_ttl_seconds' => 180, 'gps_stale_minutes' => 5, 'search_minutes' => 20,
            'booking_min_minutes' => 60, 'reminder_minutes' => [60, 15], 'max_active_missions' => 1, 'version' => $v, 'confirm_sensitive' => true])->assertOk();
    }

    private function network(): DeliveryCompany
    {
        $this->as($this->owner)->postJson('/api/v1/platform/marketplace/network', ['trade_name' => 'Réseau Donigo', 'legal_name' => 'Donigo SAS', 'city' => 'Abidjan', 'contact_email' => 'ops@test.local', 'contact_phone' => '+2250700000000'])
            ->assertCreated();

        return $this->net = DeliveryCompany::where('source', 'platform')->firstOrFail();
    }

    /** Livreur indépendant : inscription L02, e-mail, véhicule, pièces, validation par le réseau plateforme. Retourne [profil, jeton]. */
    private function independent(string $first, float $lat, float $lng): array
    {
        $r = $this->bt(null)->postJson('/api/v1/courier/register', ['first_name' => $first, 'last_name' => 'Koné', 'email' => mb_strtolower($first).uniqid().'@test.local', 'phone' => '+22507'.random_int(10000000, 99999999),
            'password' => 'Livreur-Passw0rd1', 'password_confirmation' => 'Livreur-Passw0rd1', 'accept_terms' => true])->assertCreated()->assertJsonPath('me.status', 'pending')->assertJsonPath('me.independent', true);
        $tok = $r->json('token.value');
        $this->bt($tok)->post('/api/v1/courier/documents', ['type' => 'identity', 'file' => UploadedFile::fake()->create('id.pdf', 40, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('error.code', 'email_unverified');
        $this->bt($tok)->postJson('/api/v1/courier/verify', ['code' => $this->code()])->assertOk()->assertJsonPath('me.email_verified', true);
        $this->bt($tok)->putJson('/api/v1/courier/profile', ['vehicle' => 'bike', 'zone' => 'Cocody'])->assertOk()->assertJsonPath('me.missing_documents', ['identity', 'selfie']);
        $this->bt($tok)->post('/api/v1/courier/documents', ['type' => 'identity', 'file' => UploadedFile::fake()->create('id.pdf', 40, 'application/pdf')], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('me.missing_documents', ['selfie']);
        $this->bt($tok)->post('/api/v1/courier/documents', ['type' => 'selfie', 'file' => UploadedFile::fake()->image('visage.jpg', 200, 200)], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('me.missing_documents', []);
        // aucune disponibilité avant validation (D10)
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => true, 'lat' => $lat, 'lng' => $lng])->assertStatus(422)->assertJsonPath('error.code', 'not_approved');
        $cp = CourierProfile::whereHas('user', fn ($w) => $w->where('first_name', $first))->latest('id')->firstOrFail();
        foreach (\App\Models\CourierDocument::where('courier_id', $cp->id)->get() as $doc) {
            $this->asTenant($this->owner, $this->net)->postJson("/api/v1/tenant/couriers/{$cp->public_id}/documents/{$doc->public_id}/review", ['decision' => 'approved'])->assertOk();
        }
        $this->asTenant($this->owner, $this->net)->postJson("/api/v1/tenant/couriers/{$cp->public_id}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.marketplace', true);
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => true])->assertStatus(422);
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => true, 'lat' => $lat, 'lng' => $lng, 'accuracy_m' => 12])->assertOk()->assertJsonPath('me.available', true);

        return [$cp->fresh(), $tok];
    }

    /** Expéditeur particulier (D25) : inscription simple, e-mail vérifié, jeton « sender ». */
    private function sender(): array
    {
        $email = 's'.uniqid().'@test.local';
        $r = $this->bt(null)->postJson('/api/v1/merchant/register', ['first_name' => 'Aya', 'last_name' => 'Traoré', 'email' => $email, 'phone' => '+2250102030405',
            'password' => 'Sender-Passw0rd1', 'password_confirmation' => 'Sender-Passw0rd1', 'accept_terms' => true])->assertCreated();
        $this->bt($r->json('token.value'))->getJson('/api/v1/sender/config')->assertStatus(403);
        $tok = $this->bt($r->json('token.value'))->postJson('/api/v1/merchant/onboarding/verify', ['code' => $this->code()])->assertOk()->assertJsonPath('step', 'personal')->json('token.value');
        $this->bt(null)->postJson('/api/v1/merchant/auth/login', ['email' => $email, 'password' => 'Sender-Passw0rd1'])->assertOk()->assertJsonPath('step', 'personal');

        return [$tok, User::where('email', $email)->first()];
    }

    private function payload(array $over = []): array
    {
        return $over + ['pickup_label' => 'Riviera 2, près de la pharmacie', 'pickup_commune' => 'Cocody', 'pickup_lat' => self::PICKUP['lat'], 'pickup_lng' => self::PICKUP['lng'],
            'pickup_contact' => 'Aya Traoré', 'pickup_phone' => '+225 01 02 03 04 05', 'dropoff_label' => 'Zone 4, rue du marché', 'dropoff_commune' => 'Marcory', 'dropoff_lat' => 5.30, 'dropoff_lng' => -3.98,
            'recipient_name' => 'Moussa Diallo', 'recipient_phone' => '+2250708090807', 'parcel_size' => 'small', 'parcel_description' => 'Documents', 'fragile' => false,
            'proposed_price_xof' => 2000, 'payment_mode' => 'cash_delivery'];
    }

    public function test_on_demand_negotiation_single_winner_tracking_and_settlement(): void
    {
        [$stok, $su] = $this->sender();
        // fermé tant que l'administration n'a pas ouvert la place de marché
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertStatus(409)->assertJsonPath('error.code', 'marketplace_closed');
        $this->bt(null)->postJson('/api/v1/courier/register', ['first_name' => 'X', 'last_name' => 'Y', 'email' => 'x@test.local', 'phone' => '+2250700000001', 'password' => 'Livreur-Passw0rd1',
            'password_confirmation' => 'Livreur-Passw0rd1', 'accept_terms' => true])->assertStatus(409)->assertJsonPath('error.code', 'network_closed');
        $this->network();
        $this->settings();
        [$near, $ntok] = $this->independent('Ibrahim', 5.3610, -3.9905); // ~120 m
        [$far, $ftok] = $this->independent('Kouadio', 5.3900, -3.9900);  // ~3,3 km

        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['proposed_price_xof' => 300]))->assertStatus(422)->assertJsonPath('error.code', 'price_too_low');
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['payment_mode' => 'prepaid']))->assertStatus(422)->assertJsonPath('error.code', 'payment_unavailable');
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->assertJsonPath('data.status', 'searching')->assertJsonPath('data.search.couriers_contacted', 1)->json('data.id');

        // vague 1 : le plus proche seulement ; aucune adresse ni contact avant attribution
        $this->bt($ftok)->getJson('/api/v1/courier/offers')->assertOk()->assertJsonCount(0, 'data');
        $offer = $this->bt($ntok)->getJson('/api/v1/courier/offers')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['Cocody', 'Marcory', 2000, 1800], [$offer['pickup_commune'], $offer['dropoff_commune'], $offer['price_xof'], $offer['net_xof']]);
        $this->assertArrayNotHasKey('pickup_label', $offer);
        $this->assertStringNotContainsString('0102030405', json_encode($offer));
        $this->assertLessThan(300, $offer['distance_to_pickup_m']);

        // contre-offre du plus proche, visible par l'expéditeur
        $this->bt($ntok)->postJson('/api/v1/courier/offers/'.$offer['id'], ['action' => 'counter', 'price_xof' => 1500])->assertStatus(422)->assertJsonPath('error.code', 'counter_too_low');
        $this->bt($ntok)->postJson('/api/v1/courier/offers/'.$offer['id'], ['action' => 'counter', 'price_xof' => 2500])->assertOk();
        $counter = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.counters.0.price_xof', 2500)->assertJsonPath('data.counters.0.courier.name', 'Ibrahim')->json('data.counters.0.id');

        // vague 2 (rayon élargi) : le second livreur reçoit la demande au prix initial et l'accepte
        $this->travel(31)->seconds();
        $foffer = $this->bt($ftok)->getJson('/api/v1/courier/offers')->assertJsonCount(1, 'data')->json('data.0.id');
        $this->bt($ftok)->postJson('/api/v1/courier/offers/'.$foffer, ['action' => 'accept'])->assertOk()->assertJsonPath('status', 'matched');
        // un seul gagnant : la contre-offre ne peut plus être acceptée, ni l'offre reprise
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/counters/$counter/accept")->assertStatus(409);
        $this->bt($ntok)->postJson('/api/v1/courier/offers/'.$offer['id'], ['action' => 'accept'])->assertStatus(409);
        $this->assertSame(1, Shipment::count());

        // suivi : livreur, téléphone, position ; code de collecte
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.status', 'matched')->assertJsonPath('data.agreed_price_xof', 2000)
            ->assertJsonPath('data.courier.name', 'Kouadio Koné')->json('data');
        $this->assertNotNull($d['courier']['phone']);
        $this->assertNotNull($d['courier']['position']);
        $code = $d['shipment']['pickup_code'];
        $s = Shipment::firstOrFail();
        $this->assertSame([$this->net->id, $far->id, 'ASSIGNED'], [$s->company_id, $s->courier_id, $s->status]);

        // mission : contacts visibles du livreur attribué, autres livreurs exclus
        $this->bt($ntok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertNotFound();
        $m = $this->bt($ftok)->getJson("/api/v1/courier/missions/{$s->public_id}")->assertOk()->assertJsonPath('data.pickup.phone', '+2250102030405')->json('data');
        $this->assertStringContainsString('google.com/maps/dir', $m['pickup']['navigation_url']);
        // le code de collecte (6 chiffres) n'est connu que de l'expéditeur
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertStringNotContainsString($code, json_encode($m));
        $this->assertNotSame($s->reference, $code);
        $this->bt($ftok)->postJson('/api/v1/courier/availability', ['available' => false])->assertOk()->assertJsonPath('me.available', false);
        foreach (['start_pickup' => [], 'collect' => ['code' => $s->reference], ] as $a => $extra) {
            $resp = $this->bt($ftok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => $a] + $extra);
            $a === 'collect' ? $resp->assertStatus(422) : $resp->assertOk();
        }
        $this->bt($ftok)->postJson('/api/v1/courier/position', ['lat' => 5.355, 'lng' => -3.989])->assertOk();
        $this->bt($ftok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'collect', 'code' => $code])->assertOk()->assertJsonPath('data.status', 'COLLECTED');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/cancel", ['reason' => 'Changement'])->assertStatus(409)->assertJsonPath('error.code', 'too_late');
        $this->bt($ftok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'start_dropoff'])->assertOk();
        $this->bt($ftok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'deliver'])->assertStatus(422)->assertJsonPath('error.code', 'proof_required');
        $this->bt($ftok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'deliver', 'photo' => UploadedFile::fake()->image('remise.jpg')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.status', 'DELIVERED')
            ->assertJsonPath('data.payment_status', 'paid');
        $e = $this->bt($ftok)->getJson('/api/v1/courier/earnings')->assertOk()->json('data');
        $this->assertSame([1, 2000, 200, 1800, 200], [$e['today']['missions'], $e['today']['gross_xof'], $e['today']['commission_xof'], $e['today']['net_xof'], $e['commission_due_xof']]);
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.shipment.status', 'DELIVERED')->assertJsonPath('data.courier.phone', null);
        $this->assertTrue(InboxNotification::where(['user_id' => $su->id, 'title' => 'Colis livré — '.$s->reference])->exists());
        // isolation : un autre expéditeur ne voit pas la demande
        [$other] = $this->sender();
        $this->bt($other)->getJson("/api/v1/sender/requests/$id")->assertNotFound();
        $this->bt($other)->getJson('/api/v1/sender/requests')->assertJsonCount(0, 'data');
    }

    public function test_counter_accepted_raise_expiry_and_salaried_authorization(): void
    {
        $this->network();
        $this->settings(['wave_size' => 5]);
        [$stok] = $this->sender();
        [$ind, $itok] = $this->independent('Awa', 5.3605, -3.9902);
        // salarié d'une entreprise partenaire : pas d'offre sans autorisation de son entreprise
        $co = $this->company();
        $admin = $this->member($co);
        $emp = $this->courier($co, $admin, 'moto');
        $this->online($emp, 5.3601, -3.9901);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->json('data.id');
        $this->assertSame([$ind->id], RequestOffer::pluck('courier_id')->all());

        $this->asTenant($admin, $co)->postJson("/api/v1/tenant/couriers/{$emp->public_id}/marketplace", ['allowed' => true])->assertOk()->assertJsonPath('data.marketplace', true);
        $this->online($emp->fresh(), 5.3601, -3.9901);
        $this->travel(31)->seconds();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertOk();
        $this->assertEqualsCanonicalizing([$ind->id, $emp->id], RequestOffer::pluck('courier_id')->all());

        // contre-offre acceptée par l'expéditeur : mission dans l'entreprise du livreur salarié
        $eu = $emp->user;
        $etok = $eu->createToken('t', ['courier'], now()->addHour())->plainTextToken;
        $o = $this->bt($etok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($etok)->postJson("/api/v1/courier/offers/$o", ['action' => 'counter', 'price_xof' => 3000])->assertOk();
        $this->bt($itok)->postJson('/api/v1/courier/offers/'.$this->bt($itok)->getJson('/api/v1/courier/offers')->json('data.0.id'), ['action' => 'decline'])->assertOk();
        $c = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data.counters.0.id');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/counters/$c/accept")->assertOk()->assertJsonPath('data.status', 'matched')->assertJsonPath('data.agreed_price_xof', 3000);
        $s = Shipment::firstOrFail();
        $this->assertSame([$co->id, $emp->id, 3000], [$s->company_id, $s->courier_id, $s->price_xof]);
        $this->asTenant($admin, $co)->getJson("/api/v1/tenant/missions/{$s->public_id}")->assertOk();
        $this->asTenant($this->owner, $this->net)->getJson("/api/v1/tenant/missions/{$s->public_id}")->assertNotFound();

        // demande sans preneur : expiration, puis relance avec un prix supérieur
        $id2 = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['pickup_lat' => 6.80, 'pickup_lng' => -5.27, 'pickup_commune' => 'Yamoussoukro']))->assertCreated()
            ->assertJsonPath('data.search.couriers_contacted', 0)->json('data.id');
        $this->travel(21)->minutes();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id2")->assertJsonPath('data.status', 'expired');
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id2/raise", ['price_xof' => 2500])->assertOk()->assertJsonPath('data.status', 'searching')->assertJsonPath('data.proposed_price_xof', 2500);
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id2/cancel", ['reason' => 'Plus besoin'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_scheduled_booking_and_reminders(): void
    {
        $this->network();
        $this->settings();
        [$stok, $su] = $this->sender();
        [$cp, $tok] = $this->independent('Fatou', 5.3602, -3.9903);
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => false])->assertOk();
        $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['scheduled_at' => now()->addMinutes(30)->toIso8601String()]))->assertStatus(422)->assertJsonPath('error.code', 'too_soon');
        $at = now()->addHours(3)->startOfMinute();
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['scheduled_at' => $at->toIso8601String()]))->assertCreated()->assertJsonPath('data.mode', 'scheduled')->json('data.id');
        // réservation proposée même hors ligne (accepte les réservations)
        $o = $this->bt($tok)->getJson('/api/v1/courier/offers')->assertJsonPath('data.0.mode', 'scheduled')->json('data.0.id');
        $this->bt($tok)->postJson("/api/v1/courier/offers/$o", ['action' => 'accept'])->assertOk();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.status', 'matched');
        $this->travelTo($at->copy()->subMinutes(59));
        \App\Domain\Marketplace::tick(true);
        \App\Domain\Marketplace::tick(true);
        $this->assertSame(1, InboxNotification::where('user_id', $su->id)->where('title', 'like', 'Rappel%')->count());
        $this->assertSame(1, InboxNotification::where('user_id', $cp->user_id)->where('title', 'like', 'Rappel%')->count());
        $this->travelTo($at->copy()->subMinutes(14));
        \App\Domain\Marketplace::tick(true);
        $this->assertSame(2, InboxNotification::where('user_id', $su->id)->where('title', 'like', 'Rappel%')->count());
        $this->assertSame([60, 15], DeliveryRequest::firstOrFail()->reminders_sent);
    }
}
