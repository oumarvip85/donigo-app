<?php

namespace App\Support;

use App\Models\IntegrationConfig;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Catalogue des intégrations externes : champs publics / secrets par service, validation et tests de connexion réels.
 * Un fournisseur sans adaptateur implémenté peut être configuré (clés stockées chiffrées) mais jamais activé.
 */
class Integrations
{
    public const CATALOG = [
        'maps' => [
            'label' => 'Cartographie', 'help' => 'Suivi des colis, position du livreur, géocodage des adresses. Google : activer Geocoding API et Places API (New) sur la clé serveur, Map Tiles API sur les clés Android/iOS/navigateur ; restreindre chaque clé (domaine, package ci.donigo.expediteur + empreinte SHA-1, bundle).',
            'providers' => ['google' => 'Google Maps Platform', 'mapbox' => 'Mapbox'],
            'public' => [],
            'secret' => [
                'server_key' => ['label' => 'Clé serveur (géocodage)', 'max' => 200, 'required' => true],
                'web_key' => ['label' => 'Clé navigateur (restreinte au domaine)', 'max' => 200],
                'android_key' => ['label' => 'Clé Android (restreinte au package)', 'max' => 200],
                'ios_key' => ['label' => 'Clé iOS (restreinte au bundle)', 'max' => 200],
            ],
            'modes' => false, 'testable' => ['google', 'mapbox'],
        ],
        'payments.aggregator' => [
            'label' => 'Paiements (agrégateur mobile money + carte)', 'help' => 'Compte marchand validé auprès d\'un agrégateur agréé. Renseigner d\'abord les clés de test.',
            'providers' => ['cinetpay' => 'CinetPay', 'paydunya' => 'PayDunya', 'fedapay' => 'FedaPay', 'paystack' => 'Paystack'],
            'public' => ['merchant_id' => ['label' => 'Identifiant marchand / site', 'max' => 120, 'required' => true]],
            'secret' => [
                'api_key' => ['label' => 'Clé API', 'max' => 400, 'required' => true],
                'secret_key' => ['label' => 'Clé secrète', 'max' => 400],
                'webhook_secret' => ['label' => 'Secret de signature des notifications', 'max' => 400],
            ],
            'modes' => true, 'testable' => [],
        ],
        'payments.orange_money' => ['label' => 'Orange Money (contrat direct)', 'help' => 'Uniquement en cas de contrat direct avec l\'opérateur.', 'providers' => ['orange' => 'Orange Money API'],
            'public' => ['merchant_id' => ['label' => 'Identifiant marchand', 'max' => 120, 'required' => true]], 'secret' => ['client_id' => ['label' => 'Client ID', 'max' => 200, 'required' => true], 'client_secret' => ['label' => 'Client secret', 'max' => 400, 'required' => true]], 'modes' => true, 'testable' => []],
        'payments.mtn_momo' => ['label' => 'MTN MoMo (contrat direct)', 'help' => 'Uniquement en cas de contrat direct avec l\'opérateur.', 'providers' => ['mtn' => 'MTN MoMo API'],
            'public' => ['api_user' => ['label' => 'API user', 'max' => 120, 'required' => true]], 'secret' => ['api_key' => ['label' => 'Clé API', 'max' => 200, 'required' => true], 'subscription_key' => ['label' => 'Clé d\'abonnement', 'max' => 200, 'required' => true]], 'modes' => true, 'testable' => []],
        'payments.moov_money' => ['label' => 'Moov Money (contrat direct)', 'help' => 'Uniquement en cas de contrat direct avec l\'opérateur.', 'providers' => ['moov' => 'Moov Money API'],
            'public' => ['merchant_id' => ['label' => 'Identifiant marchand', 'max' => 120, 'required' => true]], 'secret' => ['api_key' => ['label' => 'Clé API', 'max' => 400, 'required' => true]], 'modes' => true, 'testable' => []],
        'payments.wave' => ['label' => 'Wave (contrat direct)', 'help' => 'Clé API Wave Business.', 'providers' => ['wave' => 'Wave Business API'],
            'public' => [], 'secret' => ['api_key' => ['label' => 'Clé API', 'max' => 400, 'required' => true], 'webhook_secret' => ['label' => 'Secret de signature des notifications', 'max' => 400]], 'modes' => true, 'testable' => []],
        'payments.card' => ['label' => 'Carte bancaire (agrégateur agréé)', 'help' => 'Si différent de l\'agrégateur principal.', 'providers' => ['cinetpay' => 'CinetPay', 'paydunya' => 'PayDunya', 'paystack' => 'Paystack'],
            'public' => ['merchant_id' => ['label' => 'Identifiant marchand', 'max' => 120, 'required' => true]], 'secret' => ['api_key' => ['label' => 'Clé API', 'max' => 400, 'required' => true], 'secret_key' => ['label' => 'Clé secrète', 'max' => 400]], 'modes' => true, 'testable' => []],
        'sms' => [
            'label' => 'SMS', 'help' => 'Alertes clients et codes. Orange SMS API Côte d\'Ivoire : Client ID et Client secret (developer.orange.com). ChapChapSend : clé d\'API (portail › Développeurs › Clés d\'API, permissions sms:send, sms:template:read, credits:read, sms:history:read) et identifiant du template de test validé ; passerelle personnelle ou Pro choisie dans le portail ChapChapSend (SMS › Paramètres). Nom d\'expéditeur : laisser vide tant qu\'il n\'est pas validé. Le test vérifie la connexion, les templates et le solde, sans consommer de SMS. SMS automatiques (destinataire seulement) : coller l\'identifiant du template validé de chaque étape voulue ; un champ vide = étape sans SMS ; 1 SMS par étape et par course.',
            'providers' => ['orange' => 'Orange SMS API (Côte d\'Ivoire)', 'chapchapsend' => 'ChapChapSend (passerelle personnelle ou Pro)', 'twilio' => 'Twilio', 'infobip' => 'Infobip'],
            'public' => ['sender' => ['label' => 'Nom d\'expéditeur validé (vide = défaut)', 'max' => 11, 'regex' => '/^[A-Za-z0-9 ]{3,11}$/'],
                'account' => ['label' => 'Client ID (Orange) / SID (Twilio)', 'labels' => ['orange' => 'Client ID', 'twilio' => 'SID'], 'max' => 120, 'required' => true, 'only' => ['orange', 'twilio', 'infobip']],
                'test_template' => ['label' => 'Identifiant du template de test validé (ChapChapSend, sans variable)', 'labels' => ['chapchapsend' => 'Template de test'], 'max' => 80, 'regex' => '/^[A-Za-z0-9-]{8,80}$/', 'required' => true, 'only' => ['chapchapsend']],
                'tpl_recipient_code' => ['label' => 'SMS destinataire « livreur trouvé + code de remise » : identifiant du template (variables expediteur, code, lien) ; vide = non envoyé', 'labels' => ['chapchapsend' => 'SMS livreur trouvé + code de remise'], 'max' => 80, 'regex' => '/^[A-Za-z0-9-]{8,80}$/', 'only' => ['chapchapsend']],
                'tpl_recipient_link' => ['label' => 'SMS destinataire « livreur trouvé (envoi sans code) » : identifiant du template (variables expediteur, lien) ; vide = non envoyé', 'labels' => ['chapchapsend' => 'SMS livreur trouvé (envoi sans code)'], 'max' => 80, 'regex' => '/^[A-Za-z0-9-]{8,80}$/', 'only' => ['chapchapsend']],
                'tpl_recipient_collected' => ['label' => 'SMS destinataire « colis récupéré » : identifiant du template (variables expediteur, lien) ; vide = non envoyé', 'labels' => ['chapchapsend' => 'SMS colis récupéré'], 'max' => 80, 'regex' => '/^[A-Za-z0-9-]{8,80}$/', 'only' => ['chapchapsend']],
                'tpl_recipient_arrived' => ['label' => 'SMS destinataire « livreur arrivé » : identifiant du template (variables expediteur) ; vide = non envoyé', 'labels' => ['chapchapsend' => 'SMS livreur arrivé'], 'max' => 80, 'regex' => '/^[A-Za-z0-9-]{8,80}$/', 'only' => ['chapchapsend']],
                'tpl_recipient_delivered' => ['label' => 'SMS destinataire « colis livré » : identifiant du template (variables expediteur, statut, heure) ; vide = non envoyé', 'labels' => ['chapchapsend' => 'SMS colis livré'], 'max' => 80, 'regex' => '/^[A-Za-z0-9-]{8,80}$/', 'only' => ['chapchapsend']],
                'tpl_recipient_failed' => ['label' => 'SMS destinataire « livraison reportée » : identifiant du template (variables expediteur) ; vide = non envoyé', 'labels' => ['chapchapsend' => 'SMS livraison reportée'], 'max' => 80, 'regex' => '/^[A-Za-z0-9-]{8,80}$/', 'only' => ['chapchapsend']],
                'tpl_recipient_cancelled' => ['label' => 'SMS destinataire « envoi annulé » : identifiant du template (variables expediteur) ; vide = non envoyé', 'labels' => ['chapchapsend' => 'SMS envoi annulé'], 'max' => 80, 'regex' => '/^[A-Za-z0-9-]{8,80}$/', 'only' => ['chapchapsend']],
            ],
            'secret' => ['api_key' => ['label' => 'Client secret (Orange) / clé d\'API (ChapChapSend) / jeton (Twilio)', 'labels' => ['orange' => 'Client secret', 'chapchapsend' => 'Clé d\'API', 'twilio' => 'Jeton', 'infobip' => 'Clé d\'API'], 'max' => 400, 'required' => true]],
            'modes' => false, 'testable' => ['orange', 'chapchapsend', 'twilio'], 'send_test' => ['orange', 'chapchapsend'],
        ],
        'push' => [
            'label' => 'Notifications push (FCM / APNs)', 'help' => 'Projet Firebase : compte de service (JSON). iOS : clé APNs .p8, Key ID, Team ID.',
            'providers' => ['firebase' => 'Firebase Cloud Messaging'],
            'public' => ['project_id' => ['label' => 'ID du projet Firebase', 'max' => 120, 'required' => true], 'apns_key_id' => ['label' => 'APNs Key ID', 'max' => 20], 'apple_team_id' => ['label' => 'Apple Team ID', 'max' => 20], 'ios_bundle_id' => ['label' => 'Bundle iOS', 'max' => 120]],
            'secret' => ['service_account' => ['label' => 'Compte de service Firebase (JSON)', 'max' => 8000, 'required' => true, 'multiline' => true, 'json' => true], 'apns_p8' => ['label' => 'Clé APNs (.p8)', 'max' => 4000, 'multiline' => true, 'pem' => true]],
            'modes' => false, 'testable' => ['firebase'],
        ],
        'mail' => [
            'label' => 'E-mail transactionnel', 'help' => 'Transport SMTP défini dans la configuration du serveur. Le test envoie un message à l\'adresse d\'expédition.',
            'providers' => ['smtp' => 'SMTP du serveur'], 'public' => [], 'secret' => [], 'modes' => false, 'testable' => ['smtp'], 'server' => true,
        ],
    ];

