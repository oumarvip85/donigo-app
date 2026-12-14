<?php

namespace Database\Seeders;

use App\Models\IntegrationConfig;
use App\Support\Integrations;
use App\Support\Rbac;
use Illuminate\Database\Seeder;

/** Données de référence (production comprise) : permissions, rôles, intégrations non configurées. Aucune donnée métier. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Rbac::sync();
        $integrations = [
            'payments.aggregator' => 'Paiements (agrégateur)', 'payments.orange_money' => 'Orange Money', 'payments.mtn_momo' => 'MTN MoMo', 'payments.moov_money' => 'Moov Money', 'payments.wave' => 'Wave',
            'payments.card' => 'Carte bancaire (agrégateur agréé)', 'maps' => 'Service cartographique (distances)', 'sms' => 'SMS', 'push' => 'Push (FCM/APNs)', 'mail' => 'E-mail transactionnel',
        ];
        foreach ($integrations as $key => $label) {
            IntegrationConfig::firstOrCreate(['key' => $key], ['label' => Integrations::CATALOG[$key]['label'] ?? $label, 'status' => 'not_configured']);
        }
    }
}
