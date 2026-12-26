# Fiche technique : retirer ce qui ne sert plus

## 1. Le problème

Le projet a commencé en 2025, puis je l'ai repris partie par partie. Chaque reprise a
laissé des restes : des méthodes sans route, des vues jamais affichées, des captures de
l'ancienne interface, une bibliothèque installée pour rien. Quelqu'un qui ouvre le dépôt
perd du temps à les lire, et peut croire que le site marche encore comme ça.

J'ai aussi gardé une donnée personnelle dont l'application n'a plus besoin : le numéro
de permis des premiers conducteurs.

## 2. Ce que j'ai retiré

| Quoi | Exemples |
|---|---|
| L'ancien modèle « demande, puis acceptation par le conducteur » | `Ride.php`, `acceptRide`, `completeRide`, la partie de `Carpool` qui lisait la table `rides` |
| Une route qui doublait `/register` | `POST /register-driver` et `DriverController` |
| Des méthodes et des imports jamais utilisés | `updateProfile`, `ReviewController::moderate` |
| Quatre vues et leur script | `carpool.twig`, `driver-carpools.twig`, `driver-requests.twig`, `ride-history.twig` |
| Un script et une feuille de style jamais chargés | `register copy.js`, `style.css` |
| Des fichiers de travail | listes de fichiers, script de 2025, `data/`, essai de connexion MongoDB |
| Des images jamais affichées | 19 captures de l'ancienne interface, deux logos |
| Une bibliothèque | `firebase/php-jwt` : le site utilise une session |
| Une colonne | `users.license_number` |

Environ 3 900 lignes en moins, dont un peu plus de la moitié dans les fichiers de travail.
Chaque groupe a son commit : je peux en annuler un sans toucher aux autres.

En vérifiant, j'ai aussi corrigé :

- l'adresse du site dans `robots.txt` et `sitemap.xml`, qui n'était pas la bonne ;
- le gain affiché quand on modifie un trajet : Twig collait le texte avant de faire la
  soustraction, et PHP écrivait un avertissement ;
- la page des mentions légales, qui ne parlait ni de la demande pour conduire, ni de ce
  que voit l'administration.

## 3. Comment j'ai prouvé que c'était inutilisé

Une recherche du nom ne suffit pas : une route ou une vue est appelée par un texte. J'ai
donc croisé plusieurs preuves.

1. **Les routes.** J'ai comparé toutes les routes avec toutes les méthodes publiques des
   contrôleurs. Huit méthodes n'avaient pas de route. Il n'en reste aucune.
2. **Les vues, les scripts et les images.** J'ai cherché chaque nom dans les `render(`,
   les `include` et les `extends`, le HTML, le CSS et le JavaScript.
3. **La base.** Plusieurs méthodes lisaient `rides`, une table qui n'existe pas dans
   `schema.sql`. Elles ne pouvaient pas marcher.
4. **Un outil d'analyse** (PHPStan avec un détecteur de code mort), lancé hors du dépôt.
   Il a confirmé ma liste.
5. **Le site.** Les tests, puis tous les parcours dans un navigateur, avant et après.

`User::deleteUser` semblait inutile. Elle sert à la suppression d'un compte par l'admin,
donc je l'ai gardée.

## 4. La colonne du numéro de permis

L'application ne la lit plus et ne l'écrit plus depuis
[la validation des conducteurs](validation-conducteur.md). Je l'avais gardée pour pouvoir
revenir à l'ancien code. Maintenant, garder ces numéros n'a plus de raison.

- `database/migration-nettoyage.sql` regarde d'abord si la colonne existe. On peut donc le
  lancer deux fois.
- Le code passe en ligne **avant** la base. Les deux ordres marchent, mais supprimer ne
  s'annule pas : je le fais en dernier, quand le nouveau code est vérifié.
- Les numéros sont perdus, sauf dans la sauvegarde faite juste avant. Je l'efface une fois
  le site vérifié, sinon je les garderais encore.

La procédure est dans [déploiement](../deploiement.md), section 12.

## 5. Jeu d'essai

| Essai | Attendu | Obtenu |
|---|---|---|
| Tests PHPUnit | 112 réussis, comme avant | identique |
| Liste des routes, avant et après | seule `POST /register-driver` disparaît | identique |
| Migration sur une base remplie, deux fois, MySQL 8.0 et TiDB v8.5.3 | colonne retirée, tout le reste inchangé | identique |
| Somme des crédits, avant et après | la même | identique |
| Structure migrée comparée à une base neuve | la même | identique |
| Sauvegarde restaurée, puis migration relancée | numéros revenus, puis retirés | identique |
| Ancien et nouveau code, avec et sans la colonne | aucune erreur liée à la colonne | identique |
| Parcours dans Chrome sur les deux bases, ordinateur et téléphone | aucune erreur, aucun fichier manquant, console vide | identique |

## 6. Limites

- Les essais sont en local. La migration n'est pas encore faite en ligne.
- Le téléphone est simulé par la taille de la fenêtre, pas un vrai appareil.
- Les fichiers retirés restent dans l'historique Git. C'est utile pour les retrouver, mais
  le dépôt complet ne devient pas plus petit.
- Un outil ne voit pas tout : une méthode appelée par un nom construit pendant l'exécution
  lui échappe. C'est pour ça que j'ai aussi refait les parcours.
