-- EcoRidePool : migration « validation du conducteur ».
--
-- Pour une base DÉJÀ REMPLIE, créée avec le schéma d'avant. Une base neuve n'en
-- a pas besoin : schema.sql contient déjà cette table.
--
-- Avant : sauvegarder (backup.sh). Procédure et ordre : docs/deploiement.md,
-- section 11. Le script ajoute une table vide. Il ne lit ni ne modifie aucun
-- compte, aucun trajet et aucun crédit : les conducteurs restent conducteurs.
-- L'ancien code continue de fonctionner, il ne connaît pas cette table.
--
-- Relancer ce fichier est sans danger : IF NOT EXISTS ne touche pas une table
-- déjà créée. Une seule instruction, donc rien ne peut rester à moitié fait.
--
-- EN: migration for an existing database. Adds one empty table and touches
-- nothing else. Safe to run again.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS driver_applications (
  id              INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  user_id         INT UNSIGNED      NOT NULL,
  -- Le numéro ne reste ici que pendant l'attente. Accepté, il passe dans users ;
  -- refusé, il est effacé. Il n'est donc jamais à deux endroits.
  license_number  VARCHAR(20)       NULL,
  make            VARCHAR(255)      NOT NULL,
  model           VARCHAR(255)      NOT NULL,
  year            SMALLINT UNSIGNED NOT NULL,
  -- Pas d'unicité : deux personnes peuvent déclarer la même plaque. Celle de
  -- vehicles décide au moment de l'accord.
  plate           VARCHAR(20)       NOT NULL,
  energy_type     ENUM('electric', 'hybrid', 'gasoline', 'diesel') NOT NULL,
  seats           TINYINT UNSIGNED  NOT NULL,
  status          ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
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
  CONSTRAINT chk_driver_applications_license CHECK (
    (status = 'pending') = (license_number IS NOT NULL)
  ),
  CONSTRAINT chk_driver_applications_decision CHECK (
    (status = 'pending') = (decided_by IS NULL) AND (status = 'pending') = (decided_at IS NULL)
  ),
  CONSTRAINT chk_driver_applications_reason CHECK (
    (status = 'rejected') = (decision_reason IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Résultat ───────────────────────────────────────────────────────────────
-- Attendu : 4 règles CHECK. 0 voudrait dire que TiDB les ignore
-- (tidb_enable_check_constraint à OFF) : l'activer avant la création de la table.
SELECT 'règles CHECK de la table driver_applications (attendu : 4)' AS resultat, COUNT(*) AS lignes
  FROM information_schema.check_constraints
 WHERE constraint_schema = DATABASE() AND constraint_name LIKE 'chk\_driver\_applications\_%'
UNION ALL
SELECT 'demandes en attente', COUNT(*) FROM driver_applications WHERE status = 'pending'
UNION ALL
SELECT 'conducteurs (inchangé)', COUNT(*) FROM users WHERE role = 'driver'
UNION ALL
SELECT 'somme des soldes (inchangée)', COALESCE(SUM(credits), 0) FROM users;
