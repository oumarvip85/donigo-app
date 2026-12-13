# DoniGo — Guide d'utilisation du logo

## 1. Le logo
- **L'idée :** un D replié comme le rabat d'un colis. On le confie, il est pris en main, il part. Le D du nom « DoniGo » porte le même pli.
- **L'écriture du nom :** toujours **DoniGo**, avec un D et un G majuscules. « Doni » veut dire la charge, « Go » le départ. Le carré sur le i rappelle le colis.
- **Les versions :**
  - **horizontale** (principale) : `donigo-horizontal-*`
  - **empilée** : `donigo-empile-*`
  - **symbole seul** : `donigo-symbole-*`
  - **nom seul** : `donigo-nom-*`
- **Les déclinaisons :**
  - `couleur` : sur fond clair
  - `inverse` : sur fond prune ou foncé
  - `noir`, `blanc`, `prune`, `magenta` : une seule couleur, pour un tampon, une broderie ou un autocollant
- **Les fichiers :**
  - `logo/svg/` : pour l'écran et l'impression (vectoriel, sans limite de taille)
  - `logo/png/` : pour les documents, en 3 tailles

## 2. Zone de protection
Laissez autour du logo un espace vide au moins égal à **la taille du pli** (le petit triangle, environ 40 % de la hauteur du symbole). Cet espace grandit et rétrécit avec le logo.

## 3. Taille minimale
| Version | Écran | Impression |
|---|---|---|
| Horizontale | 100 px de large | 25 mm de large |
| Empilée | 64 px de large | 15 mm de large |
| Symbole seul | 16 px (favicon) | 6 mm |

## 4. Couleurs
| Nom | HEX | RVB | CMJN (approx.) | Usage |
|---|---|---|---|---|
| Magenta DoniGo | `#D10AA4` | 209 10 164 | 10 95 0 0 | Couleur principale, symbole, application Expéditeur |
| Prune | `#4A1640` | 74 22 64 | 55 95 40 50 | Nom « DoniGo », textes, fonds foncés |
| Rose pâle | `#F9D5EF` | 249 213 239 | 0 20 0 0 | Fond de l'application Livreur, fonds doux |
| Nuit | `#1F1630` | 31 22 48 | 80 85 50 70 | Fond de l'application Entreprise |
| Lavande | `#6E5A7E` | 110 90 126 | 55 65 25 15 | Second plan de l'icône Entreprise uniquement |

Les valeurs CMJN sont indicatives : faites faire une épreuve à l'imprimeur avant un gros tirage.

**Associations logo / fond autorisées :**
- logo couleur sur blanc ou rose pâle
- logo `inverse` sur prune ou nuit
- symbole blanc avec pli prune sur magenta
- logo noir ou blanc d'une seule couleur

## 5. Les trois applications
| Application | Fond | Symbole | Le pli dit… |
|---|---|---|---|
| DoniGo Expéditeur | Magenta | D blanc, pli en haut (prune) | on ferme le colis |
| DoniGo Livreur | Rose pâle | D prune, pli en bas (magenta) | le colis est pris, il part |
| DoniGo Entreprise | Nuit | D blanc devant un second D (lavande) | on gère la flotte |

Fichiers par application, dans `apps/<application>/` :
- `*-icone-1024.png` : image de départ pour l'App Store et pour Flutter
- `*-play-store-512.png` : icône Google Play
- `android/mipmap-*/ic_launcher.png` : icônes Android classiques
- `*-adaptive-avant-plan-*.png` et `couleur-de-fond.txt` : icône adaptative Android
- `flutter_launcher_icons.yaml` : réglages prêts à l'emploi. Copiez les PNG dans `assets/icon/`, puis lancez `dart run flutter_launcher_icons`.

## 6. Site web
Le dossier `web/` contient `favicon.ico`, les favicons PNG, `apple-touch-icon.png`, les icônes 192 et 512, `site.webmanifest` et `head-snippet.html` (les lignes à coller dans le `<head>` du site).

## 7. À ne pas faire
- Étirer ou écraser le logo.
- Le recolorer en dehors de la palette.
- Le tourner, ou retourner le pli : sa position a un sens.
- Ajouter des ombres, des contours, des dégradés ou des effets.
- Changer la place ou la taille relative du symbole et du nom.
- Le poser sur une photo chargée sans fond uni derrière.
- Retaper « DoniGo » dans une police : utilisez toujours les fichiers fournis. Ne l'écrivez pas « Donigo » ni « DONIGO » dans le logo.

## 8. Police conseillée pour les textes
**Inter** (licence libre OFL), celle de votre site actuel. Utilisez Bold pour les titres, Regular et Medium pour le texte. Dans un texte courant, écrivez simplement « DoniGo ».

## 9. Avant d'utiliser le logo officiellement
Faites vérifier que le nom et le logo ne sont pas déjà déposés, par une recherche de marque à l'OAPI (Organisation africaine de la propriété intellectuelle, compétente pour la Côte d'Ivoire). Faites-le avant d'imprimer en grande quantité.