    public static function row(IntegrationConfig $i): array
    {
        $c = self::CATALOG[$i->key] ?? null;
        $sec = $i->secrets();
        $hints = ($i->public_config['_hints'] ?? []);

        return ['key' => $i->key, 'label' => $c['label'] ?? $i->label, 'help' => $c['help'] ?? null, 'provider' => $i->provider, 'mode' => $i->mode, 'status' => $i->status,
            'providers' => $c['providers'] ?? [], 'modes' => (bool) ($c['modes'] ?? false), 'server' => (bool) ($c['server'] ?? false),
            'testable' => $c ? in_array($i->provider ?? array_key_first($c['providers']), $c['testable'], true) : false,
            'send_test' => $c && in_array($i->provider, $c['send_test'] ?? [], true),
            'public_fields' => collect($c['public'] ?? [])->map(fn ($f, $k) => ['key' => $k, 'label' => $f['label'], 'required' => (bool) ($f['required'] ?? false), 'only' => $f['only'] ?? null, 'short' => $f['labels'][$i->provider] ?? null, 'value' => $i->public_config[$k] ?? null])->values(),
            'secret_fields' => collect($c['secret'] ?? [])->map(fn ($f, $k) => ['key' => $k, 'label' => $f['label'], 'required' => (bool) ($f['required'] ?? false), 'multiline' => (bool) ($f['multiline'] ?? false), 'short' => $f['labels'][$i->provider] ?? null, 'set' => isset($sec[$k]), 'hint' => $hints[$k] ?? null])->values(),
            'last_test_at' => $i->last_test_at, 'last_test_result' => $i->last_test_result, 'configured_at' => $i->configured_at,
            'configured_by' => $i->configured_by ? User::whereKey($i->configured_by)->value('name') : null];
    }

