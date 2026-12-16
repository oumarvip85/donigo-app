<?php

namespace App\Support;

use App\Models\IntegrationConfig;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Envoi de SMS via l'intégration « sms » : Orange SMS API Côte d'Ivoire (texte) ou ChapChapSend (template validé + variables,
 * passerelle personnelle ou Pro choisie dans leur portail, même API). Journal sms_messages : numéro masqué, jamais le texte.
 */
class Sms
{
    public const ORANGE = 'https://api.orange.com';

    /** Expéditeur technique Orange CI (numéro court du contrat). */
    public const ORANGE_SENDER = 'tel:+2250000';

    public const CCS = 'https://api.chapchapsend.com';

    /**
     * $template : ['id' => identifiant ChapChapSend, 'vars' => [...]] (ChapChapSend n'envoie que des templates validés ;
     * le texte sert aux fournisseurs à texte libre). Test console : template de test de la configuration.
     *
     * @return array{0: bool, 1: string} [ok, identifiant fournisseur ou message d'erreur]
     */
    public static function send(string $phone, string $text, string $purpose, bool $requireActive = true, ?array $template = null, ?string $ref = null): array
    {
        $i = IntegrationConfig::where('key', 'sms')->first();
        $to = self::ivorian($phone);
        if (! $i || ($requireActive && $i->status !== 'active')) {
            return self::log($to ?? $phone, $purpose, $i?->provider, false, 'Service SMS inactif', $ref);
        }
        if (! $to) {
            return self::log($phone, $purpose, $i->provider, false, 'Numéro ivoirien attendu (+225 et 10 chiffres)', $ref);
        }
        $text = trim($text);
        if ($i->provider !== 'chapchapsend' && ($text === '' || mb_strlen($text) > 480)) {
            return self::log($to, $purpose, $i->provider, false, 'Texte vide ou trop long', $ref);
        }
        try {
            [$ok, $res] = match ($i->provider) {
                'orange' => self::orangeSend($i, $to, $text),
                'chapchapsend' => self::ccsSend($i, $to, $template ?? ($purpose === 'console_test' ? ['id' => $i->public_config['test_template'] ?? null] : null)),
                default => [false, 'Adaptateur '.$i->provider.' non intégré'],
            };
        } catch (\Throwable $e) {
            [$ok, $res] = [false, 'Échec de connexion : '.mb_substr($e->getMessage(), 0, 120)];
        }

        return self::log($to, $purpose, $i->provider, $ok, $res, $ref);
    }

    /** +225 suivi de 10 chiffres, sinon null. */
    public static function ivorian(?string $p): ?string
    {
        $p = preg_replace('/[\s.\-()]/', '', (string) $p);
        if (preg_match('/^(?:\+|00)?225(\d{10})$/', $p, $m) || preg_match('/^(0\d{9})$/', $p, $m)) {
            return '+225'.$m[1];
        }

        return null;
    }

    /** Jeton secret de l'URL des accusés de réception (dérivé de la clé de l'application, jamais stocké). */
    public static function drToken(): string
    {
        return substr(hash_hmac('sha256', 'orange-sms-dr', (string) config('app.key')), 0, 40);
    }

    public static function drUrl(): string
    {
        return url('/api/v1/webhooks/orange/sms-dr/'.self::drToken());
    }

    public static function mask(string $p): string
    {
        return mb_strlen($p) > 8 ? mb_substr($p, 0, 6).str_repeat('•', mb_strlen($p) - 8).mb_substr($p, -2) : '••••';
    }

    /** Test de connexion Orange : jeton + solde du forfait (aucun SMS consommé). */
    public static function orangeBalance(IntegrationConfig $i): array
    {
        $r = self::orange($i, fn ($t) => Http::withToken($t)->acceptJson()->timeout(15)->get(self::ORANGE.'/sms/admin/v1/contracts', ['country' => 'CIV']));
        if (! $r->ok()) {
            return [false, 'Orange : '.self::error($r)];
        }
        $rows = collect(array_is_list((array) $r->json()) ? $r->json() : [$r->json()])->filter(fn ($c) => is_array($c) && isset($c['availableUnits']));
        if ($rows->isEmpty()) {
            return [false, 'Orange : authentification réussie mais aucun forfait SMS sur le compte'];
        }
        $active = $rows->filter(fn ($c) => strtoupper((string) ($c['status'] ?? 'ACTIVE')) === 'ACTIVE' && (int) $c['availableUnits'] > 0);
        $units = (int) $active->sum('availableUnits');
        $exp = $active->pluck('expirationDate')->filter()->sort()->first();
        $expTxt = $exp ? ', expiration '.date('d/m/Y', strtotime($exp)) : '';
        if ($units <= 0) {
            return [false, 'Orange : authentification réussie mais 0 SMS disponible (forfait épuisé ou expiré)'];
        }

        return [true, 'Orange SMS : '.number_format($units, 0, ',', ' ').' SMS disponibles'.$expTxt];
    }

