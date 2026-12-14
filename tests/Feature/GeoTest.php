<?php

namespace Tests\Feature;

use App\Models\IntegrationConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Adresses en Côte d'Ivoire : suggestions, détails, géocodage inverse, clé serveur jamais exposée. */
class GeoTest extends TenantTestCase
{
    use MarketplaceSetup;

    private function maps(string $provider): void
    {
        IntegrationConfig::updateOrCreate(['key' => 'maps'], ['provider' => $provider, 'status' => 'active',
            'secret' => json_encode(['server_key' => 'SRV-SECRET', 'android_key' => 'AND-PUBLIC', 'web_key' => 'pk.WEB'])]);
    }

    public function test_unconfigured_and_auth(): void
    {
        $this->bt(null)->getJson('/api/v1/sender/geo/suggest?q=Cocody')->assertStatus(401);
        [$tok] = $this->sender();
        $this->bt($tok)->getJson('/api/v1/sender/geo/config')->assertOk()->assertJsonPath('data.available', false);
        $this->bt($tok)->getJson('/api/v1/sender/geo/suggest?q=Cocody')->assertStatus(503)->assertJsonPath('error.code', 'maps_unavailable');
    }

    public function test_google_flow(): void
    {
        $this->maps('google');
        Http::fake([
            'places.googleapis.com/v1/places:autocomplete' => Http::response(['suggestions' => [['placePrediction' => [
                'placeId' => 'ChIJabcdefghij123', 'text' => ['text' => 'Carrefour Riviera 2, Abidjan, Côte d\'Ivoire'],
                'structuredFormat' => ['mainText' => ['text' => 'Carrefour Riviera 2'], 'secondaryText' => ['text' => 'Cocody, Abidjan, Côte d\'Ivoire']], 'distanceMeters' => 850,
            ]]]]),
            'places.googleapis.com/v1/places/*' => Http::response(['displayName' => ['text' => 'Carrefour Riviera 2'], 'formattedAddress' => 'Riviera 2, Abidjan, Côte d\'Ivoire',
                'location' => ['latitude' => 5.3612, 'longitude' => -3.9701], 'addressComponents' => [['longText' => 'Cocody', 'types' => ['sublocality_level_1', 'sublocality']], ['longText' => 'Abidjan', 'types' => ['locality']]]]),
            'maps.googleapis.com/maps/api/geocode/*' => Http::response(['status' => 'OK', 'results' => [
                ['types' => ['plus_code'], 'formatted_address' => 'X', 'address_components' => [], 'geometry' => ['location' => ['lat' => 5.36, 'lng' => -3.99]]],
                ['types' => ['route'], 'formatted_address' => 'Boulevard Latrille, Abidjan, Côte d\'Ivoire', 'geometry' => ['location' => ['lat' => 5.36, 'lng' => -3.99]],
                    'address_components' => [['long_name' => 'Boulevard Latrille', 'types' => ['route']], ['long_name' => 'Abidjan', 'types' => ['locality']]]],
                ['types' => ['sublocality'], 'formatted_address' => 'Cocody', 'geometry' => ['location' => ['lat' => 5.36, 'lng' => -3.99]], 'address_components' => [['long_name' => 'Cocody', 'types' => ['sublocality_level_1']]]],
            ]]),
        ]);
        [$tok] = $this->sender();
        $cfg = $this->bt($tok)->getJson('/api/v1/sender/geo/config?platform=android')->assertOk();
        $cfg->assertJsonPath('data.provider', 'google')->assertJsonPath('data.tiles_key', 'AND-PUBLIC');
        $this->assertStringNotContainsString('SRV-SECRET', $cfg->getContent());

        $s = $this->bt($tok)->getJson('/api/v1/sender/geo/suggest?q=Riviera&lat=5.36&lng=-3.99&session=abc')->assertOk();
        $s->assertJsonPath('data.0.title', 'Carrefour Riviera 2')->assertJsonPath('data.0.subtitle', 'Cocody, Abidjan');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'places:autocomplete') && $r['includedRegionCodes'] === ['ci'] && $r->header('X-Goog-Api-Key')[0] === 'SRV-SECRET');

        $this->bt($tok)->getJson('/api/v1/sender/geo/place?id=ChIJabcdefghij123')->assertOk()
            ->assertJsonPath('data.commune', 'Cocody')->assertJsonPath('data.lat', 5.3612)->assertJsonPath('data.title', 'Carrefour Riviera 2');

        // Inverse : résultat plus_code ignoré, commune (sublocality) reprise d'un résultat suivant.
        $this->bt($tok)->getJson('/api/v1/sender/geo/reverse?lat=5.36&lng=-3.99')->assertOk()
            ->assertJsonPath('data.title', 'Boulevard Latrille')->assertJsonPath('data.commune', 'Cocody');
        // Hors Côte d'Ivoire : refusé sans appel au fournisseur.
        $this->bt($tok)->getJson('/api/v1/sender/geo/reverse?lat=48.85&lng=2.35')->assertStatus(422)->assertJsonPath('error.code', 'outside_ci');
    }

    public function test_google_falls_back_to_geocoding_and_mapbox(): void
    {
        $this->maps('google');
        Http::fake([
            'places.googleapis.com/*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403),
            'maps.googleapis.com/maps/api/geocode/*' => Http::response(['status' => 'OK', 'results' => [
                ['types' => ['route'], 'formatted_address' => 'Rue des Jardins, Abidjan, Côte d\'Ivoire', 'geometry' => ['location' => ['lat' => 5.37, 'lng' => -3.98]],
                    'address_components' => [['long_name' => 'Rue des Jardins', 'types' => ['route']], ['long_name' => 'Cocody', 'types' => ['sublocality_level_1']]]],
                ['types' => ['locality'], 'formatted_address' => 'Lomé, Togo', 'geometry' => ['location' => ['lat' => 6.13, 'lng' => 1.22]], 'address_components' => []],
            ]]),
        ]);
        [$tok] = $this->sender();
        $s = $this->bt($tok)->getJson('/api/v1/sender/geo/suggest?q=Rue des Jardins')->assertOk();
        $this->assertCount(1, $s->json('data'));
        $s->assertJsonPath('data.0.commune', 'Cocody')->assertJsonPath('data.0.lat', 5.37);

        $this->maps('mapbox');
        Http::fake([
            'api.mapbox.com/search/geocode/v6/forward*' => Http::response(['features' => [['geometry' => ['coordinates' => [-4.02, 5.32]], 'properties' => ['name' => 'Plateau', 'place_formatted' => 'Abidjan, Côte d\'Ivoire', 'context' => ['place' => ['name' => 'Abidjan']]]]]]),
        ]);
        $this->bt($tok)->getJson('/api/v1/sender/geo/suggest?q=Plateau')->assertOk()->assertJsonPath('data.0.title', 'Plateau')->assertJsonPath('data.0.lat', 5.32);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'country=ci'));
        $this->bt($tok)->getJson('/api/v1/sender/geo/config?platform=ios')->assertJsonPath('data.tiles_key', 'pk.WEB');
    }

    public function test_road_route_google_with_directions_fallback(): void
    {
        [$tok] = $this->sender();
        $q = '/api/v1/sender/geo/route?from_lat=5.36&from_lng=-3.99&to_lat=5.32&to_lng=-4.02';
        $this->bt($tok)->getJson($q)->assertStatus(503)->assertJsonPath('error.code', 'maps_unavailable');
        $this->maps('google');
        Http::fake([
            'routes.googleapis.com/*' => Http::response(['routes' => [['distanceMeters' => 6400, 'duration' => '840s', 'polyline' => ['encodedPolyline' => '_p~iF~ps|U_ulLnnqC_mqNvxq`@'],
                'legs' => [['steps' => [
                    ['distanceMeters' => 120, 'startLocation' => ['latLng' => ['latitude' => 38.5, 'longitude' => -120.2]], 'navigationInstruction' => ['maneuver' => 'DEPART', 'instructions' => 'Prendre la direction nord']],
                    ['distanceMeters' => 900, 'startLocation' => ['latLng' => ['latitude' => 40.7, 'longitude' => -120.95]], 'navigationInstruction' => ['maneuver' => 'TURN_RIGHT', 'instructions' => 'Tourner à droite sur Rue Sunde Feh']],
                ]]]]]]),
        ]);
        $r = $this->bt($tok)->getJson($q)->assertOk()->assertJsonPath('data.distance_m', 6400)->assertJsonPath('data.duration_s', 840);
        $this->assertSame([38.5, -120.2], $r->json('data.points.0'));
        // virages du fournisseur pour le bandeau de guidage du livreur
        $this->assertSame(['lat' => 40.7, 'lng' => -120.95, 'maneuver' => 'TURN_RIGHT', 'text' => 'Tourner à droite sur Rue Sunde Feh', 'distance_m' => 900], $r->json('data.steps.1'));
        Http::assertSent(fn (Request $x) => str_contains($x->url(), 'computeRoutes') && str_contains($x->header('X-Goog-FieldMask')[0], 'navigationInstruction'));
        $this->assertStringNotContainsString('SRV-SECRET', $r->getContent());
        Http::assertSent(fn (Request $x) => str_contains($x->url(), 'computeRoutes') && $x->header('X-Goog-Api-Key')[0] === 'SRV-SECRET');
        // tracé haute précision, comme dans Google Maps (pas l'aperçu simplifié)
        Http::assertSent(fn (Request $x) => str_contains($x->url(), 'computeRoutes') && $x['polylineQuality'] === 'HIGH_QUALITY');
        // hors Côte d'Ivoire : refusé
        $this->bt($tok)->getJson('/api/v1/sender/geo/route?from_lat=48.85&from_lng=2.35&to_lat=5.32&to_lng=-4.02')->assertStatus(422);
    }

    public function test_road_route_fallback_and_failure(): void
    {
        $this->maps('google');
        Http::fake([
            'routes.googleapis.com/*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403),
            'maps.googleapis.com/maps/api/directions/*' => Http::sequence()
                ->push(['status' => 'OK', 'routes' => [['overview_polyline' => ['points' => '_p~iF~ps|U'], 'legs' => [['distance' => ['value' => 3100], 'duration' => ['value' => 500],
                    'steps' => [['polyline' => ['points' => '_p~iF~ps|U_ulLnnqC'], 'start_location' => ['lat' => 38.5, 'lng' => -120.2], 'html_instructions' => 'Prendre <b>nord</b>', 'distance' => ['value' => 100]],
                        ['polyline' => ['points' => '_flwFn`faV_mqNvxq`@'], 'start_location' => ['lat' => 40.7, 'lng' => -120.95], 'maneuver' => 'turn-left', 'html_instructions' => 'Tourner à <b>gauche</b> sur <b>Bd Latrille</b><div>Destination à droite</div>', 'distance' => ['value' => 3000]]]]]]]])
                ->push(['status' => 'REQUEST_DENIED']),
        ]);
        [$tok] = $this->sender();
        $r = $this->bt($tok)->getJson('/api/v1/sender/geo/route?from_lat=5.36&from_lng=-3.99&to_lat=5.32&to_lng=-4.02')->assertOk()->assertJsonPath('data.distance_m', 3100);
        // repli Directions : polylignes détaillées des étapes, pas l'aperçu (1 point)
        $this->assertSame([[38.5, -120.2], [40.7, -120.95], [43.252, -126.453]], $r->json('data.points'));
        $this->assertSame('TURN_LEFT', $r->json('data.steps.1.maneuver'));
        $this->assertSame('Tourner à gauche sur Bd Latrille Destination à droite', $r->json('data.steps.1.text'));
        // aucun tracé inventé quand le fournisseur refuse
        $this->bt($tok)->getJson('/api/v1/sender/geo/route?from_lat=5.37&from_lng=-3.98&to_lat=5.32&to_lng=-4.02')->assertStatus(502)->assertJsonPath('error.code', 'route_unavailable');
    }
}
