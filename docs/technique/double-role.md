# Fiche technique : conduire et réserver avec le même compte

## 1. Le problème

Le sujet demande qu'une personne puisse être passager, conducteur ou les deux
(fonctionnalité 8). Un conducteur ne pouvait pas réserver, et un passager ne
pouvait pas devenir conducteur : il fallait deux comptes, donc deux soldes.

## 2. Les règles

| Rôle en base | Veut dire |
|---|---|
| `user` | passager |
| `driver` | conducteur, qui peut aussi réserver chez un autre |
| `employee`, `admin` | ne voyagent pas |

- Un conducteur ne réserve jamais son propre trajet.
- Un passager devient conducteur depuis son profil, avec son permis et un premier
  véhicule. Ses crédits, ses réservations et son historique ne changent pas. Il ne
  reçoit pas de nouveaux crédits.
- Aucune table ne change. **Rien à faire sur la base en ligne** : ni migration, ni
  script.

## 3. Trajet d'une requête : devenir conducteur

1. `POST /profile/become-driver`. Le jeton CSRF est vérifié, puis `RoleMiddleware`
   relit le rôle et la suspension en base.
2. `ProfileController::becomeDriver` prend le numéro du compte dans la session.
3. `AccountService::becomeDriver` vérifie la forme du permis, puis ouvre une
   transaction.
4. `User::promoteToDriver` change le rôle, seulement si le compte est encore
   passager.
5. `VehicleService::add` vérifie et ajoute le véhicule. S'il refuse (plaque déjà
   prise, année fausse), le changement de rôle est annulé aussi.
6. La session prend le nouveau rôle, pour le menu. Retour au profil avec un message.

Réserver suit le même chemin qu'avant : `CarpoolController::joinCarpool` accepte les
rôles qui voyagent, `CarpoolService::book` refuse son propre trajet.

## 4. Les décisions

- **Garder `driver` au lieu d'ajouter un rôle « les deux ».** Tout conducteur peut
  réserver, donc un troisième rôle n'apporterait rien. Il faudrait aussi modifier la
  table et chaque contrôle d'accès.
- **La condition est dans l'`UPDATE`.** `WHERE id = ? AND role = 'user'` : si trois
  demandes arrivent ensemble, une seule change la ligne.
- **Deux listes, deux onglets.** « Je conduis » et « Je suis passager » : les actions
  ne sont pas les mêmes.
- **L'ordre des verrous ne change pas** : trajet, réservation, puis comptes par
  numéro croissant. Il devient indispensable, parce que deux conducteurs peuvent
  maintenant voyager l'un chez l'autre et se payer au même moment.

## 5. Sécurité

- Le rôle est écrit par le serveur. Un champ `role=admin` ajouté au formulaire n'est
  pas lu.
- Cacher un bouton ne protège rien : le propre trajet, les rôles et la suspension
  sont vérifiés par le serveur.
- Un texte mal encodé dans le formulaire du véhicule donnait une erreur 500. Il est
  maintenant refusé comme un champ vide.

## 6. Jeu d'essai

Vraies requêtes HTTP, sur MySQL 8.0 et TiDB v8.5.3 en local, règles `CHECK` actives.
Les résultats sont les mêmes sur les deux bases.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Un passager, puis un conducteur, réserve chez un autre | réservé et débité | identique | aucun |
| Un conducteur réserve son propre trajet | 403, aucun débit | identique | aucun |
| Un employé ou un administrateur réserve | 403 | identique | aucun |
| Un conducteur annule, valide, note et signale comme passager | crédits justes | identique | aucun |
| Un passager devient conducteur | rôle, permis et véhicule écrits, solde inchangé | identique | aucun |
| 19 formulaires faux (permis, plaque prise, année…) | refus, rien n'est écrit | identique | aucun |
| Champs ajoutés : `role=admin`, `credits`, `id`, `user_id`, `suspended` | ignorés | identique | aucun |
| Demande d'un conducteur, d'un employé ou d'un administrateur | refus, rien n'est écrit | identique | aucun |
| Sans jeton, ou avec un faux | 400 | identique | aucun |

Au total, 179 contrôles par base, sans écart.

Actions envoyées en même temps, 25 fois chacune sur chaque base :

| Actions simultanées | Attendu | Obtenu |
|---|---|---|
| A valide le trajet de B, B valide celui de A | deux paiements justes | identique |
| Les mêmes, avec deux recharges | aucun crédit perdu | identique |
| A réserve chez B, B réserve chez A | deux débits justes | identique |
| A et B annulent leurs trajets | deux remboursements justes | identique |
| Trois demandes pour devenir conducteur, même compte | un seul véhicule | identique |

Aucune erreur 500, aucun interblocage, `checks.sql` à 0. Pour vérifier que l'essai
voit bien le problème, j'ai retiré le tri des verrous et la condition sur le rôle :
les interblocages et les erreurs 500 apparaissent, et le compte reçoit trois
véhicules.

Dans `database/seed.sql`, Marc (`driver4@ecoride.com`) a une réservation chez Sofia :
elle est dans « Mes trajets », onglet « Je suis passager ».

## 7. Limites

- Le numéro de permis a une forme vérifiée, mais personne ne contrôle qu'il existe.
- L'inscription directe comme conducteur ne demande pas le permis.
- Rien n'empêche de réserver un trajet à la même heure que celui qu'on conduit.
- Pas de retour de conducteur à passager depuis le profil.
- Ces essais n'ont pas été faits sur la base en ligne, et ne sont pas encore
  automatiques.
