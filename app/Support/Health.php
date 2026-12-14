<?php

namespace App\Support;

use App\Models\IntegrationConfig;
use App\Models\SystemHealthCheck;
use App\Models\SystemIncident;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/** Contrôles de santé réellement mesurés. Un service non configuré est « unknown », jamais « ok ». */
class Health
{
    public const SERVICES = [
        'api' => 'API', 'database' => 'Base de données', 'scheduler' => 'Tâches planifiées', 'storage' => 'Stockage privé',
        'notifications' => 'Notifications', 'payments' => 'Paiements', 'maps' => 'Cartographie',
    ];

    public static function runAll(): void
    {
        foreach (array_keys(self::SERVICES) as $s) {
            $t = microtime(true);
            try {
                [$status, $detail] = self::check($s);
            } catch (\Throwable $e) {
                [$status, $detail] = ['down', mb_substr(class_basename($e).': '.$e->getMessage(), 0, 180)];
            }
            $ms = (int) round((microtime(true) - $t) * 1000);
            $prev = SystemHealthCheck::where('service', $s)->latest('id')->value('status');
            SystemHealthCheck::create(['service' => $s, 'status' => $status, 'latency_ms' => in_array($status, ['ok', 'degraded'], true) ? $ms : null, 'detail' => $detail, 'checked_at' => now()]);
            if (in_array($status, ['down', 'degraded'], true) && $prev !== $status) {
                SystemIncident::create(['service' => $s, 'severity' => $status === 'down' ? 'critical' : 'warning', 'title' => self::SERVICES[$s].' : '.($status === 'down' ? 'indisponible' : 'dégradé'), 'detail' => $detail, 'started_at' => now()]);
            }
            if ($status === 'ok') {
                SystemIncident::where('service', $s)->whereNull('resolved_at')->update(['resolved_at' => now()]);
            }
        }
        SystemHealthCheck::where('checked_at', '<', now()->subDays(30))->delete();
    }

    private static function check(string $s): array
    {
        switch ($s) {
            case 'api':
                return ['ok', 'PHP '.PHP_VERSION];
            case 'database':
                $t = microtime(true);
                DB::select('select 1');
                $ms = (microtime(true) - $t) * 1000;

                return [$ms > 500 ? 'degraded' : 'ok', 'Requête test en '.round($ms, 1).' ms'];
            case 'scheduler':
                $beat = Cache::get('scheduler:heartbeat');
                if (! $beat) {
                    return ['unknown', 'Aucun battement du planificateur enregistré'];
                }
                $age = now()->timestamp - (int) $beat;

                return [$age > 300 ? 'down' : ($age > 120 ? 'degraded' : 'ok'), 'Dernier passage il y a '.$age.' s'];
            case 'storage':
                $p = 'private/health/'.uniqid().'.txt';
                Storage::disk('local')->put($p, 'ok');
                $ok = Storage::disk('local')->get($p) === 'ok';
                Storage::disk('local')->delete($p);

                return [$ok ? 'ok' : 'down', $ok ? 'Écriture et lecture vérifiées' : 'Lecture incohérente'];
            case 'notifications':
                $mail = IntegrationConfig::where('key', 'mail')->value('status');

                return $mail === 'active' ? ['ok', 'In-app actif, e-mail vérifié'] : ['degraded', 'In-app actif ; e-mail/SMS/push non configurés'];
            case 'payments':
                $any = IntegrationConfig::where('key', 'like', 'payments.%')->where('status', 'active')->exists();

                return $any ? ['ok', 'Fournisseur vérifié'] : ['unknown', 'Aucun fournisseur de paiement configuré'];
            case 'maps':
                $st = IntegrationConfig::where('key', 'maps')->value('status');

                return $st === 'active' ? ['ok', 'Service cartographique vérifié'] : ['unknown', 'Service cartographique non configuré'];
        }

        return ['unknown', 'Non mesuré'];
    }

    /** Test de connexion d'une intégration. Sans adaptateur fournisseur validé, aucun succès n'est déclaré. */
    public static function testIntegration(IntegrationConfig $i): array
    {
        if (! $i->secret) {
            return [false, 'Aucune clé enregistrée'];
        }
        if ($i->key === 'mail') {
            if (in_array(config('mail.default'), ['log', 'array'], true)) {
                return [false, 'Transport e-mail du serveur non configuré (MAIL_MAILER)'];
            }
            try {
                Mail::raw('Test de configuration e-mail.', fn ($m) => $m->to(config('mail.from.address'))->subject('Test '.config('donigo.brand_name')));

                return [true, 'Message de test envoyé à l\'adresse d\'expédition'];
            } catch (\Throwable $e) {
                return [false, 'Échec : '.mb_substr($e->getMessage(), 0, 120)];
            }
        }

        return [false, 'Adaptateur fournisseur non encore intégré : test impossible (BLOQUÉ)'];
    }
}
