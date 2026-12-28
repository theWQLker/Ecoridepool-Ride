-- EcoRidePool : données de démonstration, à charger après seed.sql.
--
-- seed.sql suffit pour essayer chaque fonction. Ce fichier ajoute de quoi
-- montrer le site au jury : 45 comptes, 80 trajets et 50 avis en tout.
--
-- Deux sortes de lignes :
--   1. celles qui montrent une règle (comptes, Lyon – Paris, cas limites,
--      litiges, annulations) : chacune a sa raison, écrite à côté ;
--   2. celles qui remplissent les écrans (autres villes, historique) : une
--      raison par petit groupe.
-- Le tableau des comptes et des raisons : docs/technique/donnees-demo.md.
--
-- Les règles de seed.sql valent aussi ici : tout est fictif, les dates partent du
-- jour de chargement, les soldes, notes et places sont écrits en clair puis
-- comparés par checks.sql. Les adresses en @example.com n'existent pas : ce domaine
-- est réservé aux exemples.
--
-- Aucun compte, solde, trajet ou avis de seed.sql ne change : les nouveaux
-- comptes ne voyagent qu'entre eux. Une exception, juste après : une date.
--
-- EN: demo data, loaded after seed.sql. Every row that shows a rule has its reason
-- next to it. Balances, ratings and seats are written out, then checked.

SET NAMES utf8mb4;
SET @jour = CURDATE();

-- Tout ou rien, comme seed.sql.
START TRANSACTION;

-- ── Équipe de seed.sql ─────────────────────────────────────────────────────
-- Les premiers inscrits d'ici ont 57 jours. L'équipe du site était là avant eux.
UPDATE users SET created_at = @jour - INTERVAL 70 DAY WHERE id IN (1, 2);
UPDATE users SET created_at = @jour - INTERVAL 68 DAY WHERE id IN (15, 16);

-- ── Conducteurs ────────────────────────────────────────────────────────────
-- Mot de passe : celui des passagers dans le README, avec un hash par compte.
-- Inscrits directement comme conducteurs : l'engagement a la date d'inscription.
INSERT INTO users
  (id, name, email, password, role, phone_number, driver_commitment_at,
   driver_rating, credits, created_at)
VALUES
  -- Chère, mais écologique et bien notée.
  (17, 'Camille Renaud', 'camille.renaud@example.com',
   '$2y$10$.1YimpnAXFgT5MJyrRS5qe3K2D47EMahsgkNWCXwSlJCz9ztQVt3q',
   'driver', '06 39 98 00 17', @jour - INTERVAL 57 DAY, 4.50, 117, @jour - INTERVAL 57 DAY),
  -- Le moins cher, note moyenne.
  (18, 'Mehdi Cherif', 'mehdi.cherif@example.com',
   '$2y$10$7etmC7wx27qdEqL3AmAmaumGZ04lZ9IO8eZ1Z/n2FH8Hf856FIkqi',
   'driver', '06 39 98 00 18', @jour - INTERVAL 56 DAY, 3.00, 76, @jour - INTERVAL 56 DAY),
  -- Passe les quatre filtres de la recherche ensemble.
  (19, 'Élodie Marchand', 'elodie.marchand@example.com',
   '$2y$10$uAag4m.uLXCcKQ2IoicVNOiqEc.utzeU6sS4mBmuSjnDtQ4HH2sIC',
   'driver', '06 39 98 00 19', @jour - INTERVAL 52 DAY, 4.00, 136, @jour - INTERVAL 52 DAY),
  -- Rapide mais mal noté : la note minimale le fait disparaître.
  (20, 'Thomas Barbier', 'thomas.barbier@example.com',
   '$2y$10$DIRoF.DgRKPd0wApoJnI.e4SkwqQpEsoRjx8Q30S8AM3gp34eNS/K',
   'driver', '06 39 98 00 20', @jour - INTERVAL 49 DAY, 2.00, 77, @jour - INTERVAL 49 DAY),
  -- La meilleure note, mais trop chère et trop longue pour deux filtres.
  (21, 'Aïcha Diallo', 'aicha.diallo@example.com',
   '$2y$10$LZXcyZK5d51EEoIn9v3C7u1WPkT5ZEgSRx5TmT5HWYI9PJWuFX2i.',
   'driver', '06 39 98 00 21', @jour - INTERVAL 40 DAY, 5.00, 132, @jour - INTERVAL 40 DAY),
  -- Nouveau, sans avis : la note minimale l'écarte aussi. Il a payé un trajet (12).
  (22, 'Nicolas Perrin', 'nicolas.perrin@example.com',
   '$2y$10$jJFAK1OtqGyUxGRxH.EHJuRMoT2ZmMJuKAycsyh3jeA.aFPogVXXW',
   'driver', '06 39 98 00 22', @jour - INTERVAL 8 DAY, NULL, 8, @jour - INTERVAL 8 DAY),
  -- Annule un trajet réservé : son passager est remboursé en entier.
  (23, 'Julie Carpentier', 'julie.carpentier@example.com',
   '$2y$10$MoRUrAmjGx7MqvAHfxe3i.mGu.ZFkgaL.UOJ0Yt87c2Ac2bjpxei6',
   'driver', '06 39 98 00 23', @jour - INTERVAL 41 DAY, 4.00, 52, @jour - INTERVAL 41 DAY),
  -- A un litige ouvert : l'employé a un dossier à trancher.
  (24, 'Romain Gaudry', 'romain.gaudry@example.com',
   '$2y$10$8cuoXjYPsx5XIs8dZB1OXe3Yyzi3KOLhX1tS/0AY1ErCJVPlndy8q',
   'driver', '06 39 98 00 24', @jour - INTERVAL 37 DAY, 3.50, 33, @jour - INTERVAL 37 DAY),
  -- Deux voitures sur un seul compte.
  (25, 'Samira Haddad', 'samira.haddad@example.com',
   '$2y$10$jP.B28DinZwlvWE6vyQ2auGJmK0Byy5M2FiVQe9Ce0IR8Z2aM5NW2',
   'driver', '06 39 98 00 25', @jour - INTERVAL 44 DAY, 4.50, 43, @jour - INTERVAL 44 DAY),
  -- Un trajet complet, un trajet avec une seule place, et un voyage comme passager.
  (26, 'Vincent Morel', 'vincent.morel@example.com',
   '$2y$10$LGpmGufdc15muG2JR21tdOgZVxlksYVtgohBvDGI.AgDHgfmIL4uC',
   'driver', '06 39 98 00 26', @jour - INTERVAL 46 DAY, 4.00, 86, @jour - INTERVAL 46 DAY);

-- ── Passagers, et une employée ─────────────────────────────────────────────
INSERT INTO users
  (id, name, email, password, role, phone_number, suspended, credits, created_at)
