# Fiche technique : tranche paiement-conducteur

> **La règle a changé.** Cette fiche décrit la première correction : un seul
> paiement, à la clôture du trajet. Aujourd'hui l'arrivée ne paie plus personne.
> Le conducteur est payé quand le passager valide, ou quand un employé le
> décide : voir [validation-passager.md](validation-passager.md). Le principe
> reste le même : le contrôle et le paiement sont dans une seule transaction.

Branche `feature/paiement-conducteur`. Objectif : un trajet clôturé paie son
conducteur une seule fois, même si la demande est rejouée ou envoyée plusieurs
fois en même temps.

Code : écrit dans `CarpoolController`, déplacé depuis dans
`app/Services/CarpoolService.php` (`start`, `arrive`, `validate`, `pay`). Le
montant suit maintenant le prix figé de chaque réservation et non plus 5 crédits
par place : voir [model-layer.md](model-layer.md).

## 1. Ce que faisait cette correction

Un trajet suit un seul chemin : `upcoming` (à venir), `in progress` (en cours),
`completed` (terminé). Le démarrage n'accepte que le premier statut, la clôture
que le deuxième. La clôture paie le conducteur : 5 crédits par place, moins la
commission enregistrée à la réservation (2 par place).

Deux défauts permettaient d'être payé plusieurs fois :

| Défaut | Conséquence |
|---|---|
| `startCarpool` ne regardait pas le statut | un trajet terminé redémarrait, se clôturait et payait de nouveau, sans limite |
| `completeCarpool` lisait le statut avant la transaction, puis écrivait sans condition | des clôtures simultanées passaient toutes le contrôle et payaient toutes |

Un troisième point aggravait le premier : le montant additionnait toutes les
réservations `completed` du trajet, donc aussi celles déjà payées.

## 2. Le trajet d'une requête

```mermaid
flowchart TD
  REQ["POST /driver/carpools/12/complete"] --> CSRF["Guard CSRF puis RoleMiddleware : conducteur actif"]
  CSRF --> TX["beginTransaction"]
  TX --> UPD["UPDATE carpools SET status = completed WHERE id, driver_id et status = in progress"]
  UPD --> ROW{"rowCount() ?"}
  ROW -->|0| RB["rollBack : rien ne change"]
  RB --> EXP["Relecture du trajet pour expliquer le refus : 404, 403 ou 409"]
  ROW -->|1| LIRE["SELECT des réservations accepted, FOR UPDATE"]
  LIRE --> FIN["Chaque réservation lue passe à completed"]
  FIN --> PAY["UPDATE users : credits + net de ces réservations"]
  PAY --> OK["commit, 302 /driver/dashboard"]
```

Le démarrage suit la même idée en une seule requête : `UPDATE … WHERE id,
driver_id, status = 'upcoming' et occupied_seats > 0`, puis `rowCount()`.

Quand deux clôtures arrivent ensemble, la première verrouille la ligne du
trajet. La deuxième attend le `commit`, relit la ligne, trouve `completed` et ne
modifie rien : `rowCount()` vaut 0, elle ne paie pas.

## 3. Les décisions et leur justification

**Le contrôle est dans l'`UPDATE`.** Lire puis écrire laisse un intervalle où
une autre requête peut agir. Avec la condition dans l'écriture, la base vérifie
et modifie en une seule opération, et `rowCount()` dit qui a gagné.

**L'`UPDATE` du trajet ouvre la transaction.** Il pose le verrou avant tout
calcul. Si une étape suivante échoue, `rollBack` remet aussi le trajet en
`in progress` : le conducteur peut recommencer.

