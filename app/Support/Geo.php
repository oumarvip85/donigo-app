<?php

namespace App\Support;

use App\Models\IntegrationConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Recherche d'adresses limitée à la Côte d'Ivoire, via le fournisseur configuré dans Intégrations > Cartographie.
 * La clé serveur reste côté serveur ; l'application ne reçoit que les clés publiques restreintes (affichage de carte).
 * Aucune adresse inventée : sans fournisseur configuré, l'appelant reçoit maps_unavailable et garde la saisie manuelle.
 */
class Geo
{
    /** Emprise de la Côte d'Ivoire (avec marge) : tout point hors de cette boîte est refusé. */
    public const BOX = ['lat' => [4.2, 10.8], 'lng' => [-8.7, -2.4]];

    /** Centre par défaut (Plateau, Abidjan) quand la position est inconnue. */
    public const CENTER = [5.3236, -4.0237];

    public static function inCi(float $lat, float $lng): bool
    {
        return $lat >= self::BOX['lat'][0] && $lat <= self::BOX['lat'][1] && $lng >= self::BOX['lng'][0] && $lng <= self::BOX['lng'][1];
    }

    /** @return array{0:string,1:array}|null [fournisseur, secrets] */
    public static function provider(): ?array
    {
        $i = IntegrationConfig::where('key', 'maps')->first();
        if (! $i || ! in_array($i->provider, ['google', 'mapbox'], true) || in_array($i->status, ['not_configured', 'disabled'], true)) {
            return null;
        }
        $s = $i->secrets();

        return empty($s['server_key']) ? null : [$i->provider, $s];
    }

    /** Configuration d'affichage pour les applications : fournisseur et clé publique de la plateforme demandée. */
    public static function clientConfig(string $platform): array
    {
        $p = self::provider();
        $key = $p ? ($p[1][$platform.'_key'] ?? null) : null;
        if ($p && $p[0] === 'mapbox' && ! $key) {
            $key = $p[1]['web_key'] ?? null; // jeton public Mapbox (pk.) utilisable partout
        }

        return [
            'available' => (bool) $p, 'provider' => $p[0] ?? null, 'tiles_key' => $key,
            'country' => 'CI', 'center' => ['lat' => self::CENTER[0], 'lng' => self::CENTER[1]],
            'bounds' => ['south' => self::BOX['lat'][0], 'north' => self::BOX['lat'][1], 'west' => self::BOX['lng'][0], 'east' => self::BOX['lng'][1]],
        ];
    }

    /** Suggestions en direct. Chaque entrée : id, title, subtitle, et lat/lng quand le fournisseur les donne d'emblée. */
    public static function suggest(string $q, ?float $lat, ?float $lng, ?string $session): array
    {
        [$prov, $s] = self::need();
        $near = $lat !== null && $lng !== null && self::inCi($lat, $lng) ? [$lat, $lng] : null;
        $ck = 'geo:s:'.md5($prov.'|'.mb_strtolower($q).'|'.($near ? round($near[0], 2).','.round($near[1], 2) : '-'));

        return Cache::remember($ck, 600, fn () => $prov === 'google' ? self::googleSuggest($s['server_key'], $q, $near, $session) : self::mapboxSuggest($s['server_key'], $q, $near));
    }

    /** Détails d'une suggestion : adresse normalisée et coordonnées. */
    public static function place(string $id, ?string $session): array
    {
        [$prov, $s] = self::need();
        if ($prov === 'mapbox' || str_starts_with($id, 'geo:')) {
            [$lat, $lng] = array_map('floatval', explode(',', substr($id, 4)) + [0, 0]);

            return self::reverse($lat, $lng);
        }

        return Cache::remember('geo:p:'.md5($id), 3600, fn () => self::googlePlace($s['server_key'], $id, $session));
    }

    /** Adresse d'un point GPS (géocodage inverse). */
    public static function reverse(float $lat, float $lng): array
    {
        if (! self::inCi($lat, $lng)) {
            throw new GeoException('outside_ci', 'Position hors de Côte d\'Ivoire : le service n\'est disponible qu\'en Côte d\'Ivoire.', 422);
        }
        [$prov, $s] = self::need();
        $ck = 'geo:r:'.$prov.':'.round($lat, 4).','.round($lng, 4);

        return Cache::remember($ck, 86400, fn () => $prov === 'google' ? self::googleReverse($s['server_key'], $lat, $lng) : self::mapboxReverse($s['server_key'], $lat, $lng));
    }