VALUES
  -- Suspendue : la connexion est refusée.
  (27, 'Manon Lefort', 'manon.lefort@example.com',
   '$2y$10$TZVWfzwBxcSHG82zQl6MUuDWX26Y42JA9Mj3voD7FyiPs2l4cOVau',
   'user', '06 39 98 00 27', 1, 5, @jour - INTERVAL 54 DAY),
  -- 0 crédit : toute réservation est refusée.
  (28, 'Adrien Colas', 'adrien.colas@example.com',
   '$2y$10$YQvJypZHhv6.iqTs2KyMOOUJuJpgq/oECq7jVVnwwSRGKS/0D6mVe',
   'user', '06 39 98 00 28', 0, 0, @jour - INTERVAL 46 DAY),
  -- 23 crédits : refusée pour un trajet à 24, acceptée pour un trajet à 22.
  (29, 'Pauline Renard', 'pauline.renard@example.com',
   '$2y$10$m9mxhvYVkaVD2QrGf5n8h.ZBtypk/oW3Ho.Y9qc4fS/YjOs4bAcoK',
   'user', '06 39 98 00 29', 0, 23, @jour - INTERVAL 23 DAY),
  -- 24 crédits : juste assez pour un trajet à 24, il finit à 0.
  (30, 'Bilal Mansouri', 'bilal.mansouri@example.com',
   '$2y$10$3EUoSvRITdplKcvb7Vni1OY0nF35fpBMVkcdOXDRgEZRGoyyB4hXW',
   'user', '06 39 98 00 30', 0, 24, @jour - INTERVAL 10 DAY),
  -- Vient de s'inscrire : 20 crédits, aucun trajet, des listes vides.
  (31, 'Clara Teissier', 'clara.teissier@example.com',
   '$2y$10$JVi8s9XcdybqIJs32PHmQekyfKYRJhPtCim/10yrPQYAri5U7ZKva',
   'user', '06 39 98 00 31', 0, 20, @jour - INTERVAL 1 DAY),
  -- Demande conducteur correcte, à accepter pendant la démonstration.
  (32, 'Maxime Aubry', 'maxime.aubry@example.com',
   '$2y$10$99J2gqcNbOZ6y0u7xcVzfemAizDJAjtOGXthzvTEWQXwfXWVpvV9q',
   'user', '06 39 98 00 32', 0, 1, @jour - INTERVAL 41 DAY),
  -- Demande conducteur avec une erreur, à refuser pendant la démonstration.
  (33, 'Fatou Sagna', 'fatou.sagna@example.com',
   '$2y$10$9q3iuNVQehmqgqgPCeJt4u8luAKPrBYRPA1bs4SqGAbnSqFZTQAZ6',
   'user', '06 39 98 00 33', 0, 4, @jour - INTERVAL 43 DAY),
  -- Un trajet arrivé à valider : la conductrice n'est pas encore payée.
  (34, 'Louis Chevrel', 'louis.chevrel@example.com',
   '$2y$10$R4gD5A4iubzfBhzQianUxOAbFUH.0w0j86fYFmM.iswUWz3w01Ryu',
   'user', '06 39 98 00 34', 0, 5, @jour - INTERVAL 37 DAY),
  -- A signalé un problème : c'est le litige ouvert de Romain.
  (35, 'Amélie Prudhomme', 'amelie.prudhomme@example.com',
   '$2y$10$eeE.2nyNnvaL/eMLZG2SYO1SkQQw5tAEa9Wl6WjBnyjLl4esVoDiq',
   'user', '06 39 98 00 35', 0, 7, @jour - INTERVAL 22 DAY),
  -- Litige passé, remboursé par une employée.
  (36, 'Samuel Lacroix', 'samuel.lacroix@example.com',
   '$2y$10$7yFVzXWdHm3PFiMDOr8Cw.b.uMcjFddIFpdf/pDS8iBNN.XFz6lWW',
   'user', '06 39 98 00 36', 0, 10, @jour - INTERVAL 46 DAY),
  -- Litige passé sur le même trajet, conducteur payé : la décision contraire.
  (37, 'Yasmine Boukhari', 'yasmine.boukhari@example.com',
   '$2y$10$RMVP2Hu7NEpjA/qm8GiWCOVaxnLRURqU3hapGG2zvsnp0YwyeTOVa',
   'user', '06 39 98 00 37', 0, 1, @jour - INTERVAL 32 DAY),
  -- Remboursé après l'annulation de Julie.
  (38, 'Florian Guérin', 'florian.guerin@example.com',
   '$2y$10$YKwPwFehF6PcdH9aQMHb1OVmkacdjnKUbNwhzwV0JNoOpcMd60Skm',
   'user', '06 39 98 00 38', 0, 64, @jour - INTERVAL 40 DAY),
  -- A annulé elle-même une réservation.
  (39, 'Margaux Vallet', 'margaux.vallet@example.com',
   '$2y$10$Og5kO8mpyRtO2ud2ymGT5.SXGtjXlT.P4MXsEOCq6.wUxhNr4d7tS',
   'user', '06 39 98 00 39', 0, 10, @jour - INTERVAL 40 DAY),
  -- Passager régulier : un historique rempli.
  (40, 'Olivier Bertaud', 'olivier.bertaud@example.com',
   '$2y$10$dljcHRve8wlWW1uuuaxiguR8ommckV2Z8RQFGQF1bzTw5DRsriLhe',
   'user', '06 39 98 00 40', 0, 19, @jour - INTERVAL 54 DAY),
  -- Choisit l'électrique : quatre bonus éco dans son historique.
  (41, 'Nour Hamidi', 'nour.hamidi@example.com',
   '$2y$10$QVL6tc25ODFND0alSinqp.puFqdku4x2mHofssAR6l6JcgNoIKa2K',
   'user', '06 39 98 00 41', 0, 35, @jour - INTERVAL 40 DAY),
  -- Réserve deux places à la fois : la commission est de 4.
  (42, 'Baptiste Morin', 'baptiste.morin@example.com',
   '$2y$10$YAek7cQRmNo./oOezBm60uqf09JUPhn20ifpyRCoQCEA.Rx4qVuW.',
   'user', '06 39 98 00 42', 0, 12, @jour - INTERVAL 43 DAY),
  -- A rechargé 10, 20 et 50 : les trois montants possibles.
  (43, 'Lucie Fabre', 'lucie.fabre@example.com',
   '$2y$10$SQfsF8MCFViq2.mKwobTnObE4JYUJQF9T5l9xjjUNagceng.nVwkm',
   'user', '06 39 98 00 43', 0, 43, @jour - INTERVAL 52 DAY),
  -- A écrit une publicité à la place d'un avis : refusée par l'employé.
  (44, 'Gabriel Texier', 'gabriel.texier@example.com',
   '$2y$10$JEZnC5jYLPRDIS2mLc/kjuxoRJRUb8ydZqTb5hc/NN87yK1FnFHkm',
   'user', '06 39 98 00 44', 0, 3, @jour - INTERVAL 52 DAY),
  -- Employée suspendue : l'admin peut aussi bloquer quelqu'un de l'équipe. Son
  -- hash vient d'un texte au hasard, gardé nulle part : personne ne peut entrer.
  (45, 'Hélène Masson', 'helene.masson@example.com',
   '$2y$10$d3JD4LW/JIWrjl4KjxNkLOOwHn6bIqYZbDRgHe3nWJF58/f07HRAG',
   'employee', '06 39 98 00 45', 1, 0, @jour - INTERVAL 62 DAY);

-- ── Véhicules ──────────────────────────────────────────────────────────────
-- Ajoutés à l'inscription, sauf la deuxième voiture de Samira.
INSERT INTO vehicles
  (id, driver_id, make, model, year, plate, energy_type, seats, created_at)
VALUES
  (5,  17, 'Peugeot',    'e-208',         2022, 'IO-907-EU', 'electric', 4, @jour - INTERVAL 57 DAY),
  (6,  18, 'Renault',    'Clio',          2018, 'OU-108-AI', 'gasoline', 4, @jour - INTERVAL 56 DAY),
  (7,  19, 'Kia',        'e-Niro',        2021, 'UE-209-IO', 'electric', 4, @jour - INTERVAL 52 DAY),
  (8,  20, 'Volkswagen', 'Golf',          2017, 'AU-310-OI', 'diesel',   4, @jour - INTERVAL 49 DAY),
  (9,  21, 'Renault',    'Megane E-Tech', 2023, 'EI-411-UO', 'electric', 4, @jour - INTERVAL 40 DAY),
  (10, 22, 'Hyundai',    'Ioniq',         2020, 'IU-512-EO', 'hybrid',   4, @jour - INTERVAL 8 DAY),
  (11, 23, 'Citroën',    'C4',            2019, 'OA-613-IU', 'gasoline', 4, @jour - INTERVAL 41 DAY),
  (12, 24, 'Dacia',      'Sandero',       2020, 'UI-714-OA', 'gasoline', 4, @jour - INTERVAL 37 DAY),
  -- Samira : la Zoe pour les petits trajets, le Scénic pour les longs.
  (13, 25, 'Renault',    'Zoe',           2021, 'AO-815-UI', 'electric', 4, @jour - INTERVAL 44 DAY),
  (14, 25, 'Renault',    'Scénic',        2016, 'EU-916-IA', 'diesel',   4, @jour - INTERVAL 30 DAY),
  (15, 26, 'Peugeot',    '308',           2018, 'IA-117-OU', 'diesel',   4, @jour - INTERVAL 46 DAY);

