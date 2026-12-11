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
