-- EcoRidePool : données de test, à charger après schema.sql dans une base vide.
--
-- Tout est fictif. Les numéros 06 39 98 xx xx sont réservés aux œuvres de
-- fiction par l'Arcep, et les plaques contiennent des lettres (I, O, U) que
-- les vraies plaques n'utilisent pas.
--
-- Les dates partent du jour d'exécution : les trajets « à venir » sont toujours
-- dans le futur au moment du chargement, sans dates à corriger à la main.
--
-- Les soldes et les places occupées sont écrits en clair, pas recalculés :
-- checks.sql les compare aux mouvements et aux réservations. Une somme
-- calculée par ce fichier serait juste par construction et ne prouverait rien.
--
-- EN: fictional test data, dates relative to the day it is loaded. Balances and
-- occupied seats are written out, then verified by checks.sql.

SET NAMES utf8mb4;
SET @jour = CURDATE();

-- Tout ou rien : une erreur au milieu ne laisse pas une base à moitié remplie.
START TRANSACTION;

-- ── Comptes ────────────────────────────────────────────────────────────────
-- Mots de passe hachés en bcrypt. Passagers et conducteurs : voir le README.
-- ATTENTION : ces hashes sont publics. En ligne, les comptes admin et employé
-- reçoivent un autre mot de passe AVANT l'ouverture de la base, voir
-- docs/deploiement.md section 9.
-- Admins et employés ne voyagent pas : ni crédits, ni mouvements.
INSERT INTO users
  (id, name, email, password, role, phone_number, license_number, driver_rating, credits, created_at)
VALUES
  (1, 'Claire Fontaine', 'admin1@ecoride.com',
   '$2y$10$XcAcyijKq.lO2lCMPdhtnuYIaitGZ1sfWWxOftkJN7wD2anbrF2M2',
   'admin', '06 39 98 00 01', NULL, NULL, 0, @jour - INTERVAL 45 DAY),
  (2, 'Julien Mercier', 'admin2@ecoride.com',
   '$2y$10$8BIgwWY0DJcc7nKPOhRxiuPntyGg06I8LnD1nCL6VeIa60Htypxd2',
   'admin', '06 39 98 00 02', NULL, NULL, 0, @jour - INTERVAL 45 DAY),
  (3, 'Karim Benali', 'driver1@ecoride.com',
   '$2y$10$1npVnIHW4IkmfEssiCSEvuvMJ61ZVW9NWyc/ndeKI2EZyACwoSFQS',
   'driver', '06 39 98 00 03', 'DRV1001', 5.00, 94, @jour - INTERVAL 40 DAY),
  (4, 'Nadia Toussaint', 'driver2@ecoride.com',
   '$2y$10$Ul40up/armGo7rRE.5qejey56HT3qYZfCjRvhpxPRY/9pt0iVJySS',
   'driver', '06 39 98 00 04', 'DRV1002', 4.00, 28, @jour - INTERVAL 38 DAY),
  (5, 'Sofia Rossi', 'driver3@ecoride.com',
   '$2y$10$qJVTq/Hdp1jYxBnGLK8dOubtRvsE1dOcPBw0d9qNFeK4KS9dXOpWG',
   'driver', '06 39 98 00 05', 'DRV1003', 4.50, 50, @jour - INTERVAL 36 DAY),
  (6, 'Marc Dubois', 'driver4@ecoride.com',
   '$2y$10$GadQqjA1SN2KOt2rZpR/n.bBkZjGuTCcFHUboT7UvJknaJQPV.QZm',
   'driver', '06 39 98 00 06', 'DRV1004', 4.00, 25, @jour - INTERVAL 35 DAY),
  (7, 'Léa Martin', 'user1@ecoride.com',
   '$2y$10$QD3JMJoHNivmMiL63/5LfOawpoKw9tNLpcVaHRFzVqdz1Y7QTqdMi',
   'user', '06 39 98 00 07', NULL, NULL, 34, @jour - INTERVAL 30 DAY),
  (8, 'Hugo Petit', 'user2@ecoride.com',
   '$2y$10$/XRAMVEIKvGOD8IJR77kDuZTzYfrG4lbUg6YEavPmts5jxuRaZMSu',
   'user', '06 39 98 00 08', NULL, NULL, 38, @jour - INTERVAL 30 DAY),
  (9, 'Lucas Noël', 'user3@ecoride.com',
   '$2y$10$jiFT3owvzzCVMnLXvwze2OQ2CT5EoBP4MpsqWKgOiIy3UodVXQwbW',
   'user', '06 39 98 00 09', NULL, NULL, 8, @jour - INTERVAL 28 DAY),
  (10, 'Emma Vidal', 'user4@ecoride.com',
   '$2y$10$tu7j8z.JHL0Zw/n/RxUNNeyIFdl9G/WTAsr7GtBWEK2nfJ7anciC2',
   'user', '06 39 98 00 10', NULL, NULL, 6, @jour - INTERVAL 27 DAY),
  (11, 'Inès Garnier', 'user5@ecoride.com',
   '$2y$10$V5c/nHZoJ577SUZcvBRda.tlUJSz9OkV0YorWLQ99eteX/pRKEEZO',
   'user', '06 39 98 00 11', NULL, NULL, 2, @jour - INTERVAL 26 DAY),
  (12, 'Théo Lambert', 'user6@ecoride.com',
   '$2y$10$2aTBz8EwIAj8zicUeqYGUuyD24mZ3zGahQlFGnjkDew/8YAl8Ol4y',
   'user', '06 39 98 00 12', NULL, NULL, 12, @jour - INTERVAL 25 DAY),
  (13, 'Chloé Roussel', 'user7@ecoride.com',
   '$2y$10$VO2atFp41uuxf4W7AUxK/O50k2oNpnK0o17aRUI1CI1FRs2pB2eum',
   'user', '06 39 98 00 13', NULL, NULL, 10, @jour - INTERVAL 24 DAY),
  (14, 'Yanis Faure', 'user8@ecoride.com',
   '$2y$10$iMIPSKpohZnvqaxNQsiaEO9lSDb6mZYsxEjxCgPxcAohUswUWd4QG',
   'user', '06 39 98 00 14', NULL, NULL, 8, @jour - INTERVAL 22 DAY),
  (15, 'Paul Girard', 'employee1@ecoride.com',
   '$2y$10$rssHR.EUT9y8bEUV9Xz5ROW1udDxOabd/kQ.IX/soEAF9n7XT6ZOu',
   'employee', '06 39 98 00 15', NULL, NULL, 0, @jour - INTERVAL 44 DAY),
  (16, 'Sarah Colin', 'employee2@ecoride.com',
   '$2y$10$0NW9LXTo3tAOlCcpYuzUtesNWEe1kS3bXpiDKeUlhyOiYfOmdaPC.',
   'employee', '06 39 98 00 16', NULL, NULL, 0, @jour - INTERVAL 44 DAY);