-- ── Demandes conducteur ────────────────────────────────────────────────────
INSERT INTO driver_applications
  (user_id, make, model, year, plate, energy_type, seats, status, created_at)
VALUES
  -- Maxime : tout va ensemble, à accepter.
  (32, 'Renault', 'Captur', 2021, 'OE-218-UA', 'hybrid', 4, 'pending', @jour - INTERVAL 2 DAY),
  -- Fatou : ce modèle est vendu depuis 2021, l'année 2015 est fausse. À refuser.
  (33, 'Dacia', 'Spring', 2015, 'UA-319-EI', 'electric', 3, 'pending', @jour - INTERVAL 1 DAY);

-- ── Covoiturages ───────────────────────────────────────────────────────────
-- Prix : au plus distance / 20, arrondi au-dessus, minimum 5.
-- Dates de publication : 65 des 80 trajets sur les 30 derniers jours, de 0 à 5 par
-- jour, avec deux jours calmes. Le graphique de l'admin se lit sur une semaine
-- comme sur un mois.
INSERT INTO carpools
  (id, driver_id, vehicle_id, pickup_location, dropoff_location, departure_time,
   distance_km, duration_min, price_per_seat, total_seats, occupied_seats, status, created_at)
VALUES
  -- A. Lyon – Paris, six offres le même jour, dans 45 jours. Une démonstration
  --    faite un mois après le chargement trouve encore ces trajets. Maximum : 24.
  -- Camille : trop chère pour 20 crédits, trop longue pour 5 h.
  (20, 17, 5, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour + INTERVAL 45 DAY, '08:00:00'),
   465, 315, 24, 3, 0, 'upcoming', @jour - INTERVAL 11 DAY),
  -- Mehdi : le moins cher, seul le filtre du prix le garde.
  (21, 18, 6, 'Lyon Perrache', 'Paris Bercy', TIMESTAMP(@jour + INTERVAL 45 DAY, '06:30:00'),
   465, 340, 15, 4, 0, 'upcoming', @jour - INTERVAL 9 DAY),
  -- Élodie : la seule qui passe les quatre filtres ensemble.
  (22, 19, 7, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour + INTERVAL 45 DAY, '09:00:00'),
   465, 290, 20, 3, 1, 'upcoming', @jour - INTERVAL 10 DAY),
  -- Thomas : le plus rapide, écarté par la note et par l'énergie.
  (23, 20, 8, 'Lyon Part-Dieu', 'Paris Porte d''Orléans', TIMESTAMP(@jour + INTERVAL 45 DAY, '17:00:00'),
   465, 285, 18, 3, 0, 'upcoming', @jour - INTERVAL 8 DAY),
  -- Aïcha : la mieux notée, écartée par le prix et par la durée.
  (24, 21, 9, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour + INTERVAL 45 DAY, '10:30:00'),
   465, 330, 22, 3, 1, 'upcoming', @jour - INTERVAL 7 DAY),
  -- Nicolas : 5 h tout juste, donc gardé à 5 h. Sans note, donc écarté par la note.
  (25, 22, 10, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour + INTERVAL 45 DAY, '14:00:00'),
   465, 300, 17, 3, 0, 'upcoming', @jour - INTERVAL 1 DAY),

  -- B. Paris – Lyon : le retour des conducteurs du groupe A.
  (26, 17, 5, 'Paris Bercy', 'Lyon Part-Dieu', TIMESTAMP(@jour + INTERVAL 47 DAY, '17:00:00'),
   465, 315, 24, 3, 0, 'upcoming', @jour - INTERVAL 2 DAY),
  (27, 19, 7, 'Paris Bercy', 'Lyon Part-Dieu', TIMESTAMP(@jour + INTERVAL 48 DAY, '09:00:00'),
   465, 290, 20, 3, 0, 'upcoming', @jour - INTERVAL 1 DAY),
  (28, 22, 10, 'Paris Bercy', 'Lyon Part-Dieu', TIMESTAMP(@jour + INTERVAL 46 DAY, '18:00:00'),
   465, 300, 17, 3, 0, 'upcoming', @jour),

  -- C. Autres villes, du plus proche au plus lointain, sur 60 jours. La liste des
  --    trajets reste remplie longtemps, et toutes les régions sont là.
  (29, 24, 12, 'Nantes gare', 'Quimper gare', TIMESTAMP(@jour + INTERVAL 2 DAY, '09:30:00'),
   230, 145, 12, 3, 1, 'upcoming', @jour - INTERVAL 22 DAY),
  (30, 25, 13, 'Strasbourg gare', 'Colmar gare', TIMESTAMP(@jour + INTERVAL 4 DAY, '08:15:00'),
   75, 55, 5, 3, 0, 'upcoming', @jour - INTERVAL 16 DAY),
  (31, 23, 11, 'Toulouse Matabiau', 'Perpignan gare', TIMESTAMP(@jour + INTERVAL 5 DAY, '10:00:00'),
   205, 125, 10, 4, 0, 'upcoming', @jour - INTERVAL 18 DAY),
  (32, 26, 15, 'Lille Flandres', 'Rouen gare', TIMESTAMP(@jour + INTERVAL 7 DAY, '13:30:00'),
   255, 165, 12, 3, 0, 'upcoming', @jour - INTERVAL 21 DAY),
  (33, 20, 8, 'Paris Porte d''Orléans', 'Le Mans gare', TIMESTAMP(@jour + INTERVAL 9 DAY, '18:00:00'),
   205, 130, 10, 3, 0, 'upcoming', @jour - INTERVAL 17 DAY),
  (34, 18, 6, 'Lyon Perrache', 'Saint-Étienne Châteaucreux', TIMESTAMP(@jour + INTERVAL 12 DAY, '18:15:00'),
   65, 55, 5, 4, 0, 'upcoming', @jour - INTERVAL 12 DAY),
  (35, 21, 9, 'Lyon Part-Dieu', 'Grenoble gare', TIMESTAMP(@jour + INTERVAL 15 DAY, '08:00:00'),
   110, 75, 6, 4, 0, 'upcoming', @jour - INTERVAL 16 DAY),
  (36, 17, 5, 'Lyon Part-Dieu', 'Avignon Centre', TIMESTAMP(@jour + INTERVAL 18 DAY, '09:00:00'),
   230, 145, 12, 3, 1, 'upcoming', @jour - INTERVAL 14 DAY),
  (37, 19, 7, 'Lyon Part-Dieu', 'Montpellier Saint-Roch', TIMESTAMP(@jour + INTERVAL 20 DAY, '07:30:00'),
   305, 185, 15, 3, 1, 'upcoming', @jour - INTERVAL 5 DAY),
  -- Margaux a annulé sa réservation ici : ses places sont de nouveau libres.
  (38, 24, 12, 'Nantes gare', 'La Rochelle gare', TIMESTAMP(@jour + INTERVAL 23 DAY, '10:00:00'),
   140, 105, 7, 4, 0, 'upcoming', @jour - INTERVAL 9 DAY),
  (39, 22, 10, 'Lyon Part-Dieu', 'Valence Ville', TIMESTAMP(@jour + INTERVAL 28 DAY, '17:30:00'),
   105, 75, 6, 4, 0, 'upcoming', @jour - INTERVAL 3 DAY),
  (40, 23, 11, 'Toulouse Matabiau', 'Pau gare', TIMESTAMP(@jour + INTERVAL 34 DAY, '09:00:00'),
   195, 125, 10, 4, 0, 'upcoming', @jour - INTERVAL 7 DAY),
  (41, 26, 15, 'Lille Flandres', 'Reims gare', TIMESTAMP(@jour + INTERVAL 39 DAY, '08:30:00'),
   200, 125, 10, 3, 0, 'upcoming', @jour - INTERVAL 6 DAY),
  (42, 25, 14, 'Strasbourg gare', 'Metz gare', TIMESTAMP(@jour + INTERVAL 52 DAY, '14:00:00'),
   165, 105, 8, 4, 0, 'upcoming', @jour - INTERVAL 1 DAY),
  (43, 21, 9, 'Lyon Part-Dieu', 'Nice Ville', TIMESTAMP(@jour + INTERVAL 60 DAY, '09:00:00'),
   470, 330, 22, 3, 0, 'upcoming', @jour - INTERVAL 1 DAY),

  -- D. Cas limites de la recherche.
  -- Complet : absent de la recherche.
  (44, 26, 15, 'Lille Flandres', 'Paris Porte de la Chapelle', TIMESTAMP(@jour + INTERVAL 10 DAY, '17:00:00'),
   225, 145, 12, 3, 3, 'upcoming', @jour - INTERVAL 15 DAY),
  -- Une seule place : présent, mais plus si on cherche deux places.
  (45, 26, 15, 'Paris Porte de la Chapelle', 'Lille Flandres', TIMESTAMP(@jour + INTERVAL 13 DAY, '18:30:00'),
   225, 145, 12, 3, 2, 'upcoming', @jour - INTERVAL 12 DAY),
  -- Seul trajet Strasbourg – Paris : à une autre date, le site propose ce jour-ci.
  (46, 25, 14, 'Strasbourg gare', 'Paris Porte de Bercy', TIMESTAMP(@jour + INTERVAL 25 DAY, '08:00:00'),
   490, 300, 24, 4, 0, 'upcoming', @jour - INTERVAL 18 DAY),

  -- E. En cours. Le conducteur peut cliquer sur « arrivé ».
  -- Julie : après l'arrivée, Florian doit valider avant qu'elle soit payée.
  (47, 23, 11, 'Toulouse Matabiau', 'Albi gare', NOW() - INTERVAL 20 MINUTE,
   75, 60, 5, 3, 1, 'in progress', @jour - INTERVAL 5 DAY),
  -- Mehdi : un deuxième, pour montrer l'arrivée une fois de plus.
  (48, 18, 6, 'Lyon Perrache', 'Clermont-Ferrand gare', NOW() - INTERVAL 40 MINUTE,
   165, 115, 8, 4, 1, 'in progress', @jour - INTERVAL 4 DAY),

  -- F. Terminés : l'historique, les avis, les gains et les commissions. Plus on
  --    approche d'aujourd'hui, plus il y en a : le site démarre puis grandit.
  -- Le premier mois : les premiers conducteurs, surtout autour de Lyon.
  (49, 17, 5, 'Lyon Part-Dieu', 'Montpellier Saint-Roch', TIMESTAMP(@jour - INTERVAL 50 DAY, '08:00:00'),
   305, 200, 15, 3, 2, 'completed', @jour - INTERVAL 55 DAY),
  (50, 18, 6, 'Saint-Étienne Châteaucreux', 'Lyon Perrache', TIMESTAMP(@jour - INTERVAL 49 DAY, '17:30:00'),
   65, 55, 5, 4, 2, 'completed', @jour - INTERVAL 53 DAY),
  (51, 19, 7, 'Lyon Part-Dieu', 'Dijon gare', TIMESTAMP(@jour - INTERVAL 46 DAY, '09:00:00'),
   195, 125, 10, 3, 2, 'completed', @jour - INTERVAL 50 DAY),
  (52, 20, 8, 'Paris Porte de Bercy', 'Reims gare', TIMESTAMP(@jour - INTERVAL 43 DAY, '18:00:00'),
   145, 100, 8, 3, 2, 'completed', @jour - INTERVAL 47 DAY),
  (53, 18, 6, 'Lyon Perrache', 'Clermont-Ferrand gare', TIMESTAMP(@jour - INTERVAL 41 DAY, '14:00:00'),
   165, 115, 8, 4, 2, 'completed', @jour - INTERVAL 45 DAY),
  (54, 26, 15, 'Lille Flandres', 'Reims gare', TIMESTAMP(@jour - INTERVAL 39 DAY, '08:30:00'),
   200, 125, 10, 3, 3, 'completed', @jour - INTERVAL 44 DAY),
  (55, 25, 13, 'Strasbourg gare', 'Colmar gare', TIMESTAMP(@jour - INTERVAL 38 DAY, '09:00:00'),
   75, 55, 5, 3, 1, 'completed', @jour - INTERVAL 42 DAY),
  -- De longs trajets électriques : 20 crédits ou plus, donc un bonus éco.
  (56, 17, 5, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour - INTERVAL 35 DAY, '08:00:00'),
   465, 315, 24, 3, 2, 'completed', @jour - INTERVAL 41 DAY),
  (57, 17, 5, 'Paris Bercy', 'Lyon Part-Dieu', TIMESTAMP(@jour - INTERVAL 33 DAY, '16:00:00'),
   465, 315, 23, 3, 1, 'completed', @jour - INTERVAL 40 DAY),
  (59, 21, 9, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour - INTERVAL 28 DAY, '09:00:00'),
   465, 330, 22, 3, 2, 'completed', @jour - INTERVAL 38 DAY),
  (60, 19, 7, 'Lyon Part-Dieu', 'Paris Bercy', TIMESTAMP(@jour - INTERVAL 31 DAY, '07:30:00'),
   465, 290, 20, 3, 2, 'completed', @jour - INTERVAL 36 DAY),
  (62, 19, 7, 'Paris Bercy', 'Lyon Part-Dieu', TIMESTAMP(@jour - INTERVAL 29 DAY, '15:00:00'),
   465, 290, 20, 3, 2, 'completed', @jour - INTERVAL 34 DAY),
  (65, 21, 9, 'Lyon Part-Dieu', 'Nice Ville', TIMESTAMP(@jour - INTERVAL 4 DAY, '09:00:00'),
   470, 330, 22, 3, 3, 'completed', @jour - INTERVAL 29 DAY),
  -- Le site gagne d'autres régions : le Sud-Ouest, l'Ouest, l'Est et le Nord.
  (58, 23, 11, 'Toulouse Matabiau', 'Montpellier Saint-Roch', TIMESTAMP(@jour - INTERVAL 34 DAY, '10:00:00'),
   245, 150, 13, 4, 2, 'completed', @jour - INTERVAL 39 DAY),
  (61, 24, 12, 'Nantes gare', 'Angers Saint-Laud', TIMESTAMP(@jour - INTERVAL 30 DAY, '17:45:00'),
   90, 65, 5, 3, 1, 'completed', @jour - INTERVAL 35 DAY),
  (63, 20, 8, 'Paris Porte d''Orléans', 'Tours gare', TIMESTAMP(@jour - INTERVAL 26 DAY, '18:00:00'),
   240, 150, 12, 3, 2, 'completed', @jour - INTERVAL 33 DAY),
  (64, 25, 14, 'Strasbourg gare', 'Nancy gare', TIMESTAMP(@jour - INTERVAL 25 DAY, '07:00:00'),
   155, 110, 8, 4, 2, 'completed', @jour - INTERVAL 28 DAY),
  (66, 26, 15, 'Lille Flandres', 'Paris Porte de la Chapelle', TIMESTAMP(@jour - INTERVAL 23 DAY, '17:00:00'),
   225, 145, 12, 3, 3, 'completed', @jour - INTERVAL 27 DAY),
  (67, 18, 6, 'Lyon Perrache', 'Paris Bercy', TIMESTAMP(@jour - INTERVAL 19 DAY, '06:30:00'),
   465, 340, 16, 4, 1, 'completed', @jour - INTERVAL 29 DAY),
  (68, 23, 11, 'Toulouse Matabiau', 'Bordeaux Saint-Jean', TIMESTAMP(@jour - INTERVAL 18 DAY, '14:00:00'),
   245, 155, 12, 4, 1, 'completed', @jour - INTERVAL 28 DAY),
  (69, 20, 8, 'Tours gare', 'Paris Porte d''Orléans', TIMESTAMP(@jour - INTERVAL 17 DAY, '17:30:00'),
   240, 150, 12, 3, 2, 'completed', @jour - INTERVAL 25 DAY),
  (71, 26, 15, 'Paris Porte de la Chapelle', 'Lille Flandres', TIMESTAMP(@jour - INTERVAL 13 DAY, '18:30:00'),
   225, 145, 12, 3, 2, 'completed', @jour - INTERVAL 22 DAY),
  -- Les dix derniers jours : des commissions récentes pour le graphique.
  (70, 24, 12, 'Nantes gare', 'La Rochelle gare', TIMESTAMP(@jour - INTERVAL 9 DAY, '09:30:00'),
   140, 105, 7, 4, 2, 'completed', @jour - INTERVAL 24 DAY),
  (76, 18, 6, 'Lyon Perrache', 'Marseille Saint-Charles', TIMESTAMP(@jour - INTERVAL 8 DAY, '13:00:00'),
   315, 205, 14, 4, 2, 'completed', @jour - INTERVAL 19 DAY),
  (73, 25, 13, 'Strasbourg gare', 'Mulhouse gare', TIMESTAMP(@jour - INTERVAL 4 DAY, '08:00:00'),
   115, 80, 6, 3, 2, 'completed', @jour - INTERVAL 12 DAY),
  (72, 17, 5, 'Lyon Part-Dieu', 'Annecy gare', TIMESTAMP(@jour - INTERVAL 3 DAY, '09:00:00'),
   150, 110, 8, 3, 1, 'completed', @jour - INTERVAL 13 DAY),
  -- Arrivé : Louis n'a pas encore répondu, ses 16 crédits sont retenus.
  (74, 19, 7, 'Lyon Part-Dieu', 'Marseille Saint-Charles', TIMESTAMP(@jour - INTERVAL 2 DAY, '10:00:00'),
   315, 195, 16, 3, 3, 'completed', @jour - INTERVAL 16 DAY),
  (75, 21, 9, 'Lyon Part-Dieu', 'Grenoble gare', TIMESTAMP(@jour - INTERVAL 1 DAY, '07:45:00'),
   110, 75, 6, 4, 3, 'completed', @jour - INTERVAL 11 DAY),

  -- G. Annulations et litiges.
  -- Julie annule deux jours avant : Florian est remboursé en entier.
  (77, 23, 11, 'Bordeaux Saint-Jean', 'Toulouse Matabiau', TIMESTAMP(@jour - INTERVAL 12 DAY, '17:00:00'),
   245, 155, 13, 4, 0, 'canceled', @jour - INTERVAL 24 DAY),
  -- Vincent annule un trajet que personne n'avait réservé : rien à rembourser.
  (78, 26, 15, 'Lille Flandres', 'Amiens gare', TIMESTAMP(@jour - INTERVAL 9 DAY, '08:00:00'),
   140, 100, 7, 3, 0, 'canceled', @jour - INTERVAL 23 DAY),
  -- Litige ouvert : Amélie attend la décision d'un employé.
  (79, 24, 12, 'Nantes gare', 'Rennes gare', TIMESTAMP(@jour - INTERVAL 3 DAY, '18:00:00'),
   110, 80, 6, 4, 1, 'disputed', @jour - INTERVAL 17 DAY),
  -- Litige tranché : deux signalements, une décision dans chaque sens.
  (80, 20, 8, 'Paris Porte d''Orléans', 'Orléans gare', TIMESTAMP(@jour - INTERVAL 18 DAY, '18:15:00'),
   130, 90, 7, 3, 2, 'resolved', @jour - INTERVAL 27 DAY);

