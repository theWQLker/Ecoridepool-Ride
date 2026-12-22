# Maquettes EcoRide

Ce dossier contient la conception de l'interface : les maquettes des trois écrans du parcours principal, en version bureau et mobile, le schéma d'enchaînement des écrans, la charte graphique et les besoins d'éco-conception et d'accessibilité. La refonte des templates Twig (`feature/ui-refonte`) part de ces fichiers.

## Contenu

| Fichier | Rôle |
|---|---|
| `wireframes/` | Structure des écrans, en gris : zones, hiérarchie, ordre de lecture |
| `mockups/` | Rendu final, avec la charte appliquée |
| `enchainement.md` et ses deux images | Quel écran mène à quel autre, selon le rôle |
| `charte-graphique.pdf` | Palette avec contrastes mesurés, typographie, règles d'usage des couleurs, composants |
| `eco-conception.md` | Besoins d'éco-conception et leur traduction dans les maquettes |
| `accessibilite.md` | Exigences d'accessibilité intégrées aux maquettes |
| `source/` | Pages HTML et CSS d'où sont tirées les images, plus les outils de capture |

## Les trois écrans

| N° | Écran | Route | Fonctionnalités du sujet couvertes |
|---|---|---|---|
| 1 | Covoiturages : recherche, filtres, résultats | `/carpools` | 3 (recherche, date la plus proche), 4 (filtres) |
| 2 | Détail d'un trajet, réservation et confirmation | `/carpools/{id}` | 5 (détail, avis, véhicule, préférences), 6 (participer avec double confirmation) |
| 3 | Mes trajets | `/rides` | 10 (historique, annulation), 11 (valider le trajet, noter, signaler) |

Ensemble, ces trois écrans portent le parcours qui justifie l'application : **chercher, réserver, suivre**. Un passager qui va de Lyon à Grenoble les traverse dans cet ordre, sans autre écran entre eux.

L'accueil n'est pas maquetté à part : son seul élément fonctionnel est le formulaire de recherche, qui se retrouve en tête de l'écran 1 avec les mêmes champs. Les espaces conducteur, employé et administrateur sont des tableaux de gestion : ils reprennent les composants de la charte (cartes, statuts, boutons), et leur place dans la navigation est donnée par le schéma d'enchaînement.

## Images livrées

Chaque image existe en wireframe et en mockup, en bureau (1440 px de large) et en mobile (390 px).

| Écran | État | Fichier |
|---|---|---|
| 1 | Résultats d'une recherche | `01-recherche_resultats_{bureau,mobile}.png` |
| 1 | Aucun résultat, date la plus proche proposée | `01-recherche_aucun-resultat_{bureau,mobile}.png` |
| 2 | Détail du trajet | `02-trajet_detail_{bureau,mobile}.png` |
| 2 | Fenêtre de confirmation (remplace `confirm()`) | `02-trajet_confirmation_{bureau,mobile}.png` |
| 2 | Réservation confirmée (remplace le rechargement de page) | `02-trajet_confirmee_{bureau,mobile}.png` |
| 3 | Mes trajets : à valider, à venir, historique | `03-mes-trajets_liste_{bureau,mobile}.png` |

Soit 6 maquettes de base (3 écrans × 2 formats), chacune en wireframe et en mockup, plus les états qui comptent pour le parcours.

### La confirmation de réservation

Aujourd'hui, « Participer » ouvre la boîte `confirm()` du navigateur, puis la page se recharge. Les maquettes remplacent ces deux étapes :

1. **Fenêtre de confirmation** : elle reprend le trajet, le nombre de places, les crédits débités et le solde restant. C'est la double confirmation demandée par le sujet. Sur mobile, elle s'ouvre en bas de l'écran, à portée du pouce.
2. **Réservation confirmée** : le bloc de réservation est remplacé sur place par le récapitulatif. Le solde de l'en-tête passe de 18 à 13 crédits sans rechargement. Le bouton « Voir mes trajets » mène à l'écran 3, où la réservation apparaît marquée « Réservé à l'instant ».

## Mise en page mobile

Une seule colonne. La navigation principale passe dans une barre fixe en bas de l'écran, à quatre entrées (Accueil, Covoiturages, Mes trajets ou Contact, Compte ou Connexion), de 64 px de haut. Le contenu réserve cette hauteur en marge basse, pour que rien ne passe sous la barre. Sur l'écran 1, les filtres se replient derrière un bouton qui indique le nombre de filtres actifs. Sur l'écran 2, le bloc de réservation passe au-dessus des informations du trajet.

## Régénérer les images

Depuis la racine du dépôt, avec `playwright-core` et un Chromium installés :

```bash
NODE_PATH=<dossier contenant playwright-core>/node_modules node docs/maquettes/source/outils/capture.cjs
python docs/maquettes/source/outils/optimiser.py
node docs/maquettes/source/outils/contrastes.cjs
```

Les pages de `source/` s'ouvrent aussi directement dans un navigateur. Ajouter `?wf` à l'adresse affiche le wireframe, et `#confirmation`, `#confirmee` ou `#aucun-resultat` affiche l'état correspondant.

## Données

Toutes les personnes, trajets et avis des maquettes sont fictifs. Le prix suit la règle actuelle de l'application : 5 crédits par place.
