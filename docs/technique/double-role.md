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
- Un passager demande à devenir conducteur depuis son profil, avec un premier
  véhicule et un engagement à cocher. Il devient conducteur quand un employé accepte. Ses crédits, ses
  réservations et son historique ne changent pas. Il ne reçoit pas de nouveaux
  crédits.
- Un conducteur réserve sans demander d'accord.

**Ce qui a changé depuis.** Au début, le passager devenait conducteur tout de suite.
Depuis le 23 décembre 2026, un employé vérifie d'abord la demande. Le détail est
dans [validation-conducteur.md](validation-conducteur.md). Cette fiche garde ce qui
reste vrai : un seul rôle `driver`, et la réservation par un conducteur.

## 3. Trajet d'une requête : un conducteur réserve

1. `POST /carpools/{id}/join`. Le jeton CSRF est vérifié, puis `RoleMiddleware`
   relit le rôle et la suspension en base.
2. `CarpoolController::joinCarpool` accepte les rôles qui voyagent : `user` et
   `driver`.
3. `CarpoolService::book` verrouille le trajet et les comptes, refuse son propre
   trajet, puis débite.

Le passage de passager à conducteur est décrit dans
[validation-conducteur.md](validation-conducteur.md).

## 4. Les décisions

- **Garder `driver` au lieu d'ajouter un rôle « les deux ».** Tout conducteur peut
  réserver, donc un troisième rôle n'apporterait rien. Il faudrait aussi modifier la
  table et chaque contrôle d'accès.
- **La condition est dans l'`UPDATE`.** `WHERE id = ? AND role = 'user'` : un compte
  qui n'est plus passager ne devient pas conducteur.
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

Essais du 22 décembre 2026, avec l'ancien passage direct de passager à conducteur.
La réservation par un conducteur a été essayée de nouveau avec la validation.

Vraies requêtes HTTP, sur MySQL 8.0 et TiDB v8.5.3 en local, règles `CHECK` actives.
Les résultats sont les mêmes sur les deux bases.

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Un passager, puis un conducteur, réserve chez un autre | réservé et débité | identique | aucun |
| Un conducteur réserve son propre trajet | 403, aucun débit | identique | aucun |
| Un employé ou un administrateur réserve | 403 | identique | aucun |
| Un conducteur annule, valide, note et signale comme passager | crédits justes | identique | aucun |
| Un passager devient conducteur | rôle et véhicule écrits, solde inchangé | identique | aucun |
| Formulaires faux (plaque prise, année…) | refus, rien n'est écrit | identique | aucun |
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

- Personne ne contrôle le permis ni l'assurance d'un conducteur : il s'y engage en
  cochant une case.
- Réserver un trajet à la même heure que celui qu'on conduit était possible. C'est refusé
  depuis le 28 décembre 2026 : voir [cycle-de-vie-trajet.md](cycle-de-vie-trajet.md).
- Pas de retour de conducteur à passager depuis le profil.
- Ces essais n'ont pas été faits sur la base en ligne, et ne sont pas encore
  automatiques.