    /**
     * Itinéraire routier entre deux points (Côte d'Ivoire) : tracé, distance et durée réels du fournisseur.
     * Aucun tracé inventé : sans réponse du fournisseur, route_unavailable.
     *
     * steps : manœuvres du fournisseur (virages) pour le guidage de secours du livreur ; [] si absentes.
     *
     * @return array{points: list<array{0:float,1:float}>, distance_m:int, duration_s:int, provider:string, steps: list<array{lat:float,lng:float,maneuver:string,text:string,distance_m:int}>}
     */
    public static function route(float $fLat, float $fLng, float $tLat, float $tLng): array
    {
        if (! self::inCi($fLat, $fLng) || ! self::inCi($tLat, $tLng)) {
            throw new GeoException('outside_ci', 'Trajet hors de Côte d\'Ivoire.', 422);
        }
        [$prov, $s] = self::need();
        // départ arrondi à ~20 m : un livreur immobile ne relance pas le calcul
        $ck = 'geo:route3:'.$prov.':'.round($fLat, 4).','.round($fLng, 4).'>'.round($tLat, 5).','.round($tLng, 5);
        if ($hit = Cache::get($ck)) {
            return $hit;
        }
        $r = $prov === 'google' ? self::googleRoute($s['server_key'], $fLat, $fLng, $tLat, $tLng) : self::mapboxRoute($s['server_key'], $fLat, $fLng, $tLat, $tLng);
        if (! $r) {
            throw new GeoException('route_unavailable', 'Itinéraire routier indisponible pour le moment.', 502);
        }
        Cache::put($ck, $r, 120);

        return $r;
    }

