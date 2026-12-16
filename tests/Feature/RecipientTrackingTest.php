<?php

namespace Tests\Feature;

use App\Models\Shipment;
use App\Models\TrackingState;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;

/** Suivi du destinataire par lien secret (statut, temps restant, code de remise, jamais de GPS) et ville de l'utilisateur (déploiement par ville). */
class RecipientTrackingTest extends TenantTestCase
{
    use MarketplaceSetup;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function act(string $ctok, Shipment $s, string $a, array $extra = [])
    {
        return $this->bt($ctok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => $a] + $extra, ['Accept' => 'application/json']);
    }

    private function pub(string $url)
    {
        $this->flushHeaders();

        return $this->getJson('/api/v1/suivi/'.basename($url));
    }

    public function test_recipient_link_shows_status_eta_and_code_without_gps(): void
    {
        [$stok] = $this->sender();
        [$other] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Ibrahim', 5.3610, -3.9905);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload(['require_delivery_code' => true]))->assertCreated()->json('data.id');
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.track_url', null);

        // création à la demande, stable, réservée au propriétaire
        $this->bt($other)->postJson("/api/v1/sender/requests/$id/share")->assertNotFound();
        $url = $this->bt($stok)->postJson("/api/v1/sender/requests/$id/share")->assertOk()->json('data.url');
        $this->assertMatchesRegularExpression('#/suivi/[A-Za-z0-9]{32}$#', $url);
        $this->assertSame($url, $this->bt($stok)->postJson("/api/v1/sender/requests/$id/share")->json('data.url'));
        $code = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->assertJsonPath('data.track_url', $url)->json('data.delivery_code');

        $v = $this->pub($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex')->assertJsonPath('data.state', 'searching')
            ->assertJsonPath('data.delivery_code', $code)->assertJsonPath('data.steps.0.done', true)->assertJsonPath('data.steps.1.done', false)->json('data');
        $this->assertSame(15, $v['refresh_s']);

        // livreur trouvé, colis récupéré, en route : temps et distance restants, prénom du livreur
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($ctok)->postJson('/api/v1/courier/offers/'.$offer, ['action' => 'accept'])->assertOk();
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data');
        $s = Shipment::where('public_id', $d['shipment']['id'])->firstOrFail();
        $this->pub($url)->assertJsonPath('data.state', 'pickup')->assertJsonPath('data.courier.name', 'Ibrahim')->assertJsonPath('data.eta', null);
        $this->act($ctok, $s, 'start_pickup')->assertOk();
        $this->act($ctok, $s, 'collect', ['code' => $d['shipment']['pickup_code'], 'photo' => UploadedFile::fake()->image('c.jpg')])->assertOk();
        $this->act($ctok, $s, 'start_dropoff')->assertOk();
        $t = TrackingState::firstOrNew(['shipment_id' => $s->id]);
        $t->forceFill(['lat' => 5.35, 'lng' => -3.98, 'received_at' => now(), 'remaining_s' => 600, 'remaining_m' => 4200, 'leg_version' => 1, 'route_leg_version' => 1] + ($t->exists ? [] : ['company_id' => $s->company_id]))->save();
        $r = $this->pub($url)->assertJsonPath('data.state', 'on_the_way')->assertJsonPath('data.eta.minutes', 10)->assertJsonPath('data.eta.distance_km', 4.2)
            ->assertJsonPath('data.steps.2.done', true);
        $json = $r->getContent();
        foreach (['"lat"', '"lng"', '5.35', '-3.98', 'pickup_code', '"phone"', $d['shipment']['pickup_code']] as $needle) {
            $this->assertStringNotContainsString($needle, $json, "fuite : $needle");
        }
        // position périmée : pas d'estimation
        $t->forceFill(['received_at' => now()->subMinutes(5)])->save();
        $this->pub($url)->assertJsonPath('data.eta', null);

        // remise avec le code : livré, code retiré, lien expiré 24 h après
        $this->act($ctok, $s, 'deliver', ['photo' => UploadedFile::fake()->image('r.jpg'), 'otp' => $code])->assertOk();
        $this->pub($url)->assertJsonPath('data.state', 'delivered')->assertJsonPath('data.delivery_code', null)->assertJsonPath('data.finished', true)->assertJsonPath('data.refresh_s', 0);
        $this->travel(25)->hours();
        $this->pub($url)->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    public function test_revoke_and_invalid_tokens_and_web_page(): void
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->json('data.id');
        $url = $this->bt($stok)->postJson("/api/v1/sender/requests/$id/share")->json('data.url');
        $this->pub($url)->assertOk()->assertJsonPath('data.delivery_code', null);
        $tok = basename($url);
        $this->flushHeaders();
        $this->get('/suivi/'.$tok)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertSee('/suivi.js', false)->assertDontSee('<script>', false);
        $this->get('/suivi/court')->assertNotFound();
        $this->getJson('/api/v1/suivi/'.str_repeat('A', 32))->assertNotFound();

        $this->bt($stok)->deleteJson("/api/v1/sender/requests/$id/share")->assertOk()->assertJsonPath('data.url', null);
        $this->pub($url)->assertNotFound();
        $new = $this->bt($stok)->postJson("/api/v1/sender/requests/$id/share")->json('data.url');
        $this->assertNotSame($url, $new);
        $this->pub($new)->assertOk();
        // envoi annulé : plus de partage possible
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/cancel")->assertOk();
        $this->bt($stok)->postJson("/api/v1/sender/requests/$id/share")->assertStatus(422)->assertJsonPath('error.code', 'not_shareable');
        $this->pub($new)->assertJsonPath('data.state', 'cancelled');
    }

    public function test_user_city_and_rollout_by_city(): void
    {
        [$stok, $su] = $this->sender();
        [$otok] = $this->sender();
        $this->network();
        $this->settings();
        $this->as($this->owner)->putJson('/api/v1/platform/settings/localization', ['version' => (int) \App\Support\Settings::version('localization'), 'language' => 'fr-CI', 'currency' => 'XOF', 'timezone' => 'Africa/Abidjan', 'phone_prefix' => '+225', 'cities' => ['Abidjan', 'Bouaké'], 'confirm_sensitive' => true])->assertOk();
        $this->bt($stok)->getJson('/api/v1/sender/profile')->assertJsonPath('data.city', null)->assertJsonPath('data.cities', ['Abidjan', 'Bouaké']);
        $this->bt($stok)->putJson('/api/v1/sender/city', ['city' => 'Paris'])->assertStatus(422);
        $this->bt($stok)->putJson('/api/v1/sender/city', ['city' => 'Bouaké'])->assertOk();
        $this->bt($otok)->putJson('/api/v1/sender/city', ['city' => 'Abidjan'])->assertOk();
        $this->bt($stok)->getJson('/api/v1/sender/profile')->assertJsonPath('data.city', 'Bouaké');
        [, $ctok] = $this->independent('Awa', 5.36, -3.99);
        $this->bt($ctok)->putJson('/api/v1/courier/city', ['city' => 'Abidjan'])->assertOk();
        $this->bt($ctok)->getJson('/api/v1/courier/me')->assertJsonPath('me.city', 'Abidjan');

        $v = fn () => $this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data.version');
        $put = fn (array $b) => $this->as($this->owner)->putJson('/api/v1/platform/settings/apps', $b + ['version' => $v(), 'confirm_sensitive' => true]);
        $put(['audience' => ['chat' => 'cities'], 'audience_cities' => ['chat' => []]])->assertStatus(422);
        $put(['audience' => ['chat' => 'cities'], 'audience_cities' => ['chat' => ['Bouaké', 'Inconnue']]])->assertOk();
        $f = collect($this->as($this->owner)->getJson('/api/v1/platform/apps-config')->json('data.features'))->firstWhere('key', 'chat');
        $this->assertSame(['cities', ['Bouaké']], [$f['audience'], $f['audience_cities']]);
        $this->flushHeaders();
        $this->bt($stok)->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.chat', true);
        $this->bt($otok)->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.chat', false);
        $this->bt($ctok)->getJson('/api/v1/app-config/livreur')->assertJsonPath('data.features.chat', false);
        $this->flushHeaders();
        $this->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.chat', false);
        // retour à « tout le monde »
        $put(['audience' => ['chat' => 'all']])->assertOk();
        $this->bt($otok)->getJson('/api/v1/app-config/expediteur')->assertJsonPath('data.features.chat', true);
    }
}
