# Rapport de tests — Phases S et D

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

# Phase D (entreprises de livraison) — 11/12/2026

## PHPUnit
`php artisan test` : 36 tests, 807 assertions, tous réussis (PlatformGateTest + TenantGateTest).
TenantGateTest : connexion tenant + choix d'entreprise, isolation deux entreprises (404), permissions par rôle, suspension (mode continuité), zones/services/tarifs versionnés + simulation, livreurs (invitation, pièces, décision), cycle mission complet, attribution concurrente (409), incidents, tournées, retours, réclamations, remboursements quatre yeux, COD, reversements livreurs/commerçants, promotions, modèles, équipe/rôles, paramètres, rapports CSV/PDF, journal.

## Playwright (serveur local, données de test locales uniquement)
- Visite des 31 écrans `/pro` (+ page inexistante) : aucune erreur JS ; seule erreur HTTP : 401 attendu de `/tenant/me` avant connexion.
- Actions : attribution d'un livreur, annulation avec motif, signalement + prise en charge + résolution d'incident, création de zone, simulation tarifaire (8 km, 6 kg → 2 200 F CFA, conforme au calcul serveur), invitation livreur, invitation membre d'équipe, enregistrement des paramètres, export CSV et PDF, recherche globale, déconnexion.
- Rôle répartiteur sur mobile (Pixel 7) : menu limité aux permissions, pages Équipe / Paramètres / Reversements → « Accès refusé », listes en cartes.
- Défaut corrigé pendant les tests : statut de paiement affiché brut (« paid ») → libellé français.

## Non testable à ce stade
- Encaissements réels, SMS (OTP destinataire), push, carte routière : BLOQUÉ.
- Missions réelles créées par expéditeurs (B/C) et livreurs (L) : simulées en test par les services de domaine que ces API exposeront.

## Production phase D (11/12/2026)
- Migration `2026_12_12_000100_create_dispatch_tables` appliquée (additive) ; version précédente conservée pour retour arrière (`donigo_app_prev_*`).
- `/`, `/admin/connexion`, `/pro/connexion`, `/pro/missions` : 200 ; `/api/v1/tenant/me` sans session : 401.
- Connexion `/pro` avec identifiants inconnus : refus générique affiché, aucune erreur JS.
- `.env` : 403 ; installateur et archive : 404 après clôture.