-- ── Réservations ───────────────────────────────────────────────────────────
-- Comme dans seed.sql : le trajet est recopié par la jointure, la commission vaut 2
-- par place.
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
    -- Terminées et payées : l'historique du groupe F.
    SELECT 25 AS id, 27 AS passenger_id, 49 AS carpool_id, 1 AS places, 'completed' AS statut, 52 AS jours
    UNION ALL SELECT 26, 40, 49, 1, 'completed', 53
    UNION ALL SELECT 27, 44, 50, 1, 'completed', 51
    UNION ALL SELECT 28, 43, 50, 1, 'completed', 50
    UNION ALL SELECT 29, 40, 51, 1, 'completed', 48
    UNION ALL SELECT 30, 43, 51, 1, 'completed', 47
    UNION ALL SELECT 31, 28, 52, 1, 'completed', 45
    UNION ALL SELECT 32, 36, 52, 1, 'completed', 44
    UNION ALL SELECT 33, 40, 53, 1, 'completed', 43
    UNION ALL SELECT 34, 44, 53, 1, 'completed', 42
    UNION ALL SELECT 35, 42, 54, 2, 'completed', 42
    UNION ALL SELECT 36, 33, 54, 1, 'completed', 41
    UNION ALL SELECT 37, 32, 55, 1, 'completed', 40
    UNION ALL SELECT 38, 41, 56, 1, 'completed', 38
    UNION ALL SELECT 39, 43, 56, 1, 'completed', 38
    -- Celle-ci n'a pas d'avis : Nour peut en écrire un pendant la démonstration.
    UNION ALL SELECT 40, 41, 57, 1, 'completed', 37
    UNION ALL SELECT 41, 38, 58, 1, 'completed', 38
    UNION ALL SELECT 42, 39, 58, 1, 'completed', 37
    UNION ALL SELECT 43, 41, 59, 1, 'completed', 34
    UNION ALL SELECT 44, 34, 59, 1, 'completed', 33
    UNION ALL SELECT 45, 40, 60, 1, 'completed', 34
    UNION ALL SELECT 46, 43, 60, 1, 'completed', 33
    UNION ALL SELECT 47, 39, 61, 1, 'completed', 33
    UNION ALL SELECT 48, 40, 62, 1, 'completed', 32
    UNION ALL SELECT 49, 43, 62, 1, 'completed', 31
    UNION ALL SELECT 50, 28, 63, 1, 'completed', 30
    UNION ALL SELECT 51, 37, 63, 1, 'completed', 29
    UNION ALL SELECT 52, 32, 64, 1, 'completed', 27
    -- Vincent (26) conduit, mais voyage ici chez Samira : un compte, deux usages.
    UNION ALL SELECT 53, 26, 64, 1, 'completed', 26
    UNION ALL SELECT 54, 41, 65, 1, 'completed', 27
    -- Deux places à 22 : 44 crédits, commission 4, bonus 2.
    UNION ALL SELECT 55, 42, 65, 2, 'completed', 24
    UNION ALL SELECT 56, 33, 66, 1, 'completed', 26
    UNION ALL SELECT 57, 42, 66, 2, 'completed', 25
    UNION ALL SELECT 58, 43, 67, 1, 'completed', 26
    UNION ALL SELECT 59, 38, 68, 1, 'completed', 23
    UNION ALL SELECT 60, 42, 69, 2, 'completed', 21
    UNION ALL SELECT 61, 29, 70, 1, 'completed', 20
    UNION ALL SELECT 62, 35, 70, 1, 'completed', 18
    UNION ALL SELECT 63, 33, 71, 1, 'completed', 18
    UNION ALL SELECT 64, 36, 71, 1, 'completed', 16
    UNION ALL SELECT 65, 34, 72, 1, 'completed',  7
    UNION ALL SELECT 66, 38, 73, 1, 'completed', 10
    UNION ALL SELECT 67, 32, 73, 1, 'completed',  9
    UNION ALL SELECT 68, 40, 74, 1, 'completed', 11
    -- Louis doit encore valider ou signaler un problème.
    UNION ALL SELECT 69, 34, 74, 1, 'accepted',   9
    UNION ALL SELECT 70, 43, 74, 1, 'completed', 10
    UNION ALL SELECT 71, 41, 75, 1, 'completed',  6
    UNION ALL SELECT 72, 30, 75, 1, 'completed',  7
    UNION ALL SELECT 73, 44, 75, 1, 'completed',  5
    UNION ALL SELECT 74, 40, 76, 1, 'completed', 14
    UNION ALL SELECT 75, 43, 76, 1, 'completed', 13
    -- Florian : annulée par la conductrice (trajet 77).
    UNION ALL SELECT 76, 38, 77, 1, 'canceled',  20
    -- Amélie : signalée, en attente d'une décision.
    UNION ALL SELECT 77, 35, 79, 1, 'disputed',   8
    -- Samuel et Yasmine : même trajet, deux signalements, deux décisions.
    UNION ALL SELECT 78, 36, 80, 1, 'refunded',  22
    UNION ALL SELECT 79, 37, 80, 1, 'completed', 21
    -- Margaux : annulée par elle-même, le trajet 38 a toujours lieu.
    UNION ALL SELECT 80, 39, 38, 1, 'canceled',   4
    -- À venir : quelques places prises, pour que tous les trajets ne soient pas vides.
    UNION ALL SELECT 81, 39, 29, 1, 'accepted',  16
    UNION ALL SELECT 82, 40, 22, 1, 'accepted',   1
    UNION ALL SELECT 83, 41, 24, 1, 'accepted',   2
    UNION ALL SELECT 89, 22, 36, 1, 'accepted',   5
    UNION ALL SELECT 90, 43, 37, 1, 'accepted',   3
    -- 2 + 1 places sur 3 : le trajet 44 est complet.
    UNION ALL SELECT 84, 42, 44, 2, 'accepted',   9
    UNION ALL SELECT 85, 33, 44, 1, 'accepted',   8
    -- 2 places sur 3 : il en reste une seule dans le trajet 45.
    UNION ALL SELECT 86, 42, 45, 2, 'accepted',   7
    -- Un trajet ne démarre pas sans passager : un pour chaque trajet en cours.
    UNION ALL SELECT 87, 38, 47, 1, 'accepted',   2
    UNION ALL SELECT 88, 44, 48, 1, 'accepted',   1
  ) AS r
  JOIN carpools c ON c.id = r.carpool_id;

