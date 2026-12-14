<?php

namespace App\Console\Commands;

use App\Support\Rtdb;
use Illuminate\Console\Command;

/** Détecte la base Firebase Realtime Database du projet et installe les règles de lecture par mission (écriture serveur seule). */
class TrackingRtdbSetup extends Command
{
    protected $signature = 'tracking:rtdb-setup';

    protected $description = 'Détecte Firebase Realtime Database et installe les règles du suivi en direct';

    public function handle(): int
    {
        $url = Rtdb::url(true);
        if (! $url) {
            $this->error('Base Realtime Database introuvable (créez-la dans la console Firebase, région europe-west1, mode verrouillé).');

            return self::FAILURE;
        }
        $this->info('Base détectée : '.parse_url($url, PHP_URL_HOST));
        if (! Rtdb::installRules()) {
            $this->error('Installation des règles refusée.');

            return self::FAILURE;
        }
        $this->info('Règles installées : lecture par mission autorisée, écriture serveur seule.');
        $ok = Rtdb::write('PUT', 'tracking_acl/_probe', true) && Rtdb::write('DELETE', 'tracking_acl/_probe');
        $this->info('Écriture serveur : '.($ok ? 'OK' : 'échec'));
        $this->info('Jeton personnalisé : '.(Rtdb::customToken('probe') ? 'signé' : 'échec'));

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
