# Fiche technique : un employé valide les passagers qui veulent conduire

## 1. Le problème

Un passager devenait conducteur tout de suite, en remplissant un formulaire.
Personne ne regardait son permis ni sa voiture avant son premier trajet. L'admin
pouvait aussi donner n'importe quel rôle, même un mot inventé, à n'importe quel
compte.

## 2. Les règles

| Situation | Ce qui se passe |
|---|---|
| Un passager veut conduire | il envoie son permis et un premier véhicule, un employé décide |
| Une personne s'inscrit comme conducteur | conducteur tout de suite, permis et véhicule demandés |
| Un conducteur veut réserver | aucun accord à demander |
| L'admin change un rôle | passager, employé ou admin, jamais conducteur |
| L'admin change le rôle d'un conducteur qui a des trajets | refus, 409 |

- Pendant l'attente, le compte reste passager : mêmes crédits, mêmes réservations,
  et il ne peut pas publier.
- Un compte a une seule demande en attente. Après un refus, il peut en envoyer une
  autre.
- Un refus a toujours un motif. Le demandeur le lit dans son profil.
- On garde qui a décidé et quand. Une demande traitée ne se traite pas deux fois.
- Les comptes déjà conducteurs le restent.

L'employé compare des informations **déclarées**. Il ne prouve pas que le permis
existe.

## 3. Le trajet d'un accord

1. `POST /employee/driver-applications/{id}/approve`. Le jeton CSRF est vérifié,
   puis `RoleMiddleware` laisse passer les employés seulement.
2. `EmployeeController` prend le numéro de l'employé dans la session.
3. `DriverApplicationService::approve` ouvre une transaction et verrouille les deux
   comptes, puis la demande. Il les relit après les verrous.
4. Il refuse si la demande est déjà traitée, si le compte est suspendu ou s'il n'est
   plus passager.
5. Il écrit le rôle et le permis, la décision, puis le véhicule. Si la plaque a été
   prise entre-temps, tout est annulé et la demande reste en attente.
6. À la page suivante du demandeur, `RoleMiddleware` relit son rôle en base. Il n'a
   pas besoin de se reconnecter.

