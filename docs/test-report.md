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

# Phase B (expéditeurs professionnels) + Intégrations — 11/12/2026

## PHPUnit
`php artisan test` : 50 tests, 1 457 assertions, tous réussis.
- MerchantGateTest (11) : connexion/OTP/étapes d'inscription, jetons révoqués/expirés, import CSV + validation + devis + créneau complet + devis changé/expiré + confirmation idempotente + étiquettes PDF, prépayé `payment_unavailable` et plafond de crédit, envoi unitaire (devis, rejeu, écart de devis, brouillons), isolation entre organisations, équipe (rôles, invitations, dernier propriétaire), compte bénéficiaire par code, factures (instantané, règlement transporteur, reçu), COD + demande de reversement, assistance sans notes internes (non-lu, notification), organisation suspendue en lecture seule.
- IntegrationsTest (3) : secrets chiffrés en base, masqués, absents des réponses et du journal ; mot de passe exigé ; champs obligatoires et formats (JSON Firebase, expéditeur SMS) ; test Google simulé (refus puis succès → actif), désactivation ; paiement : clés stockées mais jamais activé (BLOQUÉ) ; rôle sans `settings.update` → 403.

## Flutter
`flutter analyze` : aucun problème. `flutter test` : 3 tests (formats, erreurs API, composants).

## Playwright sur l'application web Flutter (`/entreprise`, serveur local, CSP de production appliquée)
Parcours complet, 27 étapes, aucune erreur JavaScript ni HTTP 5xx :
inscription B19 (compte → code e-mail → organisation → pièce PDF → soumission) → approbation par le transporteur (API D) → tableau de bord → envoi unitaire B20 avec COD B21 (plafond contrôlé, devis recalculé) → confirmation sur facture → suivi B10 + étiquette PDF → lot CSV B03 (3 lignes dont 1 invalide) → correction B05 → devis B06 → créneau B08 → lot réservé B07 → étiquettes du lot B11 (PDF) → liste B09 → rafraîchissement du tableau de bord → équipe B12 (invitation comptable, annulation) → préférences B18 → ticket B24 avec pièce jointe → réponse transporteur + note interne (non affichée) → réponse et fermeture → notifications B17 (tout marquer lu) → facture mensuelle (commande `merchants:invoice`) B13/B14 + PDF → dépenses B15 → facturation B16 → encaissements B22 → compte bénéficiaire B23 (code e-mail) → déconnexion.

Défauts trouvés et corrigés pendant ces tests :
- liste des tickets en erreur 500 après une réponse du transporteur (date de lecture non typée) ;
- devis non recalculé après ajout d'un encaissement ;
- listes (tableau de bord, lots, factures, tickets) non rafraîchies au retour ;
- retour impossible depuis un écran ouvert directement par URL ;
- libellés de champs non exposés aux lecteurs d'écran ;
- caractères hors police (≤, →) déclenchant un téléchargement de police externe (bloqué par la CSP).

Page `/admin/integrations` (Playwright) : refus avec mauvais mot de passe, enregistrement (repère ••••9999), test indisponible pour un fournisseur sans connecteur, test e-mail en échec explicite en local (transport « log »).

## Non testable à ce stade
- Paiements, SMS, push, carte : BLOQUÉ (clés à saisir dans `/admin/integrations`, connecteurs à intégrer).
- Encaissement COD réel et reversement payé : nécessitent l'application livreur (phase L).
- Builds Android/iOS : BLOQUÉ (voir decisions.md D23).

## Production phase B — 11/12/2026
- Migrations additives appliquées : `2026_12_13_000100_create_merchant_tables`, `2026_12_14_000100_extend_integration_configs`. Seed et optimize : OK.
- `/entreprise/`, `/entreprise/connexion`, `main.dart.js`, `flutter_bootstrap.js` : 200, CSP dédiée et `no-cache` présentes.
- Navigateur (Playwright) sur `/entreprise/connexion` : champs « E-mail professionnel » et « Mot de passe » rendus, aucune erreur console.
- `/admin/integrations` sans session : redirige vers `/admin/connexion`. `/pro/connexion` : 200. `/.env` : 403. `/api/v1/merchant/me` sans jeton : 401.
- Installateur supprimé après finish (404). Version précédente conservée pour retour arrière.
- Correctif : l'installateur copie désormais `public/entreprise` (étape `public`, aussi utilisée par extract et rollback).

## Candidature en ligne des entreprises de livraison — 11/12/2026
- `PartnerApplicationTest` (2 tests, 77 assertions) : consentement et mot de passe, normalisation, e-mail vérifié avant pièces, dossier incomplet refusé, conflit de version, dossier figé en examen, notification approbateurs, connexion → espace candidature sans accès D, compléments demandés puis resoumission, approbation → administrateur de l'espace, espace candidature fermé ; doublons e-mail/nom/RCCM, isolement entre demandeurs, pas de session plateforme, refus motivé.
- Régression trouvée et corrigée : session invalide juste après l'inscription (version de session non relue en base) ; le test échoue sans le correctif.
- Navigateur (Playwright, local) : 11 étapes de l'inscription à l'accès `/pro/vue-ensemble`, aucune erreur console.
- Suite complète : 52 tests.
- Production : `/pro/inscription`, `/pro/candidature`, `/pro/connexion` : 200 ; envoi vide → 8 erreurs de champ affichées, aucune donnée créée ; `/pro/candidature` sans session → `/pro/connexion` ; `/api/v1/partner-application` sans session : 401. Cache CDN purgé (redirection 301 périmée sur `/entreprise/`), puis 200.

## Place de marché, application Livreur, expéditeur particulier — 11/12/2026
- `MarketplaceTest` (3 tests) : négociation à la demande, attribution unique, suivi, règlement (commission 10 % : 2 000 / 200 / 1 800) ; contre-offre acceptée, relance après expiration, autorisation des salariés ; réservation et rappels. Ajouts : code de collecte à 6 chiffres absent de la réponse livreur, référence refusée comme code ; selfie exigé par le réseau.
- Suite complète : 55 tests, 1 770 assertions.
- Navigateur (Playwright, local, chaîne complète sur base neuve) :
  - `/admin/place-de-marche` : création du réseau, refus d'ouverture sans commission, ouverture à 10 %.
  - `/livreur` (l-reg, l-flow ; 15 étapes) : inscription (erreurs en français), code e-mail, véhicule et zone, 5 pièces, validation du dossier dans `/pro`, bascule « Autoriser les demandes ouvertes » active, passage en ligne avec GPS, offre reçue (1 350 F CFA net), contre-offre (prix inférieur refusé), acceptation par l'expéditeur, collecte (mauvais code refusé), livraison avec photo et confirmation des espèces, gains (1 800 F CFA), historique.
  - `/entreprise` (s-flow ; 6 étapes) : inscription particulier, espace personnel, formulaire (position GPS), contre-offre affichée et acceptée, livreur et code de collecte affichés, suivi jusqu'à « Livré », compte professionnel facultatif accessible.
  - Régression B (b-reg, b-app) : inscription professionnelle via l'espace personnel puis parcours commerçant complet, aucune erreur.
- Corrections trouvées par ces tests : messages de validation en anglais (traduction ajoutée), quotas anonymes partagés entre routes, polices de secours chargées depuis l'extérieur (bloquées par la CSP), photo `blob:` bloquée par la CSP de `/livreur`, code de collecte non lisible par lecteur d'écran.
