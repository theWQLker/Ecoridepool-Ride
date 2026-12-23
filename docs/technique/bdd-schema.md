# Fiche technique : base de données relationnelle

Fichiers : `database/schema.sql` (création), `database/seed.sql` (données de
test), `database/checks.sql` (contrôles), `database/backup.sh` et
`database/restore.sh`.

## 1. Ce que ça fait

Sept tables décrivent les comptes, les demandes conducteur, les véhicules, les
trajets, les réservations, les avis et les mouvements de crédits. Un clone neuf crée la base et la remplit
au premier `docker compose up`.

Avant, la structure venait d'exports de 2025 : cinq fichiers séparés, sans lien
entre réservation et trajet, sans limite sur les places, et sans la colonne
`completed_at` que le code écrivait déjà. Clôturer un trajet sur une base neuve
répondait 500.

## 2. La démarche

1. **Partir des besoins** : pour chaque fonctionnalité, noter ce qu'il faut
   garder. Réserver demande un passager, un trajet, un nombre de places et un
   prix.
2. **Lire le code existant** : les noms de tables et de colonnes sont gardés,
   l'application continue de fonctionner sans réécriture.
3. **MCD** : les objets et leurs liens, sans penser à MySQL.
4. **MLD** : les tables, les clés primaires et étrangères.
5. **MPD** : les types, les index, les contraintes, pour MySQL 8 et TiDB.
6. **Essayer de casser** : 33 écritures interdites, puis les parcours de
   l'application, avant et après.

## 3. MCD (modèle conceptuel)

Les rectangles sont les objets, les formes arrondies les liens. `0,n` se lit
« au minimum 0, au maximum plusieurs ».

```mermaid
flowchart LR
  C["COMPTE<br/>nom, email, mot de passe, rôle,<br/>téléphone, date de l'engagement conducteur,<br/>suspendu, note, solde"]
  V["VÉHICULE<br/>marque, modèle, année,<br/>plaque, énergie, places"]
  T["TRAJET<br/>départ, arrivée, date, distance,<br/>durée, prix, places, statut"]
  R["RÉSERVATION<br/>places, prix figé, commission, statut,<br/>heure d'arrivée, signalement, date de décision"]
  A["AVIS<br/>note, commentaire, statut"]
  M["MOUVEMENT<br/>type, montant, date"]
  D["DEMANDE CONDUCTEUR<br/>véhicule déclaré, statut,<br/>date, motif du refus, date de décision"]

  C ---|0,n| L1(["possède"]) ---|1,1| V
  C ---|0,n| L2(["conduit"]) ---|1,1| T
  V ---|0,n| L3(["sert à"]) ---|1,1| T
  C ---|0,n| L4(["réserve"]) ---|1,1| R
  T ---|0,n| L5(["reçoit"]) ---|1,1| R
  R ---|0,1| L6(["est notée par"]) ---|1,1| A
  R ---|0,n| L7(["provoque"]) ---|0,1| M
  C ---|0,n| L8(["reçoit ou dépense"]) ---|0,1| M
  C ---|0,n| L9(["décide"]) ---|0,1| R
  C ---|0,n| L10(["envoie"]) ---|1,1| D
  C ---|0,n| L11(["répond à"]) ---|0,1| D
```