**Seules les réservations de cette clôture sont payées.** Elles sont lues avec
`FOR UPDATE` (les lignes restent verrouillées jusqu'au `commit`), puis terminées
une par une par leur id. Ce qui est payé est exactement ce qui est terminé.

**Le conducteur est aussi une condition de l'`UPDATE`.** La fiche
`securite-acces.md` décrivait une comparaison en PHP avant l'écriture. Elle sert
maintenant à choisir le message, plus à décider.

**La raison du refus est lue après.** Un `UPDATE` sans effet ne dit pas
pourquoi. `explainRefusal` relit le trajet pour le message seulement :

| Situation | Code | Message |
|---|---|---|
| trajet inexistant | 404 | Ce trajet n'existe pas. |
| trajet d'un autre conducteur | 403 | Action refusée : ce trajet appartient à un autre conducteur. |
| démarrage sans passager | 400 | Impossible de démarrer : aucun passager n'a réservé ce trajet. |
| mauvais statut | 409 | Impossible de démarrer (ou de clôturer) : ce trajet est déjà terminé, en litige, annulé… |

409 (Conflict) : la demande est correcte, c'est l'état du trajet qui s'y oppose.
Avant, une clôture refusée répondait 403 avec une page vide. Le message s'affiche
sur la page de détail du trajet, qui avait déjà un emplacement pour cela.

**Écarté :** `SELECT … FOR UPDATE` puis un `if` (correct, mais une requête de
plus et un contrôle qu'on peut oublier) ; bouton désactivé en JavaScript (une
requête directe passe à côté) ; colonne « déjà payé » (le statut le dit déjà, et
elle change le schéma).

## 4. Le point de sécurité

La faille est une condition de concurrence de type « vérification puis action »
(CWE-367) : le résultat du contrôle n'est plus vrai au moment d'agir. Une
transaction seule ne suffit pas si le contrôle reste dehors.

Le verrou de session de PHP cachait une partie du problème : deux requêtes de la
même session passent l'une après l'autre. Il suffit d'ouvrir deux sessions du
même compte pour le contourner. La protection doit donc être dans la base.

## 5. Preuves avant / après

En local : image du Dockerfile, MySQL 8 sur volume neuf avec les dumps du dépôt.
L'ancien code (`dev`) et le nouveau tournent côte à côte sur la même base.
Une clôture juste de 2 places vaut +6 crédits.

| Scénario | Ancien code | Nouveau code |
|---|---|---|
| Réserver 2 places, démarrer, clôturer | 20 → 26 | 1061 → 1067 |
| Première clôture, puis 3 fois « redémarrer, reclôturer » | 26 → 50 (+24) | 1067 → 1073 (+6), refus en 409 |
| Une réservation déjà terminée (1 place) et une à terminer (2 places) | 56 → 65 (+9) | 1073 → 1079 (+6) |
| Démarrer depuis `in progress`, `completed`, `disputed`, `resolved`, `canceled` | 302, le trajet passe ou reste en cours | 409, statut et crédits inchangés |
| Clôturer depuis tout autre statut que `in progress` | 403, page vide | 409 avec la raison, rien ne change |
| Trajet d'un autre conducteur | 403, page vide | 403 avec la raison, rien ne change |
| Démarrer sans passager | 400 | 400, message en français |
| Erreur SQL pendant la clôture | 500, tout est annulé | 500, tout est annulé |

**Clôtures en parallèle** : 30 essais, chacun sur un trajet neuf, avec 10
clôtures lancées ensemble depuis 10 sessions distinctes du même conducteur.

| | Ancien code | Nouveau code |
|---|---|---|
| Essais payés plus d'une fois | 30 sur 30 | 0 sur 30 |
| Paiements par essai | 5 ou 6 | 1 |
| Réponses | 166 × 302, 134 × 403 | 30 × 302, 270 × 409 |

Le même essai échoue sur l'ancien code : il détecte bien la course.

**Réserve.** Les dumps de `data/data2/22253/` n'ont pas la colonne
`ride_requests.completed_at`, que la clôture écrivait déjà avant cette tranche.
Sur une base créée depuis le dépôt, clôturer répond donc 500 et rien n'est payé.
Je l'avais ajoutée dans la base d'essai seulement. Depuis, elle fait partie de
[`database/schema.sql`](bdd-schema.md) et la clôture fonctionne sur un clone neuf. Les essais portent sur MySQL 8, pas sur TiDB. D'après sa
documentation, TiDB relit aussi la dernière version validée dans un `UPDATE` en
mode pessimiste, qui est le mode par défaut des clusters neufs.

## 6. Ce qui reste ouvert

- Corrigé depuis (`feature/model-layer`) : un trajet terminé ne se réserve plus,
  et le prix n'est plus écrit en dur.
- Corrigé depuis : litige et résolution contrôlent leur statut de départ, voir
  [cycle-de-vie-trajet.md](cycle-de-vie-trajet.md).
- La 500 de la clôture renvoie le message SQL (`feature/validation`).
- Le message de refus s'affiche en vert, deux fois, sous un bouton « Join »
  inutile au conducteur : c'est la page existante (`feature/ui-refonte`).
