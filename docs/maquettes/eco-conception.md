# Besoins d'éco-conception

Une page plus légère consomme moins de données, s'affiche plus vite sur un téléphone en 4G faible et fait moins travailler le processeur. Pour EcoRide, c'est aussi une question de cohérence : un service qui promeut le covoiturage pour réduire les émissions ne doit pas servir des pages inutilement lourdes.

Ce document fixe les besoins, relève l'état actuel quand il est mesurable, et montre où chaque besoin se voit dans les maquettes. Leur mise en œuvre et leur mesure appartiennent à `feature/ui-refonte`.

## Objectifs chiffrés

| Indicateur | Objectif par page | État actuel mesuré le 22/12/2026 |
|---|---|---|
| Poids transféré, page de résultats ou de détail | moins de 150 Ko | plus de 400 Ko : le script Tailwind du CDN pèse à lui seul 407 279 octets |
| Requêtes HTTP | 10 au plus | à mesurer dans ui-refonte |
| Domaines tiers appelés | 0 hors page admin | 1 sur toutes les pages (`cdn.tailwindcss.com`), 2 sur la page admin (avec `cdn.jsdelivr.net` pour Chart.js) |
| Polices téléchargées | 0 | 0 effectif : Montserrat et Roboto sont nommées dans les templates mais jamais chargées |
| JavaScript exécuté au chargement | moins de 30 Ko, aucun pour construire la mise en page | Tailwind CDN compile les styles dans le navigateur à chaque affichage |

Repère : les sources HTML des maquettes pèsent entre 2,4 et 3,5 Ko compressées par page, et la feuille de style commune 5,3 Ko compressée. Une page complète avec HTML et CSS reste sous 10 Ko avant les données.

## Besoins et leur trace dans les maquettes

### 1. Une feuille de style compilée, pas un compilateur dans le navigateur

**Besoin** : remplacer `<script src="https://cdn.tailwindcss.com">` par une feuille CSS générée une fois, au moment du build, et servie depuis le domaine d'EcoRide.
**Pourquoi** : le script CDN télécharge 407 Ko de JavaScript sur chaque page puis génère le CSS sur le téléphone de l'utilisateur. Une feuille compilée ne contient que les classes utilisées.
**Dans les maquettes** : toutes les valeurs (couleurs, tailles, espacements) sont des variables dans un seul fichier, `source/css/maquettes.css`, de 22 Ko non compressé. C'est l'ordre de grandeur visé.

### 2. Aucune police téléchargée

**Besoin** : utiliser la police du système (`system-ui`, Segoe UI, San Francisco, Roboto selon l'appareil).
**Pourquoi** : une famille web en deux graisses pèse 40 à 100 Ko et peut retarder l'affichage du texte.
**Dans les maquettes** : toutes les maquettes et la charte sont composées en police système. La hiérarchie vient de la taille et de la graisse, pas d'une police de titre.

### 3. Des images seulement quand elles informent

**Besoin** : pas de photo décorative sur les écrans de travail. Sur l'accueil, l'image d'ambiance actuelle (`caecoride_img_0.webp`, 207 Ko) est servie avec ses dimensions, en `loading="lazy"` si elle est sous la ligne de flottaison, et en taille adaptée au mobile (`srcset`).
**Pourquoi** : l'image est souvent le premier poste de poids d'une page.
**Dans les maquettes** : les trois écrans n'ont aucune image matricielle. La photo du conducteur est une pastille d'initiale en CSS (déjà le cas depuis la tranche avatars). Les icônes sont des SVG en ligne, quelques centaines d'octets chacune, définies une fois par page et réutilisées.

### 4. Pas de bibliothèque pour ce que le navigateur sait faire

**Besoin** : la fenêtre de confirmation utilise l'élément `<dialog>` natif, le compteur de places un `<input type="number">`, la case « écologique » une vraie case à cocher.
**Pourquoi** : chaque bibliothèque d'interface ajoute du poids et des requêtes.
**Dans les maquettes** : la fenêtre, le compteur et les filtres sont dessinés comme des éléments natifs, stylés par la charte.

### 5. Une requête au lieu d'un rechargement complet

**Besoin** : la confirmation de réservation envoie un seul appel `fetch` et met à jour le bloc concerné et le solde.
**Pourquoi** : recharger la page renvoie l'en-tête, le CSS, le JavaScript et tout le détail du trajet pour changer trois nombres.
**Dans les maquettes** : l'état « Réservation confirmée » remplace le bloc de réservation sur place ; le reste de la page ne bouge pas.

### 6. Sobriété des animations

**Besoin** : aucune animation décorative. Les changements d'état sont instantanés, ou courts (moins de 200 ms) quand ils aident à comprendre. `prefers-reduced-motion` les coupe toutes, y compris le défilement doux des boutons de l'espace admin.
**Pourquoi** : une animation fait travailler le processeur, et le mouvement gêne certaines personnes (troubles vestibulaires).
**Dans les maquettes** : aucun effet n'est prévu. La feuille de style contient déjà la règle `prefers-reduced-motion: reduce`.

### 7. Des listes de taille raisonnable

**Besoin** : la page de résultats et l'historique affichent un nombre borné d'éléments (20 trajets, 10 derniers trajets passés), avec un lien vers la suite.
**Pourquoi** : la requête SQL, le HTML produit et le temps d'affichage restent constants quand la base grandit.
**Dans les maquettes** : l'historique de l'écran 3 montre « 4 derniers trajets » ; les résultats de l'écran 1 indiquent combien de trajets un filtre a masqués.

### 8. Graphiques admin seulement là où ils servent

**Besoin** : Chart.js n'est chargé que sur `/admin`, idéalement servi depuis le domaine d'EcoRide.
**Pourquoi** : c'est la seule page qui en a besoin.
**Dans les maquettes** : hors périmètre des trois écrans ; noté pour ui-refonte.

## Vérification prévue

ui-refonte mesure chaque page avec l'onglet Réseau du navigateur (poids transféré, nombre de requêtes, domaines) et consigne les résultats dans `docs/exigences.md`, ligne « Poids des pages, nombre de requêtes et images dimensionnées » de CP3.