    /**
     * Diagnostic lisible, sans envoi : clés, authentification, forfait, consommation Orange, expéditeur, accusés, journal.
     * Chaque étape : ok | warn | fail | info ; puis un verdict et les actions à mener.
     */
    public static function diagnose(): array
    {
        $c = [];
        $add = function (string $label, string $state, string $detail) use (&$c) {
            $c[] = ['label' => $label, 'state' => $state, 'detail' => $detail];
        };
        $i = IntegrationConfig::where('key', 'sms')->first();
        if ($i && $i->provider === 'chapchapsend') {
            return self::ccsDiagnose($i, $add, $c);
        }
        if (! $i || $i->provider !== 'orange') {
            $add('Fournisseur', 'fail', 'Orange SMS API non sélectionné.');

            return ['checks' => $c, 'verdict' => ['state' => 'fail', 'title' => 'SMS non configuré', 'actions' => ['Configurer : fournisseur Orange, Client ID, Client secret.']]];
        }
        $hasKeys = ($i->public_config['account'] ?? '') !== '' && ($i->secrets()['api_key'] ?? '') !== '';
        $add('Clés Orange', $hasKeys ? 'ok' : 'fail', $hasKeys ? 'Client ID et Client secret enregistrés.' : 'Client ID ou Client secret manquant.');
        $add('Service', $i->status === 'active' ? 'ok' : 'warn', $i->status === 'active' ? 'Actif : les envois sont autorisés.' : 'Inactif : lancez « Tester la connexion ».');

        $auth = $units = $usage = null;
        if ($hasKeys) {
            try {
                $r = self::orange($i, fn ($t) => Http::withToken($t)->acceptJson()->timeout(15)->get(self::ORANGE.'/sms/admin/v1/contracts', ['country' => 'CIV']));
                $auth = true;
                $add('Authentification Orange', 'ok', 'Jeton obtenu.');
                $rows = collect(array_is_list((array) $r->json()) ? $r->json() : [$r->json()])->filter(fn ($x) => is_array($x) && isset($x['availableUnits']));
                $act = $rows->filter(fn ($x) => strtoupper((string) ($x['status'] ?? 'ACTIVE')) === 'ACTIVE');
                $units = (int) $act->sum('availableUnits');
                $exp = $act->pluck('expirationDate')->filter()->sort()->first();
                $add('Forfait SMS', $units > 0 ? 'ok' : 'fail', $rows->isEmpty() ? 'Aucun forfait SMS sur le compte.' : $units.' SMS disponibles'.($exp ? ', expiration '.date('d/m/Y', strtotime($exp)) : '').'.');
                $st = self::orange($i, fn ($t) => Http::withToken($t)->acceptJson()->timeout(15)->get(self::ORANGE.'/sms/admin/v1/statistics', ['country' => 'CIV']));
                if ($st->ok()) {
                    $usage = 0;
                    foreach ((array) $st->json('partnerStatistics.statistics') as $sv) {
                        foreach ((array) ($sv['serviceStatistics'] ?? []) as $cs) {
                            foreach ((array) ($cs['countryStatistics'] ?? []) as $a) {
                                $usage += (int) ($a['usage'] ?? 0);
                            }
                        }
                    }
                    $add('Consommation chez Orange', 'info', $usage.' SMS décomptés par Orange sur ce compte (Côte d\'Ivoire).');
                }
            } catch (\Throwable $e) {
                $auth = false;
                $add('Authentification Orange', 'fail', mb_substr($e->getMessage(), 0, 160));
            }
        }

        $sender = trim((string) ($i->public_config['sender'] ?? ''));
        $add('Nom d\'expéditeur', $sender === '' ? 'warn' : 'info', $sender === '' ? 'Nom par défaut du compte (« SMS xxxxxx »). Orange signale que certains pays ne le livrent plus depuis juin 2026.' : '« '.$sender.' » : doit être validé par Orange, sinon refus ou non-livraison.');

        $log = DB::table('sms_messages')->where('provider', 'orange');
        $sent = (clone $log)->where('status', 'sent')->count();
        $failed = (clone $log)->where('status', 'failed')->count();
        $dr = (clone $log)->whereNotNull('delivery_status')->count();
        $ok = (clone $log)->where('delivery_status', 'DeliveredToTerminal')->count();
        $ko = (clone $log)->whereIn('delivery_status', ['DeliveryImpossible', 'DeliveryUncertain', 'ReportedNotReceived'])->count();
        $old = (clone $log)->where('status', 'sent')->whereNull('delivery_status')->where('created_at', '<', now()->subDay())->count();
        $add('Envois DoniGo', $sent ? 'info' : 'warn', $sent.' accepté(s) par Orange, '.$failed.' refusé(s).');
        $add('Accusés de livraison', $dr ? 'ok' : 'warn', $dr ? $dr.' accusé(s) reçu(s) : '.$ok.' reçu(s) par le téléphone, '.$ko.' non délivré(s), incertain(s) ou signalé(s) non reçu(s).'
            : 'Aucun accusé reçu : URL pas encore enregistrée chez Orange (« Configure Callback »), ou délai jusqu\'à 24 h.');

        // verdict
        $actions = [];
        if (! $hasKeys || $auth === false) {
            $v = ['fail', 'Connexion à Orange impossible'];
            $actions[] = 'Vérifier Client ID et Client secret (developer.orange.com › My apps › DoniGo).';
        } elseif ($units === 0) {
            $v = ['fail', 'Forfait SMS épuisé ou expiré'];
            $actions[] = 'Acheter un forfait SMS Côte d\'Ivoire sur developer.orange.com.';
        } elseif ($ok > 0) {
            $v = ['ok', 'Les SMS arrivent sur les téléphones'];
        } elseif ($ko > 0 || ($sent > 0 && $old > 0)) {
            $v = ['fail', 'Orange accepte et décompte les SMS, mais ne les livre pas'];
            $actions[] = 'Le blocage est chez Orange, pas dans DoniGo.';
            $actions[] = $sender === '' ? 'Demander à Orange Côte d\'Ivoire la validation urgente du nom « DoniGo » (le nom par défaut n\'est probablement plus livré).' : 'Vérifier auprès d\'Orange que « '.$sender.' » est validé pour la Côte d\'Ivoire.';
            $actions[] = 'Communiquer à Orange les références des SMS non livrés (journal ci-dessous).';
        } elseif ($sent > 0) {
            $v = ['warn', 'SMS acceptés par Orange, livraison non confirmée'];
            $actions[] = $dr ? 'Attendre les accusés (jusqu\'à 24 h).' : 'Enregistrer l\'URL d\'accusés chez Orange pour connaître la cause exacte.';
            $actions[] = 'Si rien n\'arrive sur deux lignes différentes : contacter Orange (nom d\'expéditeur).';
        } else {
            $v = [$i->status === 'active' ? 'ok' : 'warn', $i->status === 'active' ? 'Prêt : aucun envoi encore' : 'Lancer « Tester la connexion »'];
        }

        return ['checks' => $c, 'verdict' => ['state' => $v[0], 'title' => $v[1], 'actions' => $actions]];
    }