    private static function googleRoute(string $key, float $fLat, float $fLng, float $tLat, float $tLng): ?array
    {
        // Routes API (computeRoutes), tracé haute précision (l'aperçu par défaut coupe les virages et traverse les pâtés), repli sur l'ancienne Directions API si Routes n'est pas activée sur la clé
        try {
            $wp = fn ($a, $b) => ['location' => ['latLng' => ['latitude' => $a, 'longitude' => $b]]];
            $res = Http::timeout(10)->withHeaders(['X-Goog-Api-Key' => $key, 'X-Goog-FieldMask' => 'routes.distanceMeters,routes.duration,routes.polyline.encodedPolyline,routes.legs.steps.distanceMeters,routes.legs.steps.startLocation,routes.legs.steps.navigationInstruction'])
                ->post('https://routes.googleapis.com/directions/v2:computeRoutes', ['origin' => $wp($fLat, $fLng), 'destination' => $wp($tLat, $tLng), 'travelMode' => 'DRIVE', 'polylineQuality' => 'HIGH_QUALITY', 'languageCode' => 'fr', 'regionCode' => 'CI']);
            $x = $res->json('routes.0');
            if ($res->ok() && ! empty($x['polyline']['encodedPolyline'])) {
                return ['points' => self::decode($x['polyline']['encodedPolyline']), 'distance_m' => (int) ($x['distanceMeters'] ?? 0), 'duration_s' => (int) rtrim((string) ($x['duration'] ?? '0'), 's'), 'provider' => 'google',
                    'steps' => self::steps($x['legs'][0]['steps'] ?? [], fn ($st) => [$st['startLocation']['latLng']['latitude'] ?? null, $st['startLocation']['latLng']['longitude'] ?? null, $st['navigationInstruction']['maneuver'] ?? '', $st['navigationInstruction']['instructions'] ?? '', $st['distanceMeters'] ?? 0])];
            }
            $g = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/directions/json', ['origin' => $fLat.','.$fLng, 'destination' => $tLat.','.$tLng, 'mode' => 'driving', 'language' => 'fr', 'region' => 'ci', 'key' => $key])->json();
            $leg = $g['routes'][0]['legs'][0] ?? null;
            if (($g['status'] ?? '') === 'OK' && $leg) {
                // tracé détaillé : polylignes de chaque étape bout à bout (l'aperçu global est simplifié)
                $pts = [];
                foreach ($leg['steps'] ?? [] as $st) {
                    $seg = self::decode($st['polyline']['points'] ?? '');
                    if ($pts && $seg && $pts[count($pts) - 1] === $seg[0]) {
                        array_shift($seg);
                    }
                    array_push($pts, ...$seg);
                }

                return ['points' => count($pts) >= 2 ? $pts : self::decode($g['routes'][0]['overview_polyline']['points']), 'distance_m' => (int) $leg['distance']['value'], 'duration_s' => (int) $leg['duration']['value'], 'provider' => 'google',
                    'steps' => self::steps($leg['steps'] ?? [], fn ($st) => [$st['start_location']['lat'] ?? null, $st['start_location']['lng'] ?? null, strtoupper(str_replace('-', '_', $st['maneuver'] ?? '')), strip_tags(str_replace('<div', ' <div', $st['html_instructions'] ?? '')), $st['distance']['value'] ?? 0])];
            }
            report(new \RuntimeException('Geo route: '.($res->json('error.status') ?? $res->status()).' / '.($g['status'] ?? '?')));
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }

    private static function mapboxRoute(string $key, float $fLat, float $fLng, float $tLat, float $tLng): ?array
    {
        try {
            $r = Http::timeout(10)->get("https://api.mapbox.com/directions/v5/mapbox/driving/{$fLng},{$fLat};{$tLng},{$tLat}", ['geometries' => 'polyline', 'overview' => 'full', 'steps' => 'true', 'language' => 'fr', 'access_token' => $key]);
            $x = $r->json('routes.0');
            if ($r->ok() && ! empty($x['geometry'])) {
                return ['points' => self::decode($x['geometry']), 'distance_m' => (int) round($x['distance'] ?? 0), 'duration_s' => (int) round($x['duration'] ?? 0), 'provider' => 'mapbox',
                    'steps' => self::steps($x['legs'][0]['steps'] ?? [], fn ($st) => [$st['maneuver']['location'][1] ?? null, $st['maneuver']['location'][0] ?? null, strtoupper(trim(($st['maneuver']['type'] ?? '').'_'.str_replace(' ', '_', $st['maneuver']['modifier'] ?? ''), '_')), $st['maneuver']['instruction'] ?? '', (int) round($st['distance'] ?? 0)])];
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return null;
    }

    /**
     * Étapes normalisées : point de manœuvre, code de manœuvre (TURN_RIGHT, ROUNDABOUT_LEFT…), consigne en français, longueur.
     * Les étapes sans point sont écartées ; jamais de consigne inventée.
     */
    private static function steps(array $raw, callable $f): array
    {
        $out = [];
        foreach ($raw as $st) {
            [$lat, $lng, $man, $text, $len] = $f($st);
            if (! is_numeric($lat) || ! is_numeric($lng)) {
                continue;
            }
            $out[] = ['lat' => round((float) $lat, 6), 'lng' => round((float) $lng, 6), 'maneuver' => substr((string) $man, 0, 40), 'text' => trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $text, ENT_QUOTES)) ?? ''), 'distance_m' => (int) $len];
        }

        return $out;
    }

    /** Polyligne encodée (précision 5) → liste [lat, lng]. */
    public static function decode(string $enc): array
    {
        $pts = [];
        $i = $lat = $lng = 0;
        $n = strlen($enc);
        while ($i < $n) {
            foreach ([0, 1] as $k) {
                $shift = $res = 0;
                do {
                    $b = ord($enc[$i++]) - 63;
                    $res |= ($b & 0x1F) << $shift;
                    $shift += 5;
                } while ($b >= 0x20 && $i < $n);
                $d = ($res & 1) ? ~($res >> 1) : ($res >> 1);
                $k === 0 ? $lat += $d : $lng += $d;
            }
            $pts[] = [round($lat / 1e5, 5), round($lng / 1e5, 5)];
        }

        return $pts;
    }

    private static function need(): array
    {
        return self::provider() ?? throw new GeoException('maps_unavailable', 'Cartographie non configurée : saisissez l\'adresse manuellement.', 503);
    }

    private static function fail(string $why): never
    {
        report(new \RuntimeException('Geo: '.$why));

        throw new GeoException('maps_error', 'Recherche d\'adresse momentanément indisponible. Réessayez ou saisissez l\'adresse.', 502);
    }

    // ---- Google ----