| Lien | Cardinalités | Pourquoi |
|---|---|---|
| COMPTE possède VÉHICULE | 0,n / 1,1 | Un passager n'a pas de voiture, un conducteur peut en avoir plusieurs. Une voiture a un seul propriétaire. |
| COMPTE conduit TRAJET | 0,n / 1,1 | Un trajet a toujours un conducteur, et un seul. |
| VÉHICULE sert à TRAJET | 0,n / 1,1 | Une voiture neuve n'a servi à aucun trajet. Un trajet se fait avec une voiture. |
| COMPTE réserve RÉSERVATION | 0,n / 1,1 | Une réservation appartient à un passager, même s'il prend plusieurs places. |
| TRAJET reçoit RÉSERVATION | 0,n / 1,1 | Un trajet vient d'être publié : personne n'a encore réservé. |
| RÉSERVATION est notée par AVIS | 0,1 / 1,1 | Noter est facultatif, et une seule fois par réservation. |
| RÉSERVATION provoque MOUVEMENT | 0,n / 0,1 | Débit, gain, commission, bonus, remboursement. Une recharge ou un cadeau n'a pas de réservation. |
| COMPTE décide RÉSERVATION | 0,n / 0,1 | Un employé tranche un signalement ou une réservation sans réponse. La plupart des réservations n'en ont pas besoin. |
| COMPTE envoie DEMANDE | 0,n / 1,1 | Après un refus, une nouvelle demande est possible. Une seule attend à la fois. |
| COMPTE répond à DEMANDE | 0,n / 0,1 | L'employé qui a décidé. Personne tant que la demande attend. |
| COMPTE reçoit ou dépense MOUVEMENT | 0,n / 0,1 | 0 côté mouvement : les lignes de la plateforme n'ont pas de compte. |

Entre COMPTE et TRAJET, le lien « réserve » est de plusieurs à plusieurs : un
passager fait plusieurs trajets, un trajet a plusieurs passagers. Il porte ses
propres informations (places, prix, statut), et l'avis comme les mouvements s'y
rattachent. C'est pour cela que RÉSERVATION est un objet, pas un simple lien.

## 4. MLD (modèle logique)

Le MCD parle avec les mots du métier, les tables gardent les noms du code :

| Objet du MCD | Table |
|---|---|
| COMPTE | `users` |
| VÉHICULE | `vehicles` |
| TRAJET | `carpools` |
| RÉSERVATION | `ride_requests` |
| AVIS | `ride_reviews` |
| MOUVEMENT | `credit_movements` |
| DEMANDE CONDUCTEUR | `driver_applications` |

Clé primaire en **gras**, clé étrangère précédée de `#`.

