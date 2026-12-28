-- EcoRidePool : contrôles de cohérence. Lecture seule, sans effet sur la base.
--
-- Chaque ligne compte des anomalies : 0 partout = base cohérente. À lancer
-- après le chargement des données, après une restauration, et en ligne.
--
-- Pourquoi en plus des contraintes : une contrainte ne regarde qu'une ligne.
-- « Le solde est la somme des mouvements » compare deux tables. Et TiDB ignore
-- les CHECK tant que tidb_enable_check_constraint vaut OFF : la deuxième
-- partie refait donc ces contrôles par une simple lecture.
--
-- EN: read-only consistency checks. Every row counts anomalies, 0 is expected.

SET NAMES utf8mb4;

-- ── 1. Règles entre plusieurs lignes ou plusieurs tables ───────────────────
SELECT 'solde différent de la somme des mouvements' AS controle, COUNT(*) AS anomalies
  FROM (SELECT u.id
          FROM users u LEFT JOIN credit_movements m ON m.user_id = u.id
         GROUP BY u.id, u.credits
        HAVING u.credits <> COALESCE(SUM(m.amount), 0)) t
UNION ALL
SELECT 'solde passé sous zéro dans l''historique', COUNT(*)
  FROM (SELECT SUM(amount) OVER (PARTITION BY user_id ORDER BY created_at, id) AS solde
          FROM credit_movements WHERE user_id IS NOT NULL) t
 WHERE solde < 0
UNION ALL
SELECT 'places occupées différentes des réservations actives', COUNT(*)
  FROM (SELECT c.id
          FROM carpools c
          LEFT JOIN ride_requests r ON r.carpool_id = c.id AND r.status <> 'canceled'
         GROUP BY c.id, c.occupied_seats
        HAVING c.occupied_seats <> COALESCE(SUM(r.passenger_count), 0)) t
UNION ALL
-- Payée, annulée ou remboursée : tout ce que le passager a versé est réparti.
SELECT 'réservation close mal équilibrée (mouvements différents de 0)', COUNT(*)
  FROM (SELECT r.id
          FROM ride_requests r LEFT JOIN credit_movements m ON m.ride_request_id = r.id
         WHERE r.status IN ('completed', 'canceled', 'refunded')
         GROUP BY r.id
        HAVING COALESCE(SUM(m.amount), 0) <> 0 OR COUNT(m.id) = 0) t
UNION ALL
-- À venir, à valider ou signalée : les crédits du passager sont retenus.
SELECT 'crédits retenus différents du prix payé', COUNT(*)
  FROM (SELECT r.id
          FROM ride_requests r LEFT JOIN credit_movements m ON m.ride_request_id = r.id
         WHERE r.status IN ('accepted', 'disputed')
         GROUP BY r.id, r.passenger_count, r.price_per_seat
        HAVING COALESCE(SUM(m.amount), 0) + r.passenger_count * r.price_per_seat <> 0) t
UNION ALL
SELECT 'conducteur payé deux fois, ou sans réservation terminée', COUNT(*)
  FROM (SELECT r.id
          FROM ride_requests r
          LEFT JOIN credit_movements m ON m.ride_request_id = r.id AND m.type = 'earning'
         GROUP BY r.id, r.status
        HAVING COUNT(m.id) <> CASE WHEN r.status = 'completed' THEN 1 ELSE 0 END) t
UNION ALL
SELECT 'commission différente de 2 crédits par place', COUNT(*)
  FROM ride_requests WHERE commission <> passenger_count * 2
UNION ALL
SELECT 'prix au-dessus du prix conseillé', COUNT(*)
  FROM carpools
 WHERE distance_km IS NOT NULL AND price_per_seat > GREATEST(5, CEIL(distance_km / 20))
UNION ALL
-- Une réservation annulée garde le départ et l'arrivée de son époque : le
-- conducteur a pu modifier le trajet depuis.
SELECT 'réservation dont le conducteur ou le trajet recopié diffère', COUNT(*)
  FROM ride_requests r JOIN carpools c ON c.id = r.carpool_id
 WHERE r.driver_id <> c.driver_id
    OR (r.status <> 'canceled' AND (r.pickup_location <> c.pickup_location
                                 OR r.dropoff_location <> c.dropoff_location))
UNION ALL
SELECT 'statuts du trajet et de la réservation incompatibles', COUNT(*)
  FROM ride_requests r JOIN carpools c ON c.id = r.carpool_id
 WHERE (r.status = 'accepted' AND c.status = 'canceled')
    OR (r.status IN ('completed', 'refunded') AND c.status NOT IN ('completed', 'disputed', 'resolved'))
    OR (r.status = 'disputed' AND c.status <> 'disputed')
