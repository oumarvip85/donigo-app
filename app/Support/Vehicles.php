<?php

namespace App\Support;

use App\Models\MinPriceRule;
use App\Models\VehicleType;
use Illuminate\Support\Facades\Cache;

/**
 * D51 : catalogue des véhicules et prix minimum, gérés par le super administrateur.
 * Lecture mise en cache, invalidée à chaque modification (effet immédiat dans les applications).
 */
class Vehicles
{
    private const KEY = 'catalog:v1';

    public static function flush(): void
    {
        Cache::forget(self::KEY);
    }

    private static function data(): array
    {
        return Cache::remember(self::KEY, 3600, fn () => [
            'types' => VehicleType::orderBy('sort')->orderBy('id')->get()->map(fn ($v) => [
                'code' => $v->code, 'label' => $v->label, 'image' => (bool) $v->image_path, 'v' => $v->image_version, 'parcel_size' => $v->parcel_size,
                'docs' => $v->required_docs ?: ['identity'], 'shipper' => $v->shipper_visible, 'active' => $v->active,
            ])->all(),
            'rules' => MinPriceRule::orderBy('from_km')->get()->map(fn ($x) => ['id' => $x->id, 'from_km' => $x->from_km, 'to_km' => $x->to_km, 'price_xof' => $x->price_xof, 'vehicles' => array_values($x->vehicles ?? [])])->all(),
        ]);
    }

    public static function imageUrl(string $code, int $v): string
    {
        return url('/api/v1/vehicle-types/'.rawurlencode($code).'/image').'?v='.$v;
    }

    /** Véhicules actifs ; $shipper = seulement ceux proposés aux expéditeurs. */
    public static function active(bool $shipper = false): array
    {
        return array_values(array_map(fn ($t) => ['value' => $t['code'], 'label' => $t['label'], 'image_url' => $t['image'] ? self::imageUrl($t['code'], $t['v']) : null, 'parcel_size' => $t['parcel_size']],
            array_filter(self::data()['types'], fn ($t) => $t['active'] && (! $shipper || $t['shipper']))));
    }

    /** code => libellé (actifs). */
    public static function labels(bool $shipper = false): array
    {
        return collect(self::active($shipper))->pluck('label', 'value')->all();
    }

    /** code => libellé, actifs ou non (affichage de l'historique). */
    public static function allLabels(): array
    {
        return collect(self::data()['types'])->pluck('label', 'code')->all();
    }

    public static function codes(bool $shipper = false): array
    {
        return array_keys(self::labels($shipper));
    }

    public static function allCodes(): array
    {
        return array_keys(self::allLabels());
    }

    public static function label(?string $code): ?string
    {
        return $code === null ? null : (self::allLabels()[$code] ?? $code);
    }

    public static function parcelSize(?string $code): ?string
    {
        return collect(self::data()['types'])->firstWhere('code', $code)['parcel_size'] ?? null;
    }

    public static function docs(?string $code): ?array
    {
        return collect(self::data()['types'])->firstWhere('code', $code)['docs'] ?? null;
    }

    public static function rules(): array
    {
        return self::data()['rules'];
    }

    /**
     * Prix minimum d'un trajet : règle couvrant la distance (km arrondi, au moins 1) pour le véhicule ;
     * sans véhicule choisi, la plus basse des règles couvrant la distance. null si aucune règle.
     */
    public static function minPrice(int $distanceM, ?string $vehicle): ?int
    {
        $km = max(1, (int) round($distanceM / 1000));
        $hits = array_filter(self::rules(), fn ($x) => $km >= $x['from_km'] && ($x['to_km'] === null || $km <= $x['to_km'])
            && ($vehicle === null || in_array($vehicle, $x['vehicles'], true)));

        return $hits ? min(array_column($hits, 'price_xof')) : null;
    }
}
