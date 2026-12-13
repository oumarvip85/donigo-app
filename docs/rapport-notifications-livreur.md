# Rapport — réception des commandes application livreur fermée (D52)

Date : 13/12/2026. Périmètre : serveur Laravel (donigo.prix2gros.fr), application Donigo Livreur (ci.donigo.livreur). Les autres applications (expéditeur, entreprise) n'ont pas été modifiées.

## 1. Cause racine (preuves dans le code avant correction)

Constat : un livreur qui a quitté l'application depuis un moment ne reçoit plus les demandes ; il les reçoit s'il l'a quittée depuis quelques minutes seulement.

| # | Cause | Preuve (version précédente) |
|---|---|---|
| 1 | Ciblage limité aux livreurs « en ligne » avec position GPS de moins de 5 min (`gps_stale_minutes`). Sans position récente : aucune offre, donc aucun push. | `app/Domain/Marketplace.php` (avant 9e9e186) : `$q->where('available', true)` puis `if ($r->mode === 'now' && ! $fresh) continue;` |
| 2 | La position n'était plus envoyée application quittée : flux GPS Flutter (`distanceFilter: 20`) arrêté avec le processus, rien envoyé à l'arrêt. Au bout de 5 min, le livreur sortait du ciblage. C'est exactement le délai « quelques minutes » observé. | `apps/courier/lib/core/session.dart` (avant a2033cb) : `Geolocator.getPositionStream(... distanceFilter: 20)` |
| 3 | Le push d'offre ne contenait que des données (`kind=call`), sans notification. Son affichage dépendait d'un isolat Dart en arrière-plan, que les surcouches Android (Tecno/Infinix/Xiaomi…) tuent ou retardent. | `app/Support/Push.php` (avant 66c13d2) : `['data' => [... 'kind' => 'call'], 'android' => ['priority' => 'HIGH', 'ttl' => '60s']]` |
| 4 | Aucun journal des envois push : impossible de distinguer « pas ciblé », « refusé par FCM » et « non affiché ». | Pas de table d'envois ; seul un `Log::warning` en cas d'erreur. |

## 2. Corrections

Chaque point est corrigé sans refonte, avec la session persistante, la signature, les identifiants d'application et les données conservés.

**Ciblage serveur (D52).** La session, le processus, la disponibilité et le push sont désormais découplés.

Un livreur reçoit les demandes « maintenant » de sa zone, même application fermée ou hors ligne, s'il remplit toutes ces conditions :

- dossier validé et autorisé ;
- connecté (jeton mobile `l:` non expiré) ;
- téléphone inscrit aux notifications ;
- alertes actives : `receives_offers`, réglage activé par défaut et distinct de « en ligne ».

Le ciblage suit deux bases :

- **gps** : position de moins de 5 min, dans le rayon ;
- **zone** : commune de collecte comprise dans ses zones de travail déclarées. La distance reste alors nulle et l'application affiche « proximité non vérifiée ». Une ancienne position n'est jamais présentée comme actuelle.

Ne sont jamais notifiés : un compte déconnecté, suspendu, restreint ou non autorisé, ni l'expéditeur lui-même.

Un livreur hors ligne avec alertes actives peut accepter une offre. L'acceptation est idempotente : le gagnant qui répète sa demande reçoit la même mission, les autres reçoivent un 409.

**Push d'offre.**

- Format : FCM HTTP v1 avec notification visible et données. Android l'affiche même application fermée, sans code Dart.
- Paramètres : priorité HIGH ; durée de vie égale à la validité restante de l'offre ; un tag par offre ; visibilité PRIVATE ; canal `donigo_appel` avec le son `res/raw/donigo_sonnerie`.
- Données : `type=delivery_offer`, `offer_id`, `expires_at`, `match_basis`.

**Journal `push_attempts`.**