UNION ALL
SELECT 'trajet en litige sans signalement ouvert', COUNT(*)
  FROM carpools c
 WHERE c.status = 'disputed'
   AND NOT EXISTS (SELECT 1 FROM ride_requests r WHERE r.carpool_id = c.id AND r.status = 'disputed')
UNION ALL
SELECT 'trajet résolu sans signalement tranché', COUNT(*)
  FROM carpools c
 WHERE c.status = 'resolved'
   AND NOT EXISTS (SELECT 1 FROM ride_requests r
                    WHERE r.carpool_id = c.id AND r.report_comment IS NOT NULL AND r.decided_at IS NOT NULL)
UNION ALL
SELECT 'signalement sans commentaire, ou décision incohérente', COUNT(*)
  FROM ride_requests
 WHERE (status = 'disputed' AND (report_comment IS NULL OR decided_at IS NOT NULL))
    OR (status = 'refunded' AND decided_at IS NULL)
    OR (status = 'completed' AND report_comment IS NOT NULL AND decided_at IS NULL)
    OR (status IN ('accepted', 'canceled') AND (report_comment IS NOT NULL OR decided_at IS NOT NULL))
    OR (decided_by IS NOT NULL AND decided_at IS NULL)
UNION ALL
SELECT 'trajet avec le véhicule d''un autre conducteur', COUNT(*)
  FROM carpools c JOIN vehicles v ON v.id = c.vehicle_id
 WHERE v.driver_id <> c.driver_id
UNION ALL
SELECT 'trajet publié par un compte non conducteur', COUNT(*)
  FROM carpools c JOIN users u ON u.id = c.driver_id
 WHERE u.role <> 'driver'
UNION ALL
SELECT 'avis dont l''auteur ou la cible ne vient pas de la réservation', COUNT(*)
  FROM ride_reviews a JOIN ride_requests r ON r.id = a.ride_request_id
 WHERE a.reviewer_id <> r.passenger_id OR a.target_id <> r.driver_id
UNION ALL
SELECT 'note du conducteur différente de la moyenne des avis approuvés', COUNT(*)
  FROM (SELECT u.id
          FROM users u
          LEFT JOIN ride_reviews a ON a.target_id = u.id AND a.status = 'approved'
         GROUP BY u.id, u.driver_rating
        HAVING COALESCE(u.driver_rating, 0) <> COALESCE(ROUND(AVG(a.rating), 2), 0)) t
UNION ALL
SELECT 'demande conducteur décidée par le demandeur lui-même', COUNT(*)
  FROM driver_applications WHERE decided_by = user_id
UNION ALL
SELECT 'demande acceptée sans date d''engagement dans le compte', COUNT(*)
  FROM driver_applications a JOIN users u ON u.id = a.user_id
 WHERE a.status = 'approved' AND u.driver_commitment_at IS NULL
UNION ALL
SELECT 'heure d''arrivée absente, ou écrite avant l''arrivée', COUNT(*)
  FROM ride_requests r JOIN carpools c ON c.id = r.carpool_id
 WHERE r.status <> 'canceled'
   AND (c.status IN ('completed', 'disputed', 'resolved')) <> (r.completed_at IS NOT NULL)
UNION ALL
SELECT 'cadeau ou recharge d''un montant inconnu', COUNT(*)
  FROM credit_movements
 WHERE (type = 'signup' AND amount <> 20) OR (type = 'free_km' AND amount <> 80)
    OR (type = 'topup' AND amount NOT IN (10, 20, 50))
UNION ALL
-- 1 crédit par tranche entière de 20, en électrique, au plus la commission. Un
-- bonus versé avant cette limite est accepté : la partie 4 le compte à part.
SELECT 'bonus éco absent, en trop, ou d''un montant faux', COUNT(*)
  FROM (SELECT r.id
          FROM ride_requests r
          JOIN carpools c ON c.id = r.carpool_id
          JOIN vehicles v ON v.id = c.vehicle_id
          LEFT JOIN credit_movements m ON m.ride_request_id = r.id
                                      AND m.type = 'eco_bonus' AND m.user_id IS NOT NULL
         GROUP BY r.id, r.status, r.passenger_count, r.price_per_seat, r.commission, v.energy_type
        HAVING COALESCE(SUM(m.amount), 0) NOT IN (
                 CASE WHEN r.status = 'completed' AND v.energy_type = 'electric'
                      THEN LEAST(FLOOR(r.passenger_count * r.price_per_seat / 20), r.commission) ELSE 0 END,
                 CASE WHEN r.status = 'completed' AND v.energy_type = 'electric'
                      THEN FLOOR(r.passenger_count * r.price_per_seat / 20) ELSE 0 END)) t
UNION ALL
SELECT 'conducteur passager de son propre trajet', COUNT(*)
  FROM ride_requests WHERE passenger_id = driver_id
