<?php

namespace App\Support;

/**
 * Configuration des applications mobiles réglée par le super administrateur (phase 1 : interrupteurs de fonctions).
 * Une fonction désactivée est masquée dans les applications ET refusée par le serveur (anciennes versions comprises).
 * Valeur par défaut : activée (comportement actuel conservé tant que rien n'est réglé).
 */
class AppConfig
{
    public const APPS = ['expediteur' => 'Application expéditeur', 'livreur' => 'Application livreur', 'entreprise' => 'Application entreprise'];

    /** Catalogue : clé => [applications concernées, libellé, effet]. La première application est l'onglet d'affichage. */
    public const FEATURES = [
        'immediate' => [['expediteur'], 'Livraison immédiate', 'Envoi tout de suite, recherche d’un livreur disponible.'],
        'scheduled' => [['expediteur'], 'Livraison programmée', 'Réservation d’une livraison à une date et une heure choisies.'],
        'station' => [['expediteur', 'livreur'], 'Expédition en gare', 'Dépôt du colis dans une gare routière (compagnie de car) pour l’intérieur du pays.'],
        'group' => [['expediteur', 'livreur'], 'Envoi groupé', 'Plusieurs colis récupérés par un seul livreur.'],
        'raise_price' => [['expediteur'], 'Nouvelle proposition de prix', 'L’expéditeur relance la recherche avec un autre prix.'],
        'pay_pickup' => [['expediteur'], 'Paiement à la collecte', 'Course payée en espèces au livreur à la collecte.'],
        'pay_delivery' => [['expediteur'], 'Paiement à la livraison', 'Course payée en espèces à la livraison.'],
        'article_cod' => [['expediteur', 'livreur'], 'Article payé à la livraison', 'Le livreur encaisse le prix de l’article auprès du destinataire et le remet au vendeur, qui confirme la réception.'],
        'return_now' => [['expediteur', 'livreur'], 'Retour immédiat payant', 'Après un échec, retour tout de suite au prix fixé par le livreur. Le retour gratuit au prochain passage reste toujours possible.'],
        'track_link' => [['expediteur'], 'Lien de suivi pour le destinataire', 'Page web sans application : statut, temps restant estimé et code de remise. Jamais la position GPS.'],
        'chat' => [['expediteur', 'livreur'], 'Messagerie', 'Échange de messages et de photos entre expéditeur et livreur pendant la course.'],
        'claims' => [['expediteur'], 'Réclamations', 'Ouverture d’une réclamation (colis perdu, abîmé…).'],
        'reviews' => [['expediteur'], 'Avis sur le livreur', 'Note et commentaire après la livraison.'],
        'support' => [['expediteur'], 'Assistance', 'Demandes d’assistance (tickets) depuis l’application.'],
        'receipt_share' => [['expediteur'], 'Partage et téléchargement du reçu de gare', 'Boutons « Partager le reçu » et « Télécharger le reçu ».'],
        'counter_offer' => [['livreur', 'expediteur'], 'Contre-offre', 'Le livreur propose un autre prix au lieu d’accepter ou refuser.'],
        'company_map' => [['entreprise'], 'Carte de la flotte', 'Carte des livreurs et missions en cours.'],
        'company_assign' => [['entreprise'], 'Attribution manuelle', 'Choisir le livreur d’une mission depuis l’application.'],
        'company_invite' => [['entreprise'], 'Invitation de livreurs', 'Inviter un livreur à rejoindre l’entreprise.'],
        'company_claims' => [['entreprise'], 'Réclamations', 'Consultation et traitement des réclamations dans l’application.'],
    ];