    private static function googleSuggest(string $key, string $q, ?array $near, ?string $session): array
    {
        $body = ['input' => $q, 'includedRegionCodes' => ['ci'], 'languageCode' => 'fr', 'regionCode' => 'ci'];
        if ($near) {
            $body['locationBias'] = ['circle' => ['center' => ['latitude' => $near[0], 'longitude' => $near[1]], 'radius' => 30000.0]];
            $body['origin'] = ['latitude' => $near[0], 'longitude' => $near[1]];
        }
        if ($session) {
            $body['sessionToken'] = $session;
        }
        $r = Http::timeout(8)->withHeaders(['X-Goog-Api-Key' => $key])->post('https://places.googleapis.com/v1/places:autocomplete', $body);
        if ($r->ok()) {
            return collect($r->json('suggestions') ?? [])->pluck('placePrediction')->filter()->take(8)->map(fn ($p) => [
                'id' => $p['placeId'],
                'title' => $p['structuredFormat']['mainText']['text'] ?? $p['text']['text'] ?? '',
                'subtitle' => self::stripCountry($p['structuredFormat']['secondaryText']['text'] ?? ''),
                'distance_m' => $p['distanceMeters'] ?? null,
            ])->values()->all();
        }
        // Places API non activée : repli sur le géocodage (moins de résultats, coordonnées directes).
        $g = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/geocode/json', ['address' => $q, 'components' => 'country:CI', 'language' => 'fr', 'key' => $key])->json();
        if (! in_array($g['status'] ?? '', ['OK', 'ZERO_RESULTS'], true)) {
            self::fail('google autocomplete HTTP '.$r->status().' / geocode '.($g['status'] ?? '?'));
        }

        return collect($g['results'] ?? [])->take(6)->map(function ($x) {
            $a = self::googleAddress($x);

            return ['id' => 'geo:'.$a['lat'].','.$a['lng'], 'title' => $a['title'], 'subtitle' => $a['subtitle'], 'lat' => $a['lat'], 'lng' => $a['lng'], 'commune' => $a['commune']];
        })->filter(fn ($x) => self::inCi($x['lat'], $x['lng']))->values()->all();
    }

