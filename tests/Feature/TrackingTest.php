<?php

namespace Tests\Feature;

use App\Models\IntegrationConfig;
use App\Models\Shipment;
use App\Models\TrackingState;
use App\Support\Geo;
use App\Support\Tracking;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Suivi en direct (cahier navigation) : fixes GPS validés, progression le long du tracé, étapes, droits, diffusion temps réel. */
class TrackingTest extends TenantTestCase
{
    use MarketplaceSetup;

    private int $seq = 0;

    /** Tracé rectiligne nord → sud de (5.39, -3.99) jusqu'au point de collecte (5.36, -3.99), 31 points. */
    private function line(float $from, float $to, float $lng = -3.99): array
    {
        $pts = [];
        for ($i = 0; $i <= 30; $i++) {
            $pts[] = [round($from + ($to - $from) * $i / 30, 5), $lng];
        }

        return $pts;
    }

    private function maps(): void
    {
        IntegrationConfig::updateOrCreate(['key' => 'maps'], ['provider' => 'google', 'status' => 'active',
            'secret' => json_encode(['server_key' => 'SRV-SECRET', 'android_key' => 'AND-PUBLIC', 'web_key' => 'pk.WEB'])]);
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'computeRoutes')) {
                $o = $r['origin']['location']['latLng'];
                $d = $r['destination']['location']['latLng'];
                $pts = $this->line($o['latitude'], $d['latitude'], $d['longitude']);

                return Http::response(['routes' => [['distanceMeters' => (int) round(abs($o['latitude'] - $d['latitude']) * 110540), 'duration' => '600s', 'polyline' => ['encodedPolyline' => Tracking::encode($pts)]]]]);
            }

            return Http::response([], 404);
        });
    }

    /** Demande attribuée au livreur « Kouadio » (5.39, -3.99). [jeton expéditeur, jeton livreur, id demande, expédition] */
    private function assigned(bool $enRoute = true): array
    {
        [$stok] = $this->sender();
        $this->network();
        $this->settings();
        [, $ctok] = $this->independent('Kouadio', 5.3900, -3.9900);
        $id = $this->bt($stok)->postJson('/api/v1/sender/requests', $this->payload())->assertCreated()->json('data.id');
        $offer = $this->bt($ctok)->getJson('/api/v1/courier/offers')->json('data.0.id');
        $this->bt($ctok)->postJson("/api/v1/courier/offers/$offer", ['action' => 'accept'])->assertOk();
        $s = Shipment::firstOrFail();
        if ($enRoute) {
            // le livreur appuie sur « Je suis en route »
            $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'start_pickup'])->assertOk();
        }

        return [$stok, $ctok, $id, $s->fresh()];
    }

    private function fix(string $tok, Shipment $s, float $lat, float $lng, array $over = [])
    {
        return $this->bt($tok)->postJson("/api/v1/courier/missions/{$s->public_id}/tracking", $over + ['stream' => 'stream-A1', 'seq' => ++$this->seq,
            'captured_at' => now()->toIso8601ZuluString('millisecond'), 'lat' => $lat, 'lng' => $lng, 'accuracy_m' => 8, 'speed_mps' => 7, 'bearing_deg' => 180]);
    }

    private int $routeBase = 0;

    /** Appels de calcul d'itinéraire du suivi (hors calcul de distance fait à la création de la demande). */
    private function routeCalls(): int
    {
        return count(Http::recorded(fn (Request $r) => str_contains($r->url(), 'computeRoutes'))) - $this->routeBase;
    }

    public function test_assignment_progress_legs_and_closing(): void
    {
        $this->maps();
        [$stok, $ctok, $id, $s] = $this->assigned(false);
        $this->routeBase = $this->routeCalls();

        // mission acceptée mais livreur pas encore parti : ni itinéraire ni ETA, position seule, cadence lente
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->assertOk()->assertJsonPath('data.live', true)->assertJsonPath('data.phase', 'ACCEPTED')->assertJsonPath('data.navigation', null);
        $this->assertSame('ASSIGNED', $s->fresh()->status, 'jamais en route sans action du livreur');
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'start_pickup'])->assertOk();
        $this->assertSame(0, $this->routeCalls(), 'sans position : pas d’itinéraire inventé');

        // acceptation : suivi ouvert, aucune position ni ETA inventée avant le premier fix
        $t = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->assertOk()->assertJsonPath('data.live', true)->assertJsonPath('data.phase', 'TO_PICKUP')
            ->assertJsonPath('data.target.kind', 'pickup')->assertJsonPath('data.driver_position', null)->assertJsonPath('realtime', null)->json('data');
        $this->assertNull($t['navigation']['remaining_m']);
        $this->assertArrayNotHasKey('route', $t);
        $this->bt($ctok)->getJson('/api/v1/courier/active-mission')->assertJsonPath('data.id', $s->public_id)->assertJsonPath('data.tracking.leg', 'pickup');

        // premier fix : itinéraire routier calculé une fois, reste mesuré le long du tracé
        $r = $this->fix($ctok, $s, 5.389, -3.99)->assertOk()->assertJsonPath('accepted', true)->assertJsonPath('leg', 'pickup')->json();
        $this->assertSame(1, $this->routeCalls());
        $this->assertEqualsWithDelta(3205, $r['navigation']['remaining_m'], 40);
        $this->assertSame(3, $r['next_interval_s']);
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->json('data');
        $this->assertSame([5.389, -3.99, 'good'], [$d['driver_position']['lat'], $d['driver_position']['lng'], $d['driver_position']['quality']]);
        $this->assertSame(1, $d['route']['version']);
        $this->assertCount(31, Geo::decode($d['route']['polyline']));
        $this->assertSame('DRIVE', $d['navigation']['travel_mode']);

        // doublon, fix ancien : ignorés, le dernier fix valide n'est jamais écrasé
        $this->fix($ctok, $s, 5.37, -3.99, ['seq' => $this->seq])->assertJsonPath('accepted', false)->assertJsonPath('reason', 'old_or_duplicate');
        $this->fix($ctok, $s, 5.37, -3.99, ['captured_at' => now()->subSeconds(30)->toIso8601ZuluString()])->assertJsonPath('accepted', false);
        $this->assertSame(5.389, TrackingState::first()->lat);

        // progression : la distance restante diminue sans nouvel appel payant
        $this->travel(150)->seconds(); // ~1 km en 150 s : vitesse plausible
        $r = $this->fix($ctok, $s, 5.38, -3.99)->assertJsonPath('accepted', true)->json();
        $this->assertEqualsWithDelta(2211, $r['navigation']['remaining_m'], 40);
        $this->assertEqualsWithDelta(600 * 2211 / 3316, $r['navigation']['remaining_s'], 15);
        $this->assertSame(1, $this->routeCalls());

        // imprécis (> 100 m) : conservé et signalé, jamais utilisé pour la progression
        $this->travel(3)->seconds();
        $this->fix($ctok, $s, 5.375, -3.99, ['accuracy_m' => 400])->assertJsonPath('accepted', true)->assertJsonPath('navigation.remaining_m', $r['navigation']['remaining_m']);
        $this->assertSame('approximate', $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->json('data.driver_position.quality'));

        // écart durable au tracé (2 fixes précis à plus de 60 m) : recalcul depuis la position réelle
        $this->travel(25)->seconds();
        $this->fix($ctok, $s, 5.378, -3.985)->assertJsonPath('accepted', true);
        $this->assertSame(1, $this->routeCalls());
        $this->travel(3)->seconds();
        $this->fix($ctok, $s, 5.377, -3.985)->assertJsonPath('accepted', true)->assertJsonPath('navigation.off_route', false);
        $this->assertSame(2, $this->routeCalls());
        $this->assertSame(2, $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->json('data.route.version'));

        // droits : autre expéditeur et autre livreur refusés
        [$other] = $this->sender();
        $this->bt($other)->getJson("/api/v1/sender/requests/$id/tracking")->assertNotFound();
        [, $otok] = $this->independent('Awa', 5.37, -3.99);
        $this->fix($otok, $s, 5.37, -3.99)->assertNotFound();

        // arrivée : pas d'ETA vers la collecte ; la collecte n'est jamais déduite du GPS
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'arrive_pickup'])->assertOk();
        $this->travel(3)->seconds();
        $this->fix($ctok, $s, 5.3600, -3.99)->assertJsonPath('accepted', true)->assertJsonPath('navigation', null)->assertJsonPath('next_interval_s', 15);
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->assertJsonPath('data.phase', 'WAITING_PICKUP')->assertJsonPath('data.status', 'ARRIVED_PICKUP');

        // collecte confirmée : nouvelle étape vers le destinataire, nouvel itinéraire, aucune ETA de l'étape précédente
        $code = $this->bt($stok)->getJson("/api/v1/sender/requests/$id")->json('data.shipment.pickup_code');
        $this->bt($ctok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'collect', 'code' => $code, 'photo' => UploadedFile::fake()->image('c.jpg')], ['Accept' => 'application/json'])->assertOk();
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->assertJsonPath('data.phase', 'TO_DROPOFF')->assertJsonPath('data.leg', 'dropoff')
            ->assertJsonPath('data.leg_version', 2)->assertJsonPath('data.target.kind', 'dropoff')->json('data');
        $this->assertSame(3, $this->routeCalls());
        $this->assertSame(3, $d['route']['version']);
        $last = collect(Geo::decode($d['route']['polyline']))->last();
        $this->assertSame([5.3, -3.98], $last);

        // livraison : suivi fermé, position retirée, le livreur ne peut plus publier
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'start_dropoff'])->assertOk();
        $this->bt($ctok)->post("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'deliver', 'photo' => UploadedFile::fake()->image('r.jpg')], ['Accept' => 'application/json'])->assertOk();
        $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->assertJsonPath('data.live', false)->assertJsonPath('data.driver_position', null)->assertJsonPath('realtime', null);
        $this->fix($ctok, $s, 5.30, -3.98)->assertStatus(403);
        $this->assertNotNull(TrackingState::first()->closed_at);
    }

    public function test_accepted_mission_waits_for_en_route_before_routing(): void
    {
        $this->maps();
        [$stok, $ctok, $id, $s] = $this->assigned(false);
        $this->routeBase = $this->routeCalls();
        // acceptée, livreur pas encore parti : position partagée, mais ni itinéraire ni ETA, cadence lente
        $w = $this->fix($ctok, $s, 5.389, -3.99)->assertOk()->assertJsonPath('accepted', true)->json();
        $this->assertSame(0, $this->routeCalls());
        $this->assertSame(15, $w['next_interval_s']);
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->assertJsonPath('data.phase', 'ACCEPTED')->assertJsonPath('data.navigation', null)->json('data');
        $this->assertSame(5.389, $d['driver_position']['lat']);
        $this->assertArrayNotHasKey('route', $d);
        $this->assertSame('ASSIGNED', $s->fresh()->status);
        // « Je suis en route » : itinéraire calculé tout de suite depuis la dernière position, ETA disponible
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/actions", ['action' => 'start_pickup'])->assertOk();
        $this->assertSame(1, $this->routeCalls());
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->assertJsonPath('data.phase', 'TO_PICKUP')->json('data');
        $this->assertNotNull($d['navigation']['remaining_m']);
        $this->assertSame(1, $d['route']['version']);
    }

    public function test_tracking_diagnostic_command_hides_coordinates(): void
    {
        $this->maps();
        [, $ctok, , $s] = $this->assigned();
        $this->fix($ctok, $s, 5.389, -3.99)->assertOk();
        $this->artisan('tracking:recent')->expectsOutputToContain('statut=EN_ROUTE_PICKUP phase=TO_PICKUP')->doesntExpectOutputToContain('5.389')->assertSuccessful();
    }

    public function test_phone_with_wrong_clock_still_shares_position(): void
    {
        $this->maps();
        [$stok, $ctok, $id, $s] = $this->assigned();
        // téléphone en avance de 2 h puis en retard de 3 h : points datés à la réception, jamais perdus
        $this->fix($ctok, $s, 5.389, -3.99, ['captured_at' => now()->addHours(2)->toIso8601ZuluString()])->assertJsonPath('accepted', true);
        $this->travel(5)->seconds();
        $this->fix($ctok, $s, 5.388, -3.99, ['captured_at' => now()->subHours(3)->toIso8601ZuluString()])->assertJsonPath('accepted', true);
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->json('data');
        $this->assertSame(5.388, $d['driver_position']['lat']);
        $this->assertLessThan(10, $d['driver_position']['age_s']);
        $this->assertSame(['clock_skew' => 2], Tracking::rejections($s));
        // relais de l'application : diagnostic accepté
        $this->bt($ctok)->postJson('/api/v1/courier/diagnostics', ['kind' => 'tracking', 'message' => 'Relais du suivi par l’application. Service natif : démarrage refusé : SecurityException', 'app_version' => '135'])->assertSuccessful();
        $this->artisan('tracking:recent')->expectsOutputToContain('clock_skew=2')->expectsOutputToContain('démarrage refusé')->assertSuccessful();
    }

    public function test_route_unavailable_keeps_real_position_without_inventing_a_route(): void
    {
        IntegrationConfig::updateOrCreate(['key' => 'maps'], ['provider' => 'google', 'status' => 'active', 'secret' => json_encode(['server_key' => 'K'])]);
        Http::fake(['routes.googleapis.com/*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403), 'maps.googleapis.com/*' => Http::response(['status' => 'REQUEST_DENIED'])]);
        [$stok, $ctok, $id, $s] = $this->assigned();
        $this->fix($ctok, $s, 5.389, -3.99)->assertOk()->assertJsonPath('accepted', true)->assertJsonPath('navigation.remaining_m', null)->assertJsonPath('navigation.error', 'route_unavailable');
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->json('data');
        $this->assertSame(5.389, $d['driver_position']['lat']);
        $this->assertArrayNotHasKey('route', $d);
    }

    public function test_realtime_feed_is_written_by_server_and_scoped_per_mission(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $pub = openssl_pkey_get_details($key)['key'];
        IntegrationConfig::updateOrCreate(['key' => 'push'], ['provider' => 'firebase', 'status' => 'active', 'public_config' => ['project_id' => 'donigo-test'],
            'secret' => json_encode(['service_account' => json_encode(['client_email' => 'sa@donigo-test.iam.gserviceaccount.com', 'private_key' => $pem, 'project_id' => 'donigo-test'])])]);
        IntegrationConfig::updateOrCreate(['key' => 'maps'], ['provider' => 'google', 'status' => 'active', 'secret' => json_encode(['server_key' => 'K'])]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'AT-RTDB']),
            'donigo-test-default-rtdb.europe-west1.firebasedatabase.app/*' => Http::response(null),
            'routes.googleapis.com/*' => Http::response(['routes' => [['distanceMeters' => 3316, 'duration' => '600s', 'polyline' => ['encodedPolyline' => Tracking::encode($this->line(5.39, 5.36))]]]]),
        ]);
        Cache::forget('rtdb:url');
        [$stok, $ctok, $id, $s] = $this->assigned();
        $this->fix($ctok, $s, 5.389, -3.99)->assertJsonPath('accepted', true);
        $t = TrackingState::first();
        $base = 'https://donigo-test-default-rtdb.europe-west1.firebasedatabase.app';
        // état sans géométrie à chaque fix, géométrie seulement quand l'itinéraire change ; jeton serveur, jamais la clé
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r->url() === "$base/tracking/{$t->rt_key}.json" && ($r->data()['driver_position']['lat'] ?? null) === 5.389 && ! isset($r->data()['route'])
            && $r->header('Authorization')[0] === 'Bearer AT-RTDB');
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->url() === "$base/tracking/{$t->rt_key}/route.json" && ($r->data()['version'] ?? null) === 1);

        // expéditeur : inscrit dans l'ACL du seul nœud de sa mission, jeton personnalisé signé par le compte de service
        $rt = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->assertOk()->json('realtime');
        $this->assertSame(["$base", "tracking/{$t->rt_key}"], [$rt['url'], $rt['path']]);
        [$h, $p, $sig] = explode('.', $rt['token']);
        $b = fn ($x) => base64_decode(strtr($x, '-_', '+/'));
        $this->assertSame(1, openssl_verify("$h.$p", $b($sig), $pub, 'sha256WithRSAEncryption'));
        $claims = json_decode($b($p), true);
        $this->assertSame('https://identitytoolkit.googleapis.com/google.identity.identitytoolkit.v1.IdentityToolkit', $claims['aud']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->url() === "$base/tracking_acl/{$t->rt_key}/{$claims['uid']}.json");
        $this->assertStringNotContainsString((string) $s->sender_phone, $rt['token']);

        // annulation par réattribution impossible ici ; fin de mission : nœud et ACL supprimés
        $s->update(['status' => 'CANCELLED']);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === "$base/tracking/{$t->rt_key}.json");
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === "$base/tracking_acl/{$t->rt_key}.json");

        // installation : règles, sonde écrite puis supprimée ; jamais de PUT à corps vide (refusé par Firebase)
        $this->artisan('tracking:rtdb-setup')->assertSuccessful();
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->url() === "$base/tracking_acl/_probe.json" && $r->body() === 'true');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === "$base/tracking_acl/_probe.json");
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' && in_array($r->body(), ['', '[]', 'null'], true));
    }

    public function test_reassignment_revokes_previous_feed_and_position(): void
    {
        $this->maps();
        [$stok, $ctok, $id, $s] = $this->assigned();
        $this->fix($ctok, $s, 5.389, -3.99)->assertJsonPath('accepted', true);
        $old = TrackingState::first();
        [$other] = $this->independent('Awa', 5.37, -3.99);
        $s->update(['courier_id' => $other->id]);
        $t = TrackingState::first();
        $this->assertNotSame($old->rt_key, $t->rt_key);
        $this->assertSame(2, $t->epoch);
        $this->assertNull($t->lat);
    }

    public function test_supervision_board_reports_gps_freshness_and_progress(): void
    {
        $this->maps();
        [, $ctok, , $s] = $this->assigned();
        $this->fix($ctok, $s, 5.389, -3.99)->assertOk();

        $row = $this->as($this->owner)->getJson('/api/v1/platform/tracking/live')->assertOk()
            ->assertJsonPath('summary.total', 1)->assertJsonPath('summary.live', 1)->assertJsonPath('realtime', false)
            ->assertJsonPath('data.0.reference', $s->reference)->json('data.0');
        $this->assertSame('live', $row['gps']['freshness']);
        $this->assertSame('pickup', $row['gps']['leg']);
        $this->assertEqualsWithDelta(3205, $row['gps']['remaining_m'], 40);
        $this->assertFalse($row['gps']['off_route']);

        $this->travel(45)->seconds();
        $this->as($this->owner)->getJson('/api/v1/platform/tracking/live')->assertJsonPath('summary.last_known', 1)->assertJsonPath('data.0.gps.freshness', 'last_known');
        $this->travel(30)->seconds();
        $this->assertSame('lost', Tracking::board([$s->id])[$s->id]['freshness']);
    }

    public function test_courier_crash_report_is_stored_without_personal_data(): void
    {
        [, $ctok] = $this->assigned();
        $this->bt($ctok)->postJson('/api/v1/courier/diagnostics', ['kind' => 'nav_crash', 'message' => "java.lang.IllegalStateException: x\n at a.b(c) user test@ex.com +225 07 00 00 00 00", 'app_version' => '129', 'device' => 'Tecno KI7 / Android 14'])->assertOk();
        $d = DB::table('client_diagnostics')->first();
        $this->assertSame(['courier', 'nav_crash', '129'], [$d->app, $d->kind, $d->app_version]);
        $this->assertStringNotContainsString('test@ex.com', $d->message);
        $this->assertStringNotContainsString('07 00 00', $d->message);
        $this->bt($ctok)->postJson('/api/v1/courier/diagnostics', ['kind' => 'autre', 'message' => 'x'])->assertStatus(422);
        $this->artisan('diagnostics:recent')->expectsOutputToContain('nav_crash')->assertSuccessful();
    }

    public function test_projection_helpers(): void
    {
        $pts = $this->line(5.39, 5.36);
        $this->assertSame($pts, Geo::decode(Tracking::encode($pts)));
        [$i, $d, $f] = Tracking::project($pts, 5.3855, -3.9902, 0, 29);
        $this->assertSame(4, $i);
        $this->assertEqualsWithDelta(22, $d, 2);
        $this->assertEqualsWithDelta(0.5, $f, 0.01);
    }

    public function test_courier_google_route_becomes_client_route_with_google_eta(): void
    {
        $this->maps();
        [$stok, $ctok, $id, $s] = $this->assigned();
        $this->fix($ctok, $s, 5.389, -3.99)->assertOk();
        $this->assertSame(1, TrackingState::first()->route_version);

        // la navigation Google du livreur choisit un autre parcours (par l'est) : il devient celui du client
        $east = array_merge($this->line(5.389, 5.375, -3.99), $this->line(5.375, 5.36, -3.985));
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/tracking/route", ['status' => 'EN_ROUTE_PICKUP', 'points' => $east, 'remaining_s' => 300, 'remaining_m' => 1500])
            ->assertOk()->assertJsonPath('accepted', true)->assertJsonPath('route_changed', true);
        $d = $this->bt($stok)->getJson("/api/v1/sender/requests/$id/tracking")->json('data');
        $this->assertSame(2, $d['route']['version']);
        $this->assertCount(62, Geo::decode($d['route']['polyline']));
        $this->assertSame(300, $d['navigation']['remaining_s']); // temps Google du livreur, pas une durée serveur

        // fixes suivants : pas de recalcul serveur concurrent, le temps Google s'écoule jusqu'à la mise à jour suivante
        $calls = $this->routeCalls();
        $this->travel(20)->seconds();
        $this->fix($ctok, $s, 5.385, -3.99, ['captured_at' => now()->toIso8601ZuluString('millisecond')])->assertOk();
        $this->assertSame($calls, $this->routeCalls());
        $this->assertEqualsWithDelta(280, TrackingState::first()->remaining_s, 2);
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/tracking/route", ['status' => 'EN_ROUTE_PICKUP', 'remaining_s' => 420, 'remaining_m' => 1400])->assertOk()
            ->assertJsonPath('route_changed', false);
        $this->assertSame(420, TrackingState::first()->remaining_s); // bouchon vu par Google : le client le voit aussitôt

        // statut périmé (étape suivante déjà commencée côté serveur) : ignoré
        $this->bt($ctok)->postJson("/api/v1/courier/missions/{$s->public_id}/tracking/route", ['status' => 'ASSIGNED', 'points' => $east])->assertOk()->assertJsonPath('accepted', false);
        $this->assertSame(2, TrackingState::first()->route_version);

        // navigation du livreur muette depuis plus d'une minute : le serveur reprend la main (durée prévue, vitesse réelle)
        $this->travel(90)->seconds();
        $this->fix($ctok, $s, 5.38, -3.99, ['captured_at' => now()->toIso8601ZuluString('millisecond')])->assertOk();
        $this->assertFalse(Tracking::deviceLive(TrackingState::first()));
        $this->assertNotNull(TrackingState::first()->remaining_s);
    }
}