    /**
     * Phase 2 — boutons réglables : clé => [application, libellé d'origine, emplacement, style, masquable, couleur d'origine].
     * Style : filled (fond coloré, texte blanc ou noir choisi pour le contraste), outline (texte et bordure colorés sur fond blanc).
     * Les boutons indispensables au parcours (valider, accepter, annuler) ne peuvent pas être masqués.
     */
    public const BUTTONS = [
        'home_send' => ['expediteur', 'Envoyer un colis', 'Accueil, bouton principal', 'outline', true, '#4A1640'],
        'home_group' => ['expediteur', 'Plusieurs colis', 'Accueil, à côté de « Envoyer un colis »', 'outline', true, '#4A1640'],
        'home_station' => ['expediteur', 'Expédition à l’intérieur', 'Accueil, sous « Envoyer un colis »', 'outline', true, '#4A1640'],
        'form_search' => ['expediteur', 'Chercher un livreur', 'Formulaire d’envoi, dernière étape (livraison immédiate)', 'filled', false, '#4A1640'],
        'form_book' => ['expediteur', 'Réserver un livreur', 'Formulaire d’envoi, dernière étape (livraison programmée)', 'filled', false, '#4A1640'],
        'search_cancel' => ['expediteur', 'Annuler la recherche', 'Écran de recherche d’un livreur', 'outline', false, '#4A1640'],
        'courier_call' => ['expediteur', 'Appeler', 'Suivi de livraison, carte du livreur', 'filled', true, '#4A1640'],
        'resend' => ['expediteur', 'Réexpédier', 'Livraison terminée ou annulée', 'filled', true, '#4A1640'],
        'offer_accept' => ['livreur', 'Accepter', 'Nouvelle demande (écran d’appel et accueil)', 'filled', false, '#087D5D'],
        'offer_decline' => ['livreur', 'Refuser', 'Nouvelle demande (écran d’appel et accueil)', 'filled', false, '#B42336'],
        'offer_counter' => ['livreur', 'Proposer un autre prix', 'Nouvelle demande (masquage : fonction « Contre-offre »)', 'outline', false, '#4A1640'],
        'mission_route' => ['livreur', 'Suivre l’itinéraire', 'Détail de la mission', 'filled', false, '#4A1640'],
        'mission_call' => ['livreur', 'Appeler', 'Détail de la mission, à côté de l’itinéraire', 'outline', true, '#4A1640'],
        'company_assign' => ['entreprise', 'Attribuer un livreur', 'Détail d’une mission (masquage : fonction « Attribution manuelle »)', 'filled', false, '#4A1640'],
        'company_invite' => ['entreprise', 'Ajouter un livreur', 'Liste des livreurs (masquage : fonction « Invitation de livreurs »)', 'filled', false, '#4A1640'],
    ];

    /** Couleurs proposées dans la console (toute autre couleur reste possible si le contraste est suffisant). */
    public const PALETTE = ['#4A1640' => 'Prune DoniGo', '#2458A6' => 'Bleu', '#087D5D' => 'Vert', '#B42336' => 'Rouge', '#A34E00' => 'Orange', '#00695C' => 'Turquoise', '#6A1B9A' => 'Violet', '#191B26' => 'Noir'];

    /** Textes modifiables : clé => [application, texte d'origine, emplacement, longueur maximale]. */
    public const TEXTS = [
        'home_title' => ['expediteur', 'Proposez votre prix aux livreurs proches', 'Accueil, titre au-dessus des boutons', 60],
        'home_subtitle' => ['expediteur', 'Le premier qui accepte vient chercher votre colis.', 'Accueil, sous le titre', 120],
        'courier_home_title' => ['livreur', 'Demandes à proximité', 'Accueil, titre de la liste des demandes', 40],
        'company_home_subtitle' => ['entreprise', 'Espace entreprise', 'En-tête de l’accueil, sous le nom de l’entreprise', 40],
    ];

    /**
     * Phase 3 — thème de chaque application : couleur principale (boutons, liens, éléments actifs) et fond des écrans.
     * Les couleurs de sens (succès, erreur, avertissement) restent fixes ; le logo et l'icône ne changent pas à distance.
     */
    public const THEME_DEFAULTS = ['primary' => '#4A1640', 'bg' => '#F5F6FA'];

    /** Fonds proposés (clairs : textes secondaires lisibles). */
    public const BG_PALETTE = ['#F5F6FA' => 'Gris clair (origine)', '#FFFFFF' => 'Blanc', '#F7F3EE' => 'Crème', '#EEF3F8' => 'Bleuté', '#F1F6F2' => 'Vert pâle'];

    public const TEXT = '#191B26';

    public const MUTED = '#626777';

