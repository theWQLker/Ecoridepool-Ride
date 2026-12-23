# Maquettes EcoRide

Ces maquettes précèdent la refonte de l'interface. Les pages publiques et passager les suivent maintenant ([fiche technique](../technique/ui-refonte-passager.md), avec les écarts voulus). Les pages conducteur, employé et admin restent à refaire.

## Trois écrans en wireframe et en maquette

Recherche, détail avec réservation et confirmation forment le parcours principal : chercher, choisir, payer. C'est là que se jouent les décisions de structure (ordre des informations, place du bouton, adaptation au téléphone). Ces trois écrans ont donc deux vues, en 1440 px et en 390 px :

- le wireframe montre la structure, en noir, blanc et gris : le texte utile reste lisible, le texte secondaire est remplacé par des barres, le logo et les avatars par des cases barrées ;
- la maquette y ajoute la charte.

Les autres écrans réutilisent les mêmes composants. La charte suffit à les dessiner : ils existent en maquette seulement, dans leur format principal.

| Écran | Wireframe | Maquette | Fonctions du sujet |
|---|---|---|---|
| Liste des trajets | [bureau](wireframes/01-liste_resultats_bureau.png), [mobile](wireframes/01-liste_resultats_mobile.png) | [bureau](mockups/01-liste_resultats_bureau.png), [mobile](mockups/01-liste_resultats_mobile.png) | 3, 4 |
| Détail et réservation | [bureau](wireframes/02-trajet_detail_bureau.png), [mobile](wireframes/02-trajet_detail_mobile.png) | [bureau](mockups/02-trajet_detail_bureau.png), [mobile](mockups/02-trajet_detail_mobile.png) | 5, 6 |
| Réservation confirmée | [bureau](wireframes/03-reservation_confirmee_bureau.png), [mobile](wireframes/03-reservation_confirmee_mobile.png) | [bureau](mockups/03-reservation_confirmee_bureau.png), [mobile](mockups/03-reservation_confirmee_mobile.png) | 6 |

### États

| État | Images |
|---|---|
| Filtres ouverts sur téléphone (repliés par défaut) | [mobile](mockups/01-liste_filtres-ouverts_mobile.png) |
| Aucun résultat, date la plus proche proposée | [bureau](mockups/01-liste_aucun-resultat_bureau.png), [mobile](mockups/01-liste_aucun-resultat_mobile.png) |
| Double confirmation avant le débit | [bureau](mockups/02-trajet_double-confirmation_bureau.png), [mobile](mockups/02-trajet_double-confirmation_mobile.png) |
| Solde insuffisant, qui mène à « Recharger » | [bureau](mockups/02-trajet_solde-insuffisant_bureau.png), [mobile](mockups/02-trajet_solde-insuffisant_mobile.png) |

### Autres écrans

| Écran | Image | Fonctions du sujet |
|---|---|---|
| Accueil | [bureau](ecrans/accueil_bureau.png) | 1, 2 |
| Mes trajets | [mobile](ecrans/mes-trajets_mobile.png) | 10, 11 |
| Mes trajets d'un conducteur, côté passager | [mobile](ecrans/mes-trajets-conducteur_mobile.png) | 8, 10 |
| Mes crédits | [mobile](ecrans/mes-credits_mobile.png) | 7 |
| Publier un trajet | [bureau](ecrans/publier-un-trajet_bureau.png) | 9 |
| Conducteurs à valider | [bureau](ecrans/conducteurs-a-valider_bureau.png) | 8, 12 |
| Litiges ouverts | [bureau](ecrans/litiges_bureau.png) | 12 |
| Avis à relire | [mobile](ecrans/avis-a-relire_mobile.png) | 12 |
| Utilisateurs | [bureau](ecrans/utilisateurs_bureau.png) | 13 |
| Statistiques | [bureau](ecrans/statistiques_bureau.png) | 13 |

## Planches

| Planche | Contenu |
|---|---|
| [Liste des trajets](planches/01-liste_planche.png) | wireframe et maquette côte à côte, bureau et mobile |
| [Détail et réservation](planches/02-trajet_planche.png) | idem |
| [Réservation confirmée](planches/03-reservation_planche.png) | idem |
| [Tous les écrans](planches/ensemble.png) | passager, conducteur, espaces internes, charte et enchaînement |

## Documents

- [Charte graphique](charte-graphique.pdf)
- [Enchaînement des écrans](enchainement.png)
- [Cas d'utilisation et séquences](../conception/README.md)
- [Accessibilité](accessibilite.md)
- [Éco-conception](eco-conception.md)

## Les données des écrans

Elles sont fictives et racontent une seule histoire. Nous sommes le dimanche 10 janvier 2027. Léa a 18 crédits : ses 20 crédits d'inscription, deux réservations Lyon–Grenoble à 6 et une recharge de 10. Le trajet Lyon–Paris du mardi 12 coûte 24 crédits, il lui en manque 6. Elle active ses 1 600 km offerts (98 crédits), réserve, et il lui reste 74.

L'écran « Mes crédits » montre le moment avant l'activation, « Mes trajets » le moment après la réservation. Le trajet Grenoble–Lyon attend encore la réponse de Léa : le conducteur n'est pas payé tant qu'elle n'a pas répondu ou qu'un employé n'a pas décidé.

Karim conduit Léa à Paris le mardi 12, puis rentre à Lyon le jeudi 14 comme passager de Sofia. C'est le même compte : deux onglets séparent ce qu'il conduit et ce qu'il réserve.

Le prix conseillé vaut la distance divisée par 20, arrondie au-dessus, avec un minimum de 5. Lyon–Paris : 465 km, donc 24.

## Fonctions prévues, pas encore codées

| Écran | Prévu |
|---|---|
| Litiges, conducteurs à valider | liste et dossier côte à côte |
| Utilisateurs | filtres par rôle et par compte suspendu |

Les maquettes de la liste montrent un trajet complet. L'application ne l'affiche pas : le sujet demande seulement les trajets avec au moins une place.

La suspension ne retire pas les trajets déjà publiés par le compte : l'écran « Utilisateurs » le dit tel quel.

## Régénérer

Les pages sont dans `source/`, les valeurs de la charte en variables dans `source/css/maquettes.css`. Les HTML sont écrits par `generer.py`, qui contient une seule fois le menu et le pied de page : modifier le script, pas les HTML.

Depuis la racine du dépôt, avec `playwright-core`, son Chromium et Pillow :

```bash
python docs/maquettes/source/outils/generer.py
node docs/maquettes/source/outils/verifier.cjs     # contrastes, cibles, étiquettes, débordements
node docs/maquettes/source/outils/contrastes.cjs   # couples de la charte
node docs/maquettes/source/outils/capture.cjs      # PNG et PDF
node docs/maquettes/source/outils/planches.cjs     # planches, à partir des PNG
python docs/maquettes/source/outils/optimiser.py
```

`NODE_PATH` doit désigner le dossier `node_modules` qui contient `playwright-core`. La police Inter des maquettes est chargée depuis Google Fonts : il faut une connexion pour obtenir le même rendu.