- users (**id**, name, email *unique*, password, role, phone_number, license_number *plus utilisé*, driver_commitment_at *facultatif*, suspended, driver_rating, credits, created_at)
- vehicles (**id**, #driver_id → users, make, model, year, plate *unique*, energy_type, seats, created_at)
- carpools (**id**, #driver_id → users, #vehicle_id → vehicles, pickup_location, dropoff_location, departure_time, distance_km, duration_min, price_per_seat, total_seats, occupied_seats, status, created_at, updated_at)
- ride_requests (**id**, #passenger_id → users, #driver_id → users, #carpool_id → carpools, pickup_location, dropoff_location, passenger_count, price_per_seat, commission, status, created_at, completed_at, report_comment, #decided_by → users *facultatif*, decided_at), *unique (passenger_id, carpool_id)*
- ride_reviews (**id**, #ride_request_id → ride_requests *unique*, #reviewer_id → users, #target_id → users, rating, comment, status, created_at)
- credit_movements (**id**, #user_id → users *facultatif*, #ride_request_id → ride_requests *facultatif*, type, amount, created_at, one_time_type *calculé*), *unique (user_id, one_time_type)*
- driver_applications (**id**, #user_id → users, make, model, year, plate, energy_type, seats, status, created_at, #decided_by → users *facultatif*, decided_at, decision_reason, is_pending *calculé*), *unique (user_id, is_pending)*

Règle de passage : un lien `1,1` devient une clé étrangère obligatoire du côté
du 1, un lien `0,1` une clé étrangère qui accepte NULL. « Une réservation, un
avis au plus » devient une unicité sur `ride_request_id`.

### Les copies gardées, et leur contrôle

Une base normalisée n'écrit chaque information qu'une fois. Cinq copies
restent, parce que l'application les lit :

| Copie | Vraie source | Pourquoi elle reste |
|---|---|---|
| `users.credits` | somme des mouvements | lu à chaque réservation |
| `users.driver_rating` | moyenne des avis approuvés | affichée sur chaque trajet, recalculée à chaque avis relu |
| `carpools.occupied_seats` | somme des places réservées | la liste filtre dessus |
| `ride_requests.driver_id`, départ, arrivée | le trajet | historique et tableaux de bord les lisent |
| `ride_reviews.reviewer_id`, `target_id` | la réservation | la modération et le profil les lisent |

`checks.sql` compare chaque copie à sa source. Une réservation annulée garde le
départ et l'arrivée de son époque : le conducteur peut modifier le trajet
ensuite. `ride_requests.price_per_seat`
n'est pas une copie : c'est le prix du jour de la réservation, il ne doit pas
suivre celui du trajet.

## 5. MPD (modèle physique)

```mermaid
erDiagram
  users ||--o{ vehicles : "driver_id"
  users ||--o{ carpools : "driver_id"
  vehicles ||--o{ carpools : "vehicle_id"
  users ||--o{ ride_requests : "passenger_id, driver_id"
  users |o--o{ ride_requests : "decided_by"
  carpools ||--o{ ride_requests : "carpool_id"
  ride_requests ||--o| ride_reviews : "ride_request_id"
  users ||--o{ ride_reviews : "reviewer_id, target_id"
  users |o--o{ credit_movements : "user_id"
  ride_requests |o--o{ credit_movements : "ride_request_id"
  users ||--o{ driver_applications : "user_id"
  users |o--o{ driver_applications : "decided_by"

  users {
    INT_UNSIGNED id PK
    VARCHAR_100 name
    VARCHAR_255 email UK
    VARCHAR_255 password "hash bcrypt"
    ENUM role "user, driver, employee, admin"
    VARCHAR_20 phone_number "NULL"
    VARCHAR_255 license_number "NULL, plus utilisé"
    DATETIME driver_commitment_at "NULL"
    TINYINT_1 suspended "0"
    DECIMAL_3_2 driver_rating "NULL ou 1 à 5"
    INT_UNSIGNED credits "20"
    TIMESTAMP created_at
  }
  vehicles {
    INT_UNSIGNED id PK
    INT_UNSIGNED driver_id FK "CASCADE"
    VARCHAR_255 make
    VARCHAR_255 model
    SMALLINT_UNSIGNED year
    VARCHAR_20 plate UK
    ENUM energy_type "NULL"
    TINYINT_UNSIGNED seats "1 à 8"
    TIMESTAMP created_at
  }
  carpools {
    INT_UNSIGNED id PK
    INT_UNSIGNED driver_id FK
    INT_UNSIGNED vehicle_id FK
    VARCHAR_255 pickup_location
    VARCHAR_255 dropoff_location
    DATETIME departure_time
    SMALLINT_UNSIGNED distance_km "NULL"
    SMALLINT_UNSIGNED duration_min "NULL"
    SMALLINT_UNSIGNED price_per_seat "5, minimum 5"
    TINYINT_UNSIGNED total_seats "1 à 8"
    TINYINT_UNSIGNED occupied_seats "0 à total_seats"
    ENUM status
    TIMESTAMP created_at
    TIMESTAMP updated_at
  }
  ride_requests {
    INT_UNSIGNED id PK
    INT_UNSIGNED passenger_id FK "unique avec carpool_id"
    INT_UNSIGNED driver_id FK
    INT_UNSIGNED carpool_id FK
    VARCHAR_255 pickup_location
    VARCHAR_255 dropoff_location
    TINYINT_UNSIGNED passenger_count "1 à 8"
    SMALLINT_UNSIGNED price_per_seat "figé"
    INT_UNSIGNED commission "0"
    ENUM status
    TIMESTAMP created_at
    DATETIME completed_at "NULL, heure d'arrivée"
    VARCHAR_500 report_comment "NULL"
    INT_UNSIGNED decided_by FK "NULL, employé"
    DATETIME decided_at "NULL"
  }
  ride_reviews {
    INT_UNSIGNED id PK
    INT_UNSIGNED ride_request_id FK "unique"
    INT_UNSIGNED reviewer_id FK
    INT_UNSIGNED target_id FK
    TINYINT_UNSIGNED rating "1 à 5"
    TEXT comment "NULL"
    ENUM status "pending"
    TIMESTAMP created_at
  }
  credit_movements {
    INT_UNSIGNED id PK
    INT_UNSIGNED user_id FK "NULL = plateforme"
    INT_UNSIGNED ride_request_id FK "NULL"
    ENUM type
    INT amount "signé"
    TIMESTAMP created_at
    VARCHAR_10 one_time_type "calculé"
  }
  driver_applications {
    INT_UNSIGNED id PK
    INT_UNSIGNED user_id FK "CASCADE"
    VARCHAR_255 make
    VARCHAR_255 model
    SMALLINT_UNSIGNED year
    VARCHAR_20 plate "pas unique"
    ENUM energy_type
    TINYINT_UNSIGNED seats "1 à 8"
    ENUM status "pending, approved, rejected"
    TIMESTAMP created_at
    INT_UNSIGNED decided_by FK "NULL, employé"
    DATETIME decided_at "NULL"
    VARCHAR_500 decision_reason "NULL sauf refus"
    TINYINT_UNSIGNED is_pending "calculé"
  }
```

## 6. Les décisions principales

| Décision | Pourquoi |
|---|---|
| **Refuser la suppression d'un compte qui a un historique** | Effacer un conducteur effaçait ses trajets et les réservations de ses passagers, sans les rembourser. L'admin le suspend à la place. |
| **Une ligne par mouvement de crédits** | Le solde dit combien, l'historique dit pourquoi. Un compte est juste si son solde est égal à la somme de ses mouvements. |
| **Prix figé dans la réservation** | Le conducteur peut changer son prix. Le remboursement doit rendre ce qui a été payé. |
| **Une seule réservation par passager et par trajet** | Deux demandes envoyées en même temps ne doivent pas faire payer deux fois. Après une annulation, réserver de nouveau remet la même ligne en service. |
| **Listes fermées pour les statuts et l'énergie** | `canceled` et `cancelled` cohabitaient, et le filtre « essence » ne trouvait pas toutes les voitures. |
| **Une demande conducteur a sa propre table** | Un compte peut avoir plusieurs demandes, avec une réponse chacune. Des colonnes dans `users` n'en garderaient qu'une, et un véhicule non accepté n'a rien à faire dans `vehicles`. |
| **La date de l'engagement est dans `users`** | L'inscription directe n'a pas de demande : `users` est le seul endroit commun aux deux chemins. NULL veut dire passager, ou conducteur inscrit avant la case. |
| **`users.license_number` reste, sans être utilisé** | L'application ne demande plus de numéro de permis. La colonne permet encore de revenir à l'ancien code. Sa suppression est prévue plus tard. |
| **Plateforme sans compte (`user_id` NULL)** | Elle n'a ni email ni mot de passe. Un faux compte apparaîtrait dans la liste de l'admin. |

Les autres choix sont expliqués en commentaire dans `schema.sql`.

## 7. Le point de sécurité

Une règle dans la base tient même si le code se trompe. La réservation
verrouille le trajet avant de compter les places ; si ce contrôle manquait un
jour, la base refuserait encore la place en trop.

TiDB, la base en ligne, ignore les règles `CHECK` par défaut. La procédure de
[deploiement.md](../deploiement.md), section 9, en tient compte.

## 8. Vérifications

| Vérification | Résultat |
|---|---|
| Clone neuf puis `docker compose up` | l'application démarre, une connexion par rôle |
| 33 écritures interdites sur MySQL 8 | 33 refus |
| 8 passagers en même temps pour une place | une seule réservation |
| Suppression d'un compte avec historique | refusée, réservations intactes |
| Sauvegarde puis restauration | données identiques |

## 9. Limites

- L'historique des crédits, le prix par trajet et la réservation en transaction
  sont arrivés après cette fiche : voir [model-layer.md](model-layer.md).
  L'annulation aussi : voir [cycle-de-vie-trajet.md](cycle-de-vie-trajet.md).
- Le signalement et la décision d'un employé : voir
  [validation-passager.md](validation-passager.md), avec la migration d'une base
  déjà remplie.
- La demande conducteur : voir
  [validation-conducteur.md](validation-conducteur.md).
- L'anonymisation d'un compte (RGPD) n'est pas codée.
