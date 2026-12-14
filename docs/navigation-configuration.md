# DoniGo — configuration Google et Firebase pour la navigation intégrée

Aucune valeur secrète ne doit être collée dans le chat ni commitée. Les clés passent par les secrets GitHub ou la console d'administration DoniGo.

## 1. Google Cloud — clé Android (cartes + navigation)

Projet Google Cloud utilisé par DoniGo (le même que les itinéraires serveur).

1. APIs et services > Bibliothèque : activer **Navigation SDK** et **Maps SDK for Android**.
   Facturation active obligatoire. Créer une alerte budgétaire (Facturation > Budgets et alertes).
2. APIs et services > Identifiants > Créer une clé API, nommée « DoniGo Android cartes ».
3. Restrictions d'application : **Applications Android**. Ajouter deux lignes, même empreinte :
   - `ci.donigo.livreur` — SHA-1 `2C:F5:C3:65:97:B7:79:59:D8:87:9A:DD:96:96:A3:50:DF:90:03:CA`
   - `ci.donigo.expediteur` — SHA-1 `2C:F5:C3:65:97:B7:79:59:D8:87:9A:DD:96:96:A3:50:DF:90:03:CA`
4. Restrictions d'API : **Navigation SDK** et **Maps SDK for Android** uniquement.
5. GitHub, dépôt `oumarvip85/donigo-app` > Settings > Secrets and variables > Actions > New repository secret :
   nom `MAPS_ANDROID_KEY`, valeur = la clé. La CI l'injecte dans les APK ; elle n'apparaît ni dans Git ni dans les journaux.

Sans ce secret, les APK restent fonctionnels : la navigation retombe sur la carte DoniGo actuelle (aucun lien vers Google Maps).

## 2. Firebase — Realtime Database (suivi en direct)

Projet Firebase des notifications (déjà configuré dans DoniGo).

1. Console Firebase > Créer > Realtime Database > Créer une base de données.
   Emplacement : **Belgique (europe-west1)**. Démarrer en **mode verrouillé**.
2. Console Firebase > Authentication > **Commencer** (aucun fournisseur à activer : DoniGo utilise des jetons émis par son serveur).
3. Prévenir Claude : le serveur détecte l'adresse de la base, installe les règles de sécurité (lecture seulement par les personnes autorisées pour chaque mission, écriture serveur seule) et vérifie la connexion.

Sans base temps réel, le suivi fonctionne en interrogation du serveur toutes les 3 s.

## 3. Ce qui n'est pas activé

- Itinéraires serveur avec trafic (`TRAFFIC_AWARE`) : refusé (coût « Pro »). Le guidage livreur du SDK Navigation gère le trafic de son côté.
- Mode moto (`TWO_WHEELER`) : non couvert par Google en Côte d'Ivoire ; navigation en mode voiture (`DRIVE`).
