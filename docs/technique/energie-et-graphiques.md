# Fiche technique : énergie visible et graphiques

## 1. Le problème

- Dans la liste des trajets, il fallait lire chaque carte pour trouver une voiture électrique.
- Le filtre mélangeait électrique et hybride, sans moyen d'écarter les hybrides.
- Un trajet en hybride affichait « Voyage écologique : Non », alors que le filtre le gardait.
- Les graphiques de l'administration montraient 7 jours seulement.

## 2. Mes choix

**Une précision sous la case.** « Écologique, hybrides compris » garde l'électrique et l'hybride. Une
fois cochée, une ligne plus petite apparaît : « sans les hybrides ». Deux mots suffisent pour savoir
avant de cliquer que l'hybride est dedans. Ils disparaissent quand on écarte les hybrides, car ils
seraient faux. *Écarté* : trois cases, une par énergie. C'est plus long à lire, pour un choix rare.

**Le serveur décide.** `CarpoolSearch` lit `no_hybrid=1` seulement avec `eco=1`. Seul, il est ignoré.
Le compteur, « Effacer les filtres », la date la plus proche et « Retour aux résultats » suivent.
La ligne est montrée par le CSS, donc aussi sans JavaScript.

**Un bord coloré.** Vert `#15803d` pour l'électrique, jaune-vert `#65a30d` pour l'hybride, rien pour
l'essence et le diesel. L'énergie reste écrite en mots sur chaque carte. Une petite légende
explique les deux verts. La règle de la [charte](../maquettes/charte-graphique.pdf) devient : vert
plein = action à faire, bord vert = énergie de la voiture. *Écarté* : une étiquette verte, trop
proche d'un bouton.

**Seulement dans la liste.** Le bord sert à comparer des trajets. L'accueil n'en montre aucun. La page
d'un trajet n'a qu'une voiture, décrite en mots, à côté du bouton vert « Participer ».

**« En partie (hybride) ».** C'est la réponse de la page du trajet à « Voyage écologique ». La mention
dans la liste et le bonus restent réservés à l'électrique.

**7, 15 ou 30 jours.** De vrais liens, avec la plage dans l'adresse : `/admin?jours=15`. Sans choix, ou
avec une valeur inconnue, la page montre 30 jours. Un filtre de recherche inconnu est refusé, car il
fausserait les résultats ; ici, seul l'affichage change et la page dit sa plage.

**Des dates réelles.** Une barre par jour, jours vides compris. Sur 15 et 30 jours, une date sur sept
est écrite. *Écarté* : regrouper par semaine, car le sujet demande des chiffres par jour.

**Sur téléphone, plusieurs rangées.** 30 valeurs à trois chiffres ne tiennent pas sur une ligne de
390 px. Les jours passent sur deux rangées de 15, à la même échelle, ou trois rangées de 10 à 320 px.
*Écarté* : des chiffres tournés ou plus petits, et un défilement horizontal.

**5 h dans « Durée maximale ».** L'adresse l'acceptait déjà, mais la liste ne le proposait pas.

## 3. Jeu d'essai

Dans Chrome, en local, sur MySQL 8.0 et TiDB v8.5.3, le 28 décembre 2026.

| Entrée | Attendu | Obtenu |
|---|---|---|
| `eco=1` | électrique et hybride | identique |
| `eco=1&no_hybrid=1` | électrique seulement, 2 filtres comptés | identique |
| `no_hybrid=1` seul | tous les trajets | identique |
| `eco=1&no_hybrid=oui` | 400 et une phrase | identique |
| Filtre à la souris et au clavier, avec et sans JavaScript, sur les deux bases | même résultat | 198 contrôles, 0 défaut |
| `jours=7`, `15`, `30`, `8`, tableau | 7, 15, 30, 30, 30 barres | identique |
| Valeurs à trois chiffres, de 320 à 1440 px et zoom 200 % | aucune superposition, aucun défilement horizontal | identique |
| axe, 13 adresses, 5 formats, 2 bases | 0 défaut | 0 sur 130 analyses |
| Un passager, un conducteur ou un employé ouvre `/admin?jours=7` | 403 | identique |

139 tests PHPUnit passent. Sur l'ancien code, les tests des nouvelles règles échouent.

**Daltonisme**, simulé par Chrome : les deux bords deviennent un brun foncé et un ocre plus clair. On
les distingue côte à côte. Un bord seul ne suffit pas : c'est le mot sur la carte qui donne
l'information. En contraste forcé, les bords gardent leur couleur.

## 4. Limites

- `#65a30d` fait 3,09:1 sur la carte blanche, mais 2,81:1 sur le fond gris de la page.
- Une valeur à quatre chiffres pourrait toucher sa voisine sur téléphone.
- Pas d'essai avec un lecteur d'écran, ni sur un vrai téléphone.
