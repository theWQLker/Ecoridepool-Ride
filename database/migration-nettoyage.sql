-- EcoRidePool : migration « nettoyage ».
--
-- Pour une base DÉJÀ REMPLIE, créée avec le schéma d'avant. Une base neuve n'en
-- a pas besoin : schema.sql n'a plus cette colonne.
--
-- Avant : sauvegarder (backup.sh). Procédure et ordre : docs/deploiement.md,
-- section 12. Le script retire une seule colonne, users.license_number. Depuis la
-- validation des conducteurs, une case à cocher remplace le numéro de permis :
-- l'application ne lit plus cette colonne et ne l'écrit plus.
--
-- Les numéros enregistrés sont EFFACÉS. Seule la sauvegarde les garde. Aucun
-- compte, rôle, trajet ou crédit ne change.
--
-- Relancer ce fichier est sans danger : il regarde d'abord si la colonne existe.
--
-- EN: migration for an existing database. Drops the unused licence number column;
-- its values are lost without the backup. Safe to run again.

SET NAMES utf8mb4;

-- ── 1. L'ancien numéro de permis ───────────────────────────────────────────
-- Aucun index, aucune clé et aucune règle CHECK n'utilise cette colonne : une seule
-- instruction suffit, sur MySQL comme sur TiDB.
SET @reste = (SELECT COUNT(*) FROM information_schema.columns
               WHERE table_schema = DATABASE() AND table_name = 'users'
                 AND column_name = 'license_number');
SET @sql = IF(@reste = 0, 'DO 0', 'ALTER TABLE users DROP COLUMN license_number');
PREPARE etape FROM @sql;
EXECUTE etape;
DEALLOCATE PREPARE etape;

-- ── 2. Résultat ────────────────────────────────────────────────────────────
SELECT 'colonne license_number (attendu : 0)' AS resultat, COUNT(*) AS lignes
  FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'license_number'
UNION ALL
SELECT 'comptes (inchangé)', COUNT(*) FROM users
UNION ALL
SELECT 'conducteurs (inchangé)', COUNT(*) FROM users WHERE role = 'driver'
UNION ALL
SELECT 'somme des soldes (inchangée)', COALESCE(SUM(credits), 0) FROM users;