-- Signalements. Le 77 est assez précis pour décider devant le jury.
UPDATE ride_requests SET report_comment = 'Le conducteur est parti avec 45 minutes de retard sans prévenir, et m''a déposée à l''entrée de Rennes au lieu de la gare.'
 WHERE id = 77;
-- Samuel n'est pas arrivé où c'était prévu : remboursé par Sarah.
UPDATE ride_requests SET report_comment = 'Déposé sur une aire d''autoroute à 15 km d''Orléans, j''ai fini le trajet en taxi.',
       decided_by = 16, decided_at = TIMESTAMP(@jour - INTERVAL 14 DAY, '14:30:00')
 WHERE id = 78;
-- Yasmine est bien arrivée : Paul paie le conducteur.
UPDATE ride_requests SET report_comment = 'Le conducteur a gardé la radio très forte pendant tout le trajet.',
       decided_by = 15, decided_at = TIMESTAMP(@jour - INTERVAL 14 DAY, '10:00:00')
 WHERE id = 79;

-- ── Avis ───────────────────────────────────────────────────────────────────
-- Le nombre d'avis publiés par conducteur est choisi pour que la moyenne tombe
-- juste sur la note écrite dans son compte. 36 publiés, 4 en attente, 2 refusés.
INSERT INTO ride_reviews (ride_request_id, reviewer_id, target_id, rating, comment, status, created_at) VALUES
  -- Camille : 5 + 4 + 5 + 4 = 18, sur 4 avis = 4,5.
  (26, 40, 17, 5, 'Départ à l''heure, conduite très douce. Je repartirai avec elle.',  'approved', @jour - INTERVAL 48 DAY),
  (25, 27, 17, 4, 'Très bien, juste une pause recharge un peu longue.',                'approved', @jour - INTERVAL 48 DAY),
  (38, 41, 17, 5, 'Voiture silencieuse et conversation agréable jusqu''à Paris.',      'approved', @jour - INTERVAL 33 DAY),
  (39, 43, 17, 4, 'Trajet confortable, arrivée dix minutes après l''heure prévue.',    'approved', @jour - INTERVAL 32 DAY),
  -- Mehdi : 3 + 3 + 4 + 2 + 3 = 15, sur 5 avis = 3.
  (27, 44, 18, 3, 'Correct pour le prix, mais la voiture est petite.',                 'approved', @jour - INTERVAL 47 DAY),
  (28, 43, 18, 3, 'Trajet court et sans histoire.',                                    'approved', @jour - INTERVAL 48 DAY),
  (33, 40, 18, 4, 'Sympathique et ponctuel, la route de Clermont passe vite.',         'approved', @jour - INTERVAL 40 DAY),
  (58, 43, 18, 2, 'Trois arrêts non prévus, nous sommes arrivés fatigués.',            'approved', @jour - INTERVAL 18 DAY),
  (74, 40, 18, 3, 'Prix imbattable, confort moyen sur un long trajet.',                'approved', @jour - INTERVAL 7 DAY),
  -- Élodie : 4 + 4 + 5 + 3 + 4 + 4 = 24, sur 6 avis = 4.
  (29, 40, 19, 4, 'Bonne conductrice, rendez-vous facile à trouver.',                  'approved', @jour - INTERVAL 45 DAY),
  (30, 43, 19, 4, 'Voiture propre, trajet agréable.',                                  'approved', @jour - INTERVAL 44 DAY),
  (45, 40, 19, 5, 'Moins de cinq heures jusqu''à Paris, sans stress. Parfait.',        'approved', @jour - INTERVAL 30 DAY),
  (46, 43, 19, 3, 'Trajet rapide, mais peu de place pour ma valise.',                  'approved', @jour - INTERVAL 29 DAY),
  (48, 40, 19, 4, 'Retour aussi bien que l''aller.',                                   'approved', @jour - INTERVAL 28 DAY),
  (49, 43, 19, 4, 'Cette fois ma valise est entrée sans problème, merci.',             'approved', @jour - INTERVAL 27 DAY),
  -- Thomas : 2 + 3 + 1 = 6, sur 3 avis = 2.
  (31, 28, 20, 2, 'Conduite trop brusque à mon goût.',                                 'approved', @jour - INTERVAL 42 DAY),
  (32, 36, 20, 3, 'Rapide, mais il a beaucoup téléphoné en kit mains libres.',         'approved', @jour - INTERVAL 41 DAY),
  (51, 37, 20, 1, 'Vingt minutes de retard et pas un mot d''excuse.',                  'approved', @jour - INTERVAL 24 DAY),
  -- Aïcha : quatre fois 5 = 5.
  (43, 41, 21, 5, 'Prudente et très accueillante, je recommande.',                     'approved', @jour - INTERVAL 27 DAY),
  (44, 34, 21, 5, 'Le trajet le plus agréable que j''ai fait en covoiturage.',         'approved', @jour - INTERVAL 26 DAY),
  (54, 41, 21, 5, 'Deux pauses bien choisies, on arrive reposé à Nice.',               'approved', @jour - INTERVAL 3 DAY),
  (55, 42, 21, 5, 'Nous étions deux, tout était parfait.',                             'approved', @jour - INTERVAL 2 DAY),
  -- Julie : 4 + 5 + 3 = 12, sur 3 avis = 4.
  (41, 38, 23, 4, 'Bonne ambiance et musique bien choisie.',                           'approved', @jour - INTERVAL 33 DAY),
  (42, 39, 23, 5, 'Elle a fait un détour pour me déposer près de chez mes amis.',      'approved', @jour - INTERVAL 33 DAY),
  (59, 38, 23, 3, 'Trajet correct, départ un peu en retard.',                          'approved', @jour - INTERVAL 17 DAY),
  -- Romain : 4 + 3 = 7, sur 2 avis = 3,5.
  (47, 39, 24, 4, 'Trajet rapide et conducteur discret.',                              'approved', @jour - INTERVAL 29 DAY),
  (61, 29, 24, 3, 'Point de rendez-vous difficile à trouver, sinon tout va bien.',     'approved', @jour - INTERVAL 8 DAY),
  -- Samira : 5 + 4 + 5 + 4 = 18, sur 4 avis = 4,5.
  (37, 32, 25, 5, 'Très ponctuelle, idéal pour aller travailler à Colmar.',            'approved', @jour - INTERVAL 37 DAY),
  (52, 32, 25, 4, 'Beaucoup de place dans le Scénic, départ matinal.',                 'approved', @jour - INTERVAL 24 DAY),
  (53, 26, 25, 5, 'Je conduis souvent, j''ai apprécié de me laisser conduire.',        'approved', @jour - INTERVAL 23 DAY),
  (66, 38, 25, 4, 'Trajet court et agréable.',                                         'approved', @jour - INTERVAL 2 DAY),
  -- Vincent : 4 + 4 + 5 + 3 + 4 = 20, sur 5 avis = 4.
  (35, 42, 26, 4, 'Nous étions deux avec des bagages, aucun souci.',                   'approved', @jour - INTERVAL 38 DAY),
  (36, 33, 26, 4, 'Conducteur prudent, voiture confortable.',                          'approved', @jour - INTERVAL 38 DAY),
  (56, 33, 26, 5, 'Arrivée en avance malgré la circulation autour de Paris.',          'approved', @jour - INTERVAL 22 DAY),
  (57, 42, 26, 3, 'Bien, mais la voiture était complète et un peu serrée.',            'approved', @jour - INTERVAL 21 DAY),
  (64, 36, 26, 4, 'Trajet du soir tranquille, arrivée à l''heure.',                    'approved', @jour - INTERVAL 11 DAY),
  -- En attente : à relire pendant la démonstration. Ils ne comptent pas encore.
  -- Facile à publier, et la note de Camille monte.
  (65, 34, 17, 5, 'Très belle route vers Annecy, conductrice attentive.',              'pending',  @jour - INTERVAL 1 DAY),
  -- Maxime a déjà noté Samira : un avis par réservation, pas par conducteur.
  (67, 32, 25, 5, 'Toujours aussi ponctuelle, je prends ce trajet dès que je peux.',   'pending',  @jour - INTERVAL 1 DAY),
  -- Écrit tard : rien n'oblige à donner son avis le jour même.
  (63, 33, 26, 5, 'Troisième trajet avec Vincent, toujours parfait.',                  'pending',  @jour - INTERVAL 3 DAY),
  -- Négatif mais poli : un employé publie aussi les mauvaises notes.
  (79, 37, 20, 2, 'Radio trop forte pendant tout le trajet, même après ma demande.',   'pending',  @jour - INTERVAL 1 DAY),
  -- Refusés : jamais affichés, jamais comptés dans la note.
  -- Une publicité.
  (34, 44, 18, 5, 'Code promo GABRIEL sur mon site de pneus, livraison gratuite !',    'rejected', @jour - INTERVAL 39 DAY),
  -- Une insulte.
  (50, 28, 20, 1, 'Quel abruti, ce conducteur.',                                       'rejected', @jour - INTERVAL 24 DAY);

