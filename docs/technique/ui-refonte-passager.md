# Fiche technique : refonte des pages publiques et passager

## 1. Le problème

- L'interface ne ressemblait pas aux maquettes, et mélangeait français et anglais.
- Chaque page chargeait Tailwind depuis un autre site : deux requêtes externes par page.
- Les messages passaient par des boîtes `alert()` et `confirm()` du navigateur.
- La recherche n'avait ni date, ni prix, ni durée, ni note. Une recherche vide ne proposait
  rien.
- Après une réservation, aucun écran ne la confirmait.

Cette partie couvre l'accueil, la connexion, l'inscription, la recherche, le détail, la
confirmation, « Mes trajets », les avis, le compte, les crédits, le contact, les mentions
légales et le plan du site. La suite : [conducteur, employé et administration](ui-refonte-interne.md).

## 2. Mes choix

**Une feuille de style écrite à la main.** `public/css/site.css` reprend les couleurs de la
charte en variables. Pas d'outil de construction, pas de dépendance, police du système. Les
pages internes ont suivi dans la deuxième partie.

**La recherche se fait sur le serveur.** Les critères sont dans l'adresse : on peut la
partager, revenir en arrière, et tout marche sans JavaScript. `CarpoolSearch` les contrôle.
Un critère illisible reçoit 400 et une phrase : l'ignorer ferait croire qu'il s'applique.
Les valeurs passent par des requêtes préparées. `%` et `_` sont protégés en plus par le code :
pour `LIKE`, ils veulent dire « n'importe quoi », même dans une valeur liée.
Une case « Écologique » remplace l'ancienne liste des énergies. Elle comprend l'hybride, et une
précision permet de l'écarter : voir [énergie et graphiques](energie-et-graphiques.md).

**La date la plus proche.** Sans trajet ce jour-là, le serveur cherche avant et après, avec
les mêmes filtres.

**Deux confirmations avant de payer.** Avec JavaScript, une fenêtre `<dialog>`. Sans lui, une
étape dans la page. Le serveur recalcule toujours le prix.

**Une confirmation relue en base.** Après la réservation, le serveur renvoie vers
`/rides/{id}/confirmation`. Recharger la page ne réserve pas deux fois. Le numéro d'un autre
passager répond 404, comme un numéro inconnu.

**Les messages sont dans la page.** Un refus est en rouge, avec une phrase et le focus
dessus. La saisie est gardée, jamais le mot de passe.

**Le retour après connexion.** L'adresse de retour doit être un chemin du site
(`ReturnPath`), sinon un lien piégé pourrait mener ailleurs.

**Une seule source pour les règles.** Le formulaire de véhicule lit les limites de
`VehicleService`.

## 3. Avant et après

| | Avant | Après |
|---|---|---|
| Poids de l'accueil | 348,4 Ko | 82,3 Ko |
| Poids de la liste | 145,8 Ko | 11,9 Ko |
| Requêtes vers un autre site | 2 par page | 0 |
| Boîtes `alert()` et `confirm()` sur ces pages | oui | aucune |
| Filtres | villes, places, énergie | villes, date, places, énergie, prix, durée, note |
| Tests automatiques | 56 | 92 |

Toutes les mesures : [éco-conception](../maquettes/eco-conception.md). Les contrôles au
clavier et avec axe : [accessibilité](../maquettes/accessibilite.md).

## 4. Jeu d'essai

Parcours complet dans Chrome : 46 étapes en 1440 px sur MySQL 8.0, les mêmes en 390 px sur
TiDB v8.5.3, en local.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Lyon → Paris, un jour sans trajet | date la plus proche proposée | identique | aucun |
| `max_price=abc`, 31 février, tableau | 400 et une phrase | identique | aucun |
| Solde insuffisant | pas de bouton pour payer, lien « Recharger » | identique | aucun |
| Plus de places que ce qui reste | refus expliqué | le nombre était réduit sans le dire | corrigé |
| Réserver, recharger la confirmation | un seul débit | identique | aucun |
| Confirmation d'un autre passager | 404 | identique | aucun |
| Tout le parcours sans JavaScript | réservation et annulation possibles | identique | aucun |
| Pages conducteur, employé, admin | elles marchent comme avant | identique | aucun |

`checks.sql` à 0 sur les deux bases, aucune erreur 500 à la fin. Une erreur 500 est apparue
pendant le travail, sur la date la plus proche : MySQL refusait le regroupement. La requête a
été réécrite, puis revérifiée sur les deux bases.

J'ai aussi cassé le code exprès, 7 fois : à chaque fois, au moins un test passe au rouge.
L'un d'eux ne voyait rien au départ, je l'ai renforcé.