- Un essai par téléphone, avec les statuts `queued`, `sending`, `fcm_accepted`, `retry_wait`, `failed_permanent` et `expired`.
- `fcm_accepted` signifie que FCM a accepté le message, pas que le téléphone l'a reçu.
- Horodatages : `send_started_at`, `fcm_accepted_at`, `opened_at`.

**Gestion des erreurs FCM.**

- UNREGISTERED ou 404 : le jeton est retiré, la session est conservée.
- INVALID_ARGUMENT : échec sans suppression du jeton ; le message est journalisé pour analyse.
- SENDER_ID_MISMATCH : log critique et événement plateforme.
- 429 ou 5xx : reprises exponentielles (2, 4, 8… s) avec aléa, en respectant Retry-After. Au plus 5 reprises, jamais au-delà de l'expiration de l'offre.
- Offre prise, refusée ou expirée : les envois en attente passent à `expired`.

**Hébergement mutualisé sans processus permanent.**

- L'envoi part juste après la réponse HTTP (`dispatchAfterResponse`), avec au plus 20 s d'attente pour une reprise.
- La tâche planifiée `offer-push` tourne chaque minute (reprises, envois restés en file, envois bloqués plus de 2 min).
- Les offres ne passent plus par la boîte de réception, donc il n'y a pas de doublon.

**Application livreur.**

