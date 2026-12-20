<?php

namespace Tests\Feature;

use App\Mail\VerificationCodeMail;
use App\Models\CourierDocument;
use App\Models\CourierPosition;
use App\Models\CourierProfile;
use App\Models\DeliveryCompany;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/** Mise en place commune des tests de la place de marché (réseau, livreurs indépendants, expéditeurs). */
trait MarketplaceSetup
{
    protected ?string $bearer = null;

    private DeliveryCompany $net;

    private const PICKUP = ['lat' => 5.3600, 'lng' => -3.9900]; // Cocody

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function bt(?string $t): static
    {
        $this->bearer = $t;

        return $this;
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (preg_match('#^/api/v1/(merchant|courier|sender|app-config)#', $uri)) {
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
        $this->as($this->owner)->putJson('/api/v1/platform/settings/marketplace', $over + ['enabled' => true, 'commission_bps' => 1000, 'min_price_xof' => 500, 'wave_seconds' => 30,
            'max_radius_km' => 20, 'offer_ttl_seconds' => 120, 'gps_stale_minutes' => 5, 'search_minutes' => 20,
            'booking_min_minutes' => 60, 'reminder_minutes' => [60, 15], 'max_active_missions' => 1, 'ring_enabled' => false, 'version' => $v, 'confirm_sensitive' => true])->assertOk();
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
        foreach (CourierDocument::where('courier_id', $cp->id)->get() as $doc) {
            $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/documents/{$doc->public_id}/review", ['decision' => 'approved'])->assertOk();
        }
        $this->as($this->owner)->postJson("/api/v1/platform/couriers/{$cp->public_id}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        // D44 : le livreur active lui-même les colis des particuliers
        $this->bt($tok)->postJson('/api/v1/courier/requests-preference', ['enabled' => true])->assertOk()->assertJsonPath('me.receives_requests', true);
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

    /** Livreur validé, puis hors ligne, position périmée, appareil enregistré. */
    private function offline(string $name, array $zones = ['Cocody'], bool $device = true): array
    {
        [$cp, $tok] = $this->independent($name.random_int(100, 999), 5.3610, -3.9905);
        $this->bt($tok)->postJson('/api/v1/courier/availability', ['available' => false])->assertOk()->assertJsonPath('me.available', false);
        CourierPosition::where('courier_id', $cp->id)->update(['recorded_at' => now()->subHours(3)]);
        $this->bt($tok)->postJson('/api/v1/courier/dispatch-preferences', ['work_zones' => $zones])->assertOk();
        if ($device) {
            DeviceToken::create(['user_id' => $cp->user_id, 'app' => 'courier', 'token' => 'fcm-'.uniqid(), 'platform' => 'android', 'last_seen_at' => now()]);
        }

        return [$cp->fresh(), $tok];
    }
}
