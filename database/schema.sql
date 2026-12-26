-- EcoRidePool : création de la base relationnelle (sept tables).
--
-- Ordre d'exécution : ce fichier, puis seed.sql (données de test).
-- En local, compose.yaml lance les deux au premier démarrage.
--
-- Pas de DROP TABLE ni de CREATE DATABASE : on choisit la base au moment de se
-- connecter, et relancer ce script sur une base déjà remplie échoue à la
-- première table au lieu d'effacer les données.
--
-- EN: creates the seven tables. No DROP and no CREATE DATABASE on purpose: run
-- against a non-empty database, it stops at the first table and erases nothing.
--
-- Trois règles valent pour tout le fichier :
--   1. Les identifiants sont tous en INT UNSIGNED. Une clé étrangère exige le
--      même type des deux côtés ; avant, carpools.id était en BIGINT et
--      ride_requests.carpool_id en INT, donc le lien n'existait pas.
--   2. Une quantité qui ne peut pas être négative est UNSIGNED. Le refus vient
--      du type, il ne dépend pas d'un réglage du serveur. Un CHECK s'ajoute
--      quand la règle est plus précise (un minimum, deux colonnes à comparer).
--   3. ON DELETE RESTRICT dès que la ligne appartient à un historique.
--
-- La collation (la règle de comparaison des textes) est écrite sur chaque
-- table. Sans elle, chaque serveur prend la sienne : utf8mb4_0900_ai_ci sur
-- MySQL 8, utf8mb4_bin sur TiDB. Chercher « lyon » trouvait donc « Lyon » en
-- local et rien en ligne. utf8mb4_unicode_ci ignore la casse et les accents, et
-- existe sur les deux.

SET NAMES utf8mb4;