## 5. Écarts voulus avec les maquettes

- **Trajets complets** : ils ne sont pas affichés, le sujet demande au moins une place.
- **Bonus éco** : la page dit la vraie règle, 1 crédit pour 20 payés, 2 au plus par place.
- **Commission et « Voyage écologique »** : ajoutés au détail, les maquettes les oubliaient.
- **« Mes trajets » et « Mes crédits »** : dessinés pour le téléphone seulement, je les ai
  adaptés au bureau.
- **Pause recharge et adresse précise du rendez-vous** : retirées, ces données n'existent
  pas.
- **Accueil** : la photo garde sa propre hauteur et les trois atouts restent en bas de la
  page. La maquette alignait la photo sur le formulaire.
- **Date** : le champ du navigateur, dont le format suit la langue du téléphone.

## 6. Ajout de couleur

**Le problème.** « Mes trajets » et « Mon compte » étaient trop blanches. Tous les trajets se
ressemblaient : il fallait tout lire pour trouver celui qui attend une réponse.

**Le choix.** Une couleur de plus dans la [charte](../maquettes/charte-graphique.pdf), le bleu
« Repère » `#1e4e79`. Il montre une information, jamais un bouton. Un vert plein garde son seul sens :
« tapez ici ». Depuis, un bord vert montre aussi l'[énergie](energie-et-graphiques.md) d'un trajet. L'attente et le refus gardent leurs couleurs, avec une teinte claire en fond.

| Texte | Fond | Contraste | Où |
|---|---|---|---|
| `#1e4e79` | `#e4edf5` | 7,32:1 | date à venir, réservation confirmée |
| `#8a3c06` | `#fdf0dd` | 6,85:1 | réponse attendue, problème signalé |
| `#b91c1c` | `#fdecec` | 5,66:1 | annulé |
| `#1f2937` | `#eceae7` | 12,23:1 | terminé, remboursé |
| `#ffffff` | `#1e4e79` | 8,67:1 | solde |
| `#dbe7f2` | `#1e4e79` | 6,91:1 | texte secondaire du bloc du solde |

- **La date et le statut** viennent d'une seule vue, `partials/trip-head.twig`, partagée avec le
  conducteur. Le statut est écrit en mots. Un lecteur d'écran lit la date entière, avec l'année.
- **L'année** s'affiche si elle n'est pas l'année en cours, et sur tous les trajets passés.
- **Les trajets passés** sont dans une seule carte, le plus récent en premier. Les avis, les
  signalements et les décisions y sont toujours.
- **Le solde** ressort dans « Mon compte », pour les comptes qui ont des crédits. Un employé ou un
  admin garde un bloc blanc, sans solde.

- **Sur téléphone**, les cartes sont plus basses : la date à gauche, le statut à gauche et le prix
  ou les places à droite, puis les boutons côte à côte, de 44 px de haut au minimum. Certains
  libellés sont raccourcis à l'écran (« Voir », « Annuler ») ; un lecteur d'écran lit le libellé
  entier. Les maquettes mobiles montraient les boutons l'un sous l'autre.

- **Départ et arrivée** : deux ronds reliés par un trait, comme sur un plan de métro. La flèche de
  texte était trop fine. Le même dessin, `partials/route.twig`, sert aux cartes, à la recherche et
  aux tableaux des employés. Il tient sur une ligne si les deux noms ont la place, sinon les villes
  se mettent l'une sous l'autre. Le CSS compare la longueur des noms à la largeur disponible
  (`@container`) : pas de JavaScript, donc rien ne bouge au chargement. Un navigateur trop ancien
  garde la version verticale. L'espace employé est toujours en vertical : dans un tableau, mélanger
  les deux sens se lisait mal. Dans une phrase, on écrit « Lyon – Paris ». Les maquettes montraient
  la flèche.
- **Réservation confirmée** : le titre est la confirmation, à côté de la coche. La date était plus
  grosse que lui dans la maquette. Sur téléphone, le bouton « Voir mes trajets » se voit maintenant
  sans faire défiler.

Si plusieurs trajets attendent une réponse, chacun garde son bouton vert : c'est la seule
exception à la règle d'un seul bouton vert par écran.

## 7. Limites

- Pas d'essai avec un lecteur d'écran, ni sur un vrai téléphone.
- La liste sans date s'arrête à 50 trajets. L'historique n'est pas découpé en pages.
- La page Contact donne l'adresse fictive du sujet : pas de formulaire, car aucun mail ne
  part vraiment en ligne.
- Le nom de l'éditeur manque dans les mentions légales.