- Plus de handler Dart en arrière-plan ni de notification locale en double : application fermée ou en arrière-plan, c'est Android qui affiche la notification.
- Application ouverte (`onMessage`) : sonnerie et écran de réponse.
- `onMessageOpenedApp` et `getInitialMessage` sont traités après restauration de la session. L'application ouvre l'offre touchée, ou indique « Demande expirée ou déjà prise » sans proposer une autre demande à la place. Elle signale l'ouverture au serveur (indicatif).
- Inscription push : version de l'application et état de l'autorisation envoyés au serveur, resynchronisation au retour au premier plan, `onTokenRefresh`. Même avec les notifications refusées, le jeton est inscrit pour que le diagnostic l'indique.
- Retirés : USE_FULL_SCREEN_INTENT, fullScreenIntent, l'affichage par-dessus l'écran verrouillé, et la demande d'exemption de batterie (REQUEST_IGNORE_BATTERY_OPTIMIZATIONS). L'application montre seulement le chemin vers les réglages.
- Changement visible par rapport à avant : l'écran d'appel ne s'ouvre plus tout seul en plein écran par-dessus l'écran verrouillé. La notification (son Donigo) ouvre l'offre quand on la touche.
- Service de position (APK 115) : il démarre uniquement par le geste « Passer en ligne », a sa notification et un bouton « Passer hors ligne ». Il n'est plus nécessaire pour recevoir les demandes de zone.
- L'accueil liste les offres reçues même hors ligne quand les alertes sont actives. Les notifications d'offres caduques sont retirées du tiroir à la reprise.
- Nouvelle page Compte > Réception des commandes :
  - session ;
  - interrupteur d'alertes ;
  - état réel de l'autorisation et du canal, avec liens vers les réglages ;
  - dernière synchronisation et dernier envoi, avec un bouton « Synchroniser » ;
  - zones de travail (13 communes d'Abidjan, 12 au maximum) ;
  - push de test (3 par 10 min) ;
  - batterie (information et ouverture des réglages seulement).

**Administration.** Place de marché > Dernières demandes > « Diagnostic ». La vue affiche :

- les livreurs éligibles maintenant, par base gps ou zone ;
- les offres envoyées : base, distance ou « non vérifiée », statut ;
- les envois push par téléphone : statut, code d'erreur, reprises, ouverture, version de l'application, notifications refusées.

## 3. Fichiers et migration

**Migration** `database/migrations/2026_12_25_000100_offer_alerts_and_push_attempts.php` : additive, sans perte, exécutée en production le 13/12/2026.

- `courier_profiles` : `receives_offers` (défaut vrai), `work_zones`.
- `request_offers` : `match_basis`.
- `device_tokens` : `app_version`, `notifications_allowed`.
- Nouvelle table `push_attempts`.
- `down()` supprime exactement ces ajouts.

**Serveur**

- `app/Domain/Marketplace.php`
- `app/Support/OfferPush.php` (nouveau)
- `app/Support/Push.php`
- `app/Jobs/SendOfferPushes.php` (nouveau)
- `app/Models/PushAttempt.php` (nouveau)
- `app/Models/CourierProfile.php`
- `app/Models/DeviceToken.php`
- `app/Http/Controllers/Api/Courier/CourierController.php`
- `app/Http/Controllers/Api/DeviceController.php`
- `app/Http/Controllers/Api/Platform/MarketplaceController.php`
- `routes/marketplace.php`
- `routes/platform.php`
- `routes/console.php`
- `resources/js/admin/views/Marketplace.vue`
- `docs/decisions.md` (D52)

**Nouvelles routes**

- `POST /api/v1/courier/dispatch-preferences`
- `POST /api/v1/courier/push-test`
- `POST /api/v1/courier/push-opened`
- `GET /api/v1/platform/marketplace/requests/{id}/dispatch`

**Application livreur**

- `lib/core/push.dart`, `lib/core/call.dart`, `lib/core/presence.dart`
- `lib/main.dart`, `lib/router.dart`
- `lib/screens/reception.dart` (nouveau), `lib/screens/home.dart`, `lib/screens/call.dart`, `lib/screens/account.dart`
- `android/.../MainActivity.kt`, `android/.../PresenceService.kt`, `AndroidManifest.xml`

**Intégration continue** : `.github/workflows/mobile.yml`, qui définit `APP_VERSION` = numéro de build.

Configuration : aucune nouvelle variable ni aucun secret. Le push utilise l'intégration Firebase déjà configurée dans la console plateforme. Si elle est inactive, les envois sont journalisés `failed_permanent / push_not_configured`, le diagnostic affiche « Push non configuré » et la page livreur indique « Notifications push pas encore activées par la plateforme ».

## 3 bis. APK publié

- APK livreur 117 (versionCode 117, ci.donigo.livreur), signé avec la clé de production (SHA-256 4E:DB:8A:45:0B:64:B5:9E:…:F9:18, identique aux versions précédentes) : mise à jour sans désinstallation.
- SHA-256 `donigo-livreur.apk` : `94d06b2bcc801af62eeac4310d5c9c7771f2ac6996e68bbc8655a4f5cc3f572d`.
- Publié sur https://donigo.prix2gros.fr/telechargement/donigo-livreur.apk ; somme vérifiée après téléchargement.
- Manifeste fusionné vérifié : plus de USE_FULL_SCREEN_INTENT ni de REQUEST_IGNORE_BATTERY_OPTIMIZATIONS.
- Les APK expéditeur et entreprise 117 sont reconstruits sans changement de code.

## 4. Tests

**Exécutés (automatisés)**

- **Serveur** : 91 tests, 3093 assertions, tous verts. Les nouveaux tests couvrent :
  - `OfferAlertsTest`, ciblage :
    - livreur hors ligne avec alertes, appareil et session reçoit l'offre par zone (distance nulle) et l'accepte ;
    - base gps avec position fraîche ;
    - aucune offre si alertes en pause, sans téléphone, autre zone ou session expirée ;
    - validation et dédoublonnage des zones ;
    - deux livreurs de la même zone sont alertés, un seul gagnant (409 pour l'autre), acceptation répétée idempotente.
  - `OfferPushTest`, envois :
    - contenu exact du message FCM ;
    - journal et absence de renvoi ;
    - 503 puis reprise, puis acceptation ;
    - 429 avec Retry-After au-delà de la validité, donc `expired` ;
    - INVALID_ARGUMENT : jeton conservé ;
    - SENDER_ID_MISMATCH : log critique ;
    - UNREGISTERED : jeton retiré, session conservée ;
    - offre prise : envoi expiré, rien n'est envoyé ;
    - push non configuré ;
    - push de test limité à 3 par 10 min ;
    - signalement d'ouverture ;
    - diagnostic administrateur.
- **Application livreur** : 31 tests verts et `flutter analyze` sans remarque.
  - `reception_test` : état réel, alertes, zones, push de test, réglages sans exemption ; offre ouverte depuis sa notification ; offre disparue sans substitution ; « proximité non vérifiée ».
  - `presence_test` : ouverture des réglages seulement.
- **Production** : migration appliquée, pages publiques 200, nouvelles routes 401 sans session.

**Non exécutés : T01 à T40 (tests sur téléphones physiques)**

Je n'ai accès à aucun téléphone physique, émulateur avec Google Play ou réseau mobile. Aucun de ces tests n'a été exécuté, y compris les durées de 2 h, 24 h et 72 h, Doze, arrêt forcé, OEM Tecno/Infinix et mesures p95.

| Test | Statut |
|---|---|
| T01–T22, T31–T34, T38–T40 | non exécuté (appareil requis) |
| T23, T24, T25, T26, T27 (autre zone), T28, T29, T30, T35 | couverts côté serveur par tests automatisés ; non exécutés sur appareil |
| T36, T37 | non exécutés spécifiquement (pipeline commun expéditeur/commerçant inchangé) |

**Procédure conseillée sur téléphone**

1. Installer l'APK sans désinstaller l'ancien et se connecter.
2. Compte > Réception des commandes : vérifier les coches vertes et déclarer ses zones.
3. Envoyer une notification de test, puis quitter l'application : la notification « Test de réception » doit sonner.
4. Fermer l'application (retirée des récentes), attendre, puis créer une demande depuis l'app expéditeur dans la zone.
5. Comparer avec le diagnostic administrateur de la demande.

## 5. Limitations

- Hostinger mutualisé ne permet pas de processus permanent. Le premier envoi part juste après la création de la demande ; les reprises dépendent de la tâche planifiée (au plus 1 min de délai) et du court délai d'attente après la réponse.
- FCM accepté ≠ affiché. Ces cas sont hors du contrôle du serveur :
  - Doze profond ;
  - économie de batterie constructeur (HiOS/XOS/MIUI…) ;
  - « Ne pas déranger » ;
  - canal mis en silencieux ;
  - notifications refusées.
- Arrêt forcé depuis les Paramètres : Android bloque toute réception jusqu'à la réouverture (comportement normal, non contourné).
- Appareils sans services Google Play : FCM ne fonctionne pas ; aucun autre transport n'est prévu.
- Le canal `donigo_appel` est créé au premier lancement de l'application. Avant cela (installation jamais ouverte), Android utilise un canal par défaut. La connexion impose de toute façon une ouverture.
- Les zones de travail sont limitées aux 13 communes d'Abidjan du catalogue. Le rapprochement se fait par la commune saisie à la collecte.

## 6. Retour arrière

- **Code serveur** : `deploy.sh rollback` remet la version précédente conservée par l'installateur (`donigo_app_prev_*`). La migration étant additive, l'ancien code fonctionne avec le nouveau schéma : aucune action base de données n'est nécessaire.
- **Base** (seulement si exigé) : `php artisan migrate:rollback --step=1` supprime les colonnes et la table `push_attempts`, ce qui perd le journal des envois. Ce n'est pas nécessaire pour revenir au code précédent.
- **Désactiver seulement le ciblage par zone** : les livreurs peuvent mettre leurs alertes en pause, ou un administrateur peut passer `receives_offers` à faux. La diffusion revient alors au comportement « en ligne + GPS frais ».
- **Application** : APK 115 précédent (même signature) ; les versionCode inférieurs exigent une désinstallation.
