# Architecture — plateforme Livraison (nom de travail « Donigo »)

## Audit de l'environnement (11/12/2026)

| Élément | Constat | Conséquence |
|---|---|---|
| Hébergement | Hostinger mutualisé CloudLinux, compte `u662889375` (partagé avec prix2gros.fr, gestio.ci, klassia.org) | Aucun Docker, Redis, worker permanent ni Node serveur |
| Domaine | `donigo.eu` (depuis le 01/01/2027 ; ancien donigo.prix2gros.fr redirigé en 308), docroot `/home/u662889375/domains/donigo.eu/public_html` | Le docroot est aussi joignable via `prix2gros.fr/donigo` : il ne contient que le dossier `public` de l'application |
| PHP | 8.2.36 (8.3 à 8.5 disponibles) ; pdo_mysql, intl, mbstring, bcmath, gmp, zip, gd, fileinfo, opcache ; `exec`, `proc_open`, `shell_exec` désactivés | Laravel 12, plateforme Composer figée à PHP 8.2 |
| Base | MySQL `u662889375_donigo`, utilisateur dédié, 3 Go, connexion locale 127.0.0.1 | Base dédiée, aucune autre base touchée |
| Cron | Cron du compte disponible (14 tâches existantes d'autres sites, non modifiées) | File durable en base + `schedule:run` chaque minute |
| TLS | HTTPS actif sur le sous-domaine (certificat valide) | Cookies Secure |
| Accès | API Hostinger (fichiers, bases, cron, PHP) ; pas de SSH | Déploiement : archive envoyée par TUS + extraction par un script de déploiement protégé par jeton |
| Dépôt | Aucun dépôt Git distant fourni | Dépôt Git local ; dépôt distant à fournir par le propriétaire (BLOQUANT pour la persistance hors session) |

## Choix techniques

- Monolithe modulaire Laravel 12 (PHP 8.2), API REST versionnée `/api/v1`, MySQL en production, SQLite en mémoire pour les tests automatiques.
- Authentification console : session cookie (Sanctum SPA, même origine), HttpOnly, Secure, SameSite=Lax, CSRF. MFA TOTP (RFC 6238) obligatoire pour la super administration.
- Applications mobiles (phases 3 à 5) : jetons Sanctum courts avec rotation.
- RBAC serveur : permissions `ressource.verbe`, rôles par portée (`platform`, `tenant`, `merchant`), memberships ; politique vérifiée dans chaque contrôleur via `Gate`.
- Asynchrone : table `outbox_events` + table `jobs` (driver `database`), traitées par `schedule:run` (cron chaque minute, verrou `withoutOverlapping`).
- Synchronisation des écrans : polling authentifié avec curseur (`/api/v1/events?after=`) ; pas de WebSocket sur mutualisé.
- Front console : Vue 3 + Vite, compilé en statique dans `public/build`, servi sous `/admin` (S) et plus tard `/pro` (D). Tokens graphiques uniques dans `resources/css/tokens.css`.
- Montants : entiers XOF. Ledger en partie double, écritures immuables, corrections par contre-écriture.
- Heures en UTC en base, affichage Africa/Abidjan.

## Disposition sur le serveur

```
/home/u662889375/donigo_app/              application (hors web)
/home/u662889375/donigo_app/storage/      fichiers privés, logs
/home/u662889375/domains/donigo.eu/public_html/   contenu de public/ uniquement
```

`index.php` du docroot charge `../../../../donigo_app`. Le fichier `.env` n'est jamais dans le docroot.
