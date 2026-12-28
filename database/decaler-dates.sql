-- EcoRidePool : avancer les dates de démonstration jusqu'à aujourd'hui.
--
-- OUTIL DE DÉMONSTRATION SEULEMENT. Jamais sur un vrai site : ce script réécrit
-- l'historique (inscriptions, paiements, avis). Ici, tout est fictif.
--
-- Pourquoi : les données sont chargées une fois, puis vieillissent. Les trajets à
-- venir passent et les graphiques de l'admin se vident. Recharger la base
-- effacerait les comptes créés en ligne et les mots de passe de l'équipe. Avancer
-- les dates garde tout.
--
-- Le nombre de jours n'est pas à taper : c'est aujourd'hui moins le jour du dernier
-- trajet publié, à l'heure de la base (UTC, comme les graphiques). À 0 ou moins, le
-- script ne change rien : le relancer le même jour est sans danger.
--
-- Deux règles, pour toutes les dates de toutes les tables :
--   1. le même nombre entier de jours partout. Avancer seulement les publications
--      mettrait un trajet après ses réservations ;
--   2. ce qui a déjà eu lieu ne dépasse jamais « maintenant ». Un trajet en cours,
--      parti à 17 h 30, serait encore dans le futur si le script tourne à 8 h : il
--      part alors maintenant. Même chose pour ce qui s'est passé sur le site après
--      le dernier trajet publié. L'ordre des événements ne change pas : une date ne
--      passe jamais devant une autre, au pire elles deviennent égales.
-- Un trajet à venir ou annulé n'a pas cette limite : son départ peut être futur.
--
-- À lancer sans visiteur sur le site, après une sauvegarde. Voir
-- docs/deploiement.md, section 13.
--
-- EN: demo tool only, never on a real site: it rewrites history. Adds the same whole
-- number of days to every date, up to the last published trip being today. Past
-- events never go beyond now. Does nothing when run twice on the same day.

SET NAMES utf8mb4;
-- UTC : une journée fait toujours 24 h, sans changement d'heure au milieu.
SET time_zone = '+00:00';

-- Fixés une fois, avant toute écriture : les UPDATE changent la table qui sert au
-- calcul, et l'heure avance pendant le script.
SET @maintenant = NOW();
SET @jours = (SELECT DATEDIFF(@maintenant, MAX(created_at)) FROM carpools);

SELECT CASE
         WHEN @jours IS NULL THEN 'Aucun trajet dans cette base : rien à avancer.'
         WHEN @jours <= 0    THEN 'Le dernier trajet publié est déjà à la date du jour : rien à avancer.'
         ELSE CONCAT('Dates avancées de ', @jours, ' jour(s).')
       END AS decision;

SELECT 'avant' AS moment, MIN(created_at) AS premier_publie, MAX(created_at) AS dernier_publie,
       COALESCE(SUM(status = 'upcoming' AND departure_time > @maintenant), 0) AS trajets_a_venir,
       (SELECT SUM(credits) FROM users) AS somme_credits
  FROM carpools;

-- Tout ou rien : une erreur au milieu n'avance pas la moitié des tables.
-- Une date vide le reste : NULL plus dix jours donne NULL.
START TRANSACTION;

UPDATE users
   SET created_at = LEAST(created_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME)),
       driver_commitment_at = LEAST(driver_commitment_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME))
 WHERE @jours > 0;

UPDATE vehicles
   SET created_at = LEAST(created_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME))
 WHERE @jours > 0;

UPDATE driver_applications
   SET created_at = LEAST(created_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME)),
       decided_at = LEAST(decided_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME))
 WHERE @jours > 0;

-- updated_at est écrit aussi : sinon la base y mettrait l'heure du script.
UPDATE carpools
   SET departure_time = CASE WHEN status IN ('upcoming', 'canceled')
                             THEN departure_time + INTERVAL @jours DAY
                             ELSE LEAST(departure_time + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME)) END,
       created_at = LEAST(created_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME)),
       updated_at = LEAST(updated_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME))
 WHERE @jours > 0;

UPDATE ride_requests
   SET created_at   = LEAST(created_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME)),
       completed_at = LEAST(completed_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME)),
       decided_at   = LEAST(decided_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME))
 WHERE @jours > 0;

UPDATE ride_reviews
   SET created_at = LEAST(created_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME))
 WHERE @jours > 0;

UPDATE credit_movements
   SET created_at = LEAST(created_at + INTERVAL @jours DAY, CAST(@maintenant AS DATETIME))
 WHERE @jours > 0;

COMMIT;

SELECT 'après' AS moment, MIN(created_at) AS premier_publie, MAX(created_at) AS dernier_publie,
       COALESCE(SUM(status = 'upcoming' AND departure_time > @maintenant), 0) AS trajets_a_venir,
       (SELECT SUM(credits) FROM users) AS somme_credits
  FROM carpools;
