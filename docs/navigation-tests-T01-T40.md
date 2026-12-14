# Navigation et suivi en direct : protocole et rapport T01–T40

Branche `feat/navigation`. Rapport rédigé le 14/12/2026.

## Statuts utilisés

- PASS : validé sur appareil physique avec un déplacement réel.
- AUTO : logique validée par un test automatisé (serveur PHPUnit ou Flutter). Ce n'est **pas** une validation terrain.
- NOT RUN : pas encore exécuté sur appareil.
- FAIL : échec constaté.

**Aucun test sur appareil physique n'a encore été exécuté.** L'environnement de développement n'a ni téléphone ni GPS réel. Toutes les lignes sont donc NOT RUN côté terrain. La colonne « Couverture automatisée » indique ce qui est déjà prouvé par le code.

## Prérequis avant les essais terrain

1. Clé Google restreinte et secret GitHub `MAPS_ANDROID_KEY` : voir `docs/navigation-configuration.md`.
   - Sans cette clé, l'APK livreur affiche la carte DoniGo (tracé serveur), sans guidage vocal Google.
2. Base Firebase Realtime Database (europe-west1, mode verrouillé) et Authentication activée (« Commencer »).
   - Ensuite, côté serveur : `tracking:rtdb-setup` (commande d'installation `cmd=rtdb`).
   - Sans cette base, le client reçoit un instantané toutes les 3 s.
3. Deux téléphones Android :
   - livreur : APK `donigo-livreur` ;
   - client : APK `donigo-expediteur`.
   - Noter le modèle, la version Android et la version de l'APK.
4. Un compte livreur indépendant approuvé et un compte expéditeur.
5. Trajet réel à moto, de 2 à 5 km, en Côte d'Ivoire (Cocody, Abobo, Yopougon).

À noter pour chaque essai :
- date et heure ;
- réseau (4G / Wi-Fi) ;
- âge maximal de la position affichée côté client ;
- écart entre l'ETA affichée et l'arrivée réelle ;
- captures d'écran sans numéros de téléphone ni codes.

## Couverture cartographique en Côte d'Ivoire

- Routes API (`computeRoutes`) en mode `DRIVE` : couverte.
- `TWO_WHEELER` (moto) : **non couvert** en Côte d'Ivoire. Le guidage utilise donc l'itinéraire voiture.
  - Conséquence : aucune restriction propre aux motos n'est connue de Google (voies interdites aux deux-roues, ponts, autoroutes).
  - Le livreur doit respecter la signalisation.
  - T37 doit vérifier ces zones sur le terrain.
- Trafic (`TRAFFIC_AWARE`) : désactivé, par décision de la direction. L'ETA est affichée comme « estimation (sans trafic) ».
- Navigation SDK (guidage vocal, recalcul) : disponible en mode voiture.

## Résultats

| N° | Scénario | Résultat attendu | Couverture automatisée | Terrain |
|---|---|---|---|---|
| T01 | Acceptation normale | Une attribution ; ouverture de la carte livreur et client | AUTO : serveur (accept → suivi ouvert) ; client (ouverture automatique) ; livreur (ouverture du guidage) | NOT RUN |
| T02 | Deux acceptations simultanées | Un gagnant, aucun suivi pour le perdant | AUTO : verrou d'acceptation atomique existant (tests place de marché) | NOT RUN |
| T03 | Client sur un autre écran | Bandeau, ouverture interne | Partiel : ouverture automatique depuis la fiche de la demande ; ailleurs, notification push d'attribution existante | NOT RUN |
| T04 | Client en arrière-plan | Notification / lien, sans ouverture forcée | Non : push existant, ouverture du suivi au retour sur la demande | NOT RUN |
| T05 | Premier fix indisponible | Attente, aucun marqueur fictif | AUTO : serveur (`driver_position` null, ETA null) ; client (« Position du livreur en attente… ») | NOT RUN |
| T06 | Permission GPS refusée | État explicite | Code : message livreur « Autorisez la position précise… » ; pas de test terrain | NOT RUN |
| T07 | Permission approximative | Qualité signalée | AUTO : serveur (qualité `approximate`, exclue de la progression) ; client (« Position approximative ») | NOT RUN |
| T08 | GPS désactivé | Alerte, reprise après activation | Non testé | NOT RUN |
| T09 | Déplacement réel | Moto, distance et ETA actualisées | AUTO : progression le long du tracé ; interpolation 0,7–2 s | NOT RUN |
| T10 | Cap 359° → 1° | Rotation courte | AUTO : `shortestTurn` | NOT RUN |
| T11 | Arrêt au feu | Moto immobile ; ETA non décroissante artificiellement | Code : ETA proportionnelle à la distance restante mesurée, sans animation inventée | NOT RUN |
| T12 | Mauvaise direction | Recalcul, nouvelle ETA | Code : SDK Google (recalcul) ; serveur (recalcul si hors tracé ≥ 2 fois, ≥ 20 s) | NOT RUN |
| T13 | Route parallèle / échangeur | Pas de saut au segment voisin | Code : projection dans une fenêtre [i−3, i+80] | NOT RUN |
| T14 | Perte réseau livreur 30 s | Âge signalé, moto figée | AUTO : client (seuils 15 / 30 / 60 s, moto estompée, ETA suspendue) | NOT RUN |
| T15 | Retour réseau | Dernier fix frais, pas de rejeu | AUTO : point plus ancien ignoré ; service natif envoyant le dernier point en attente | NOT RUN |
| T16 | Perte réseau client | Instantané à la reconnexion | Code : rechargement à la reprise ; nouvel essai toutes les 3 s | NOT RUN |
| T17 | Écran livreur verrouillé 30 min | Suivi actif | Code : service de premier plan `location` (canal `delivery_tracking`) | NOT RUN |
| T18 | Livreur dans une autre app | Service actif, guidage restauré | Code : service natif indépendant de l'interface | NOT RUN |
| T19 | Tâche retirée des récentes | Comportement selon le fabricant | Code : `stopWithTask=false` et SDK `continueService` | NOT RUN |
| T20 | Android tue le processus | Reprise ou position ancienne | Code : `START_REDELIVER_INTENT` | NOT RUN |
| T21 | Arrêt forcé | Pas de promesse ; reprise à l'ouverture | Code : reprise par la session (mission active) | NOT RUN |
| T22 | Redémarrage du téléphone | Mission restaurée | Code : session persistante et mission active rechargée | NOT RUN |
| T23 | Économie d'énergie | Retard mesuré | À mesurer | NOT RUN |
| T24 | Arrivée à la collecte | État synchronisé, pas de collecte automatique | AUTO : livreur (bouton d'arrivée → `arrive_pickup`) ; la collecte exige code et photo | NOT RUN |
| T25 | Récupération confirmée | Nouvelle étape, route et ETA sur les deux appareils | AUTO : serveur (étape et version) ; livreur (bascule vers la remise) ; client (bascule vers la livraison) | NOT RUN |
| T26 | Réponse tardive de la route de collecte | Ignorée | Code : réponse rejetée si l'étape a changé ; pas de test dédié | NOT RUN |
| T27 | Arrivée à destination | Attente de remise, preuve requise | AUTO : `stepFor(ARRIVED_DROPOFF)` exige une preuve | NOT RUN |
| T28 | Livraison confirmée | Arrêt du service, accès révoqué | AUTO : serveur (flux fermé, ACL supprimée) ; client (« Suivi terminé », plus d'interrogation) | NOT RUN |
| T29 | Annulation | Arrêt de la navigation et du partage | AUTO : livreur (écran fermé) ; serveur (fermeture sur état terminal) | NOT RUN |
| T30 | Réattribution | Ancien flux supprimé | AUTO : serveur (nouvelle clé, epoch+1, ancienne position effacée) ; client (epoch ancienne ignorée) | NOT RUN |
| T31 | Expiration du jeton | Rafraîchissement, mission conservée | Code : service relancé si le jeton change | NOT RUN |
| T32 | Mise à jour de l'APK | Session et mission conservées | Correctif de session persistante existant | NOT RUN |
| T33 | Clé Google invalide / quota | Erreur explicite, pas de route inventée | AUTO : serveur (route indisponible sans tracé inventé) ; livreur (libellés de statut du SDK) | NOT RUN |
| T34 | Délai dépassé / aucune route | Repli, nouvel essai borné | AUTO : serveur (pause de 30 s après échec) | NOT RUN |
| T35 | Client ou partenaire tiers | 403 / flux refusé | AUTO : serveur (403 `not_assigned`, ACL par mission) | NOT RUN |
| T36 | Point dupliqué, ancien ou futur | Pas d'écrasement | AUTO : serveur (`old_or_duplicate`, `clock_ahead`, `stale`) | NOT RUN |
| T37 | Abobo / Cocody, zones à restrictions | Vérification terrain | Impossible hors terrain (DRIVE seulement) | NOT RUN |
| T38 | Yopougon, voies non nommées | Repère et accès corrects | Impossible hors terrain | NOT RUN |
| T39 | Charge et consommation sur 1 h | Mesures p50 / p95 | À mesurer | NOT RUN |
| T40 | Régression notifications, paiement, preuves | Existant préservé, aucune redirection vers Maps | AUTO : 98 tests serveur, 41 livreur, 45 expéditeur ; aucun lien `google.navigation:` ni `maps.google` dans le code des apps | NOT RUN |

## Procédure terrain (résumé)

1. Le client crée une demande ; le livreur accepte.
   - Les deux cartes doivent s'ouvrir seules (T01).
   - Chronométrer le délai.
2. Le livreur roule vers la collecte, guidage vocal actif.
   - Le client observe la moto, l'ETA et l'âge de la position (T09).
   - Le livreur prend une mauvaise direction volontairement (T12).
3. Mode avion sur le téléphone livreur pendant 30 s, puis retour du réseau (T14, T15).
4. Verrouiller l'écran 10 min en roulant (T17). Passer dans une autre application (T18).
5. Arrivée, collecte avec code et photo.
   - Les deux apps basculent sur la remise (T24, T25).
6. Arrivée à destination, remise avec preuve.
   - Le suivi s'arrête des deux côtés (T27, T28).
7. Recommencer avec une annulation (T29) et une réattribution depuis la console (T30).

Remplir le tableau ci-dessus (PASS ou FAIL, plus observations) après chaque essai.