    private static function googlePlace(string $key, string $id, ?string $session): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{10,300}$/', $id)) {
            throw new GeoException('validation_failed', 'Lieu inconnu.', 422);
        }
        $r = Http::timeout(8)->withHeaders(['X-Goog-Api-Key' => $key, 'X-Goog-FieldMask' => 'id,displayName,formattedAddress,location,addressComponents'])
            ->get('https://places.googleapis.com/v1/places/'.$id, array_filter(['languageCode' => 'fr', 'sessionToken' => $session]));
        if (! $r->ok()) {
            self::fail('google place HTTP '.$r->status());
        }
        $p = $r->json();
        $lat = (float) ($p['location']['latitude'] ?? 0);
        $lng = (float) ($p['location']['longitude'] ?? 0);
        if (! self::inCi($lat, $lng)) {
            throw new GeoException('outside_ci', 'Adresse hors de Côte d\'Ivoire.', 422);
        }
        $comps = collect($p['addressComponents'] ?? [])->map(fn ($c) => ['long_name' => $c['longText'] ?? '', 'types' => $c['types'] ?? []])->all();
        $commune = self::commune($comps);
        $title = $p['displayName']['text'] ?? self::street($comps) ?? $commune ?? 'Position sélectionnée';

        return self::out($title, self::stripCountry($p['formattedAddress'] ?? ''), $commune, $lat, $lng);
    }

    private static function googleReverse(string $key, float $lat, float $lng): array
    {
        $g = Http::timeout(8)->get('https://maps.googleapis.com/maps/api/geocode/json', ['latlng' => $lat.','.$lng, 'language' => 'fr', 'key' => $key])->json();
        if (($g['status'] ?? '') === 'ZERO_RESULTS') {
            return self::out('Position sélectionnée', '', null, $lat, $lng);
        }
        if (($g['status'] ?? '') !== 'OK') {
            self::fail('google reverse '.($g['status'] ?? '?'));
        }
        $best = collect($g['results'])->first(fn ($x) => ! array_intersect($x['types'] ?? [], ['plus_code'])) ?? $g['results'][0];
        $a = self::googleAddress($best);
        // À Abidjan la commune est une « sublocality » souvent absente du résultat le plus précis : la chercher dans tous.
        $a['commune'] = collect($g['results'])->map(fn ($x) => self::commune($x['address_components'] ?? [], true))->filter()->first() ?? $a['commune'];

        return self::out($a['title'], $a['subtitle'], $a['commune'], $lat, $lng);
    }

    private static function googleAddress(array $x): array
    {
        $comps = $x['address_components'] ?? [];
        $commune = self::commune($comps);
        $title = self::street($comps) ?? $commune ?? 'Position sélectionnée';
        $sub = self::stripCountry($x['formatted_address'] ?? '');

        return ['title' => $title, 'subtitle' => $sub, 'commune' => $commune, 'lat' => (float) $x['geometry']['location']['lat'], 'lng' => (float) $x['geometry']['location']['lng']];
    }

    private static function street(array $comps): ?string
    {
        $get = fn (string $t) => collect($comps)->first(fn ($c) => in_array($t, $c['types'] ?? [], true))['long_name'] ?? null;
        $route = $get('route');
        $name = $get('point_of_interest') ?? $get('establishment') ?? $get('premise');
        $hood = $get('neighborhood') ?? $get('sublocality_level_2');

        return $name ?? ($route ? trim(($get('street_number') ?? '').' '.$route) : null) ?? $hood;
    }

    private static function commune(array $comps, bool $subOnly = false): ?string
    {
        foreach ($subOnly ? ['sublocality_level_1', 'sublocality'] : ['sublocality_level_1', 'sublocality', 'locality', 'administrative_area_level_3', 'administrative_area_level_2'] as $t) {
            foreach ($comps as $c) {
                if (in_array($t, $c['types'] ?? [], true) && ($c['long_name'] ?? '') !== '') {
                    return $c['long_name'];
                }
            }
        }

        return null;
    }

    // ---- Mapbox ----

    private static function mapboxSuggest(string $key, string $q, ?array $near): array
    {
        $r = Http::timeout(8)->get('https://api.mapbox.com/search/geocode/v6/forward', array_filter([
            'q' => $q, 'country' => 'ci', 'language' => 'fr', 'autocomplete' => 'true', 'limit' => 8, 'access_token' => $key,
            'proximity' => $near ? $near[1].','.$near[0] : null,
        ]));
        if (! $r->ok()) {
            self::fail('mapbox forward HTTP '.$r->status());
        }

        return collect($r->json('features') ?? [])->map(function ($f) {
            [$lng, $lat] = $f['geometry']['coordinates'];
            $p = $f['properties'] ?? [];

            return ['id' => 'geo:'.$lat.','.$lng, 'title' => $p['name'] ?? '', 'subtitle' => self::stripCountry($p['place_formatted'] ?? ''), 'lat' => (float) $lat, 'lng' => (float) $lng, 'commune' => self::mapboxCommune($p)];
        })->filter(fn ($x) => self::inCi($x['lat'], $x['lng']))->values()->all();
    }

    private static function mapboxReverse(string $key, float $lat, float $lng): array
    {
        $r = Http::timeout(8)->get('https://api.mapbox.com/search/geocode/v6/reverse', ['longitude' => $lng, 'latitude' => $lat, 'country' => 'ci', 'language' => 'fr', 'limit' => 1, 'access_token' => $key]);
        if (! $r->ok()) {
            self::fail('mapbox reverse HTTP '.$r->status());
        }
        $p = $r->json('features.0.properties');

        return $p ? self::out($p['name'] ?? 'Position sélectionnée', self::stripCountry($p['place_formatted'] ?? ''), self::mapboxCommune($p), $lat, $lng) : self::out('Position sélectionnée', '', null, $lat, $lng);
    }

    private static function mapboxCommune(array $p): ?string
    {
        $c = $p['context'] ?? [];

        return $c['locality']['name'] ?? $c['place']['name'] ?? $c['district']['name'] ?? null;
    }

    private static function stripCountry(string $s): string
    {
        return trim(preg_replace('/,?\s*(Côte d[\'’]Ivoire|Cote d[\'’]Ivoire|Ivory Coast)\s*$/iu', '', $s), ', ');
    }

    private static function out(string $title, string $sub, ?string $commune, float $lat, float $lng): array
    {
        return ['title' => $title, 'subtitle' => $sub, 'commune' => $commune, 'label' => $sub !== '' && ! str_contains($sub, $title) ? $title.', '.$sub : ($sub ?: $title), 'lat' => round($lat, 7), 'lng' => round($lng, 7)];
    }
}
