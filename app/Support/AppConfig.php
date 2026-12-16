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
        'return_now' => [['expediteur', 'livreur'], 'Retour immédiat payant', 'Après un échec, retour tout de suite au prix fixé par le livreur. Le retour gratuit au prochain passage reste toujours possible.'],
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

    /** État de toutes les fonctions (catalogue + réglage enregistré). */
    public static function features(): array
    {
        $saved = (array) (Settings::get('apps')['features'] ?? []);

        return collect(self::FEATURES)->mapWithKeys(fn ($f, $k) => [$k => (bool) ($saved[$k] ?? true)])->all();
    }

    public static function on(string $key): bool
    {
        return self::features()[$key] ?? true;
    }

    /** Refuse l'opération si la fonction est désactivée. */
    public static function require(string $key): void
    {
        if (! self::on($key)) {
            throw DomainError::forbidden('feature_disabled', '« '.self::FEATURES[$key][1].' » est désactivé pour le moment.');
        }
    }

    /** Configuration publique d'une application (aucune donnée personnelle). */
    public static function forApp(string $app): array
    {
        $all = self::features();

        return [
            'app' => $app,
            'version' => Settings::version('apps'),
            'features' => collect(self::FEATURES)->filter(fn ($f) => in_array($app, $f[0], true))->mapWithKeys(fn ($f, $k) => [$k => $all[$k]])->all(),
        ];
    }

    /** Catalogue pour la console. */
    public static function catalog(): array
    {
        $all = self::features();

        return collect(self::FEATURES)->map(fn ($f, $k) => ['key' => $k, 'apps' => $f[0], 'label' => $f[1], 'help' => $f[2], 'enabled' => $all[$k]])->values()->all();
    }
}