    // ---------------- ChapChapSend ----------------

    private static function ccsDiagnose(IntegrationConfig $i, callable $add, array &$c): array
    {
        $hasKey = ($i->secrets()['api_key'] ?? '') !== '';
        $add('Fournisseur', 'info', 'ChapChapSend : passerelle personnelle (SIM du téléphone Android, numéro affiché, ~200 SMS/h) ou Pro (nom d\'expéditeur), choisie dans leur portail.');
        $add('Clé d\'API', $hasKey ? 'ok' : 'fail', $hasKey ? 'Enregistrée.' : 'Manquante.');
        $add('Service', $i->status === 'active' ? 'ok' : 'warn', $i->status === 'active' ? 'Actif : les envois sont autorisés.' : 'Inactif : lancez « Tester la connexion ».');
        $conn = null;
        if ($hasKey) {
            try {
                [$conn, $msg] = self::ccsCheck($i);
                $add('Connexion et template de test', $conn ? 'ok' : 'fail', $msg);
            } catch (\Throwable $e) {
                $conn = false;
                $add('Connexion', 'fail', mb_substr($e->getMessage(), 0, 160));
            }
        }
        self::ccsRefresh();
        $log = DB::table('sms_messages')->where('provider', 'chapchapsend');
        $sent = (clone $log)->where('status', 'sent')->count();
        $failed = (clone $log)->where('status', 'failed')->count();
        $ok = (clone $log)->where('delivery_status', 'DeliveredToTerminal')->count();
        $ko = (clone $log)->whereIn('delivery_status', ['DeliveryImpossible', 'ReportedNotReceived'])->count();
        $lastErr = (clone $log)->where('status', 'failed')->latest('id')->value('error');
        $add('Envois DoniGo', $sent ? 'info' : 'warn', $sent.' accepté(s), '.$failed.' refusé(s)'.($lastErr ? ' — dernier refus : '.$lastErr : '').'.');
        $add('Livraison', $ok ? 'ok' : 'info', $ok.' livré(s), '.$ko.' en échec ou signalé(s) non reçu(s) (statut lu chez ChapChapSend).');
        $actions = [];
        if (! $hasKey || $conn === false) {
            $v = ['fail', 'Connexion à ChapChapSend impossible'];
            $actions[] = 'Vérifier la clé d\'API et ses permissions, et que le template de test est validé (portail › SMS › Templates).';
        } elseif ($lastErr && str_contains($lastErr, '409')) {
            $v = ['fail', 'Envoi refusé par ChapChapSend'];
            $actions[] = 'Passerelle personnelle : ouvrir l\'application ChapChapSend SMS Gateway, vérifier réseau, batterie (exemption d\'optimisation) et que la passerelle n\'est pas en pause.';
        } elseif ($lastErr && str_contains($lastErr, '402')) {
            $v = ['fail', 'Crédits ChapChapSend épuisés'];
            $actions[] = 'Réclamer les crédits du mois ou recharger (portail › SMS › Facturation).';
        } elseif ($ok > 0) {
            $v = ['ok', 'Les SMS arrivent sur les téléphones'];
        } else {
            $v = [$i->status === 'active' ? 'ok' : 'warn', $i->status === 'active' ? ($sent ? 'SMS acceptés, livraison en attente de confirmation' : 'Prêt : aucun envoi encore') : 'Lancer « Tester la connexion »'];
        }

        return ['checks' => $c, 'verdict' => ['state' => $v[0], 'title' => $v[1], 'actions' => $actions]];
    }