    /** Erreurs de lisibilité d'un thème : [champ => message]. Texte blanc sur la couleur principale et couleur principale sur le fond ≥ 4,5:1 ; textes secondaires sur le fond ≥ 4,5:1. */
    public static function themeIssues(string $primary, string $bg): array
    {
        $f = fn ($r) => number_format($r, 1, ',', '');
        $e = [];
        if (($r = self::contrast($bg, self::MUTED)) < 4.5) {
            $e['bg'] = 'Fond trop foncé ('.$f($r).':1, minimum 4,5:1) : les textes gris seraient difficiles à lire. Choisissez un fond plus clair.';
        }
        $r = min(self::contrast($primary, '#FFFFFF'), self::contrast($primary, $bg));
        if ($r < 4.5) {
            $e['primary'] = 'Couleur principale trop claire ('.$f($r).':1, minimum 4,5:1) : le texte blanc des boutons et les liens seraient difficiles à lire. Choisissez une couleur plus foncée.';
        }

        return $e;
    }

    /** Thème enregistré d'une application (null = couleur d'origine). */
    public static function theme(string $app): array
    {
        $t = (array) ((self::saved()['theme'] ?? [])[$app] ?? []);

        return ['primary' => $t['primary'] ?? null, 'bg' => $t['bg'] ?? null];
    }

    /** Phase 4 — fichiers APK publiés (page /telechargement) pour la mise à jour. */
    public const APK = ['expediteur' => 'donigo-expediteur', 'livreur' => 'donigo-livreur', 'entreprise' => 'donigo-entreprise'];

    /** Comptes de test (e-mails ou téléphones +225) : voient les fonctions en essai et passent la maintenance. */
    public static function testers(): array
    {
        return array_values(array_filter((array) (self::saved()['testers'] ?? [])));
    }

    public static function isTester($user): bool
    {
        if (! $user) {
            return false;
        }
        $t = array_map('mb_strtolower', self::testers());

        return ($user->email && in_array(mb_strtolower($user->email), $t, true)) || ($user->phone && in_array($user->phone, $t, true));
    }

    /** Public d'une fonction : all (tout le monde), testers (comptes de test uniquement) ou cities (villes choisies + comptes de test). */
    public static function audience(string $key): string
    {
        $a = (self::saved()['audience'] ?? [])[$key] ?? 'all';

        return in_array($a, ['testers', 'cities'], true) ? $a : 'all';
    }

    /** Villes ouvertes pour une fonction en déploiement par ville. */
    public static function audienceCities(string $key): array
    {
        return array_values((array) ((self::saved()['audience_cities'] ?? [])[$key] ?? []));
    }

    /** Version minimale (blocage) et conseillée d'une application. */
    public static function update(string $app): array
    {
        $u = (array) ((self::saved()['update'] ?? [])[$app] ?? []);

        return ['min_build' => (int) ($u['min_build'] ?? 0), 'recommended_build' => (int) ($u['recommended_build'] ?? 0), 'message' => $u['message'] ?? null,
            'url' => rtrim((string) config('app.url'), '/').'/telechargement/'.self::APK[$app].'.apk'];
    }

    /** Maintenance réglée d'une application (console). */
    public static function maintenanceSetting(string $app): array
    {
        $m = (array) ((self::saved()['maintenance'] ?? [])[$app] ?? []);

        return ['enabled' => (bool) ($m['enabled'] ?? false), 'message' => $m['message'] ?? null, 'until' => $m['until'] ?? null];
    }

    /** Maintenance en cours pour cet utilisateur (null : application ouverte ; comptes de test exemptés ; fin passée : terminée). */
    public static function maintenance(string $app, $user = null): ?array
    {
        $m = self::maintenanceSetting($app);
        if (! $m['enabled'] || ($m['until'] && now()->greaterThan(\Illuminate\Support\Carbon::parse($m['until']))) || self::isTester($user)) {
            return null;
        }

        return ['message' => $m['message'] ?: 'Application en maintenance. Merci de réessayer un peu plus tard.', 'until' => $m['until']];
    }

    public const TONES = ['info' => 'Information', 'warning' => 'Avertissement', 'success' => 'Bonne nouvelle'];

