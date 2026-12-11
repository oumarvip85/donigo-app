# Décisions techniques

| # | Décision | Motif |
|---|---|---|
| D1 | Laravel 12 (et non 13) | Hébergement en PHP 8.2.36 ; Laravel 13 exige PHP 8.3. Changer la version PHP du compte toucherait les autres sites : interdit. |
| D2 | Application hors racine web (`/home/u662889375/donigo_app`), seul `public/` dans `public_html/donigo` | Le dossier est aussi joignable via `prix2gros.fr/donigo` : aucun code ni `.env` n'y est exposé. |
| D3 | Déploiement par archive TUS + installateur PHP à usage unique (jeton haché, dossier de transit `Require all denied`), supprimé en fin d'installation | Pas de SSH, `exec`/`proc_open` désactivés. Script `deploy/deploy.sh` (build, upload, install, rollback, finish). |
| D4 | Planificateur via un cron dédié `* * * * * php artisan schedule:run` ; file d'attente traitée par `queue:work --stop-when-empty` planifiée | Pas de worker permanent sur mutualisé. Aucun cron existant modifié. |
| D5 | Console S en SPA Vue 3 sans framework CSS, jetons graphiques du cahier | Bundle léger (≈48 Ko gzip), CSP stricte `script-src 'self'`. |
| D6 | API sous `/api/v1`, session + CSRF pour la console ; jetons Sanctum réservés aux applications mobiles (phases L, C) | Cookies HttpOnly, Secure, SameSite=Lax, session chiffrée. |
| D7 | Registre comptable en partie double, montants entiers XOF, écritures immuables, corrections par contre-passation | Exigence finance du cahier. |
| D8 | Reversements : préparation, validation et confirmation par des personnes distinctes ; preuve obligatoire ; écart de rapprochement bloquant | Quatre yeux. Aucun paiement réel déclenché : fournisseur non configuré. |
| D9 | Maquettes S = fils de fer basse fidélité : la spécification textuelle prime | Écarts listés ci-dessous. |
| D10 | Valeurs véhicule normalisées : moto, velo, voiture, tricycle, pied | Base commune pour les phases D et L. |
| D11 | Nom de marque par défaut « Livraison », modifiable en S13 | Pas de nom/logo DropRobin. |
| D12 | Création du propriétaire par la page `/installation` protégée par un jeton serveur, utilisable une seule fois | Aucun mot de passe transmis par le chat. |

## Écarts maquettes / spécification (S)
- Mise en page à barre latérale 240 px et cartes KPI conservées ; contenus des tableaux alignés sur les champs réels de l'API.
- Graphiques en barres simples accessibles (table équivalente pour lecteurs d'écran).
- Les chiffres de démonstration des maquettes ne sont pas reproduits : affichage des données réelles ou d'un état vide.

## Dépendances externes — BLOQUÉ
| Service | État | Effet |
|---|---|---|
| E-mail (SMTP) | CONFIGURÉ (11/12/2026) : smtp.hostinger.com:465 SMTPS, expéditeur infos@prix2gros.fr, nom « Donigo » ; authentification vérifiée depuis le serveur ; identifiants uniquement dans le .env serveur | Invitations et réinitialisations envoyées par e-mail. Canal « E-mail » des diffusions activé après « Tester » dans S13 > Intégrations. |
| Paiements (Orange Money, MTN MoMo, Moov, Wave, carte) | BLOQUÉ, non configurés | Aucun encaissement ni versement automatique ; reversements confirmés manuellement avec preuve. |
| SMS, push | BLOQUÉ | Diffusion limitée au canal in-app. |
| Cartographie | BLOQUÉ | Pas de géocodage ni de suivi carte. |
| Dépôt Git distant | BLOQUÉ | Code versionné localement dans la session ; à pousser sur un dépôt fourni par le propriétaire. |