    private static function ccs(IntegrationConfig $i): \Illuminate\Http\Client\PendingRequest
    {
        $key = (string) ($i->secrets()['api_key'] ?? '');
        if ($key === '') {
            throw new \RuntimeException('Clé d\'API ChapChapSend requise');
        }

        return Http::withHeaders(['X-Api-Key' => $key])->acceptJson()->timeout(30);
    }

    private static function ccsError(Response $r): string
    {
        $d = $r->json('detail');
        $txt = is_string($d) ? $d : (is_array($d) ? json_encode($d, JSON_UNESCAPED_UNICODE) : '');

        return 'ChapChapSend : HTTP '.$r->status().($txt !== '' ? ' — '.mb_substr($txt, 0, 160) : '');
    }

    private static function ccsSend(IntegrationConfig $i, string $to, ?array $tpl): array
    {
        $id = trim((string) ($tpl['id'] ?? ''));
        if ($id === '') {
            return [false, 'ChapChapSend : aucun template validé associé à cet envoi'];
        }
        $body = ['to' => $to, 'template_id' => $id];
        if ($vars = array_map('strval', (array) ($tpl['vars'] ?? []))) {
            $body['variables'] = $vars;
        }
        if ($name = trim((string) ($i->public_config['sender'] ?? ''))) {
            $body['sender_name'] = $name;
        }
        $r = self::ccs($i)->post(self::CCS.'/api/integrations/sms/send-template', $body);
        if (! $r->successful() || ! $r->json('message_id')) {
            return [false, self::ccsError($r)];
        }

        return [true, (string) $r->json('message_id')];
    }

