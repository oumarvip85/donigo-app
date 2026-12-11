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
| D13 | Console entreprise séparée `/pro` (SPA Vue, même bundle partagé `admin/ui.js`) ; entreprise issue de la session (`tenant_id`), jamais d'un paramètre client ; toute ressource d'une autre entreprise → 404 | Isolation tenant. |
| D14 | Distance routière BLOQUÉE (fournisseur cartographique absent) : tarif = tarif fixe + suppléments poids/urgence ; simulation D12 avec distance saisie, signalée « ENTRÉE DE TEST » | Aucun tarif ni distance inventés. |
| D15 | Tarif choisi d'après la zone de collecte (commune d'origine), versionné, prix figé sur la mission | Traçabilité des prix. |
| D16 | Rémunération livreur configurable par l'entreprise (fixe ou pourcentage, D28) ; pas de valeur imposée | Aucune règle commerciale inventée. |
| D17 | Code de remise (OTP) généré et stocké haché ; envoi au destinataire par SMS BLOQUÉ | Pas de fournisseur SMS. |
| D18 | Attribution atomique (verrou ligne + version), 409 en cas de concurrence ; remboursements et reversements : préparateur ≠ validateur | Missions concurrentes, quatre yeux. |
| D19 | Graphiques SVG maison ; palette catégorielle #D10AA4, #B86E00, #2458A6 (+ « Autre » #8A8F9C) validée (bande de clarté, séparation daltonisme, contraste) ; tableau équivalent pour chaque graphique | Accessibilité. |
| D17 | Application commerçant en Flutter (apps/merchant), publiée en web sous `/entreprise` (route Laravel + `.htaccess` CSP `script-src 'self' 'wasm-unsafe-eval'`) ; ressources Flutter embarquées (`--no-web-resources-cdn`) | Un seul code pour web, Android, iOS ; aucune ressource tierce chargée. |
| D18 | Jeton porteur Sanctum par organisation (`merchant:<org>`, 12 h, rotation au rafraîchissement) ; sur le web le jeton reste en mémoire (rechargement de page = reconnexion) ; sur mobile, stockage sécurisé du système | Pas de jeton dans localStorage (XSS). |
| D19 | Relation commerçant ↔ transporteur demandée par le commerçant (B19), conditions fixées puis approuvées par le transporteur (D) ; facturation mensuelle par cron `merchants:invoice` (1er du mois 02:13) ; règlement enregistré par le transporteur avec preuve | Paiement en ligne BLOQUÉ. |
| D20 | Demande de reversement COD par le commerçant → lot préparé côté transporteur, validé par une autre personne (quatre yeux) ; changement de compte bénéficiaire par code e-mail + vérification transporteur | Sécurité des fonds. |
| D21 | Arbre d'accessibilité Flutter toujours actif sur le web ; chaque champ porte son libellé | Lecteurs d'écran, tests E2E. |
| D22 | Clés des services externes saisies uniquement dans `/admin/integrations` (chiffrées, masquées, mot de passe exigé, jamais journalisées) ; activation seulement après test réel ; fournisseur sans connecteur : « Configuré », fonction BLOQUÉE | Aucun secret dans le chat ni le dépôt. |
| D23 | Builds Android/iOS non produits ici : dl.google.com bloqué par le réseau de la session, iOS exige macOS + compte Apple. Procédure : `cd apps/merchant && flutter build apk --release --dart-define=API_BASE=https://donigo.prix2gros.fr` / `flutter build ipa` | Dépendances hors environnement. |
| D24 | Candidature en ligne des entreprises de livraison (W06/S26) : `/pro/inscription` crée compte + dossier brouillon (source « self ») ; e-mail vérifié par code avant dépôt des pièces dans l'espace privé `/pro/candidature` ; soumission → notification aux approbateurs ; décision par `/admin` (motif visible du demandeur, e-mail) ; approbation → le demandeur devient administrateur de l'espace, sans invitation ; aucun accès à la gestion avant approbation | Demande utilisateur 11/12/2026 ; pièces sensibles jamais via formulaire public ouvert. |
| D25 | Une seule application Expéditeur (B étendue) : inscription simple nom, prénom, téléphone, e-mail, mot de passe ; utilisable par tout particulier dès l'e-mail vérifié ; compte professionnel (lots, factures, COD) facultatif | Demande propriétaire 11/12/2026 ; remplace la séparation B/C du cahier des charges. |
| D26 | Demandes ouvertes (place de marché) : l'expéditeur propose son prix ; offres envoyées par vagues aux livreurs disponibles les plus proches du point de collecte (position GPS récente) ; le livreur accepte, refuse ou contre-propose un prix supérieur ; l'expéditeur accepte une contre-offre ; attribution atomique à un seul livreur ; adresse précise et contacts révélés après attribution | Demande propriétaire ; aucun tarif inventé par la plateforme. |
| D27 | Livreurs indépendants : rattachés au « réseau plateforme », entreprise opérée par la plateforme (créée explicitement depuis /admin), vérifiés par l'équipe plateforme ; livreurs salariés : reçoivent les demandes ouvertes seulement si leur entreprise les y autorise ; la course acceptée devient une mission de l'entreprise du livreur | Cahier des charges : « la plateforme peut exploiter son propre tenant » ; isolement des tenants conservé. |
| D28 | Paiement choisi par l'expéditeur : espèces au livreur à la collecte ou à la livraison, ou paiement avant expédition (BLOQUÉ tant que l'agrégateur n'est pas actif) ; commission plateforme en % paramétrée dans /admin, enregistrée comme dû du livreur quand il encaisse en espèces | Demande propriétaire. |
| D29 | Livraisons programmées : réservation par un livreur acceptant les réservations ; rappels in-app + e-mail avant l'heure ; notifications push BLOQUÉES (Firebase) | Push non configuré. |
| D30 | Navigation : ouverture de l'itinéraire dans l'application de cartes du téléphone (lien coordonnées, sans clé) ; carte intégrée et recherche d'adresse BLOQUÉES jusqu'aux clés cartes | Aucune clé fournie. |
| D31 | Code de collecte à 6 chiffres propre à chaque mission de place de marché, affiché à l'expéditeur seul (jamais au livreur) ; l'ancien contrôle par référence reste pour les missions B | Preuve de remise réelle au point de collecte. |
| D32 | Limiteurs de débit anonymes séparés par route (préfixe) | Une connexion ne consomme plus le quota d'inscription d'un autre utilisateur derrière la même IP (NAT opérateur). |
| D33 | Réseau plateforme : photo du visage exigée en plus des pièces du véhicule (modifiable dans ses paramètres) | Vérification d'identité des indépendants. |
| D34 | Langue de l'application forcée en français (messages de validation, authentification, réinitialisation traduits) | Aucun message anglais affiché. |
| D35 | Expéditeur : une seule app (`/entreprise`) ; inscription simple (prénom, nom, téléphone, e-mail, mot de passe) puis espace personnel d'envoi ; compte professionnel facultatif ; réseau plateforme exclu des transporteurs B2B | Demande propriétaire (« une seule app »). |
| D36 | Application Livreur distincte (`/livreur`, Flutter, Android/iOS prêts : permissions GPS et appareil photo) ; position envoyée toutes les 20 s en ligne ou en mission ; navigation par lien Google Maps (sans clé) | Demande propriétaire ; cartographie intégrée BLOQUÉ. |
| D37 | Trois espaces distincts, chacun avec sa propre inscription et connexion : entreprises de livraison (`/pro`), particuliers et petits commerçants (`/expediteur`, inscription simple sans organisation ni document), livreurs (`/livreur`). Page `/` = portail de choix ; `/entreprise/*` redirigé (301) vers `/expediteur/*` | Demande propriétaire (« distinguer 3 formulaires »). |
| D38 | Expéditeur : messagerie avec le livreur ouverte pendant la mission et 24 h après ; code de remise facultatif ; reçu PDF uniquement si paiement encaissé, sans mention fiscale | Pas de données fiscales configurées. |
| D39 | Trois applications mobiles Android/iOS distinctes : Particuliers et commerçants (`ci.donigo.expediteur`), Livreur (`ci.donigo.livreur`), Entreprise (`ci.donigo.entreprise`). Accès web réservé à la super administration (`/admin`) et aux entreprises (`/pro`) ; `/expediteur`, `/livreur`, `/entreprise` redirigés vers le téléchargement | Demande propriétaire (« uniquement les applications mobiles »). |
| D40 | App Entreprise « terrain » : tableau du jour, missions (attribution, annulation, incident), livreurs (suspension), réclamations, notifications ; réglages, tarifs, zones, équipe, facturation et vérification des pièces restent sur `/pro`. API `/api/v1/mobile/tenant` (mêmes routes et permissions que la console), jeton Sanctum `tenant:<id>` + `sv:<version>`, 72 h, rotation | Choix propriétaire « Terrain ». |
| D41 | App Particuliers et commerçants sans compte professionnel (lots, factures, contrats retirés de l'app ; données conservées) ; connexion `space=sender` : espace personnel même si le compte a une organisation | Choix propriétaire « Retirer ». |
| D42 | Builds par GitHub Actions (`mobile.yml`) : APK publiés en version GitHub `android-<n>` puis sur le site (`/telechargement`, SHA-256 affichés) ; AAB Google Play dès que la clé de publication est fournie en secrets ; iOS compilé sans signature, publication App Store BLOQUÉE (compte Apple absent) | Réseau de la session sans SDK Android ; aucune clé dans le dépôt. |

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
| Dépôt Git distant | CONFIGURÉ : github.com/oumtra47-ui/donigo (privé), branche main, push après chaque étape validée | Sauvegarde distante sans secrets (.env exclu). |
