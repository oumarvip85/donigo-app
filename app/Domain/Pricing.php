<?php

namespace App\Domain;

use App\Models\IntegrationConfig;
use App\Models\ParcelTemplate;
use App\Models\Quote;
use App\Models\ServiceArea;
use App\Models\ServiceLevel;
use App\Models\Tariff;
use App\Models\TariffVersion;
use App\Support\DomainError;
use Illuminate\Support\Carbon;

/**
 * Calcul serveur du prix : base + distance facturable × tarif/km + suppléments − remise + taxes, minimum.
 * Entiers XOF, arrondi déterministe à l'unité supérieure pour la part kilométrique et pondérale.
 * Distance : uniquement si fournie par le service cartographique configuré ; sinon tarif fixe (base + suppléments).
 */
class Pricing
{
    public static function effectiveVersion(Tariff $tariff, ?Carbon $at = null): ?TariffVersion
    {
        return TariffVersion::where('tariff_id', $tariff->id)->where('effective_at', '<=', $at ?? now())
            ->orderByDesc('effective_at')->orderByDesc('version')->first();
    }

    public static function mapsAvailable(): bool
    {
        return IntegrationConfig::where('key', 'maps')->value('status') === 'active';
    }

    /**
     * @param  array{distance_m?: ?int, weight_g?: ?int, template_code?: ?string, distance_is_test?: bool}  $in
     */
    public static function compute(TariffVersion $v, ServiceLevel $level, array $in): array
    {
        $lines = [];
        $lines[] = ['code' => 'base', 'label' => 'Tarif de base', 'amount' => (int) $v->base_xof];

        $distance = $in['distance_m'] ?? null;
        $distanceSource = $distance === null ? 'unavailable' : (! empty($in['distance_is_test']) ? 'test_input' : 'maps');
        if ($distance !== null && $v->per_km_xof > 0) {
            $billable = max(0, (int) $distance - $v->included_km * 1000);
            $amt = intdiv($billable * (int) $v->per_km_xof + 999, 1000);
            if ($amt > 0) {
                $lines[] = ['code' => 'distance', 'label' => 'Distance facturable '.number_format($billable / 1000, 1, ',', ' ').' km', 'amount' => $amt];
            }
        }

        $w = (int) ($in['weight_g'] ?? 0);
        if ($v->per_kg_xof > 0 && $w > $v->weight_threshold_g) {
            $over = $w - $v->weight_threshold_g;
            $amt = intdiv($over * (int) $v->per_kg_xof + 999, 1000);
            $lines[] = ['code' => 'weight', 'label' => 'Supplément poids', 'amount' => $amt];
        }

        if (! empty($in['template_code'])) {
            $tpl = ParcelTemplate::where('code', $in['template_code'])->where('active', true)->first();
            if (! $tpl) {
                throw DomainError::rule('template_unavailable', 'Gabarit de colis indisponible.');
            }
            if ($w && $w > $tpl->max_weight_g) {
                throw DomainError::rule('too_heavy', 'Le poids dépasse le maximum du gabarit.');
            }
            if ($tpl->surcharge_xof > 0) {
                $lines[] = ['code' => 'size', 'label' => 'Supplément gabarit '.$tpl->name, 'amount' => (int) $tpl->surcharge_xof];
            }
        }
        if ($level->max_weight_g && $w > $level->max_weight_g) {
            throw DomainError::rule('too_heavy', 'Le poids dépasse la limite du service.');
        }

        if ($level->code === 'express' && $v->urgency_xof > 0) {
            $lines[] = ['code' => 'urgency', 'label' => 'Supplément urgence', 'amount' => (int) $v->urgency_xof];
        }

        $subtotal = array_sum(array_column($lines, 'amount'));
        if ($v->minimum_xof > $subtotal) {
            $lines[] = ['code' => 'minimum', 'label' => 'Ajustement au minimum', 'amount' => (int) $v->minimum_xof - $subtotal];
        }
        $total = array_sum(array_column($lines, 'amount'));

        return ['lines' => $lines, 'tax_xof' => 0, 'tax_note' => 'Aucune taxe configurée', 'total_xof' => $total, 'distance_source' => $distanceSource, 'tariff_version' => $v->version];
    }

    /** Zone active d'une entreprise couvrant une commune (et, si polygone et coordonnées, le point). */
    public static function areaFor(int $companyId, string $commune, ?float $lat = null, ?float $lng = null): ?ServiceArea
    {
        $areas = ServiceArea::where('company_id', $companyId)->where('active', true)->get();
        foreach ($areas as $a) {
            if ($lat !== null && $lng !== null && $a->polygon && count($a->polygon) >= 3) {
                if (self::inPolygon($lat, $lng, $a->polygon)) {
                    return $a;
                }
            } elseif (mb_strtolower(trim($a->commune)) === mb_strtolower(trim($commune))) {
                return $a;
            }
        }

        return null;
    }

    public static function inPolygon(float $lat, float $lng, array $poly): bool
    {
        $in = false;
        $n = count($poly);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$yi, $xi] = [$poly[$i][0], $poly[$i][1]];
            [$yj, $xj] = [$poly[$j][0], $poly[$j][1]];
            if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $in = ! $in;
            }
        }

        return $in;
    }

    /** Devis figé pour un tenant : zone d'origine et de destination couvertes, service actif, tarif effectif. */
    public static function quote(int $companyId, ServiceLevel $level, array $in): Quote
    {
        if (! $level->active || $level->company_id !== $companyId) {
            throw DomainError::rule('service_unavailable', 'Service indisponible.');
        }
        $from = self::areaFor($companyId, $in['origin_commune'] ?? '', $in['origin_lat'] ?? null, $in['origin_lng'] ?? null);
        $to = self::areaFor($companyId, $in['destination_commune'] ?? '', $in['dest_lat'] ?? null, $in['dest_lng'] ?? null);
        if (! $from || ! $to) {
            throw DomainError::rule('out_of_coverage', 'Adresse hors couverture.');
        }
        if ($level->area_ids && ! in_array($from->id, $level->area_ids, true)) {
            throw DomainError::rule('service_unavailable', 'Service non proposé dans cette zone.');
        }
        $tariff = Tariff::where(['area_id' => $from->id, 'service_level_id' => $level->id])->first();
        $v = $tariff ? self::effectiveVersion($tariff) : null;
        if (! $v) {
            throw DomainError::rule('no_tariff', 'Aucun tarif publié pour cette zone et ce service.');
        }
        $b = self::compute($v, $level, $in);

        return Quote::create([
            'company_id' => $companyId, 'tariff_version_id' => $v->id, 'inputs' => $in + ['area_id' => $from->id, 'dest_area_id' => $to->id, 'service_level_id' => $level->id],
            'breakdown' => $b, 'total_xof' => $b['total_xof'], 'status' => 'open', 'expires_at' => now()->addMinutes(30),
        ]);
    }
}