-- ── Véhicules ──────────────────────────────────────────────────────────────
INSERT INTO vehicles (id, driver_id, make, model, year, plate, energy_type, seats) VALUES
  (1, 3, 'Renault', 'Zoe',    2021, 'EO-301-ZI', 'electric', 4),
  (2, 4, 'Peugeot', '208',    2020, 'FI-402-PU', 'gasoline', 4),
  (3, 5, 'Toyota',  'Yaris',  2022, 'GO-503-YU', 'hybrid',   4),
  (4, 6, 'Dacia',   'Spring', 2023, 'HU-604-SO', 'electric', 3);

-- ── Demandes pour conduire ─────────────────────────────────────────────────
-- Théo (12) attend une réponse. Chloé (13) a été refusée par Paul (15) : son
-- numéro de permis est effacé, elle peut demander de nouveau.
INSERT INTO driver_applications
  (user_id, license_number, make, model, year, plate, energy_type, seats,
   status, created_at, decided_by, decided_at, decision_reason)
VALUES
  (12, 'FIC12TL0001', 'Renault', 'Megane E-Tech', 2023, 'IU-705-OI', 'electric', 4,
   'pending', @jour - INTERVAL 1 DAY, NULL, NULL, NULL),
  (13, NULL, 'Citroën', 'C3', 2019, 'OI-806-UO', 'gasoline', 8,
   'rejected', @jour - INTERVAL 4 DAY, 15, TIMESTAMP(@jour - INTERVAL 3 DAY, '09:30:00'),
   'Le nombre de places ne correspond pas à ce modèle. Vérifiez la carte grise, puis envoyez une nouvelle demande.');

-- ── Covoiturages ───────────────────────────────────────────────────────────
-- Prix conseillé : distance / 20, arrondi au-dessus, minimum 5. Le conducteur
-- peut demander moins (trajet 4 : 10 au lieu de 12), jamais plus.
INSERT INTO carpools
  (id, driver_id, vehicle_id, pickup_location, dropoff_location, departure_time,
   distance_km, duration_min, price_per_seat, total_seats, occupied_seats, status, created_at)
