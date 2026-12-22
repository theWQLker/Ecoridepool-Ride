# Fiche technique : base de données relationnelle

Fichiers : `database/schema.sql` (création), `database/seed.sql` (données de
test), `database/checks.sql` (contrôles), `database/backup.sh` et
`database/restore.sh`.

## 1. Ce que ça fait

Six tables décrivent les comptes, les véhicules, les trajets, les réservations,
les avis et les mouvements de crédits. Un clone neuf crée la base et la remplit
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
  C["COMPTE<br/>nom, email, mot de passe, rôle,<br/>téléphone, permis, suspendu, note, solde"]
  V["VÉHICULE<br/>marque, modèle, année,<br/>plaque, énergie, places"]
  T["TRAJET<br/>départ, arrivée, date, distance,<br/>durée, prix, places, statut"]
  R["RÉSERVATION<br/>places, prix figé,<br/>commission, statut, date de fin"]
  A["AVIS<br/>note, commentaire, statut"]
  M["MOUVEMENT<br/>type, montant, date"]

  C ---|0,n| L1(["possède"]) ---|1,1| V
  C ---|0,n| L2(["conduit"]) ---|1,1| T
  V ---|0,n| L3(["sert à"]) ---|1,1| T
  C ---|0,n| L4(["réserve"]) ---|1,1| R
  T ---|0,n| L5(["reçoit"]) ---|1,1| R
  R ---|0,1| L6(["est notée par"]) ---|1,1| A
  R ---|0,n| L7(["provoque"]) ---|0,1| M
  C ---|0,n| L8(["reçoit ou dépense"]) ---|0,1| M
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
| COMPTE reçoit ou dépense MOUVEMENT | 0,n / 0,1 | 0 côté mouvement : les lignes de la plateforme n'ont pas de compte. |

Entre COMPTE et TRAJET, le lien « réserve » est de plusieurs à plusieurs : un
passager fait plusieurs trajets, un trajet a plusieurs passagers. Il porte ses
propres informations (places, prix, statut), et l'avis comme les mouvements s'y
rattachent. C'est pour cela que RÉSERVATION est un objet, pas un simple lien.

## 4. MLD (modèle logique)

Clé primaire en **gras**, clé étrangère précédée de `#`.