-- ── Mouvements de crédits ──────────────────────────────────────────────────
-- Les identifiants de seed.sql s'arrêtent à 16 (comptes) et 24 (réservations).
INSERT INTO credit_movements (user_id, type, amount, created_at)
SELECT id, 'signup', 20, created_at FROM users WHERE id > 16 AND role IN ('user', 'driver');

-- Kilomètres offerts : 80, une seule fois, pour les cinq qui voyagent le plus.
INSERT INTO credit_movements (user_id, type, amount, created_at) VALUES
  (38, 'free_km', 80, @jour - INTERVAL 26 DAY),
  (40, 'free_km', 80, @jour - INTERVAL 51 DAY),
  (41, 'free_km', 80, @jour - INTERVAL 39 DAY),
  (42, 'free_km', 80, @jour - INTERVAL 36 DAY),
  (43, 'free_km', 80, @jour - INTERVAL 20 DAY);

-- Recharges : 10, 20 ou 50, toujours avant la réservation qui en a besoin.
INSERT INTO credit_movements (user_id, type, amount, created_at) VALUES
  (29, 'topup', 10, @jour - INTERVAL 4 DAY),   -- Pauline arrive à 23
  (30, 'topup', 10, @jour - INTERVAL 3 DAY),   -- Bilal arrive à 24
  (33, 'topup', 20, @jour - INTERVAL 29 DAY),
  (33, 'topup', 10, @jour - INTERVAL 9 DAY),
  (34, 'topup', 10, @jour - INTERVAL 36 DAY),
  (34, 'topup', 20, @jour - INTERVAL 12 DAY),
  (36, 'topup', 10, @jour - INTERVAL 17 DAY),
  (39, 'topup', 20, @jour - INTERVAL 17 DAY),
  (40, 'topup', 20, @jour - INTERVAL 12 DAY),
  (40, 'topup', 20, @jour - INTERVAL 3 DAY),
  (41, 'topup', 50, @jour - INTERVAL 8 DAY),
  (42, 'topup', 20, @jour - INTERVAL 22 DAY),
  (42, 'topup', 50, @jour - INTERVAL 13 DAY),
  (43, 'topup', 10, @jour - INTERVAL 40 DAY),  -- Lucie : les trois montants
  (43, 'topup', 20, @jour - INTERVAL 39 DAY),
  (43, 'topup', 50, @jour - INTERVAL 34 DAY),
  (44, 'topup', 10, @jour - INTERVAL 2 DAY);

