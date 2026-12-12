# Rapport — persistance des sessions Android (Expéditeur, Livreur, Entreprise)

Date : 12/12/2026. Version livrée : android-19 (versionCode 19, commit 3690c78). Backend déployé le même jour (migration 2026_12_22_000100).

## 1. Cause racine (prouvée)

Les 3 applications enregistraient `"$token|$expiration"`, alors que le jeton Sanctum est lui-même `ID|secret`.
Au démarrage à froid, `restore()` relisait avec `v.split('|')[0]` et n'envoyait que `ID`.
Le serveur répondait 401, et l'application effaçait la session.

- Déclencheur : tout nouveau processus (arrêt forcé, application fermée par Android après une longue période en arrière-plan, redémarrage du téléphone, mise à jour).
- Tant que le processus vivait, le jeton complet restait en mémoire : d'où les déconnexions « au bout d'un moment ».
- Le défaut existait depuis la création des applications (commit 3c1196b). Les corrections précédentes (365 jours, pas d'expiration, copie Vault) ne le touchaient pas.

Preuves :
1. Reproduction Dart : jeton relu `"42"`, jeton réel `"42|Xq9…"`.
2. Test serveur `tests/Feature/SessionRootCauseTest.php` : jeton complet → 200, ID seul → 401.
3. Émulateur Android 14, ancienne APK android-18 signée : connexion, arrêt forcé, relance → écran de connexion. Reproduit sur les 3 applications (ligne R0 ci-dessous).

## 2. Modifications

- `lib/core/session_store.dart` (3 apps) : stockage sécurisé Keystore avec `resetOnError: false`.
  - Enveloppe JSON v1 contenant le jeton complet.
  - Chaque écriture est relue et vérifiée.
  - Migration unique des anciennes clés (sécurisée et SharedPreferences), puis suppression des anciennes copies.
  - Une enveloppe illisible déclenche une erreur sans effacement.
  - Aucun jeton n'est conservé en SharedPreferences.
- `session.dart` : états restauration / connecté / session conservée avec nouvel essai (5 → 60 s) / déconnecté.
  - Seul un 401 avec code `unauthenticated`, `session_expired` ou `session_revoked` déconnecte.
  - Erreur réseau, 5xx, 429, 403 ou erreur de stockage conservent la session.
  - Les réponses tardives d'une session fermée sont ignorées (compteur de génération).
- `router.dart` : écran « Restauration de votre session… » ou « Votre session est conservée », avec un bouton Réessayer.
- AndroidManifest : `fullBackupContent` et `dataExtractionRules` excluent la sauvegarde cloud et le transfert d'appareil ; `allowBackup=false`.
- Serveur :
  - Jeton mobile opaque et révocable.
  - Fenêtre d'inactivité glissante de 90 jours (`MOBILE_SESSION_IDLE_DAYS`, minimum 7), prolongée à chaque requête (`MobileToken::slide`).
  - Aucune rotation côté mobile.
  - Les jetons web restent courts.
- Recette : `e2e/` (pilote adb/uiautomator, scénarios, comptes de test `php artisan e2e:accounts` refusés hors `APP_ENV=e2e`) et `.github/workflows/session-e2e.yml`.

## 3. Résultats réels

Environnement de recette :
- Émulateur Android 14 (API 34, google_apis x86_64, profil Pixel 6) sur GitHub Actions.
- APK release signés avec la clé de publication.
- Backend de recette SQLite isolé.
- Runs 48989845287 et 49002311954 ; preuves (captures, journaux) en pré-versions `recette-<run>-<app>`.

Aucun test n'a été fait sur téléphone physique : cette validation reste à faire.

Légende :
- E2E = mesuré sur émulateur.
- U = test unitaire Flutter (15 tests par app, `test/session_test.dart`).
- S = test serveur Laravel (`PersistentSessionTest`, `SessionRootCauseTest`, 76 tests verts).

| Test | Expéditeur | Livreur | Entreprise | Preuve / justification |
|---|---|---|---|---|
| R0 défaut ancienne version | REPRODUIT | REPRODUIT | REPRODUIT | E2E : android-18, arrêt forcé → connexion |
| T01 première connexion persistée | PASS (U) / E2E NON TESTÉ | PASS (U) / E2E NON TESTÉ | PASS (U) / E2E NON TESTÉ | U : écriture relue ; E2E : émulateur planté avant ce scénario |
| T02 accueil puis retour | PASS | PASS | PASS | E2E |
| T03 retrait des récents puis relance | PASS | PASS | PASS | E2E (le processus peut survivre à cause d'un service ; session intacte) |
| T04 arrêt forcé ×10 | PASS 10/10 | PASS 10/10 | PASS 10/10 | E2E |
| T05 redémarrage du téléphone | PASS | PASS | PASS | E2E run 48989845287 (`adb reboot`) |
| T06 mode avion au lancement | PASS | PASS | PASS | E2E (Entreprise : écran « session conservée ») |
| T07 réseau rétabli | PASS | PASS | PASS | E2E, sans saisie |
| T08 API arrêtée, 500, 429 | PASS | PASS | PASS | E2E + U |
| T09 expiration et renouvellement transparent | PASS (S) | PASS (S) | PASS (S) | Fenêtre glissante : usage tous les 60 jours pendant 2 ans = connecté |
| T10 refresh concurrents | NON APPLICABLE | NON APPLICABLE | NON APPLICABLE | Aucun refresh/rotation sur mobile (jeton opaque à fenêtre serveur) |
| T11 réponse de refresh perdue | NON APPLICABLE | NON APPLICABLE | NON APPLICABLE | Idem T10 |
| T12 android-18 connectée → `install -r` nouvelle | PASS | PASS | PASS | E2E run 49002311954 |
| T13 nouvelle → version suivante | PASS | PASS | PASS | E2E |
| T14 redémarrage du serveur | PASS | PASS | PASS | E2E + S (cache vidé) |
| T15 cache vidé | PASS | PASS | PASS | E2E |
| T16 déconnexion volontaire | FAIL automate / PASS (S, U) | PASS | NON CONCLUANT / PASS (S, U) | Expéditeur : bouton non trouvé par l'automate. Entreprise : jeton serveur supprimé (2→1) puis plantage de l'émulateur. S : jeton → 401 après déconnexion |
| T17 révocation / compte suspendu | PASS (S, U) / E2E NON TESTÉ | PASS (S, U) / E2E non concluant | PASS (S, U) / E2E NON TESTÉ | S : suspendu → 401 ; U : 401 session_revoked → connexion et effacement ; E2E : émulateur indisponible |
| T18 effacement des données | PASS (U) / E2E NON TESTÉ | PASS (U) / E2E NON TESTÉ | PASS (U) / E2E NON TESTÉ | U : aucune session → connexion |
| T19 compte A puis B, réponse A tardive | PASS (U) | PASS (U) | PASS (U) | Réponse tardive ignorée |
| T20 appel non autorisé | PASS (S) | PASS (S) | PASS (S) | Jeton livreur refusé sur les routes expéditeur (403) et entreprise (401), session légitime intacte |
| T21 token FCM modifié | PASS (S) | PASS (S) | PASS (S) | Session inchangée |
| T22 livreur hors ligne / en ligne / GPS | NON APPLICABLE | PASS (S) | NON APPLICABLE | Session inchangée |
| T23 migration du stockage | PASS (U) | PASS (U) | PASS (U) | Anciennes clés migrées ; enveloppe corrompue sans effacement |
| T24 rejeu d'un refresh | NON APPLICABLE | NON APPLICABLE | NON APPLICABLE | Pas de rotation |
| T25 refresh pendant une commande | NON APPLICABLE | NON APPLICABLE | NON APPLICABLE | Pas de refresh ; écritures déjà idempotentes (clé d'idempotence) |
| T26 vraie expiration | PASS (S, U) | PASS (S, U) | PASS (S, U) | Plus de 90 jours d'inactivité → 401 session_expired → connexion |
| T27 sauvegarde puis réinstallation | PASS (config) / E2E NON TESTÉ | idem | idem | `allowBackup=false` + règles d'exclusion ; E2E : émulateur indisponible |
| T28 même certificat, installation par-dessus | PASS | PASS | PASS | SHA-256 du certificat 4E:DB:8A:45:…:F9:18 |

Limite de la recette émulateur : l'émulateur logiciel du runner (2 cœurs, 8 Go) plante après environ 40 minutes (erreur graphique « ColorBuffer »). Les scénarios suivants sont donc marqués NON TESTÉ, et non PASS.

## 4. APK publiés (android-19)

| APK | SHA-256 |
|---|---|
| donigo-expediteur.apk | bd386ff972ded5dd0ffa9c85ca9b801e5be079c05eee308c8710f3b8de9a63ea |
| donigo-livreur.apk | f4b541c2c2bea60543a7bddb76faeb0503c0b58d7b2faad30752910be8b51e1e |
| donigo-entreprise.apk | 6e45cca00053b09cd2684c8e47042404a673c49995a53fe9eadba707a735280b |

Certificat SHA-256 : `4E:DB:8A:45:0B:64:B5:9E:5F:88:25:B0:DD:AE:58:B4:0F:01:D7:38:44:E4:EB:87:8F:5B:28:74:3E:D3:F9:18`.
Les fichiers servis sur donigo.prix2gros.fr/telechargement sont identiques (vérifié après purge CDN).

## 5. Restant

- Validation sur téléphone physique : arrêt forcé, redémarrage, mise à jour depuis android-18, déconnexion.
- T16, T17, T18, T01 et T27 sur émulateur, à rejouer en lot court (émulateur neuf).
- Politique d'inactivité de 90 jours à valider par la direction.
- Les utilisateurs déjà déconnectés par le défaut doivent se reconnecter une fois. Les sessions encore ouvertes sont migrées automatiquement.
