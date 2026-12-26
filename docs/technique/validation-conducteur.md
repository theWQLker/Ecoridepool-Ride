# Fiche technique : un employé valide les passagers qui veulent devenir conducteurs

## 1. Le problème

Un passager devenait conducteur tout de suite, en remplissant un formulaire.
Personne ne regardait sa voiture avant son premier trajet. L'admin pouvait aussi
donner n'importe quel rôle, même un mot inventé, à n'importe quel compte.

Le formulaire demandait un numéro de permis. Il ne prouvait rien, et c'était une
donnée personnelle de plus à protéger.

Le sujet ne demande pas cette validation. C'est un choix de ma part.

## 2. Les règles

| Situation | Ce qui se passe |
|---|---|
| Un passager veut devenir conducteur | il coche l'engagement et déclare un premier véhicule, un employé décide |
| Une personne s'inscrit comme conducteur | conducteur tout de suite, même engagement et même véhicule demandés |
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

L'engagement est une case obligatoire : « Je certifie avoir un permis de conduire
valide et une voiture assurée. » Le serveur la contrôle et garde la date.

L'employé vérifie que la voiture, la plaque et le nombre de places vont ensemble. Il
ne contrôle ni le permis ni l'assurance.

La confiance repose donc sur plusieurs moments :

| Quand | Quoi |
|---|---|
| Avant | la personne s'engage en cochant la case |
| À la demande | un employé vérifie la voiture |
| Après un trajet | les avis, et le signalement d'un problème |
| En cas d'abus | l'admin suspend le compte |

## 3. Le trajet d'un accord

1. `POST /employee/driver-applications/{id}/approve`. Le jeton CSRF est vérifié,
   puis `RoleMiddleware` laisse passer les employés seulement.
2. `EmployeeController` prend le numéro de l'employé dans la session.
3. `DriverApplicationService::approve` ouvre une transaction et verrouille les deux
   comptes, puis la demande. Il les relit après les verrous.
4. Il refuse si la demande est déjà traitée, si le compte est suspendu ou s'il n'est
   plus passager.
5. Il écrit le rôle et la date de l'engagement, la décision, puis le véhicule. Si la
   plaque a été prise entre-temps, tout est annulé et la demande reste en attente.
6. À la page suivante du demandeur, `RoleMiddleware` relit son rôle en base. Il n'a
   pas besoin de se reconnecter.

Le diagramme de séquence est dans
[docs/conception](../conception/README.md#4-séquence--devenir-conducteur).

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
- **Une case à cocher à la place du numéro de permis.** Je ne peux pas vérifier un
  numéro. Je demande un engagement clair, et je garde sa date. Une photo du permis
  aurait le même défaut, avec une donnée personnelle de plus à protéger.
- **La date est dans `users.driver_commitment_at`.** Une inscription directe n'a pas de
  demande, donc `users` est le seul endroit commun. À l'inscription, c'est la date du
  jour. Après un accord, c'est la date d'**envoi** de la demande, car la case a été
  cochée à ce moment-là. Les conducteurs déjà inscrits n'ont pas de date : je n'en
  invente pas.
- **L'ancienne colonne `users.license_number` n'a pas été supprimée en même temps.** Le
  nouveau code ne la lisait plus et ne l'écrivait plus, mais elle permettait de revenir à
  l'ancien code. Je l'ai retirée ensuite, dans une autre migration
  ([nettoyage.md](nettoyage.md)).
- **L'admin ne peut pas nommer un conducteur.** Cela contournerait la demande.
- **Un conducteur sans trajet peut changer de rôle.** Ses véhicules sont alors retirés,
  il en déclarera un dans une nouvelle demande. Avec des trajets, le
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
- La case accepte une seule valeur, `1`. Absente, vide, `on`, `true` ou envoyée en
  tableau, elle donne 400 et rien n'est écrit.
- Un `license_number` ajouté à la main dans une requête n'est pas lu.
- `/register` et `/register-driver` renvoyaient le détail de l'erreur SQL. Le détail
  va maintenant dans les logs, la réponse dit seulement ce qu'il faut corriger. Depuis,
  `/register-driver` a été retirée : elle faisait la même chose que `/register`.

## 6. Jeu d'essai

Vraies requêtes HTTP, sur MySQL 8.0 et TiDB v8.5.3 en local, règles `CHECK` actives.
Les résultats sont les mêmes sur les deux bases.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Un passager envoie une demande | en attente, compte inchangé | identique | aucun |
| 24 formulaires faux (case, plaque prise, année…) | 400 ou 409, rien n'est écrit | identique | aucun |
| Champs ajoutés : `role`, `status`, `credits`, `user_id`, `decided_by` | ignorés | identique | aucun |
| Demande d'un conducteur, d'un employé ou d'un admin | refus, rien n'est écrit | identique | aucun |
| Passager, conducteur ou admin essaie de décider | 403 | identique | aucun |
| Sans jeton CSRF | 400 | identique | aucun |
| Refus sans motif, ou motif de 501 caractères | 400, demande en attente | identique | aucun |
| Accord | rôle, véhicule et date de la demande écrits, crédits inchangés | identique | aucun |
| Session du demandeur déjà ouverte | menu conducteur à la page suivante | identique | aucun |
| Demande déjà traitée, compte suspendu, plaque prise | 409, rien n'est écrit | identique | aucun |
| Refus, puis nouvelle demande | motif lu, nouvelle demande en attente | identique | aucun |
| L'admin choisit « driver » pour un passager | 409 | identique | aucun |
| `license_number` ajouté à la main dans chaque formulaire | jamais écrit | identique | aucun |
| L'admin envoie un rôle inconnu | 400 | identique | aucun |
| Inscription conducteur sans la case, ou avec une valeur fausse ou un tableau | 400, aucun compte | identique | aucun |
| Inscription conducteur complète | conducteur tout de suite, 20 crédits, date du jour | identique | aucun |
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
mêmes mouvements après chaque passage, et la même structure que `schema.sql`. L'ancien code marche avant et après.

Au total, 433 contrôles par base : 253 sur les règles, 91 sur les actions simultanées,
77 sur la migration et 12 dans un navigateur. Aucune erreur 500, `checks.sql` à 0.

Dans `database/seed.sql`, Théo (`user6@ecoride.com`) a une demande en attente et Chloé
(`user7@ecoride.com`) une demande refusée.

## 7. Limites

- Une personne peut éviter la validation en ouvrant un second compte, conducteur dès
  l'inscription, avec un autre email.
- Rien ne prouve que le permis et l'assurance existent : la case est un engagement. Un
  service de vérification d'identité serait une amélioration.
- On peut réserver un trajet à la même heure que celui qu'on conduit.
- Le demandeur ne peut ni modifier ni retirer une demande en attente. Il ne reçoit pas
  de mail quand l'employé répond.
- Les demandes refusées sont gardées sans limite de durée, avec leur véhicule et leur
  motif.
- Les numéros de permis déjà enregistrés restaient dans l'ancienne colonne. Retirée depuis,
  voir [nettoyage.md](nettoyage.md).
- Ces essais n'ont pas été faits sur la base en ligne. Les principaux sont automatiques
  depuis ([securite-comptes.md](securite-comptes.md)), pas les actions simultanées.