Le diagramme de séquence est dans
[docs/conception](../conception/README.md#4-séquence--demander-à-conduire).

## 4. Les décisions

- **Une table à part, `driver_applications`.** Un compte peut avoir plusieurs
  demandes avec une réponse chacune. Un véhicule pas encore accepté n'entre pas dans
  `vehicles`, sinon il faudrait le cacher partout.
- **La base garantit une seule demande en attente.** La colonne calculée
  `is_pending` vaut 1 pendant l'attente et NULL après. L'index unique
  (`user_id`, `is_pending`) refuse un deuxième 1, mais accepte plusieurs NULL. Lire
  puis écrire en PHP ne suffirait pas pour deux clics au même instant.
- **La plaque n'est pas unique dans les demandes.** Sinon, une fausse demande
  bloquerait le vrai propriétaire. L'unicité de `vehicles` décide à l'accord.
- **Le numéro de permis n'est qu'à un seul endroit.** Il reste dans la demande
  pendant l'attente. Accepté, il passe dans `users`. Refusé, il est effacé. Une règle
  `CHECK` le vérifie.
- **Pas de photo du permis.** Le disque de l'hébergement est effacé à chaque
  redémarrage, et une photo est une donnée personnelle de plus à protéger.
- **L'admin ne peut pas nommer un conducteur.** Cela contournerait la demande. Il
  corrige seulement le permis d'un conducteur.
- **Un conducteur sans trajet peut changer de rôle.** Son permis et ses véhicules sont
  alors retirés, il les déclarera de nouveau dans une demande. Avec des trajets, le
  refus évite un trajet sans conducteur : l'admin peut suspendre le compte.
- **L'ordre des verrous reste le même** : trajet, réservation, comptes par numéro
  croissant, puis demande et véhicule. L'employé compte aussi : écrire
  `decided_by` verrouille son compte, à cause de la clé étrangère. J'ai donc ajouté
  l'employé dans cet ordre pour les litiges aussi.

## 5. Sécurité

- Le compte vient de la session. `role=admin`, `status=approved`, `credits` ou
  `user_id` ajoutés au formulaire ne sont pas lus.
- Un employé ne décide pas de sa propre demande.
- Le motif est échappé par Twig : du HTML s'affiche comme du texte.
- Le numéro de permis s'affiche chez l'employé pendant l'attente, et chez l'admin
  qui peut le corriger. Le profil ne le montre pas.
- `/register` et `/register-driver` renvoyaient le détail de l'erreur SQL. Le détail
  va maintenant dans les logs, la réponse dit seulement ce qu'il faut corriger.

## 6. Jeu d'essai

Vraies requêtes HTTP, sur MySQL 8.0 et TiDB v8.5.3 en local, règles `CHECK` actives.
Les résultats sont les mêmes sur les deux bases.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Un passager envoie une demande | en attente, compte inchangé | identique | aucun |
| 19 formulaires faux (permis, plaque prise, année…) | refus, rien n'est écrit | identique | aucun |
| Champs ajoutés : `role`, `status`, `credits`, `user_id`, `decided_by` | ignorés | identique | aucun |
| Demande d'un conducteur, d'un employé ou d'un admin | refus, rien n'est écrit | identique | aucun |
| Passager, conducteur ou admin essaie de décider | 403 | identique | aucun |
| Sans jeton CSRF | 400 | identique | aucun |
| Refus sans motif, ou motif de 501 caractères | 400, demande en attente | identique | aucun |
| Accord | rôle, permis et véhicule écrits, crédits inchangés | identique | aucun |
| Session du demandeur déjà ouverte | menu conducteur à la page suivante | identique | aucun |
| Demande déjà traitée, compte suspendu, plaque prise | 409, rien n'est écrit | identique | aucun |
| Refus, puis nouvelle demande | motif lu, permis effacé, nouvelle demande en attente | identique | aucun |
| L'admin choisit « driver » pour un passager | 409 | identique | aucun |
| L'admin envoie un rôle inconnu | 400 | identique | aucun |
| Inscription conducteur sans permis | 400, aucun compte | identique | aucun |
| Inscription conducteur complète | conducteur tout de suite, 20 crédits | identique | aucun |
| `role=admin` ou `role=employee` à l'inscription | 400 | identique | aucun |

Actions envoyées en même temps, 8 fois chacune sur chaque base :

| Actions simultanées | Attendu | Obtenu |
|---|---|---|
| Quatre demandes du même compte | une seule | identique |
| Deux employés acceptent | un accord, un 409 | identique |
| Un accord et un refus | une seule décision | identique |
| Deux demandes acceptées avec la même plaque | une voiture, l'autre demande attend | identique |
| Un accord pendant une suspension, une réservation ou un changement de rôle | données cohérentes | identique |

Migration sur une base remplie avec l'ancien schéma : mêmes comptes, mêmes crédits et
mêmes mouvements après chaque passage. L'ancien code marche avant et après.

Au total, 387 contrôles par base : 219 sur les règles, 90 sur les actions simultanées,
67 sur la migration et 11 dans un navigateur. Aucune erreur 500, `checks.sql` à 0.

Dans `database/seed.sql`, Théo (`user6@ecoride.com`) a une demande en attente et Chloé
(`user7@ecoride.com`) une demande refusée.

## 7. Limites

- Une personne peut éviter la validation en ouvrant un second compte, conducteur dès
  l'inscription, avec un autre email.
- Le permis a une forme vérifiée, mais personne ne prouve qu'il existe.
- On peut réserver un trajet à la même heure que celui qu'on conduit.
- Le demandeur ne peut ni modifier ni retirer une demande en attente. Il ne reçoit pas
  de mail quand l'employé répond.
- Le véhicule d'une demande refusée reste en base. Aucune durée de conservation n'est
  fixée.
- Ces essais n'ont pas été faits sur la base en ligne, et ne sont pas encore
  automatiques.
