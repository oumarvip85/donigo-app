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
            'max_radius_km' => 15, 'offer_ttl_seconds' => 120, 'gps_stale_minutes' => 5, 'search_minutes' => 20, 'booking_min_minutes' => 60,
            'reminder_minutes' => [60, 15], 'max_active_missions' => 1,
            // article payé à la livraison : nouvelles courses bloquées si une somme encaissée n'est pas remise au vendeur après ce délai (0 = jamais)
            'article_remit_hours' => 0,
            // diffusion par cercles (immédiate) : d'abord les livreurs à moins de ring_start_km, puis + ring_step_km toutes les ring_seconds jusqu'au rayon maximum ;
            // les livreurs déjà sollicités gardent l'offre (et la sonnerie) pendant l'élargissement
            'ring_enabled' => true, 'ring_start_km' => 1, 'ring_step_km' => 1, 'ring_seconds' => 30,
            // envoi groupé : nombre maximum de colis ; véhicules autorisés (vide = tous)
            'group_max_stops' => 10, 'group_vehicles' => []],
        // configuration des applications mobiles (fonctions activées) : voir AppConfig
        'apps' => ['features' => []],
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