UNION ALL
SELECT 'avis sur une réservation non terminée', COUNT(*)
  FROM ride_reviews a JOIN ride_requests r ON r.id = a.ride_request_id
 WHERE r.status <> 'completed'
UNION ALL
-- Places et horaires : seuls les trajets à venir et en cours comptent, comme sur le site.
SELECT 'trajet avec plus de places que sa voiture', COUNT(*)
  FROM carpools c JOIN vehicles v ON v.id = c.vehicle_id
 WHERE c.status IN ('upcoming', 'in progress') AND c.total_seats > v.seats
UNION ALL
-- Même règle que Carpool::findOverlap : chacun part avant l'arrivée de l'autre.
SELECT 'personne dans deux trajets en même temps', COUNT(*)
  FROM (SELECT driver_id AS personne, id, departure_time, duration_min
          FROM carpools WHERE status IN ('upcoming', 'in progress')
        UNION ALL
        SELECT r.passenger_id, c.id, c.departure_time, c.duration_min
          FROM ride_requests r JOIN carpools c ON c.id = r.carpool_id
         WHERE r.status = 'accepted' AND c.status IN ('upcoming', 'in progress')) a
  JOIN (SELECT driver_id AS personne, id, departure_time, duration_min
          FROM carpools WHERE status IN ('upcoming', 'in progress')
        UNION ALL
        SELECT r.passenger_id, c.id, c.departure_time, c.duration_min
          FROM ride_requests r JOIN carpools c ON c.id = r.carpool_id
         WHERE r.status = 'accepted' AND c.status IN ('upcoming', 'in progress')) b
    ON b.personne = a.personne AND b.id > a.id
   AND a.departure_time < b.departure_time + INTERVAL COALESCE(b.duration_min, 1) MINUTE
   AND b.departure_time < a.departure_time + INTERVAL COALESCE(a.duration_min, 1) MINUTE
UNION ALL
-- Inscription, publication, réservation, arrivée, paiement, avis. Le départ n'est pas
-- comparé : il est à l'heure de Paris, les autres dates à l'heure de la base.
SELECT 'dates dans le désordre',
       (SELECT COUNT(*) FROM carpools c JOIN users u ON u.id = c.driver_id
         WHERE c.created_at < u.created_at)
     + (SELECT COUNT(*) FROM ride_requests r JOIN carpools c ON c.id = r.carpool_id
                                             JOIN users u ON u.id = r.passenger_id
         WHERE r.created_at < c.created_at OR r.created_at < u.created_at
            OR r.completed_at < r.created_at OR r.decided_at < r.completed_at)
     + (SELECT COUNT(*) FROM credit_movements m JOIN ride_requests r ON r.id = m.ride_request_id
         WHERE m.type = 'earning' AND m.created_at < r.completed_at)
     + (SELECT COUNT(*) FROM ride_reviews a JOIN credit_movements m ON m.ride_request_id = a.ride_request_id
         WHERE m.type = 'earning' AND a.created_at < m.created_at)
     + (SELECT COUNT(*) FROM driver_applications WHERE decided_at < created_at);

-- ── 2. Ce que garantissent les contraintes (utile si TiDB les ignore) ──────
SELECT 'lien vers une ligne absente' AS controle,
       (SELECT COUNT(*) FROM vehicles v LEFT JOIN users u ON u.id = v.driver_id WHERE u.id IS NULL)
     + (SELECT COUNT(*) FROM carpools c LEFT JOIN users u ON u.id = c.driver_id
                                        LEFT JOIN vehicles v ON v.id = c.vehicle_id
         WHERE u.id IS NULL OR v.id IS NULL)
     + (SELECT COUNT(*) FROM ride_requests r LEFT JOIN users p ON p.id = r.passenger_id
                                             LEFT JOIN users d ON d.id = r.driver_id
                                             LEFT JOIN carpools c ON c.id = r.carpool_id
                                             LEFT JOIN users e ON e.id = r.decided_by
         WHERE p.id IS NULL OR d.id IS NULL OR c.id IS NULL
            OR (r.decided_by IS NOT NULL AND e.id IS NULL))
     + (SELECT COUNT(*) FROM ride_reviews a LEFT JOIN ride_requests r ON r.id = a.ride_request_id
                                            LEFT JOIN users u ON u.id = a.reviewer_id
                                            LEFT JOIN users t ON t.id = a.target_id
         WHERE r.id IS NULL OR u.id IS NULL OR t.id IS NULL)
     + (SELECT COUNT(*) FROM credit_movements m LEFT JOIN users u ON u.id = m.user_id
                                                LEFT JOIN ride_requests r ON r.id = m.ride_request_id
         WHERE (m.user_id IS NOT NULL AND u.id IS NULL)
            OR (m.ride_request_id IS NOT NULL AND r.id IS NULL))
     + (SELECT COUNT(*) FROM driver_applications a LEFT JOIN users u ON u.id = a.user_id
                                                   LEFT JOIN users e ON e.id = a.decided_by
         WHERE u.id IS NULL OR (a.decided_by IS NOT NULL AND e.id IS NULL)) AS anomalies
