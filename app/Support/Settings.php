<?php

namespace App\Support;

use App\Models\PlatformSetting;

/** Réglages plateforme versionnés, avec valeurs de développement explicites et configurables. */
class Settings
{
    public const DEFAULTS = [
        'identity' => ['brand_name' => 'Livraison', 'logo_path' => null, 'support_email' => null, 'support_phone' => null],
        'localization' => ['language' => 'fr-CI', 'currency' => 'XOF', 'timezone' => 'Africa/Abidjan', 'phone_prefix' => '+225', 'cities' => ['Abidjan']],
        'finance' => ['default_commission_bps' => null, 'payout_min_xof' => 0, 'payout_requires_two_people' => true, 'invoice_due_days' => 15],
        // D26 — place de marché : paramètres d'exploitation (aucun prix : l'expéditeur propose, le livreur accepte ou contre-propose)
        'marketplace' => ['enabled' => false, 'commission_bps' => null, 'min_price_xof' => null, 'wave_seconds' => 30,
            'max_radius_km' => 15, 'offer_ttl_seconds' => 60, 'distance_min_prices' => [['max_km' => 5, 'price_xof' => 800], ['max_km' => 10, 'price_xof' => 1000], ['max_km' => 20, 'price_xof' => 1500], ['max_km' => null, 'price_xof' => 2000]], 'gps_stale_minutes' => 5, 'search_minutes' => 20, 'booking_min_minutes' => 60,
            'reminder_minutes' => [60, 15], 'max_active_missions' => 1],
        'security' => ['session_idle_minutes' => 30, 'invitation_ttl_hours' => 72, 'mfa_required_platform' => true, 'password_min_length' => 12],
        'partners' => [
            'checklist' => [
                'registry_verified' => 'Registre de commerce vérifié',
                'manager_id_verified' => 'Pièce d\'identité du responsable vérifiée',
                'coverage_confirmed' => 'Zones de couverture confirmées',
                'contract_signed' => 'Contrat partenaire signé',
            ],
            'document_types' => [
                'registry' => ['label' => 'Registre de commerce (RCCM)', 'required' => true],
                'manager_id' => ['label' => 'Pièce d\'identité du responsable', 'required' => true],
                'tax' => ['label' => 'Attestation fiscale', 'required' => false],
                'insurance' => ['label' => 'Attestation d\'assurance', 'required' => false],
                'contract' => ['label' => 'Contrat signé', 'required' => false],
            ],
        ],
    ];

    public static function get(string $section): array
    {
        $row = PlatformSetting::where('section', $section)->first();

        return array_replace_recursive(self::DEFAULTS[$section] ?? [], $row?->value ?? []);
    }

    public static function version(string $section): int
    {
        return (int) (PlatformSetting::where('section', $section)->value('version') ?? 0);
    }
}