    /** Test de connexion : clé, templates validés (dont celui de test), solde. Aucun SMS consommé. */
    public static function ccsCheck(IntegrationConfig $i): array
    {
        $t = self::ccs($i)->get(self::CCS.'/api/integrations/sms/templates');
        if (! $t->ok()) {
            return [false, self::ccsError($t).($t->status() === 403 ? ' (ajoutez la permission sms:template:read à la clé)' : '')];
        }
        $items = collect((array) $t->json('items'));
        $test = (string) ($i->public_config['test_template'] ?? '');
        $tt = $items->firstWhere('template_id', $test);
        if (! $tt) {
            return [false, 'ChapChapSend : clé valide, mais le template de test n\'est pas validé ou introuvable ('.$items->count().' template(s) validé(s))'];
        }
        if (! empty($tt['required_variables'])) {
            return [false, 'ChapChapSend : le template de test ne doit pas avoir de variable ('.implode(', ', (array) $tt['required_variables']).')'];
        }
        $events = [];
        foreach (SmsEvents::EVENTS as $e) {
            $id = trim((string) ($i->public_config[$e['field']] ?? ''));
            if ($id === '') {
                continue;
            }
            $et = $items->firstWhere('template_id', $id);
            if (! $et) {
                return [false, 'ChapChapSend : template « '.$e['label'].' » non validé ou introuvable'];
            }
            $extra = array_diff((array) ($et['required_variables'] ?? []), $e['vars']);
            if ($extra) {
                return [false, 'ChapChapSend : template « '.$e['label'].' » : variable(s) inconnue(s) '.implode(', ', $extra).' (attendues : '.implode(', ', $e['vars']).')'];
            }
            $events[] = $e['label'];
        }
        $c = self::ccs($i)->get(self::CCS.'/api/integrations/sms/credits');
        $credits = $c->ok() ? self::ccsCredits((array) $c->json()) : ($c->status() === 403 ? 'solde non lisible (permission credits:read absente)' : 'solde indisponible');

        return [true, 'ChapChapSend : '.$items->count().' template(s) validé(s), template de test « '.mb_substr((string) ($tt['name'] ?? ''), 0, 40).' » prêt ; SMS automatiques : '.($events ? implode(', ', $events) : 'aucun').' ; '.$credits];
    }

    /** Résumé lisible du solde (format non documenté en détail : valeurs numériques, Côte d'Ivoire en priorité). */
    private static function ccsCredits(array $j): string
    {
        // Format documenté : {"sms":[{"country_code":"CI","balance":20}],"whatsapp":200}
        $sms = [];
        foreach ((array) ($j['sms'] ?? []) as $k => $row) {
            if (is_array($row) && isset($row['balance']) && is_numeric($row['balance'])) {
                $sms[strtoupper((string) ($row['country_code'] ?? '?'))] = (int) $row['balance'];
            } elseif (is_numeric($row) && is_string($k)) {
                $sms[strtoupper($k)] = (int) $row;
            }
        }
        $parts = [];
        if ($sms) {
            $ci = $sms['CI'] ?? null;
            unset($sms['CI']);
            $parts[] = 'solde SMS Côte d\'Ivoire : '.($ci ?? 0);
            $other = array_filter($sms);
            if ($other) {
                $parts[] = 'autres pays : '.implode(', ', array_map(fn ($c, $v) => $c.' '.$v, array_keys($other), $other));
            }
        } else {
            $parts[] = 'solde SMS : non communiqué';
        }
        if (isset($j['whatsapp']) && is_numeric($j['whatsapp'])) {
            $parts[] = 'WhatsApp : '.(int) $j['whatsapp'];
        }

        return implode(' ; ', $parts).' (crédits passerelle personnelle : voir le portail)';
    }