-- Réservation : le passager paie tout de suite, même si elle est annulée après.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at)
SELECT passenger_id, id, 'booking', -(passenger_count * CAST(price_per_seat AS SIGNED)), created_at
  FROM ride_requests WHERE id > 24;

INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at) VALUES
  -- Julie annule son trajet : Florian récupère ses 13 crédits.
  (38, 76, 'refund', 13, TIMESTAMP(@jour - INTERVAL 14 DAY, '09:00:00')),
  -- Margaux annule sa réservation : 7 crédits rendus.
  (39, 80, 'refund', 7, TIMESTAMP(@jour - INTERVAL 2 DAY, '18:00:00')),
  -- Sarah rembourse Samuel, à la minute de sa décision.
  (36, 78, 'refund', 7, TIMESTAMP(@jour - INTERVAL 14 DAY, '14:30:00'));

-- Gain du conducteur, quand le passager valide : le prix moins 2 par place. Le jour
-- est celui de la validation, parfois un ou plusieurs jours après l'arrivée.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at) VALUES
  (17, 26, 'earning', 13, TIMESTAMP(@jour - INTERVAL 50 DAY, '11:45:00')),
  (17, 25, 'earning', 13, TIMESTAMP(@jour - INTERVAL 50 DAY, '12:00:00')),
  (18, 28, 'earning',  3, TIMESTAMP(@jour - INTERVAL 49 DAY, '18:40:00')),
  (18, 27, 'earning',  3, TIMESTAMP(@jour - INTERVAL 49 DAY, '19:00:00')),
  (19, 29, 'earning',  8, TIMESTAMP(@jour - INTERVAL 46 DAY, '11:30:00')),
  (19, 30, 'earning',  8, TIMESTAMP(@jour - INTERVAL 45 DAY, '09:00:00')),
  (20, 31, 'earning',  6, TIMESTAMP(@jour - INTERVAL 43 DAY, '20:30:00')),
  (20, 32, 'earning',  6, TIMESTAMP(@jour - INTERVAL 42 DAY, '08:15:00')),
  (18, 33, 'earning',  6, TIMESTAMP(@jour - INTERVAL 41 DAY, '16:20:00')),
  (18, 34, 'earning',  6, TIMESTAMP(@jour - INTERVAL 41 DAY, '18:00:00')),
  (26, 35, 'earning', 16, TIMESTAMP(@jour - INTERVAL 39 DAY, '11:00:00')),
  (26, 36, 'earning',  8, TIMESTAMP(@jour - INTERVAL 39 DAY, '12:30:00')),
  (25, 37, 'earning',  3, TIMESTAMP(@jour - INTERVAL 38 DAY, '10:15:00')),
  (17, 38, 'earning', 22, TIMESTAMP(@jour - INTERVAL 35 DAY, '13:40:00')),
  (17, 39, 'earning', 22, TIMESTAMP(@jour - INTERVAL 35 DAY, '19:00:00')),
  (23, 41, 'earning', 11, TIMESTAMP(@jour - INTERVAL 34 DAY, '13:00:00')),
  (23, 42, 'earning', 11, TIMESTAMP(@jour - INTERVAL 34 DAY, '18:45:00')),
  (17, 40, 'earning', 21, TIMESTAMP(@jour - INTERVAL 32 DAY, '08:30:00')),
  (19, 45, 'earning', 18, TIMESTAMP(@jour - INTERVAL 31 DAY, '12:45:00')),
  (19, 46, 'earning', 18, TIMESTAMP(@jour - INTERVAL 31 DAY, '13:30:00')),
  (24, 47, 'earning',  3, TIMESTAMP(@jour - INTERVAL 30 DAY, '19:15:00')),
  (19, 48, 'earning', 18, TIMESTAMP(@jour - INTERVAL 29 DAY, '20:15:00')),
  (19, 49, 'earning', 18, TIMESTAMP(@jour - INTERVAL 28 DAY, '09:00:00')),
  (21, 43, 'earning', 20, TIMESTAMP(@jour - INTERVAL 28 DAY, '15:00:00')),
  (21, 44, 'earning', 20, TIMESTAMP(@jour - INTERVAL 27 DAY, '08:30:00')),
  (20, 50, 'earning', 10, TIMESTAMP(@jour - INTERVAL 25 DAY, '08:00:00')),
  (25, 52, 'earning',  6, TIMESTAMP(@jour - INTERVAL 25 DAY, '09:10:00')),
  (20, 51, 'earning', 10, TIMESTAMP(@jour - INTERVAL 25 DAY, '12:20:00')),
  (25, 53, 'earning',  6, TIMESTAMP(@jour - INTERVAL 24 DAY, '08:30:00')),
  (26, 56, 'earning', 10, TIMESTAMP(@jour - INTERVAL 23 DAY, '20:00:00')),
  (26, 57, 'earning', 20, TIMESTAMP(@jour - INTERVAL 22 DAY, '09:30:00')),
  (18, 58, 'earning', 14, TIMESTAMP(@jour - INTERVAL 19 DAY, '13:00:00')),
  (23, 59, 'earning', 10, TIMESTAMP(@jour - INTERVAL 18 DAY, '17:10:00')),
  (20, 60, 'earning', 20, TIMESTAMP(@jour - INTERVAL 16 DAY, '08:40:00')),
  -- Payé par la décision de Paul, pas par Yasmine.
  (20, 79, 'earning',  5, TIMESTAMP(@jour - INTERVAL 14 DAY, '10:00:00')),
  (26, 63, 'earning', 10, TIMESTAMP(@jour - INTERVAL 13 DAY, '21:30:00')),
  (26, 64, 'earning', 10, TIMESTAMP(@jour - INTERVAL 12 DAY, '08:20:00')),
  (24, 61, 'earning',  5, TIMESTAMP(@jour - INTERVAL 9 DAY, '12:00:00')),
  (24, 62, 'earning',  5, TIMESTAMP(@jour - INTERVAL 9 DAY, '19:30:00')),
  (18, 74, 'earning', 12, TIMESTAMP(@jour - INTERVAL 8 DAY, '17:00:00')),
  (18, 75, 'earning', 12, TIMESTAMP(@jour - INTERVAL 7 DAY, '20:00:00')),
  (21, 54, 'earning', 20, TIMESTAMP(@jour - INTERVAL 4 DAY, '15:00:00')),
  (21, 55, 'earning', 40, TIMESTAMP(@jour - INTERVAL 3 DAY, '09:20:00')),
  (25, 66, 'earning',  4, TIMESTAMP(@jour - INTERVAL 3 DAY, '10:00:00')),
  (25, 67, 'earning',  4, TIMESTAMP(@jour - INTERVAL 2 DAY, '08:45:00')),
  (17, 65, 'earning',  6, TIMESTAMP(@jour - INTERVAL 2 DAY, '18:30:00')),
  (19, 68, 'earning', 14, TIMESTAMP(@jour - INTERVAL 1 DAY, '09:10:00')),
  (21, 71, 'earning',  4, TIMESTAMP(@jour - INTERVAL 1 DAY, '09:30:00')),
  (19, 70, 'earning', 14, TIMESTAMP(@jour - INTERVAL 1 DAY, '12:40:00')),
  -- Minuit pile : le jour du chargement a déjà une commission, à toute heure.
  (21, 72, 'earning',  4, @jour),
  (21, 73, 'earning',  4, @jour);

