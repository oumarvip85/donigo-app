# Runbook d'exploitation

## Emplacements (compte u662889375)
- Code : `/home/u662889375/donigo_app` (hors racine web), `.env` chmod 600.
- Racine web : `/home/u662889375/domains/prix2gros.fr/public_html/donigo` (index.php, .htaccess, build/).
- Base : MySQL `u662889375_donigo` (127.0.0.1:3306).
- Cron : `* * * * * /usr/bin/php /home/u662889375/donigo_app/artisan schedule:run` (seul cron Donigo).
- Journaux : `donigo_app/storage/logs/laravel-AAAA-MM-JJ.log` (30 jours).

## Première installation du propriétaire
1. Ouvrir https://donigo.prix2gros.fr/installation.
2. Saisir le jeton d'installation (fourni hors chat), nom, e-mail, mot de passe (≥ 12 car., majuscules, minuscules, chiffres).
3. Se connecter sur /admin/connexion, scanner le QR code TOTP, conserver les 8 codes de secours.
La page refuse toute nouvelle création dès qu'un propriétaire existe.

## Déploiement d'une nouvelle version
Prérequis : fichier de secrets local (chmod 600) avec URL/AK/RK (via `hosting_files_generate-upload-url`), STAGE, INSTALL_TOKEN.
```
SECRETS=... WORK=... deploy/deploy.sh build
SECRETS=... WORK=... deploy/deploy.sh upload
SECRETS=... WORK=... deploy/deploy.sh install   # extrait, migre, initialise, optimise, vérifie
SECRETS=... WORK=... deploy/deploy.sh finish    # supprime installateur + transit, garde 1 version de retour
SECRETS=... WORK=... deploy/deploy.sh public    # (si besoin) republie public/build de la version en place
```
Après `finish` : vider le cache CDN de donigo.prix2gros.fr uniquement (hPanel ou API Hostinger `hosting_cache_clear`, scope `cdn`), puis vérifier `/` (boutons de téléchargement), `/telechargement/*.apk` (200), `/expediteur/` et `/livreur/` (redirection vers `/#applications`), `/pro/connexion`, `/admin/connexion` (200). Le CDN peut garder une redirection 301 servie pendant la copie des fichiers.

Migrations : additives uniquement ; toute migration destructive exige accord écrit + sauvegarde testée.

## Changer un secret serveur (.env)
`ENV_FILE=<fichier privé> deploy/deploy.sh upload` puis `deploy/deploy.sh env` (remplace le .env, sauvegarde `.env.bak`, reconstruit le cache, teste le SMTP) puis `finish`.

## Retour arrière
Avant `finish` : `deploy/deploy.sh rollback` restaure `donigo_app_prev_*` (code + build public), stockage conservé.
Après `finish` : re-téléverser l'installateur (`upload` sans nouvelle archive) puis `rollback`.
Base : sauvegarde Hostinger du compte (hPanel) ; aucune migration n'est annulée automatiquement.

## Maintenance à distance
`POST /_ops/{migrate|seed|optimize|clear|status|health}` avec en-tête `X-Deploy-Token` (jeton serveur, limité à 20/min).

## Incidents
- 500 : lire le dernier journal (via installateur étape `log` si nécessaire).
- Planificateur « Inconnu » dans S12 : vérifier le cron.
- Session révoquée en boucle : `session_version` incrémentée (changement de rôle/mot de passe) → reconnexion.

## Applications mobiles (Android, iOS)

- Construites par GitHub Actions (`.github/workflows/mobile.yml`) à chaque push sur `apps/**` ou à la demande (option iOS).
- Artefacts : `donigo-expediteur`, `donigo-livreur`, `donigo-entreprise` (APK, AAB si clé de publication, empreintes).
- Publication des APK sur le site : récupérer la version GitHub `android-<n>` (APK + `SHA256SUMS`) dans un dossier, puis `APK_DIR=<dossier> deploy/deploy.sh apk` (envoi par morceaux dans `public_html/telechargement`, conservé entre déploiements, contrôle HTTP 200 et taille).
- Clé de publication Android (Google Play) : secrets GitHub `ANDROID_KEYSTORE_BASE64`, `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS`, `ANDROID_KEY_PASSWORD` (créés par le propriétaire, jamais dans le dépôt). Sans eux, APK signés avec la clé de débogage (test).
- iOS : compilation sans signature uniquement ; TestFlight/App Store BLOQUÉ (compte Apple Developer requis).