-- ── Comptes ────────────────────────────────────────────────────────────────
CREATE TABLE users (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name           VARCHAR(100) NOT NULL,
  email          VARCHAR(255) NOT NULL,
  -- Un hash bcrypt, jamais le mot de passe. 255 : la longueur conseillée par
  -- PHP pour password_hash, si l'algorithme change un jour.
  password       VARCHAR(255) NOT NULL,
  role           ENUM('user', 'driver', 'employee', 'admin') NOT NULL,
  phone_number   VARCHAR(20)  NULL,
  -- N'est plus lue ni écrite : l'application ne demande plus de numéro de permis.
  -- Gardée pour que l'ancien code marche encore si on revient en arrière. À
  -- supprimer dans une migration suivante (docs/deploiement.md, section 11).
  license_number VARCHAR(255) NULL,
  -- Quand le conducteur a certifié avoir un permis valide et une voiture assurée.
  -- NULL : passager, ou conducteur inscrit avant que la case existe.
  driver_commitment_at DATETIME NULL,
  suspended      TINYINT(1)   NOT NULL DEFAULT 0,
  driver_rating  DECIMAL(3,2) NULL,
  -- Solde lu à chaque réservation. Il doit toujours être égal à la somme des
  -- mouvements du compte (credit_movements) : checks.sql le vérifie.
  -- UNSIGNED : un débit qui passerait sous zéro est refusé.
  credits        INT UNSIGNED NOT NULL DEFAULT 20,
  -- Pas de ON UPDATE : la date d'inscription ne change plus quand on modifie
  -- le compte. Avant, un simple débit de crédits la réécrivait.
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email),
  CONSTRAINT chk_users_driver_rating CHECK (driver_rating BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Véhicules ──────────────────────────────────────────────────────────────
CREATE TABLE vehicles (
  id          INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  driver_id   INT UNSIGNED      NOT NULL,
  make        VARCHAR(255)      NOT NULL,
  model       VARCHAR(255)      NOT NULL,
  year        SMALLINT UNSIGNED NOT NULL,
  plate       VARCHAR(20)       NOT NULL,
  -- Liste fermée : le filtre écologique et le bonus dépendent de cette valeur.
  -- En texte libre, « petrol » et « gasoline » cohabitaient et le filtre
  -- « Petrol » ne trouvait pas les voitures inscrites en « gasoline ».
  -- NULL : une ancienne route d'inscription ne demandait pas l'énergie. Le
  -- formulaire la demande toujours, donc un véhicule ajouté maintenant en a une.
  energy_type ENUM('electric', 'hybrid', 'gasoline', 'diesel') NULL,
  seats       TINYINT UNSIGNED  NOT NULL,
  created_at  TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_vehicles_plate (plate),
  KEY idx_vehicles_driver (driver_id),
  -- Seul CASCADE du schéma : un véhicule n'a pas de sens sans son
  -- propriétaire. S'il a servi à un trajet, fk_carpools_vehicle bloque tout.
  CONSTRAINT fk_vehicles_driver FOREIGN KEY (driver_id)
    REFERENCES users (id) ON DELETE CASCADE,
  -- 8 : une voiture (permis B) a neuf places au plus, conducteur compris.
  CONSTRAINT chk_vehicles_seats CHECK (seats BETWEEN 1 AND 8)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Demandes conducteur ────────────────────────────────────────────────────
-- Un compte passager veut devenir conducteur, un employé accepte ou refuse. Une table
-- à part, pas des colonnes dans users : après un refus, la personne peut demander
-- de nouveau, et chaque décision reste visible. Le véhicule attend ici et n'entre
-- dans vehicles qu'à l'accord : une demande ne bloque la plaque de personne.
CREATE TABLE driver_applications (
  id              INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  user_id         INT UNSIGNED      NOT NULL,
  make            VARCHAR(255)      NOT NULL,
  model           VARCHAR(255)      NOT NULL,
  year            SMALLINT UNSIGNED NOT NULL,
  -- Pas d'unicité : deux personnes peuvent déclarer la même plaque. Celle de
  -- vehicles décide au moment de l'accord.
  plate           VARCHAR(20)       NOT NULL,
  energy_type     ENUM('electric', 'hybrid', 'gasoline', 'diesel') NOT NULL,
  seats           TINYINT UNSIGNED  NOT NULL,
  status          ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  -- Aussi la date de l'engagement (permis valide, voiture assurée) : une demande
  -- sans la case cochée n'est pas enregistrée. L'accord la copie dans users.
  created_at      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- L'employé qui a décidé, quand, et pourquoi si c'est un refus.
  decided_by      INT UNSIGNED      NULL,
  decided_at      DATETIME          NULL,
  decision_reason VARCHAR(500)      NULL,
  -- Remplie par la base : 1 pendant l'attente, NULL après. Un index UNIQUE
  -- accepte plusieurs NULL : une seule demande en attente par compte, mais
  -- autant de demandes traitées que nécessaire.
  is_pending      TINYINT UNSIGNED GENERATED ALWAYS AS
                    (CASE WHEN status = 'pending' THEN 1 END) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_driver_applications_pending (user_id, is_pending),
  -- L'espace employé lit les demandes en attente, la plus ancienne d'abord.
  KEY idx_driver_applications_status (status, created_at),
  -- CASCADE, comme les véhicules : une demande n'a pas de sens sans son compte,
  -- et ses données personnelles partent avec lui.
  CONSTRAINT fk_driver_applications_user FOREIGN KEY (user_id)
    REFERENCES users (id) ON DELETE CASCADE,
  -- Pas de ON DELETE écrit : la colonne a un CHECK, et la base refuse les deux
  -- ensemble (erreur 3823). La suppression est quand même refusée.
  CONSTRAINT fk_driver_applications_decided_by FOREIGN KEY (decided_by)
    REFERENCES users (id),
  CONSTRAINT chk_driver_applications_seats CHECK (seats BETWEEN 1 AND 8),
  CONSTRAINT chk_driver_applications_decision CHECK (
    (status = 'pending') = (decided_by IS NULL) AND (status = 'pending') = (decided_at IS NULL)
  ),
  CONSTRAINT chk_driver_applications_reason CHECK (
    (status = 'rejected') = (decision_reason IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Covoiturages (les trajets publiés) ─────────────────────────────────────
CREATE TABLE carpools (
  id               INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  driver_id        INT UNSIGNED      NOT NULL,
  vehicle_id       INT UNSIGNED      NOT NULL,
  pickup_location  VARCHAR(255)      NOT NULL,
  dropoff_location VARCHAR(255)      NOT NULL,
  departure_time   DATETIME          NOT NULL,
  -- NULL veut dire « inconnue ». Le formulaire de publication demande ces deux
  -- valeurs ; un 0 par défaut serait une donnée fausse.
  distance_km      SMALLINT UNSIGNED NULL,
  duration_min     SMALLINT UNSIGNED NULL,
  -- 5 : le minimum de la règle. L'application écrit toujours le prix choisi.
  price_per_seat   SMALLINT UNSIGNED NOT NULL DEFAULT 5,
  total_seats      TINYINT UNSIGNED  NOT NULL DEFAULT 4,
  -- Copie du total des réservations actives, pour trier et filtrer la liste
  -- sans recalculer. checks.sql vérifie que la copie est juste.
  occupied_seats   TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  -- completed : arrivé ; disputed : au moins un signalement attend un employé ;
  -- resolved : il y en a eu, il n'en reste aucun. Le paiement se suit dans
  -- chaque réservation, pas ici.
  status           ENUM('upcoming', 'in progress', 'completed', 'disputed',
                        'resolved', 'canceled') NOT NULL DEFAULT 'upcoming',
  created_at       TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_carpools_driver (driver_id),
  KEY idx_carpools_vehicle (vehicle_id),
  -- La page de recherche lit les trajets « upcoming » triés par départ.
  KEY idx_carpools_status_departure (status, departure_time),
  CONSTRAINT fk_carpools_driver FOREIGN KEY (driver_id)
    REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT fk_carpools_vehicle FOREIGN KEY (vehicle_id)
    REFERENCES vehicles (id) ON DELETE RESTRICT,
  CONSTRAINT chk_carpools_distance CHECK (distance_km > 0),
  CONSTRAINT chk_carpools_duration CHECK (duration_min > 0),
  -- Le prix maximum dépend d'un calcul (distance / 20) : il est dans le code
  -- (CreditRules). Le minimum est un nombre fixe, la base peut le garantir seule.
  CONSTRAINT chk_carpools_price CHECK (price_per_seat >= 5),
  CONSTRAINT chk_carpools_total_seats CHECK (total_seats BETWEEN 1 AND 8),
  -- La dernière barrière contre la place vendue deux fois.
  CONSTRAINT chk_carpools_occupied_seats CHECK (occupied_seats <= total_seats)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Réservations ───────────────────────────────────────────────────────────
CREATE TABLE ride_requests (
  id               INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  passenger_id     INT UNSIGNED      NOT NULL,
  -- Conducteur, départ et arrivée se retrouvent par carpool_id. Ces trois
  -- copies restent parce que l'application les lit ; checks.sql les compare.
  driver_id        INT UNSIGNED      NOT NULL,
  carpool_id       INT UNSIGNED      NOT NULL,
  pickup_location  VARCHAR(255)      NOT NULL,
  dropoff_location VARCHAR(255)      NOT NULL,
  passenger_count  TINYINT UNSIGNED  NOT NULL DEFAULT 1,
  -- Prix payé, figé au moment de réserver : si le conducteur change son prix
  -- ensuite, le remboursement et le gain restent ceux de ce jour-là.
  price_per_seat   SMALLINT UNSIGNED NOT NULL DEFAULT 5,
  -- Part de la plateforme pour toute la réservation (2 crédits par place).
  commission       INT UNSIGNED      NOT NULL DEFAULT 0,
  -- Le statut dit où sont les crédits du passager :
  --   accepted  : retenus (avant, pendant, puis après le trajet tant que le
  --               passager n'a pas répondu) ;
  --   disputed  : retenus, le passager a signalé un problème ;
  --   completed : partagés entre le conducteur et la plateforme ;
  --   canceled  : rendus, annulation avant le départ ;
  --   refunded  : rendus par un employé après le trajet.
  status           ENUM('accepted', 'completed', 'disputed', 'canceled', 'refunded')
                                     NOT NULL DEFAULT 'accepted',
  created_at       TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Heure d'arrivée, écrite quand le conducteur clôt le trajet, vide avant. Le
  -- délai de 7 jours laissé au passager part d'ici.
  completed_at     DATETIME          NULL,
  -- Ce que le passager a signalé. Il reste après la décision : l'historique
  -- montre les deux. NULL : aucun signalement.
  report_comment   VARCHAR(500)      NULL,
  -- L'employé qui a tranché, et quand. Le choix lui-même se lit dans le statut :
  -- completed (conducteur payé) ou refunded (passager remboursé).
  decided_by       INT UNSIGNED      NULL,
  decided_at       DATETIME          NULL,
  PRIMARY KEY (id),
  -- Une seule ligne par passager et par trajet, même après une annulation :
  -- réserver de nouveau remet cette ligne à « accepted », au prix du jour.
  UNIQUE KEY uq_ride_requests_passenger_carpool (passenger_id, carpool_id),
  KEY idx_ride_requests_driver (driver_id),
  KEY idx_ride_requests_carpool (carpool_id),
  CONSTRAINT fk_ride_requests_passenger FOREIGN KEY (passenger_id)
    REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT fk_ride_requests_driver FOREIGN KEY (driver_id)
    REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT fk_ride_requests_carpool FOREIGN KEY (carpool_id)
    REFERENCES carpools (id) ON DELETE RESTRICT,
  -- Pas d'index à écrire : MySQL et TiDB le créent avec la clé étrangère.
  CONSTRAINT fk_ride_requests_decided_by FOREIGN KEY (decided_by)
    REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT chk_ride_requests_passenger_count CHECK (passenger_count BETWEEN 1 AND 8),
  CONSTRAINT chk_ride_requests_price CHECK (price_per_seat >= 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Avis ───────────────────────────────────────────────────────────────────
CREATE TABLE ride_reviews (
  id              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  ride_request_id INT UNSIGNED     NOT NULL,
  reviewer_id     INT UNSIGNED     NOT NULL,
  target_id       INT UNSIGNED     NOT NULL,
  rating          TINYINT UNSIGNED NOT NULL,
  comment         TEXT             NULL,
  -- « pending » par défaut : un avis attend la relecture d'un employé.
  status          ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  created_at      TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  -- Un avis au plus par réservation.
  UNIQUE KEY uq_ride_reviews_ride_request (ride_request_id),
  KEY idx_ride_reviews_reviewer (reviewer_id),
  KEY idx_ride_reviews_target (target_id),
  CONSTRAINT fk_ride_reviews_ride_request FOREIGN KEY (ride_request_id)
    REFERENCES ride_requests (id) ON DELETE RESTRICT,
  CONSTRAINT fk_ride_reviews_reviewer FOREIGN KEY (reviewer_id)
    REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT fk_ride_reviews_target FOREIGN KEY (target_id)
    REFERENCES users (id) ON DELETE RESTRICT,
  CONSTRAINT chk_ride_reviews_rating CHECK (rating BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Mouvements de crédits ──────────────────────────────────────────────────
-- Une ligne par mouvement. On n'en modifie pas : une erreur se corrige par un
-- mouvement inverse. Le solde d'un compte est la somme de ses lignes.
--
-- user_id NULL désigne la plateforme : elle n'a ni email ni mot de passe, donc
-- pas de faux compte dans users. Ses lignes sont les commissions (+) et les
-- bonus qu'elle rend (-). Le NULL ne peut pas venir d'un compte effacé : la
-- clé étrangère refuse d'effacer un compte qui a des mouvements.
--
-- Une réservation close (payée ou remboursée) s'équilibre : ce que paie le passager (-) est égal à ce
-- que reçoivent le conducteur (+) et la plateforme (+). Un bonus s'écrit en
-- deux lignes, + pour le passager et - pour la plateforme.
CREATE TABLE credit_movements (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id         INT UNSIGNED NULL,
  ride_request_id INT UNSIGNED NULL,
  -- signup : inscription ; free_km : kilomètres offerts ; topup : recharge ;
  -- booking : réservation ; earning : gain du conducteur ; commission ;
  -- eco_bonus : bonus électrique ; refund : remboursement.
  type            ENUM('signup', 'free_km', 'topup', 'booking', 'earning',
                       'commission', 'eco_bonus', 'refund') NOT NULL,
  -- Signé : plus pour un crédit reçu, moins pour un crédit dépensé.
  amount          INT          NOT NULL,
  created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Remplie par la base, pour les deux cadeaux qui ne se donnent qu'une fois.
  -- Pour les autres types elle vaut NULL, et un index UNIQUE accepte
  -- plusieurs NULL : seuls l'inscription et les kilomètres offerts sont limités.
  one_time_type   VARCHAR(10) GENERATED ALWAYS AS
                    (CASE WHEN type IN ('signup', 'free_km') THEN type END) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_credit_movements_one_time (user_id, one_time_type),
  KEY idx_credit_movements_ride_request (ride_request_id),
  -- Sans clause ON DELETE, la suppression est refusée, comme avec RESTRICT. On
  -- ne l'écrit pas ici : TiDB rejette la table (erreur 3823) quand une colonne
  -- a la fois un CHECK et une clause ON DELETE écrite. MySQL accepte les deux.
  CONSTRAINT fk_credit_movements_user FOREIGN KEY (user_id)
    REFERENCES users (id),
  CONSTRAINT fk_credit_movements_ride_request FOREIGN KEY (ride_request_id)
    REFERENCES ride_requests (id),
  -- Le signe suit le type : une réservation débite, une recharge crédite. Le
  -- bonus est positif pour le passager, négatif pour la plateforme.
  CONSTRAINT chk_credit_movements_sign CHECK (
    (type = 'booking' AND amount < 0)
    OR (type = 'eco_bonus' AND user_id IS NOT NULL AND amount > 0)
    OR (type = 'eco_bonus' AND user_id IS NULL AND amount < 0)
    OR (type NOT IN ('booking', 'eco_bonus') AND amount > 0)
  ),
  -- La commission va toujours à la plateforme, le reste à un compte.
  CONSTRAINT chk_credit_movements_owner CHECK (
    type = 'eco_bonus' OR (type = 'commission') = (user_id IS NULL)
  ),
  -- Un mouvement lié à un trajet cite sa réservation, les autres jamais.
  CONSTRAINT chk_credit_movements_ride CHECK (
    (type IN ('signup', 'free_km', 'topup')) = (ride_request_id IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