UNION ALL
SELECT 'places ou prix d''un trajet hors limites', COUNT(*)
  FROM carpools
 WHERE occupied_seats > total_seats OR total_seats NOT BETWEEN 1 AND 8
    OR price_per_seat < 5 OR distance_km = 0 OR duration_min = 0
UNION ALL
SELECT 'places ou prix d''une réservation hors limites', COUNT(*)
  FROM ride_requests WHERE passenger_count NOT BETWEEN 1 AND 8 OR price_per_seat < 5
UNION ALL
SELECT 'véhicule avec un nombre de places hors limites', COUNT(*)
  FROM vehicles WHERE seats NOT BETWEEN 1 AND 8
UNION ALL
SELECT 'plusieurs demandes en attente pour un même compte', COUNT(*)
  FROM (SELECT user_id FROM driver_applications WHERE status = 'pending'
         GROUP BY user_id HAVING COUNT(*) > 1) t
UNION ALL
SELECT 'demande conducteur avec une décision ou un motif incohérent', COUNT(*)
  FROM driver_applications
 WHERE (status = 'pending') <> (decided_by IS NULL)
    OR (status = 'pending') <> (decided_at IS NULL)
    OR (status = 'rejected') <> (decision_reason IS NOT NULL)
    OR seats NOT BETWEEN 1 AND 8
UNION ALL
SELECT 'note hors de 1 à 5', (SELECT COUNT(*) FROM ride_reviews WHERE rating NOT BETWEEN 1 AND 5)
                           + (SELECT COUNT(*) FROM users WHERE driver_rating NOT BETWEEN 1 AND 5)
UNION ALL
SELECT 'mouvement de signe, de titulaire ou de lien incorrect', COUNT(*)
  FROM credit_movements
 WHERE NOT ((type = 'booking' AND amount < 0)
         OR (type = 'eco_bonus' AND user_id IS NOT NULL AND amount > 0)
         OR (type = 'eco_bonus' AND user_id IS NULL AND amount < 0)
         OR (type NOT IN ('booking', 'eco_bonus') AND amount > 0))
    OR (type <> 'eco_bonus' AND (type = 'commission') <> (user_id IS NULL))
    OR (type IN ('signup', 'free_km', 'topup')) <> (ride_request_id IS NULL);

-- ── 3. Les totaux de la plateforme, pour lecture ───────────────────────────
-- Les crédits distribués ou rechargés sont soit sur un compte, soit chez la
-- plateforme, soit retenus sur une réservation à venir, en cours, à valider ou
-- signalée. Reste = 0.
SELECT SUM(CASE WHEN type = 'commission' THEN amount ELSE 0 END)                       AS commissions,
       SUM(CASE WHEN type = 'eco_bonus' AND user_id IS NULL THEN -amount ELSE 0 END)   AS bonus_rendus,
       SUM(CASE WHEN user_id IS NULL THEN amount ELSE 0 END)                           AS resultat_net,
       SUM(CASE WHEN type IN ('signup', 'free_km') THEN amount ELSE 0 END)             AS credits_offerts,
       SUM(CASE WHEN type = 'topup' THEN amount ELSE 0 END)                            AS credits_recharges,
       SUM(CASE WHEN type IN ('signup', 'free_km', 'topup') THEN amount ELSE 0 END)
         - (SELECT COALESCE(SUM(credits), 0) FROM users)
         - SUM(CASE WHEN user_id IS NULL THEN amount ELSE 0 END)
         - (SELECT COALESCE(SUM(passenger_count * price_per_seat), 0)
              FROM ride_requests WHERE status IN ('accepted', 'disputed'))             AS reste
  FROM credit_movements;

-- ── 4. Pour information, pas une anomalie ──────────────────────────────────
-- Depuis le 23 décembre 2026, un bonus ne dépasse plus la commission de sa
-- réservation (CreditRules::ecoBonus). Un bonus versé avant, pour une place à 60
-- crédits ou plus, peut la dépasser : il reste, un mouvement ne se modifie pas.
SELECT 'bonus versé au-dessus de la commission (ancienne règle)' AS information, COUNT(*) AS lignes
  FROM credit_movements m JOIN ride_requests r ON r.id = m.ride_request_id
 WHERE m.type = 'eco_bonus' AND m.user_id IS NOT NULL AND m.amount > r.commission;
