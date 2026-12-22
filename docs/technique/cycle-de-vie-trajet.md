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

## 5. Limites

- Une annulation tardive est aussi remboursée en entier : pas de pénalité.
- Un trajet jamais démarré reste « à venir ». Le passager peut l'annuler et
  récupérer ses crédits.
- Si le conducteur change son prix pendant qu'un passager lit la page, la
  réservation se fait au nouveau prix.
- Une date passée est encore acceptée à la publication : le trajet ne
  s'affiche alors pas dans la recherche.