VALUES
  -- À venir. Le 6 est complet : il ne doit pas apparaître dans la recherche.
  (1, 3, 1, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour + INTERVAL 3 DAY, '08:00:00'),
   465, 315, 24, 3, 1, 'upcoming', @jour - INTERVAL 6 DAY),
  (2, 3, 1, 'Paris Bercy', 'Lyon Part-Dieu', TIMESTAMP(@jour + INTERVAL 30 DAY, '17:00:00'),
   465, 315, 24, 3, 0, 'upcoming', @jour - INTERVAL 6 DAY),
  (3, 4, 2, 'Lyon Perrache', 'Grenoble gare', TIMESTAMP(@jour + INTERVAL 1 DAY, '07:30:00'),
   110, 75, 6, 4, 3, 'upcoming', @jour - INTERVAL 5 DAY),
  (4, 5, 3, 'Paris Porte de la Chapelle', 'Lille Flandres', TIMESTAMP(@jour + INTERVAL 2 DAY, '18:00:00'),
   225, 150, 10, 3, 2, 'upcoming', @jour - INTERVAL 4 DAY),
  (5, 6, 4, 'Paris Porte Maillot', 'Rouen gare', TIMESTAMP(@jour + INTERVAL 20 DAY, '09:00:00'),
   135, 105, 7, 3, 0, 'upcoming', @jour - INTERVAL 3 DAY),
  (6, 5, 3, 'Nantes gare', 'Rennes gare', TIMESTAMP(@jour + INTERVAL 6 DAY, '10:00:00'),
   110, 80, 6, 1, 1, 'upcoming', @jour - INTERVAL 3 DAY),
  (7, 4, 2, 'Bordeaux Saint-Jean', 'Toulouse Matabiau', TIMESTAMP(@jour + INTERVAL 45 DAY, '14:00:00'),
   245, 155, 13, 3, 0, 'upcoming', @jour - INTERVAL 2 DAY),
  -- En cours : parti il y a une demi-heure.
  (8, 6, 4, 'Rouen gare', 'Le Havre gare', NOW() - INTERVAL 30 MINUTE,
   90, 65, 5, 3, 1, 'in progress', @jour - INTERVAL 2 DAY),
  -- Terminés.
  (9, 3, 1, 'Paris Bercy', 'Lyon Part-Dieu', TIMESTAMP(@jour - INTERVAL 20 DAY, '08:00:00'),
   465, 315, 24, 3, 2, 'completed', @jour - INTERVAL 25 DAY),
  (10, 3, 1, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour - INTERVAL 18 DAY, '16:00:00'),
   465, 315, 24, 3, 1, 'completed', @jour - INTERVAL 25 DAY),
  (11, 4, 2, 'Lyon Perrache', 'Grenoble gare', TIMESTAMP(@jour - INTERVAL 15 DAY, '07:30:00'),
   110, 75, 6, 4, 2, 'completed', @jour - INTERVAL 19 DAY),
  (12, 5, 3, 'Paris Porte de la Chapelle', 'Lille Flandres', TIMESTAMP(@jour - INTERVAL 12 DAY, '18:00:00'),
   225, 150, 12, 3, 2, 'completed', @jour - INTERVAL 16 DAY),
  (13, 6, 4, 'Paris Porte Maillot', 'Rouen gare', TIMESTAMP(@jour - INTERVAL 10 DAY, '09:00:00'),
   135, 105, 7, 3, 3, 'completed', @jour - INTERVAL 14 DAY),
  -- Un signalement ouvert, un litige résolu, un trajet annulé par son conducteur.
  (14, 4, 2, 'Grenoble gare', 'Lyon Perrache', TIMESTAMP(@jour - INTERVAL 13 DAY, '18:30:00'),
   110, 75, 6, 4, 1, 'disputed', @jour - INTERVAL 19 DAY),
  (15, 5, 3, 'Lille Flandres', 'Paris Porte de la Chapelle', TIMESTAMP(@jour - INTERVAL 9 DAY, '17:00:00'),
   225, 150, 12, 3, 1, 'resolved', @jour - INTERVAL 16 DAY),
  (16, 6, 4, 'Rouen gare', 'Paris Porte Maillot', TIMESTAMP(@jour - INTERVAL 5 DAY, '18:00:00'),
   135, 105, 7, 3, 0, 'canceled', @jour - INTERVAL 14 DAY),
  -- Arrivés : le 17 attend la réponse d'une passagère sur deux, le 18 n'a pas de
  -- réponse depuis plus de 7 jours, le 19 a été remboursé par un employé.
  (17, 3, 1, 'Lyon Part-Dieu', 'Dijon gare', TIMESTAMP(@jour - INTERVAL 1 DAY, '09:00:00'),
   195, 125, 10, 3, 3, 'completed', @jour - INTERVAL 7 DAY),
  (18, 6, 4, 'Paris Porte Maillot', 'Évreux gare', TIMESTAMP(@jour - INTERVAL 11 DAY, '08:30:00'),
   100, 75, 5, 3, 1, 'completed', @jour - INTERVAL 15 DAY),
  (19, 5, 3, 'Rennes gare', 'Nantes gare', TIMESTAMP(@jour - INTERVAL 7 DAY, '10:00:00'),
   110, 80, 6, 3, 1, 'resolved', @jour - INTERVAL 10 DAY);

