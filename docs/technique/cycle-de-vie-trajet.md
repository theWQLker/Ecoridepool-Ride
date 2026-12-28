# Fiche technique : cycle de vie d'un trajet

Cette fiche décrit l'annulation, la modification et les statuts. Le paiement et
les signalements ont changé depuis : voir
[validation-passager.md](validation-passager.md).

## 1. Le problème

- Personne ne pouvait annuler : ni le passager, ni le conducteur.
- Un employé pouvait « résoudre » un trajet sans litige. Sur un trajet en cours,
  la clôture devenait impossible : les crédits du passager restaient bloqués.
- Un signalement changeait le trajet mais pas la réservation : l'employé lisait
  « Flagged by: N/A ». Un litige résolu pouvait être rouvert sans fin.
- Un trajet parti la veille se réservait encore.

## 2. Les statuts et qui peut les changer

```mermaid
stateDiagram-v2
  state "À venir (upcoming)" as upcoming
  state "En cours (in progress)" as progress
  state "Terminé (completed)" as completed
  state "En litige (disputed)" as disputed
  state "Résolu (resolved)" as resolved
  state "Annulé (canceled)" as canceled
  [*] --> upcoming : le conducteur publie
  upcoming --> upcoming : le conducteur modifie (aucune réservation)
  upcoming --> canceled : le conducteur annule
  upcoming --> progress : le conducteur démarre (au moins un passager)
  progress --> completed : le conducteur indique son arrivée
  completed --> disputed : un passager signale
  disputed --> resolved : un employé a décidé pour chaque signalement
  resolved --> disputed : un autre passager signale
```

Une réservation suit son propre chemin : `accepted`, puis `canceled` (et retour à
`accepted` si le passager réserve de nouveau), ou bien `completed`, `disputed` et
`refunded` selon la réponse du passager et la décision d'un employé.

## 3. Les règles

| Action | Condition | Effet |
|---|---|---|
| Annuler sa réservation | réservation active, trajet à venir | tout est remboursé, commission comprise ; places rendues |
| Annuler son trajet | trajet à venir | tous les passagers remboursés, ou rien ne change |
| Réserver de nouveau | réservation annulée, trajet à venir | la même ligne repart, au prix du jour |
| Modifier son trajet | à venir, aucune réservation active | mêmes contrôles que la publication |
| Réserver | départ pas encore passé | le conducteur, lui, peut démarrer en retard |

