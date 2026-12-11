# Rapport de tests — Phase S (super administration)

Date : 11/12/2026.

## Tests automatisés backend (PHPUnit, SQLite mémoire)
`php artisan test` : 20 tests, 177 assertions, tous réussis.
Couverture : connexion + MFA (enrôlement, codes de secours), refus comptes non plateforme, verrouillage, révocation de session, cycle partenaire jusqu'à l'adhésion tenant, isolation de deux tenants, suspension, offres versionnées, reversements quatre yeux + registre, écart bloquant + annulation, permissions, anti-escalade + dernier propriétaire, immutabilité du journal, idempotence, diffusion, tickets, paramètres + secrets, gabarits + promotions, santé, expéditeurs.

## Tests de bout en bout (Playwright, Chromium, serveur local)
Parcours réel : connexion → enrôlement MFA (TOTP calculé) → codes de secours → tableau de bord → création d'offre → dossier partenaire → dépôt de deux pièces PDF → soumission → checklist → approbation → invitation (lien) → ticket créé + réponse → brouillon de diffusion → gabarit → contrôle de santé → visite des 19 pages → page inexistante → mobile 390 px (3 pages + menu) → absence de débordement horizontal (4 pages) → déconnexion.
Résultat : aucune erreur JavaScript ; seule réponse HTTP en erreur : 401 attendu de `/platform/me` avant connexion.
Page `/installation` : création du propriétaire testée.

## Production (https://donigo.prix2gros.fr)
- `/`, `/admin/connexion`, `/api/v1/auth/csrf` : 200. Migrations appliquées, rôles et intégrations initialisés.
- Refus d'identifiants inconnus vérifié ; aucune erreur JS hors 401/422 attendus.
- En-têtes : CSP, X-Frame-Options DENY, nosniff, Referrer-Policy.
- Fichiers sensibles : `.env`, installateur, archive, dossier de transit → 403/404.
- Contrôle de santé serveur : exécuté ; services non configurés en « Inconnu ».

## Non testable à ce stade
- Flux de reversement de bout en bout en production : aucun solde réel (aucun paiement encaissé). Couvert par PHPUnit.
- Envoi d'e-mails, SMS, push, paiements : BLOQUÉ (voir decisions.md).