    /** Statut de livraison des SMS ChapChapSend récents (pas de rappel chez eux : interrogation à la lecture du journal). */
    public static function ccsRefresh(int $max = 20): void
    {
        $i = IntegrationConfig::where('key', 'sms')->first();
        if (! $i || $i->provider !== 'chapchapsend' || ! ($i->secrets()['api_key'] ?? null)) {
            return;
        }
        $rows = DB::table('sms_messages')->where('provider', 'chapchapsend')->where('status', 'sent')->whereNotNull('provider_id')->whereNull('delivery_status')
            ->where('created_at', '>=', now()->subDays(3))->latest('id')->limit($max)->get(['id', 'provider_id']);
        foreach ($rows as $m) {
            try {
                $r = self::ccs($i)->timeout(10)->get(self::CCS.'/api/integrations/sms/messages/'.rawurlencode($m->provider_id));
            } catch (\Throwable) {
                return;
            }
            $st = $r->ok() ? $r->json('status') : null;
            $map = ['delivered' => 'DeliveredToTerminal', 'read' => 'DeliveredToTerminal', 'failed' => 'DeliveryImpossible'];
            if (isset($map[$st])) {
                DB::table('sms_messages')->where('id', $m->id)->update(['delivery_status' => $map[$st], 'delivery_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    private static function orangeSend(IntegrationConfig $i, string $to, string $text): array
    {
        $req = ['address' => 'tel:'.$to, 'senderAddress' => self::ORANGE_SENDER, 'outboundSMSTextMessage' => ['message' => $text]];
        // nom d'expéditeur uniquement s'il est renseigné (validé par Orange) ; sinon nom par défaut du compte
        if ($name = trim((string) ($i->public_config['sender'] ?? ''))) {
            $req['senderName'] = $name;
        }
        $url = self::ORANGE.'/smsmessaging/v1/outbound/'.rawurlencode(self::ORANGE_SENDER).'/requests';
        $r = self::orange($i, fn ($t) => Http::withToken($t)->acceptJson()->timeout(20)->post($url, ['outboundSMSMessageRequest' => $req]));
        if ($r->status() !== 201 && ! $r->ok()) {
            return [false, 'Orange : '.self::error($r)];
        }
        $res = (string) ($r->json('outboundSMSMessageRequest.resourceURL') ?? '');

        return [true, $res !== '' ? basename(parse_url($res, PHP_URL_PATH) ?: $res) : 'envoyé'];
    }

    /** Exécute une requête avec le jeton en cache ; sur 401, renouvelle une fois. */
    private static function orange(IntegrationConfig $i, callable $call): Response
    {
        $id = (string) ($i->public_config['account'] ?? '');
        $secret = (string) ($i->secrets()['api_key'] ?? '');
        if ($id === '' || $secret === '') {
            throw new \RuntimeException('Client ID et Client secret Orange requis');
        }
        $key = 'sms.orange.token.'.hash('sha256', $id.'|'.$secret);
        for ($try = 0; $try < 2; $try++) {
            $token = Cache::get($key);
            if (! $token) {
                $t = Http::withBasicAuth($id, $secret)->asForm()->acceptJson()->timeout(15)->post(self::ORANGE.'/oauth/v3/token', ['grant_type' => 'client_credentials']);
                if (! $t->ok() || ! ($token = $t->json('access_token'))) {
                    throw new \RuntimeException('authentification refusée ('.self::error($t).')');
                }
                Cache::put($key, $token, max(60, (int) ($t->json('expires_in') ?? 3600) - 300));
            }
            $r = $call($token);
            if ($r->status() !== 401) {
                return $r;
            }
            Cache::forget($key);
        }

        return $r;
    }

    private static function error(Response $r): string
    {
        $j = (array) $r->json();
        $svc = $j['requestError']['serviceException'] ?? $j['requestError']['policyException'] ?? null;
        $txt = $svc ? trim(($svc['messageId'] ?? '').' '.($svc['text'] ?? '').' '.json_encode($svc['variables'] ?? '')) : trim(($j['message'] ?? $j['error'] ?? '').' '.($j['description'] ?? $j['error_description'] ?? ''));

        return 'HTTP '.$r->status().($txt !== '' ? ' — '.mb_substr($txt, 0, 140) : '');
    }

    private static function log(string $to, string $purpose, ?string $provider, bool $ok, string $res, ?string $ref = null): array
    {
        DB::table('sms_messages')->insert(['purpose' => mb_substr($purpose, 0, 40), 'ref' => $ref !== null ? mb_substr($ref, 0, 60) : null, 'to_masked' => self::mask($to), 'provider' => $provider, 'status' => $ok ? 'sent' : 'failed',
            'provider_id' => $ok ? mb_substr($res, 0, 120) : null, 'error' => $ok ? null : mb_substr($res, 0, 250), 'created_at' => now(), 'updated_at' => now()]);

        return [$ok, $res];
    }
}
