-- Exécuté par MySQL au premier démarrage local, après les dumps (01 à 05).
-- Pourquoi : la réservation (CarpoolController::joinCarpool) enregistre la
-- part de la plateforme dans ride_requests.commission, et le tableau de bord
-- admin en fait la somme. Les dumps de data/data2/22253/ n'ont pas cette
-- colonne : sans elle, toute réservation échoue en erreur 500.
-- Provisoire : le schéma complet de la base intégrera la colonne.

USE `ecoridepool`;

-- Entier en crédits, comme le calcul PHP (2 crédits par place).
-- NOT NULL DEFAULT 0 : une ligne sans commission vaut 0, jamais NULL, donc
-- les sommes et les soustractions du tableau de bord restent justes, et un
-- INSERT qui ne fournit pas la colonne ne plante pas.
ALTER TABLE `ride_requests`
  ADD COLUMN `commission` INT UNSIGNED NOT NULL DEFAULT 0;

-- Réservations déjà présentes dans le dump : on applique la règle de la
-- réservation (2 crédits par place) à celles qui ont été réservées, c'est-à-dire
-- acceptées, terminées ou en litige. Une demande encore en attente n'a jamais
-- été débitée : elle garde 0. Sans ce rattrapage, l'admin afficherait une
-- commission nulle et un gain conducteur de 5 crédits au lieu de 3.
UPDATE `ride_requests`
   SET `commission` = `passenger_count` * 2
 WHERE `status` IN ('accepted', 'completed', 'disputed');
