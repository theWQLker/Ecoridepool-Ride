# Fiche technique : les données de démonstration

45 comptes, 80 trajets, 50 avis. Tout est fictif.

## 1. Deux fichiers, deux usages

| Fichier | Contenu | Pourquoi |
|---|---|---|
| `database/seed.sql` | 16 comptes, 19 trajets, 8 avis | le minimum pour essayer chaque fonction |
| `database/seed-demo.sql` | 29 comptes, 61 trajets, 42 avis | montrer le site rempli, avec des cas prêts pour la démonstration |

Le second se charge après le premier et n'y change rien, sauf une date : l'équipe est
inscrite avant tout le monde. Docker charge les deux au premier démarrage. Les tests
PHPUnit n'utilisent aucun des deux.

Le jeu d'essai de la réservation est autre chose : des entrées, un résultat attendu et
un résultat obtenu ([model-layer.md](model-layer.md), section 4).

## 2. Deux couches

- **Chaque ligne montre une règle** : les comptes, les six Lyon – Paris, les cas
  limites, les litiges, les annulations. La raison est écrite à côté de la ligne.
- **Le volume rend les écrans lisibles** : les autres villes et l'historique. Une raison
  par petit groupe suffit.

Je n'ai pas mis 500 lignes au hasard : je ne pourrais pas dire à quoi elles servent, et
une erreur s'y cacherait.

## 3. Les comptes

Mot de passe : celui des passagers dans le [README](../../README.md). Les adresses
finissent par `@example.com`, un domaine réservé aux exemples.

| Compte | Ce qu'il montre |
|---|---|
| Camille Renaud, conductrice | chère, mais électrique et bien notée |
| Mehdi Cherif, conducteur | le moins cher, note moyenne ; un trajet en cours |
| Élodie Marchand, conductrice | la seule à passer les quatre filtres ensemble |
| Thomas Barbier, conducteur | rapide mais mal noté |
| Aïcha Diallo, conductrice | la meilleure note, plus de 20 crédits et plus de 5 h |
| Nicolas Perrin, conducteur | nouveau, pas encore noté ; il réserve aussi chez Camille |
| Julie Carpentier, conductrice | a annulé un trajet réservé ; un trajet en cours |
| Romain Gaudry, conducteur | un litige ouvert, à trancher |
| Samira Haddad, conductrice | deux voitures |
| Vincent Morel, conducteur | un trajet complet, un trajet à une place, un voyage comme passager |
| Manon Lefort | suspendue : connexion refusée |
| Adrien Colas | 0 crédit : réservation refusée |
| Pauline Renard | 23 crédits : refusée à 24, acceptée à 22 |
| Bilal Mansouri | 24 crédits : accepté à 24, finit à 0 |
| Clara Teissier | vient de s'inscrire : listes vides |
| Maxime Aubry | demande conducteur correcte, à accepter |
| Fatou Sagna | demande conducteur avec une année impossible, à refuser |
| Louis Chevrel | un trajet arrivé à valider |
| Amélie Prudhomme | a signalé un problème : le litige de Romain |
| Samuel Lacroix | litige passé, remboursé |
| Yasmine Boukhari | litige passé sur le même trajet, conducteur payé |
| Florian Guérin | remboursé après l'annulation de Julie |
| Margaux Vallet | a annulé elle-même sa réservation |
| Olivier Bertaud | passager régulier, historique rempli |
| Nour Hamidi | quatre bonus éco ; un avis à écrire |
| Baptiste Morin | réserve deux places à la fois |
| Lucie Fabre | a rechargé 10, 20 et 50 crédits |
| Gabriel Texier | a écrit une publicité à la place d'un avis : refusée |
| Hélène Masson, employée | suspendue ; son mot de passe n'est connu de personne |

## 4. La recherche Lyon – Paris

Six trajets le même jour, 45 jours après le chargement. Chaque filtre a un résultat
différent :

| Filtre | Trajets | Qui |
|---|---|---|
| aucun | 6 | tous |
| électrique ou hybride | 4 | Camille, Élodie, Aïcha, Nicolas |
| 20 crédits au plus | 4 | Mehdi, Élodie, Thomas, Nicolas |
| 5 h au plus | 3 | Élodie, Thomas, Nicolas |
| note de 4 au moins | 3 | Camille, Élodie, Aïcha |
| les quatre ensemble | 1 | Élodie |

La liste du site ne propose pas 5 h, seulement 4 h puis 6 h. Pour l'essayer, il faut
écrire `max_duration=5` dans l'adresse.

## 5. Les graphiques de l'admin

65 des 80 trajets sont publiés dans les 30 derniers jours, de 0 à 5 par jour. Des
commissions tombent 25 jours sur 30, dont 6 des 7 derniers.

Les données vieillissent. `database/decaler-dates.sql` avance toutes les dates du même
nombre de jours, pour que le dernier trajet publié tombe aujourd'hui. C'est un outil de
démonstration, à ne jamais lancer sur un vrai site : il réécrit l'historique.
Procédure : [deploiement.md](../deploiement.md), section 13.

## 6. Comment je sais que les données sont justes

Les soldes, les notes et les places sont écrits en clair, puis recalculés par
`database/checks.sql`. J'y ai ajouté cinq contrôles : montant des cadeaux et recharges,
bonus éco, conducteur passager de son propre trajet, avis sur une réservation non
terminée, dates dans le désordre.

| Essai, sur MySQL 8.0 et TiDB v8.5.3 | Attendu | Obtenu |
|---|---|---|
| `checks.sql`, avec `seed.sql` seul puis avec les deux fichiers | 0 partout | identique |
| Une erreur glissée exprès : solde, place, note, prix, bonus, recharge, avis, propre trajet | vue par `checks.sql` | identique |
| Chaque compte du tableau, dans un navigateur | sa raison est visible | identique |
| `checks.sql` après ces essais | 0 partout | identique |
| Dates avancées de 1, 10 et 45 jours, puis relancées le même jour | mêmes dates qu'un chargement neuf, puis rien | identique |

## 7. Limites

- La recherche Lyon – Paris marche 45 jours après le chargement, et la liste des trajets
  60 jours. Après, il faut avancer les dates.
- Un trajet « en cours » le reste jusqu'à ce que son conducteur clique sur l'arrivée.
- `checks.sql` ne voit pas deux trajets du même conducteur aux mêmes heures. Le site ne
  l'interdit pas non plus.
- Un essai change les données : une demande acceptée ne revient pas en attente.