- users (**id**, name, email *unique*, password, role, phone_number, license_number, suspended, driver_rating, credits, created_at)
- vehicles (**id**, #driver_id → users, make, model, year, plate *unique*, energy_type, seats, created_at)
- carpools (**id**, #driver_id → users, #vehicle_id → vehicles, pickup_location, dropoff_location, departure_time, distance_km, duration_min, price_per_seat, total_seats, occupied_seats, status, created_at, updated_at)
- ride_requests (**id**, #passenger_id → users, #driver_id → users, #carpool_id → carpools, pickup_location, dropoff_location, passenger_count, price_per_seat, commission, status, created_at, completed_at), *unique (passenger_id, carpool_id)*
- ride_reviews (**id**, #ride_request_id → ride_requests *unique*, #reviewer_id → users, #target_id → users, rating, comment, status, created_at)
- credit_movements (**id**, #user_id → users *facultatif*, #ride_request_id → ride_requests *facultatif*, type, amount, created_at, one_time_type *calculé*), *unique (user_id, one_time_type)*

Règle de passage : un lien `1,1` devient une clé étrangère obligatoire du côté
du 1, un lien `0,1` une clé étrangère qui accepte NULL. « Une réservation, un
avis au plus » devient une unicité sur `ride_request_id`.

### Les copies gardées, et leur contrôle

Une base normalisée n'écrit chaque information qu'une fois. Quatre copies
restent, parce que l'application les lit :

| Copie | Vraie source | Pourquoi elle reste |
|---|---|---|
| `users.credits` | somme des mouvements | lu à chaque réservation |
| `carpools.occupied_seats` | somme des places réservées | la liste filtre dessus |
| `ride_requests.driver_id`, départ, arrivée | le trajet | historique et tableaux de bord les lisent |
| `ride_reviews.reviewer_id`, `target_id` | la réservation | la modération et le profil les lisent |

`checks.sql` compare chaque copie à sa source. `ride_requests.price_per_seat`
n'est pas une copie : c'est le prix du jour de la réservation, il ne doit pas
suivre celui du trajet.

## 5. MPD (modèle physique)

```mermaid
erDiagram
  users ||--o{ vehicles : "driver_id"
  users ||--o{ carpools : "driver_id"
  vehicles ||--o{ carpools : "vehicle_id"
  users ||--o{ ride_requests : "passenger_id, driver_id"
  carpools ||--o{ ride_requests : "carpool_id"
  ride_requests ||--o| ride_reviews : "ride_request_id"
  users ||--o{ ride_reviews : "reviewer_id, target_id"
  users |o--o{ credit_movements : "user_id"
  ride_requests |o--o{ credit_movements : "ride_request_id"

  users {
    INT_UNSIGNED id PK
    VARCHAR_100 name
    VARCHAR_255 email UK
    VARCHAR_255 password "hash bcrypt"
    ENUM role "user, driver, employee, admin"
    VARCHAR_20 phone_number "NULL"
    VARCHAR_255 license_number "NULL"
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
    DATETIME completed_at "NULL"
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
```

## 6. Le trajet d'une réservation

1. `POST /carpools/{id}/join` : le contrôleur vérifie les places, le solde et
   l'absence de réservation, comme avant.
2. Il écrit la réservation, les places, puis le débit. La base contrôle chaque
   écriture : unicité (passager, trajet), `occupied_seats <= total_seats`, solde
   jamais négatif.
3. Si une autre requête est passée entre l'étape 1 et l'étape 2, la base refuse.
   Le contrôleur défait ce qui était écrit et répond 409 avec un message.

L'étape 3 défait à la main, sans transaction. Si le serveur s'arrête au milieu,
il peut rester une réservation non payée : la transaction viendra avec la
couche modèle.

## 7. Les décisions et leur justification

| Décision | Pourquoi | Écarté |
|---|---|---|
| **Une ligne par mouvement** en plus du solde | Le solde seul dit combien, pas pourquoi. Avec l'historique, un écart se voit et s'explique. | Le solde seul ; ou supprimer `users.credits`, que toute l'application lit. |
| **Plateforme = `user_id` NULL** | Elle n'a ni email ni mot de passe. Un faux compte apparaîtrait dans la liste de l'admin et pourrait se connecter. | Un compte « plateforme » ; une table à part, qui empêcherait de tout additionner en une requête. |
| **Un trajet terminé s'équilibre à 0** | 24 payés = 22 au conducteur + 2 à la plateforme. Un bonus s'écrit en deux lignes, + et −. Aucun crédit ne se crée en route. | N'écrire que les lignes des comptes : le gain de la plateforme ne serait pas vérifiable. |
| **Kilomètres offerts une seule fois : colonne calculée + UNIQUE** | La base remplit `one_time_type` pour les deux cadeaux, NULL sinon. UNIQUE accepte plusieurs NULL, donc seuls les cadeaux sont limités. Deux clics au même moment ne passent pas. | Une case « déjà activé » dans `users`, à lire puis écrire : deux requêtes peuvent lire en même temps. UNIQUE (compte, type) : interdirait une deuxième recharge. |
| **RESTRICT dès qu'il y a un historique** | Avec CASCADE, effacer un passager efface ses réservations et fausse les comptes du conducteur. | CASCADE partout, comme en 2025. |
| **CASCADE pour les véhicules seulement** | Une voiture sans propriétaire n'a pas de sens. Si elle a servi, la clé du trajet bloque l'ensemble. | |
| **Prix figé dans la réservation** | Le conducteur peut changer son prix : le remboursement doit rendre ce qui a été payé. | Relire le prix du trajet. |
| **UNSIGNED pour les quantités** | Le refus du négatif vient du type, aucun réglage du serveur ne le désactive. | CHECK seul, que TiDB peut ignorer. |
| **ENUM pour les statuts et l'énergie** | `canceled` et `cancelled` cohabitaient, comme `petrol` et `gasoline`. Une valeur hors liste est refusée. | Texte libre ; tables de référence, trop pour des listes de quatre à huit valeurs qui changent avec le code. |
| **Distance et durée NULL** | Le formulaire ne les demande pas encore. NULL dit « inconnue », 0 serait faux. | 0 par défaut. |
| **`utf8mb4_unicode_ci` écrit partout** | Chaque serveur a sa collation par défaut. En `utf8mb4_bin`, chercher « lyon » ne trouve pas « Lyon ». | Laisser le défaut : la recherche se comporterait autrement en ligne. |
| **`suspended`, pas `status`** | La base en ligne a les deux. Le code ne lit que `suspended`. | |
| **Pas de statut `pending` pour une réservation** | Aucun code accessible ne l'écrit : une réservation est acceptée tout de suite. | |

### Annuler puis réserver de nouveau

L'unicité (passager, trajet) vaut aussi pour une réservation annulée. Réserver
de nouveau devra donc remettre la même ligne à `accepted`, pas en créer une.
L'annulation n'existe pas encore dans l'application : c'est la règle à suivre
quand elle sera codée. Les mouvements, eux, gardent la trace des deux fois.

### Supprimer un compte

`DELETE /admin/delete-user/{id}` efface un compte sans historique (la ligne de
cadeau d'inscription part avec lui) et répond 409 dès qu'il a un trajet, une
réservation, un avis ou un autre mouvement : l'admin peut alors le suspendre.
Avant, les réservations du compte étaient annulées **avant** l'échec de la
suppression, et le restaient.

## 8. MySQL en local, TiDB en ligne

TiDB parle le même langage que MySQL, avec des écarts. Voici ce qui est établi
par la documentation et par des essais sur des TiDB locaux, dont la version de
l'instance en ligne (v8.5.3).

| Point | Certain | Source |
|---|---|---|
| Clés étrangères | Appliquées, actives par défaut, stables depuis v8.5.0 | [doc](https://docs.pingcap.com/tidb/stable/foreign-key), essai |
| CHECK | **Ignorées par défaut**, avec un simple avertissement. Il faut `tidb_enable_check_constraint = ON` avant de créer les tables | [doc](https://docs.pingcap.com/tidb/stable/constraints), essai |
| UNIQUE, ENUM, UNSIGNED, colonne calculée | Appliqués dans tous les cas | essai |
| CHECK et `ON DELETE` écrit sur la même colonne | Table refusée, erreur 3823. Le schéma n'écrit donc pas la clause sur `credit_movements` : la suppression est refusée pareil | essai |
| `mysqldump --single-transaction` | Échoue, erreur 1305 | essai |

**À vérifier sur l'instance en ligne** : si l'offre gratuite permet le
`SET GLOBAL`. La documentation ne le dit pas. La procédure de remplacement
([deploiement.md](../deploiement.md), section 9) contrôle ce point et dit quoi
faire s'il est refusé.

## 9. Le point de sécurité

- **Une règle dans la base tient même si le code se trompe.** Le contrôleur
  vérifie les places puis écrit : entre les deux, une autre requête peut passer.
  15 essais, 8 passagers sur une seule place en même temps :

  | Base | Essais où le trajet a été vendu en trop |
  |---|---|
  | MySQL 8.0 | 0 sur 15 |
  | TiDB 8.5.3, CHECK actives | 0 sur 15 |
  | TiDB 8.5.3, CHECK ignorées (réglage par défaut) | 14 sur 15 |

- **Les hashes de `seed.sql` sont publics**, et les mots de passe passager et
  conducteur sont dans le README. C'est voulu en local. En ligne, les comptes
  admin et employé changent de mot de passe avant l'ouverture de la base.
- **Aucun identifiant dans les scripts.** Le mot de passe passe par un fichier
  temporaire lisible par son seul propriétaire, pas en argument, où il serait
  visible dans la liste des processus.
- **`backups/` est ignoré par Git et par l'image** : une sauvegarde contient des
  données personnelles.

## 10. Comment on a vérifié

| Vérification | Résultat |
|---|---|
| Clone neuf, `cp .env.example .env`, `docker compose up` | `/health` 200, une connexion par rôle |
| 33 écritures interdites (place en trop, solde négatif, note 0 et 6, `cancelled`, deuxième cadeau, suppressions…) | MySQL 33 refus ; TiDB CHECK actives 33 ; TiDB CHECK ignorées 16 |
| `checks.sql` après chargement | 0 partout ; commissions 24, bonus 3, net 21 |
| Réserver, démarrer, clôturer, noter, signaler, résoudre | fonctionne ; la clôture répondait 500 avant sur une base neuve |
| Suppression d'un compte avec historique | 409, réservations inchangées |
| Suppression d'un compte neuf avec son véhicule | 200, plus aucune ligne |
| 10 réservations du même passager en même temps, 15 essais | une seule réservation à chaque fois |
| Solde de 12, 6 trajets à 5 réservés en même temps, 15 essais | jamais de solde négatif |
| Sauvegarder, supprimer le volume, restaurer, sauvegarder de nouveau (MySQL) | données identiques |
| Même aller-retour sur TiDB 8.5.3 | données identiques, 13 CHECK et 11 clés étrangères présentes |
| Fichier coupé, base déjà remplie, base vide | refusés avec un message |

Après une restauration, deux sauvegardes ne sont pas identiques au caractère
près : MySQL ajoute la mention `CHARACTER SET utf8mb4`, TiDB des parenthèses
dans les CHECK et un autre compteur d'identifiants. Les lignes de données, elles,
sont les mêmes.

## 11. Ce qui reste, hors de cette tranche

- **L'application n'écrit pas encore dans `credit_movements`.** Dès la première
  réservation, `checks.sql` signale donc un écart entre soldes et mouvements.
- **Elle débite toujours 5 crédits par place**, même si le trajet affiche un
  autre prix en base. Clôturer un trajet de test à 24 crédits paie donc trop peu
  le conducteur.
- **Pas d'anonymisation.** Un compte avec historique ne peut pas être effacé. Le
  RGPD donne un droit à l'effacement : la réponse serait de remplacer nom, email
  et téléphone en gardant les lignes. C'est une limite connue, pas codée.
- **Les préférences MongoDB d'un compte supprimé restent** : aucune clé
  étrangère ne relie les deux bases.
- `/register-driver` renvoie encore l'erreur SQL brute, et publier un trajet ne
  vérifie pas que le véhicule appartient au conducteur.