-- ── Réservations ───────────────────────────────────────────────────────────
-- Départ, arrivée, conducteur et prix sont recopiés du trajet par la jointure :
-- impossible de se tromper en les réécrivant. La commission vaut 2 par place.
INSERT INTO ride_requests
  (id, passenger_id, driver_id, carpool_id, pickup_location, dropoff_location,
   passenger_count, price_per_seat, commission, status, created_at, completed_at)
SELECT r.id, r.passenger_id, c.driver_id, c.id, c.pickup_location, c.dropoff_location,
       r.places, c.price_per_seat, r.places * 2, r.statut,
       @jour - INTERVAL r.jours DAY,
       CASE WHEN c.status IN ('completed', 'disputed', 'resolved')
            THEN c.departure_time + INTERVAL c.duration_min MINUTE END
  FROM (
    --     réservation      passager            trajet           places       statut                  faite il y a (jours)
    SELECT 1 AS id,  7 AS passenger_id,  9 AS carpool_id, 1 AS places, 'completed' AS statut, 23 AS jours
    UNION ALL SELECT  2,  8,  9, 1, 'completed', 22
    UNION ALL SELECT  3,  7, 10, 1, 'completed', 21
    UNION ALL SELECT  4,  9, 11, 1, 'completed', 17
    UNION ALL SELECT  5, 11, 11, 1, 'completed', 16
    UNION ALL SELECT  6, 10, 12, 1, 'completed', 14
    UNION ALL SELECT  7, 12, 12, 1, 'completed', 14
    UNION ALL SELECT  8,  9, 14, 1, 'disputed',  14
    UNION ALL SELECT  9, 13, 13, 2, 'completed', 12
    UNION ALL SELECT 10, 14, 13, 1, 'completed', 11
    UNION ALL SELECT 11, 10, 15, 1, 'completed', 11
    UNION ALL SELECT 12, 13, 16, 1, 'canceled',   8
    UNION ALL SELECT 13,  8,  1, 1, 'accepted',   4
    UNION ALL SELECT 14, 11,  3, 2, 'accepted',   4
    UNION ALL SELECT 15, 12,  3, 1, 'accepted',   3
    UNION ALL SELECT 16,  9,  3, 1, 'canceled',   3
    UNION ALL SELECT 17, 10,  4, 1, 'accepted',   2
    UNION ALL SELECT 18, 13,  6, 1, 'accepted',   2
    UNION ALL SELECT 19, 14,  8, 1, 'accepted',   1
    UNION ALL SELECT 20,  7, 17, 2, 'accepted',   6
    UNION ALL SELECT 21,  8, 17, 1, 'completed',  5
    UNION ALL SELECT 22,  8, 18, 1, 'accepted',  14
    UNION ALL SELECT 23, 12, 19, 1, 'refunded',   8
    -- Marc (6) est conducteur : il voyage ici avec Sofia (5).
    UNION ALL SELECT 24,  6,  4, 1, 'accepted',   1
  ) AS r
  JOIN carpools c ON c.id = r.carpool_id;

-- Signalements : le 8 attend un employé, les 11 et 23 sont tranchés, un dans
-- chaque sens.
UPDATE ride_requests SET report_comment = 'Le conducteur est arrivé avec une heure de retard, j''ai manqué ma correspondance.'
 WHERE id = 8;
UPDATE ride_requests SET report_comment = 'La voiture était en panne de chauffage pendant tout le trajet.',
       decided_by = 15, decided_at = TIMESTAMP(@jour - INTERVAL 6 DAY, '10:00:00')
 WHERE id = 11;
UPDATE ride_requests SET report_comment = 'Le conducteur m''a déposé à 20 km de la gare prévue.',
       decided_by = 16, decided_at = TIMESTAMP(@jour - INTERVAL 4 DAY, '11:00:00')
 WHERE id = 23;