Un refus répond 403 (pas à vous), 404 (n'existe pas) ou 409 (mauvais statut).

**Le remboursement** suit le prix figé dans la réservation. La plateforme rend
aussi ses 2 crédits par place : elle ne les gagne que si le conducteur est payé.

**Les verrous** sont pris dans le même ordre partout : le trajet, la réservation,
puis les comptes par numéro croissant. La réservation est relue
après le verrou, car elle a pu changer pendant l'attente. Sur six annulations
simultanées, une seule rembourse.

**L'heure de départ** est saisie et gardée en heure de Paris, alors que les
serveurs sont en UTC. PHP calcule donc l'heure de Paris et la compare à celle du
trajet (`Carpool::hasLeft`). `NOW()` aurait une ou deux heures de retard, et les
fuseaux nommés de MySQL demandent des tables à charger.

Code : `app/Services/CarpoolService.php`. Le schéma n'a pas changé.

### Places et horaires

Avant, une voiture de 4 places pouvait en proposer 8, et une personne pouvait être dans
deux trajets à la même heure. Deux règles ajoutées le 28 décembre 2026 :

| Règle | Contrôlée | Refus |
|---|---|---|
| Pas plus de places que la voiture | publier, modifier | 400, avec le nombre de places de la voiture |
| Un seul trajet à la fois, comme conducteur ou passager | publier, modifier l'heure ou la durée, réserver | 409, avec le trajet qui gêne |

**Les places.** `vehicles.seats` compte les places des passagers, sans le conducteur, comme
`carpools.total_seats` : les deux nombres se comparent directement.

**Les horaires.** Un trajet occupe la personne de son départ à son départ + sa durée. Deux
trajets se croisent si :

```
départ A < arrivée B   et   départ B < arrivée A
```

Les signes sont stricts : arriver à 12:00 et repartir à 12:00 est permis. Minuit ne change
rien, car on compare des dates complètes.

- Seuls les trajets « à venir » et « en cours » comptent, avec les réservations actives. Un
  trajet terminé ou annulé ne bloque plus.
- Un trajet sans durée (ancienne donnée) compte pour une minute, celle de son départ.
  *Écarté* : inventer une durée, qui refuserait des trajets sans raison sûre.
- Une modification ne compte pas le trajet modifié. Elle ne peut pas gêner un passager : un
  trajet réservé ne se modifie pas.
- Un ancien trajet contraire à ces règles reste visible, démarrable et annulable. Son prix ou
  son lieu se corrige encore si l'heure et la durée ne changent pas. Ses places, elles,
  doivent redescendre à celles de la voiture.

**Deux demandes en même temps.** Je verrouille le compte de la personne, puis je lis ses
trajets, puis j'écris. La deuxième demande attend le compte, puis voit le trajet de la
première. La lecture des autres trajets se fait sans verrou : les verrouiller après le compte
casserait l'ordre ci-dessus. *Écarté* : une contrainte dans la base. MySQL n'en a pas pour
interdire deux intervalles qui se croisent.

## 4. Jeu d'essai

Vraies requêtes HTTP sur MySQL 8, puis sur TiDB v8.5.3 avec les `CHECK`
ignorées. Mêmes résultats sur les deux. Les essais de clôture et de litige de
cette époque sont remplacés par ceux de
[validation-passager.md](validation-passager.md).

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| Annuler 2 places payées 24, prix du trajet passé à 10 | +48, 2 places rendues, un mouvement `refund` | identique | aucun |
| Annuler deux fois | 409, solde inchangé | identique | aucun |
| Annuler la réservation d'un autre / inconnue | 403 / 404 | identique | aucun |
| Sans session / sans jeton CSRF | 302 vers `/login` / 400 | identique | aucun |
| Annuler un trajet en cours, terminé ou en litige | 409 | identique | aucun |
| Le conducteur annule, 2 passagers | trajet annulé, 0 place, 2 remboursements | identique | aucun |
| Modifier un trajet réservé / celui d'un autre | 409 / 403 | identique | aucun |
| Départ il y a 5 minutes / dans 5 minutes, heure de Paris | absent et 409 / listé et réservable | identique | aucun |
| Démarrer avec 30 minutes de retard | accepté | identique | aucun |

Demandes simultanées, depuis plusieurs sessions, 6 essais chacune par base :

| Entrée | Attendu | Obtenu | Écart |
|---|---|---|---|
| 6 annulations de la même réservation | 1 remboursement, 5 refus | identique | aucun |
| Passager et conducteur annulent | 1 remboursement | identique | aucun |
| Annulation et démarrage | un seul réussit | identique | aucun |
| Annulation d'une place, 4 passagers la demandent | au plus 1 réservation | identique | aucun |
| Modification et réservation | une seule réussit | identique | aucun |

Aucune erreur 500, aucun interblocage, `database/checks.sql` à 0 à la fin.

Places et horaires, le 28 décembre 2026, sur MySQL 8.0 et TiDB v8.5.3 :

| Entrée | Attendu | Obtenu |
|---|---|---|
| 4 places, puis 5, dans une voiture de 4 | accepté, puis 400 | identique |
| Passer à une voiture de 2 places en gardant 3 places | 400, rien ne change | identique |
| Un trajet de 10:00 à 12:00, puis un autre à 12:00 / à 11:59 | accepté / 409 | identique |
| L'un dans l'autre, ou de part et d'autre de minuit | 409 | identique |
| Conducteur ailleurs, passager ailleurs, dans les deux sens | 409, aucun débit | identique |
| 6 publications du même conducteur à la même heure (10 essais) | 1 réussit, 5 refus | identique |
| 6 réservations du même passager, 6 trajets à la même heure (10 essais) | 1 débit, 5 refus | identique |
| 3 publications et 3 réservations de la même personne (10 essais) | 1 réussit, 5 refus | identique |
| 2 modifications vers la même heure (10 essais) | 1 réussit, 1 refus | identique |
| 2 conducteurs réservent l'un chez l'autre et publient, heures libres (10 essais) | tout passe | identique |

`tests/Database/ScheduleTest.php` garde les limites, sur MySQL seulement. Sur l'ancien code, 17
de ses 27 tests échouent ; les autres vérifient ce qui doit rester permis. Pour les demandes
simultanées, j'ai aussi essayé une copie sans le verrou du compte : les 6 publications passent
toutes.

## 5. Limites

- Aucun temps de pause ni de route entre deux trajets : arriver à Lyon à 12:00 et repartir de
  Paris à 12:00 est accepté.
- La durée est celle que le conducteur déclare. Un retard n'est pas compté.
- La nuit du changement d'heure, l'arrivée calculée est fausse d'une heure, comme sur la page
  du trajet.
- Les essais simultanés sont faits à la main, pas par un test automatique.
- Une annulation tardive est aussi remboursée en entier : pas de pénalité.
- Un trajet jamais démarré reste « à venir ». Le passager peut l'annuler et
  récupérer ses crédits.
- Si le conducteur change son prix pendant qu'un passager lit la page, la
  réservation se fait au nouveau prix.
- Une date passée est encore acceptée à la publication : le trajet ne
  s'affiche alors pas dans la recherche.
