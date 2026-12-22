# Accessibilité dans les maquettes

Les maquettes sont dessinées pour respecter le niveau AA des WCAG 2.1, la référence du RGAA. Ce document liste chaque exigence, l'état actuel de l'application et ce que montrent les maquettes. L'implémentation et le contrôle appartiennent à `feature/ui-refonte`.

| Exigence | Aujourd'hui | Dans les maquettes |
|---|---|---|
| Langue de la page | `lang="en"`, textes mêlés d'anglais | `lang="fr"` sur chaque page, tous les textes en français |
| Étiquettes visibles sur tous les champs | 27 `<label>` dans les templates, souvent sans lien ; les champs de recherche n'ont qu'un placeholder | chaque champ a une étiquette visible au-dessus, reliée par `for` / `id` |
| Contrastes à 4,5:1 minimum | bouton blanc sur `#16A34A` à 3,30:1 | tous les textes entre 4,62:1 et 15,86:1, voir la charte |
| Focus visible au clavier | contour du navigateur supprimé (`focus:outline-none`) sur les champs de l'inscription, remplacé par un anneau Tailwind pâle | contour encre de 3 px décalé de 2 px sur tout élément actif |
| Messages sans `alert()` | 13 appels à `alert()` dans les templates et les scripts | zones de message dans la page (succès, erreur, information) |
| Cibles tactiles en mobile | liens de la barre basse sans taille minimale | 44 × 44 px minimum partout, barre basse de 64 px |
| Information portée par autre chose que la couleur | énergie écrite en vert | statuts : mot + pastille ; énergie : mot + icône, à l'encre |
| Espace sous la barre fixe | marge `mb-24` sur `main` ; aucun pied de page dans `layout.twig` (contact et mentions dans un panneau masqué) | marge basse égale à la hauteur de la barre |

## Détail par exigence

### Langue

Chaque page déclare `<html lang="fr">`. Un lecteur d'écran choisit alors la bonne voix et prononce « Électrique » correctement. Les maquettes n'ont aucun texte anglais visible.

### Étiquettes de champ

Un placeholder disparaît dès qu'on tape et son contraste est faible : il ne remplace pas une étiquette. Sur l'écran 1, « Ville de départ », « Ville d'arrivée », « Date », « Places », « Prix maximum par place », « Durée maximale » et « Note minimale du conducteur » sont écrits au-dessus de leur champ. Sur l'écran 2, « Nombre de places » est l'étiquette du compteur ; les boutons − et + portent un nom accessible (« Retirer une place », « Ajouter une place »).

Les erreurs s'écrivent en mots sous le champ, reliées par `aria-describedby`, avec `aria-invalid="true"` sur le champ. Exemple dans la charte : « 3 places au maximum sur ce trajet ».

### Boutons et liens explicites

Un lecteur d'écran peut lister tous les liens d'une page. Cinq liens « Voir le détail » identiques ne veulent rien dire hors contexte : chaque lien porte un complément masqué visuellement, par exemple « Voir le détail du trajet de 07:40 avec Sophie R. ». Même principe pour « Annuler » et « Détail » sur l'écran 3.

### Contrastes

Tous les couples texte / fond sont mesurés dans la charte, page 2, avec la formule WCAG. Le texte le plus clair autorisé est `#5E6A65` (5,64:1 sur blanc, 5,19:1 sur le fond de page). Les éléments graphiques utiles (bordure de champ, focus, logo) dépassent 3:1.

### Focus visible

Le contour de focus est un trait encre `#1C2421` de 3 px, décalé de 2 px. Le décalage le pose sur le fond de la page et non sur le bouton : il reste visible autour d'un bouton vert (3,16:1 contre le vert, 15,86:1 contre le blanc). Un lien d'évitement « Aller au contenu » apparaît au premier appui sur Tab.

### Zones de message à la place de `alert()`

`alert()` bloque toute la page, ne se met pas en forme et coupe la lecture d'écran en cours. Les maquettes prévoient trois zones :

- **Erreur** (solde insuffisant, trajet complet) : un conteneur `role="alert"` est déjà présent, vide, dans le bloc de réservation. Le texte qu'on y écrit est lu aussitôt.
- **Succès** (réservation confirmée) : le bloc est remplacé, et le focus est placé sur son titre « Réservation confirmée » (`tabindex="-1"`). La personne au clavier ou au lecteur d'écran se retrouve au bon endroit.
- **Information** : un texte simple dans la page.

La double confirmation est une fenêtre `role="dialog"` avec `aria-modal="true"`, titrée et décrite. À l'ouverture, le focus va sur son titre ; la touche Échap et « Revenir au trajet » la ferment et rendent le focus au bouton « Participer ».

### Cibles tactiles de 44 px

Boutons, champs, liens de navigation, cases à cocher et entrées de la barre mobile mesurent au moins 44 px de haut. La case à cocher fait 22 px mais toute sa ligne, étiquette comprise, est cliquable sur 44 px. Les champs gardent un texte de 16 px : en dessous, Safari sur iPhone zoome la page pendant la saisie.

### La couleur ne porte jamais seule le sens

Un statut s'écrit toujours en mots (« Annulé », « Arrivé, à valider ») ; la couleur et la pastille le doublent. Le type d'énergie s'écrit à l'encre avec une icône. Une personne qui ne distingue pas le rouge du vert lit la même information.

### Mouvement réduit

La feuille de style coupe animations, transitions et défilement doux quand le système demande `prefers-reduced-motion: reduce`.

### Structure

Chaque page a un seul `h1`, puis des `h2` par section (« À valider », « À venir », « Historique »). Les zones portent leur rôle : `header`, `nav` nommée « Navigation principale », `main`, `footer`, formulaire de recherche en `role="search"`. Les informations en paires (véhicule, récapitulatif de prix) sont des listes de définitions `dl`.

## Contrôle prévu dans ui-refonte

Un passage au clavier seul sur les trois écrans, un scan de contraste automatique (aucun échec attendu) et une lecture avec NVDA du parcours de réservation, consignés dans `docs/exigences.md`.