    /** Valide et applique une saisie. Les secrets vides sont conservés ; « clear » les efface. */
    public static function apply(IntegrationConfig $i, array $in, int $userId): void
    {
        $c = self::CATALOG[$i->key];
        $errors = [];
        $provider = $in['provider'] ?? $i->provider;
        if (! isset($c['providers'][$provider])) {
            $errors['provider'] = 'Fournisseur non pris en charge.';
        }
        $mode = $c['modes'] ? ($in['mode'] ?? $i->mode ?? 'test') : null;
        if ($c['modes'] && ! in_array($mode, ['test', 'live'], true)) {
            $errors['mode'] = 'Mode invalide.';
        }
        $pub = $i->public_config ?? [];
        foreach ($c['public'] as $k => $f) {
            // champ propre à d'autres fournisseurs : ignoré (valeur conservée pour un retour en arrière)
            if (isset($f['only']) && ! in_array($provider, $f['only'], true)) {
                continue;
            }
            // champ envoyé vide = valeur effacée (la requête transforme "" en null) ; champ absent = valeur conservée
            $v = trim((string) (array_key_exists($k, (array) ($in['public'] ?? [])) ? $in['public'][$k] : ($pub[$k] ?? '')));
            if ($v === '' && ! empty($f['required'])) {
                $errors["public.$k"] = $f['label'].' : obligatoire.';
            } elseif (mb_strlen($v) > $f['max'] || (isset($f['regex']) && $v !== '' && ! preg_match($f['regex'], $v))) {
                $errors["public.$k"] = $f['label'].' : format invalide.';
            }
            $pub[$k] = $v === '' ? null : $v;
        }
        $sec = $i->secrets();
        $hints = $pub['_hints'] ?? [];
        foreach ($c['secret'] as $k => $f) {
            $v = trim((string) ($in['secret'][$k] ?? ''));
            if (in_array($k, $in['clear'] ?? [], true)) {
                unset($sec[$k], $hints[$k]);

                continue;
            }
            if ($v === '') {
                if (! isset($sec[$k]) && ! empty($f['required'])) {
                    $errors["secret.$k"] = $f['label'].' : obligatoire.';
                }

                continue;
            }
            if (mb_strlen($v) > $f['max']) {
                $errors["secret.$k"] = $f['label'].' : trop long.';
            } elseif (! empty($f['json']) && (! is_array($j = json_decode($v, true)) || ($j['type'] ?? '') !== 'service_account' || empty($j['private_key']) || empty($j['client_email']))) {
                $errors["secret.$k"] = 'JSON de compte de service Firebase attendu (type service_account).';
            } elseif (! empty($f['pem']) && ! str_contains($v, '-----BEGIN PRIVATE KEY-----')) {
                $errors["secret.$k"] = 'Clé .p8 attendue (-----BEGIN PRIVATE KEY-----).';
            }
            $sec[$k] = $v;
            $hints[$k] = ! empty($f['json']) ? (json_decode($v, true)['client_email'] ?? 'JSON') : '••••'.mb_substr($v, -4);
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $pub['_hints'] = $hints;
        $changed = $provider !== $i->provider || $mode !== $i->mode;
        $i->fill(['provider' => $provider, 'mode' => $mode, 'public_config' => $pub, 'secret' => $sec ? json_encode($sec) : null, 'configured_by' => $userId, 'configured_at' => now()]);
        $i->secret_hint = $sec ? '••••' : null;
        // toute modification impose un nouveau test avant activation
        $i->status = $sec || ($c['server'] ?? false) ? 'configured' : 'not_configured';
        if ($changed || $sec) {
            $i->last_test_result = null;
        }
    }

    /** Test réel quand un adaptateur existe ; sinon BLOQUÉ, jamais de succès simulé. */
    public static function test(IntegrationConfig $i): array
    {
        $s = $i->secrets();
        try {
            return match (true) {
                $i->key === 'mail' => self::mail(),
                $i->key === 'maps' && $i->provider === 'google' => self::googleGeocode($s['server_key'] ?? ''),
                $i->key === 'maps' && $i->provider === 'mapbox' => self::mapbox($s['server_key'] ?? ''),
                $i->key === 'push' && $i->provider === 'firebase' => self::firebase($s['service_account'] ?? ''),
                $i->key === 'sms' && $i->provider === 'orange' => Sms::orangeBalance($i),
                $i->key === 'sms' && $i->provider === 'chapchapsend' => Sms::ccsCheck($i),
                $i->key === 'sms' && $i->provider === 'twilio' => self::twilio($i->public_config['account'] ?? '', $s['api_key'] ?? ''),
                default => [false, 'Clés enregistrées. Adaptateur '.($i->provider ?? 'fournisseur').' non encore intégré : fonction BLOQUÉE.'],
            };
        } catch (\Throwable $e) {
            return [false, 'Échec de connexion : '.mb_substr($e->getMessage(), 0, 120)];
        }
    }

    private static function mail(): array
    {
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            return [false, 'Transport e-mail du serveur non configuré (MAIL_MAILER)'];
        }
        Mail::raw('Test de configuration e-mail.', fn ($m) => $m->to(config('mail.from.address'))->subject('Test '.config('donigo.brand_name')));

        return [true, 'Message de test envoyé à l\'adresse d\'expédition'];
    }