    /** Rapport de contraste WCAG entre deux couleurs #RRGGBB. */
    public static function contrast(string $a, string $b): float
    {
        $lum = function (string $hex): float {
            $c = array_map(fn ($x) => hexdec($x) / 255, str_split(ltrim($hex, '#'), 2));
            $c = array_map(fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        [$x, $y] = [$lum($a), $lum($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /** Couleur du texte sur un bouton plein : blanc ou noir, le plus lisible. */
    public static function onColor(string $bg): string
    {
        return self::contrast($bg, '#FFFFFF') >= self::contrast($bg, '#191B26') ? '#FFFFFF' : '#191B26';
    }

    /** Erreur de lisibilité d'une couleur pour un bouton, ou null (texte ≥ 4,5:1, norme WCAG AA). */
    public static function colorIssue(string $key, string $color): ?string
    {
        $style = self::BUTTONS[$key][3];
        $ratio = $style === 'outline' ? self::contrast($color, '#FFFFFF') : self::contrast($color, self::onColor($color));
        if ($ratio < 4.5) {
            return 'Couleur trop peu contrastée ('.number_format($ratio, 1, ',', '').':1, minimum 4,5:1) : le texte du bouton serait difficile à lire. Choisissez une couleur '.($style === 'outline' ? 'plus foncée.' : 'plus foncée ou plus claire.');
        }

        return null;
    }

    /** Réglages enregistrés de la section (boutons, textes, bandeau, contacts). */
    private static function saved(): array
    {
        return Settings::get('apps');
    }

    /** Boutons : libellé, visibilité, couleurs effectives. */
    public static function buttons(): array
    {
        $saved = (array) (self::saved()['buttons'] ?? []);

        return collect(self::BUTTONS)->map(function ($b, $k) use ($saved) {
            $o = (array) ($saved[$k] ?? []);
            $color = $o['color'] ?? null;

            return ['visible' => ! $b[4] || ($o['visible'] ?? true), 'label' => ($o['label'] ?? null) ?: null, 'color' => $color, 'on_color' => $color ? self::onColor($color) : null];
        })->all();
    }

    public static function texts(): array
    {
        $saved = (array) (self::saved()['texts'] ?? []);

        return collect(self::TEXTS)->map(fn ($t, $k) => ($saved[$k] ?? null) ?: null)->all();
    }

    /** Bandeau d'information actif pour une application (null si aucun, désactivé ou expiré). */
    public static function banner(?string $app = null): ?array
    {
        $b = (array) (self::saved()['banner'] ?? []);
        if (empty($b['enabled']) || empty($b['text'])) {
            return null;
        }
        if (! empty($b['until']) && now()->greaterThan(\Illuminate\Support\Carbon::parse($b['until']))) {
            return null;
        }
        if ($app && ! in_array($app, (array) ($b['apps'] ?? []), true)) {
            return null;
        }

        return ['text' => $b['text'], 'tone' => $b['tone'] ?? 'info', 'id' => substr(sha1($b['text'].($b['until'] ?? '')), 0, 12)];
    }

    /** Contacts de l'assistance affichés dans les applications (par défaut ceux des paramètres « Identité »). */
    public static function contacts(): array
    {
        $c = (array) (self::saved()['contacts'] ?? []);
        $id = Settings::get('identity');

        return ['phone' => ($c['phone'] ?? null) ?: ($id['support_phone'] ?? null), 'whatsapp' => ($c['whatsapp'] ?? null) ?: null, 'email' => ($c['email'] ?? null) ?: ($id['support_email'] ?? null)];
    }

    /** État de toutes les fonctions (catalogue + réglage enregistré). */
    public static function features(): array
    {
        $saved = (array) (Settings::get('apps')['features'] ?? []);

        return collect(self::FEATURES)->mapWithKeys(fn ($f, $k) => [$k => (bool) ($saved[$k] ?? true)])->all();
    }

    /** Fonction active pour cet utilisateur (par défaut l'utilisateur de la requête) : activée et, en essai, réservée aux comptes de test. */
    public static function on(string $key, $user = false): bool
    {
        if (! (self::features()[$key] ?? true)) {
            return false;
        }
        $a = self::audience($key);
        if ($a !== 'all') {
            $u = $user === false ? auth()->user() : $user;
            if (self::isTester($u)) {
                return true;
            }

            return $a === 'cities' && $u && $u->city && in_array($u->city, self::audienceCities($key), true);
        }

        return true;
    }

    /** Refuse l'opération si la fonction est désactivée. */
    public static function require(string $key): void
    {
        if (! self::on($key)) {
            throw DomainError::forbidden('feature_disabled', '« '.self::FEATURES[$key][1].' » est désactivé pour le moment.');
        }
    }

    /** Configuration publique d'une application (aucune donnée personnelle). */
    public static function forApp(string $app, $user = null): array
    {
        $all = collect(self::FEATURES)->mapWithKeys(fn ($f, $k) => [$k => self::on($k, $user)])->all();

        return [
            'app' => $app,
            'version' => Settings::version('apps'),
            'features' => collect(self::FEATURES)->filter(fn ($f) => in_array($app, $f[0], true))->mapWithKeys(fn ($f, $k) => [$k => $all[$k]])->all(),
            'buttons' => collect(self::buttons())->filter(fn ($b, $k) => self::BUTTONS[$k][0] === $app)->all(),
            'texts' => collect(self::texts())->filter(fn ($t, $k) => self::TEXTS[$k][0] === $app)->all(),
            'banner' => self::banner($app),
            'contacts' => self::contacts(),
            'theme' => self::theme($app),
            'update' => self::update($app),
            'maintenance' => self::maintenance($app, $user),
        ];
    }

    /** Catalogue pour la console. */
    public static function catalog(): array
    {
        $all = self::features();

        return collect(self::FEATURES)->map(fn ($f, $k) => ['key' => $k, 'apps' => $f[0], 'label' => $f[1], 'help' => $f[2], 'enabled' => $all[$k], 'audience' => self::audience($k), 'audience_cities' => self::audienceCities($k)])->values()->all();
    }

    /** Console : boutons, textes, bandeau et contacts avec leurs valeurs d'origine. */
    public static function design(): array
    {
        $saved = self::saved();
        $btn = self::buttons();
        $txt = self::texts();
        $b = (array) ($saved['banner'] ?? []);
        $c = (array) ($saved['contacts'] ?? []);
        $id = Settings::get('identity');

        return [
            'buttons' => collect(self::BUTTONS)->map(fn ($x, $k) => ['key' => $k, 'app' => $x[0], 'default_label' => $x[1], 'where' => $x[2], 'style' => $x[3], 'hideable' => $x[4], 'default_color' => $x[5]] + $btn[$k])->values()->all(),
            'texts' => collect(self::TEXTS)->map(fn ($x, $k) => ['key' => $k, 'app' => $x[0], 'default' => $x[1], 'where' => $x[2], 'max' => $x[3], 'value' => $txt[$k]])->values()->all(),
            'banner' => ['enabled' => (bool) ($b['enabled'] ?? false), 'text' => $b['text'] ?? '', 'tone' => $b['tone'] ?? 'info', 'apps' => $b['apps'] ?? array_keys(self::APPS), 'until' => $b['until'] ?? null],
            'contacts' => ['phone' => $c['phone'] ?? null, 'whatsapp' => $c['whatsapp'] ?? null, 'email' => $c['email'] ?? null, 'identity_phone' => $id['support_phone'] ?? null, 'identity_email' => $id['support_email'] ?? null],
            'palette' => collect(self::PALETTE)->map(fn ($l, $hex) => ['hex' => $hex, 'label' => $l])->values()->all(),
            'tones' => self::TONES,
            'theme' => collect(self::APPS)->map(fn ($l, $a) => self::theme($a))->all(),
            'theme_defaults' => self::THEME_DEFAULTS,
            'update' => collect(self::APPS)->map(fn ($l, $a) => self::update($a))->all(),
            'maintenance' => collect(self::APPS)->map(fn ($l, $a) => self::maintenanceSetting($a))->all(),
            'testers' => self::testers(),
            'cities' => \App\Http\Controllers\Api\CityController::cities(),
            'bg_palette' => collect(self::BG_PALETTE)->map(fn ($l, $hex) => ['hex' => $hex, 'label' => $l])->values()->all(),
        ];
    }
}
