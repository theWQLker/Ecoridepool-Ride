-- EcoRidePool : migration « validation par le passager ».
--
-- Pour une base DÉJÀ REMPLIE, créée avec le schéma d'avant. Une base neuve n'en
-- a pas besoin : schema.sql contient déjà ces changements.
--
-- Avant : sauvegarder (backup.sh). Procédure et ordre : docs/deploiement.md,
-- section 10. Aucune ligne n'est supprimée et aucun crédit ne bouge.
--
-- Relancer ce fichier est sans danger : chaque étape regarde d'abord si elle est
-- déjà faite. C'est nécessaire, car un ALTER TABLE ne s'annule pas. Si le script
-- s'arrête au milieu, on corrige la cause et on relance le même fichier.
--
-- EN: migration for an existing database. Deletes nothing, moves no credits.
-- Every step checks whether it is already done, so the file can be run again:
-- DDL cannot be rolled back.

SET NAMES utf8mb4;

-- ── 1. Structure ───────────────────────────────────────────────────────────
-- Une seule instruction pour le statut et les trois colonnes : la base fait
-- tout ou rien. « refunded » est ajouté à la FIN de la liste : les valeurs déjà
-- enregistrées gardent leur numéro et aucune ligne n'est réécrite.
-- L'ancien code continue de fonctionner : les colonnes acceptent NULL et il
-- nomme toujours les siennes.
SET @fait = (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'ride_requests'
                AND column_name = 'report_comment');
SET @sql = IF(@fait > 0, 'DO 0', "
  ALTER TABLE ride_requests
    MODIFY COLUMN status ENUM('accepted', 'completed', 'disputed', 'canceled', 'refunded')
                         NOT NULL DEFAULT 'accepted',
    ADD COLUMN report_comment VARCHAR(500) NULL,
    ADD COLUMN decided_by     INT UNSIGNED NULL,
    ADD COLUMN decided_at     DATETIME     NULL");
PREPARE etape FROM @sql;
EXECUTE etape;
DEALLOCATE PREPARE etape;

-- À part : TiDB ne voit pas encore la colonne si on l'ajoute dans la même
-- instruction. La clé étrangère crée elle-même son index.
SET @fait = (SELECT COUNT(*) FROM information_schema.table_constraints
              WHERE table_schema = DATABASE() AND table_name = 'ride_requests'
                AND constraint_name = 'fk_ride_requests_decided_by');
SET @sql = IF(@fait > 0, 'DO 0', "
  ALTER TABLE ride_requests
    ADD CONSTRAINT fk_ride_requests_decided_by FOREIGN KEY (decided_by)
      REFERENCES users (id) ON DELETE RESTRICT");
PREPARE etape FROM @sql;
EXECUTE etape;
DEALLOCATE PREPARE etape;

-- ── 2. Les anciens litiges ─────────────────────────────────────────────────
-- « disputed » change de sens. Avant : signalé, conducteur DÉJÀ payé à la
-- clôture. Maintenant : signalé, crédits encore retenus, un employé décide.
-- Sans rien faire, une décision paierait le conducteur une deuxième fois, ou
-- rembourserait le passager avec des crédits qui n'existent pas.
--
-- Règle : une réservation signalée qui a déjà un gain (« earning ») est close,
-- conducteur payé. C'est ce que faisait l'ancien « résoudre » : il ne bougeait
-- aucun crédit. On ne reprend rien au conducteur, il a pu dépenser ses crédits.
-- decided_by reste vide : aucun employé n'a pris cette décision.
--
-- La condition lit les mouvements, pas une date : relancée après la mise en
-- ligne, elle reprend aussi un litige ouvert par l'ancien code entre-temps, et
-- ne touche jamais un vrai signalement, qui n'a pas de gain.
START TRANSACTION;

UPDATE ride_requests r
   SET r.status = 'completed',
       r.report_comment = 'Signalement ancien, sans motif enregistré. Le conducteur avait déjà été payé à la clôture du trajet.',
       r.decided_at = NOW()
 WHERE r.status = 'disputed'
   AND EXISTS (SELECT 1 FROM credit_movements m
                WHERE m.ride_request_id = r.id AND m.type = 'earning');

-- Un trajet en litige sans signalement ouvert est résolu.
UPDATE carpools c
   SET c.status = 'resolved'
 WHERE c.status = 'disputed'
   AND NOT EXISTS (SELECT 1 FROM ride_requests r
                    WHERE r.carpool_id = c.id AND r.status = 'disputed');

COMMIT;

-- ── 3. Résultat ────────────────────────────────────────────────────────────
-- Lancer ensuite checks.sql : 0 partout.
SELECT 'anciens litiges clos, conducteur déjà payé' AS resultat, COUNT(*) AS lignes
  FROM ride_requests WHERE decided_at IS NOT NULL AND decided_by IS NULL
UNION ALL
SELECT 'signalements qui attendent un employé', COUNT(*)
  FROM ride_requests WHERE status = 'disputed';