    private static function googleGeocode(string $key): array
    {
        $r = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', ['address' => 'Plateau, Abidjan', 'key' => $key])->json();

        return ($r['status'] ?? '') === 'OK' ? [true, 'Géocodage Google opérationnel'] : [false, 'Google : '.($r['status'] ?? 'réponse invalide').(isset($r['error_message']) ? ' — '.mb_substr($r['error_message'], 0, 100) : '')];
    }

    private static function mapbox(string $key): array
    {
        $r = Http::timeout(10)->get('https://api.mapbox.com/search/geocode/v6/forward', ['q' => 'Plateau, Abidjan', 'access_token' => $key]);

        return $r->ok() ? [true, 'Géocodage Mapbox opérationnel'] : [false, 'Mapbox : HTTP '.$r->status()];
    }

    private static function firebase(string $json): array
    {
        $sa = json_decode($json, true);
        $b64 = fn ($x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
        $now = time();
        $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode(['iss' => $sa['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 600]));
        if (! openssl_sign($unsigned, $sig, $sa['private_key'], 'sha256WithRSAEncryption')) {
            return [false, 'Clé privée du compte de service illisible'];
        }
        $r = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned.'.'.$b64($sig)]);

        return $r->ok() && $r->json('access_token') ? [true, 'Authentification Firebase réussie ('.$sa['project_id'].')'] : [false, 'Firebase : '.($r->json('error_description') ?? 'HTTP '.$r->status())];
    }

    private static function twilio(string $sid, string $token): array
    {
        $r = Http::withBasicAuth($sid, $token)->timeout(10)->get("https://api.twilio.com/2010-04-01/Accounts/$sid.json");

        return $r->ok() ? [true, 'Compte Twilio authentifié'] : [false, 'Twilio : HTTP '.$r->status()];
    }
}