-- La commission part au même moment que le gain : même réservation, même heure.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at)
SELECT NULL, r.id, 'commission', r.commission, m.created_at
  FROM ride_requests r
  JOIN credit_movements m ON m.ride_request_id = r.id AND m.type = 'earning'
 WHERE r.id > 24;

-- Bonus éco : 1 crédit par tranche entière de 20 payés, en électrique. Les
-- trajets électriques à moins de 20 crédits n'en donnent pas.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at) VALUES
  (41, 38, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 35 DAY, '13:40:00')),  -- Nour, 24 payés
  (43, 39, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 35 DAY, '19:00:00')),  -- Lucie, 24
  (41, 40, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 32 DAY, '08:30:00')),  -- Nour, 23
  (40, 45, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 31 DAY, '12:45:00')),  -- Olivier, 20 tout juste
  (43, 46, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 31 DAY, '13:30:00')),  -- Lucie, 20
  (40, 48, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 29 DAY, '20:15:00')),  -- Olivier, 20
  (43, 49, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 28 DAY, '09:00:00')),  -- Lucie, 20
  (41, 43, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 28 DAY, '15:00:00')),  -- Nour, 22
  (34, 44, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 27 DAY, '08:30:00')),  -- Louis, 22
  (41, 54, 'eco_bonus', 1, TIMESTAMP(@jour - INTERVAL 4 DAY, '15:00:00')),   -- Nour, 22
  (42, 55, 'eco_bonus', 2, TIMESTAMP(@jour - INTERVAL 3 DAY, '09:20:00'));   -- Baptiste, 44 pour deux places

-- La plateforme rend ce que le passager reçoit.
INSERT INTO credit_movements (user_id, ride_request_id, type, amount, created_at)
SELECT NULL, ride_request_id, 'eco_bonus', -amount, created_at
  FROM credit_movements
 WHERE type = 'eco_bonus' AND user_id IS NOT NULL AND ride_request_id > 24;

COMMIT;