-- ── Avis ───────────────────────────────────────────────────────────────────
-- La réservation 3 est terminée mais reste sans avis, pour
-- pouvoir en écrire un pendant la démonstration (compte user1). La 20 attend
-- sa validation, pour le même compte.
INSERT INTO ride_reviews (ride_request_id, reviewer_id, target_id, rating, comment, status, created_at) VALUES
  (1,   7, 3, 5, 'Conducteur ponctuel, voiture très silencieuse.',             'approved', @jour - INTERVAL 19 DAY),
  (2,   8, 3, 4, 'Bon trajet, une pause un peu longue pour la recharge.',      'pending',  @jour - INTERVAL 1 DAY),
  (4,   9, 4, 4, 'Conduite souple et bonne ambiance.',                         'approved', @jour - INTERVAL 14 DAY),
  (5,  11, 4, 5, 'Arrivée à l''heure, je recommande.',                         'pending',  @jour - INTERVAL 1 DAY),
  (6,  10, 5, 5, 'Très agréable, point de rendez-vous facile à trouver.',      'approved', @jour - INTERVAL 11 DAY),
  (7,  12, 5, 4, 'Trajet confortable malgré les bouchons.',                    'approved', @jour - INTERVAL 11 DAY),
  (9,  13, 6, 4, 'Petite voiture, mais assez de place pour nos sacs.',         'approved', @jour - INTERVAL 9 DAY),
  (10, 14, 6, 1, 'Message publicitaire sans rapport avec le trajet.',          'rejected', @jour - INTERVAL 9 DAY);

-- ── Mouvements de crédits ──────────────────────────────────────────────────
-- Inscription : 20 crédits pour chaque passager et conducteur.
INSERT INTO credit_movements (user_id, type, amount, created_at)
SELECT id, 'signup', 20, created_at FROM users WHERE role IN ('user', 'driver');

-- Kilomètres offerts (80, une seule fois) et recharges simulées (10, 20 ou 50).
INSERT INTO credit_movements (user_id, type, amount, created_at) VALUES
  (7,  'free_km', 80, @jour - INTERVAL 24 DAY),
  (8,  'free_km', 80, @jour - INTERVAL 24 DAY),
  (10, 'topup',   20, @jour - INTERVAL 13 DAY),
  (12, 'topup',   10, @jour - INTERVAL 5 DAY),
  (13, 'topup',   10, @jour - INTERVAL 9 DAY);

-- Réservation : le passager paie tout de suite, même si elle est annulée après.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at)
SELECT passenger_id, id, 'booking', -(passenger_count * CAST(price_per_seat AS SIGNED)), created_at
  FROM ride_requests;

-- Annulation : remboursement complet.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at) VALUES
  (13, 12, 'refund', 7, @jour - INTERVAL 6 DAY),
  (9,  16, 'refund', 6, @jour - INTERVAL 2 DAY),
  -- Décision d'un employé après un signalement.
  (12, 23, 'refund', 6, TIMESTAMP(@jour - INTERVAL 4 DAY, '11:00:00'));

-- Paiement, quand le passager valide ou qu'un employé décide : le conducteur
-- reçoit le prix moins la commission, la plateforme (user_id NULL) reçoit la
-- commission. Rien pour une réservation signalée ou sans réponse.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at)
SELECT driver_id, id, 'earning', passenger_count * price_per_seat - commission,
       COALESCE(decided_at, completed_at)
  FROM ride_requests WHERE status = 'completed';

INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at)
SELECT NULL, id, 'commission', commission, COALESCE(decided_at, completed_at)
  FROM ride_requests WHERE status = 'completed';

-- Bonus éco : 1 crédit rendu par tranche entière de 20 crédits payés pour une
-- réservation en voiture électrique. Léa (7) : deux réservations à 24, donc 1
-- et 1. Hugo (8) : 24, donc 1. Chloé (13), 14, et Yanis (14), 7 : rien.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at) VALUES
  (7,    1, 'eco_bonus',  1, TIMESTAMP(@jour - INTERVAL 20 DAY, '13:15:00')),
  (NULL, 1, 'eco_bonus', -1, TIMESTAMP(@jour - INTERVAL 20 DAY, '13:15:00')),
  (8,    2, 'eco_bonus',  1, TIMESTAMP(@jour - INTERVAL 20 DAY, '13:15:00')),
  (NULL, 2, 'eco_bonus', -1, TIMESTAMP(@jour - INTERVAL 20 DAY, '13:15:00')),
  (7,    3, 'eco_bonus',  1, TIMESTAMP(@jour - INTERVAL 18 DAY, '21:15:00')),
  (NULL, 3, 'eco_bonus', -1, TIMESTAMP(@jour - INTERVAL 18 DAY, '21:15:00'));

COMMIT;
