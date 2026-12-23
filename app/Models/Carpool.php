<?php

namespace App\Models;

use PDO;

/**
 * Carpool model
 * FR : Encapsule la logique liée à la table `carpools`
 * EN : Encapsulates logic related to the `carpools` table
 */
class Carpool
{
    /** Une voiture (permis B) a neuf places au plus, conducteur compris. */
    public const MAX_SEATS = 8;

    /** Une liste sans date reste bornée. EN: longest list returned by a search. */
    public const MAX_RESULTS = 50;

    /** @var PDO Connexion PDO • PDO connection */
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Ce compte a-t-il publié au moins un trajet, même annulé ?
     * EN: has this account ever published a trip?
     */
    public function existsForDriver(int $driverId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM carpools WHERE driver_id = ? LIMIT 1');
        $stmt->execute([$driverId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Nombre de trajets publiés par jour, pour le graphique de l'admin.
     * EN: trips published per day.
     */
    public function countPerDay(): array
    {
        return $this->db->query('
            SELECT DATE(created_at) AS date, COUNT(*) AS count
              FROM carpools
             GROUP BY DATE(created_at)
             ORDER BY date
        ')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Trajets d'un conducteur pour son tableau de bord : en cours d'abord, puis
     * ceux qui ont des passagers, puis les autres à venir, puis les passés
     * (terminés, en litige, résolus, annulés). unpaid_bookings compte les
     * réservations dont les crédits sont encore retenus.
     * EN: a driver's trips, the ones needing attention first.
     */
    public function findByDriver(int $driverId): array
    {
        $stmt = $this->db->prepare("
            SELECT id, pickup_location, dropoff_location, departure_time,
                   price_per_seat, total_seats, occupied_seats, status,
                   (SELECT COUNT(*) FROM ride_requests r
                     WHERE r.carpool_id = carpools.id
                       AND r.status IN ('accepted', 'disputed')) AS unpaid_bookings
              FROM carpools
             WHERE driver_id = ?
             ORDER BY CASE
                        WHEN status = 'in progress'                     THEN 1
                        WHEN status = 'upcoming' AND occupied_seats > 0 THEN 2
                        WHEN status = 'upcoming'                        THEN 3
                        ELSE 4
                      END,
                      departure_time
        ");
        $stmt->execute([$driverId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * L'heure qu'il est à Paris, au même format que departure_time.
     *
     * Le conducteur saisit l'heure de Paris et la base la garde telle quelle.
     * PHP, MySQL et TiDB sont réglés en UTC : comparer à NOW() laisserait
     * réserver un trajet parti depuis une heure en hiver, deux en été. PHP
     * connaît ce décalage sans rien installer ; la base aurait besoin de tables
     * de fuseaux horaires, qui ne sont pas toujours chargées.
     *
     * EN: current time in Paris. Departure times are typed and stored as Paris
     * local time while the servers run in UTC, so NOW() would be 1-2 h late.
     */
    private static function parisNow(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('Y-m-d H:i:s');
    }

    /**
     * L'heure de départ est-elle passée ? Les deux textes ont le même format,
     * année en premier : les comparer revient à comparer les dates.
     * EN: is the departure time in the past?
     */
    public static function hasLeft(array $carpool): bool
    {
        return $carpool['departure_time'] <= self::parisNow();
    }

    /**
     * Trajets à venir où il reste une place, selon les critères de la recherche.
     * Un trajet en retard reste « upcoming » pour que son conducteur puisse
     * encore le démarrer, mais il n'est plus proposé.
     * EN: upcoming carpools with a free seat, matching the search criteria.
     *
     * @param array $criteria Voir CarpoolSearch::$criteria : déjà contrôlés.
     */
    public function search(array $criteria): array
    {
        [$where, $values] = self::searchConditions($criteria);
        if (isset($criteria['date'])) {
            // Deux bornes plutôt que DATE(departure_time) = ? : l'index sur le
            // départ reste utilisable. EN: a range keeps the index usable.
            $where .= ' AND c.departure_time >= ? AND c.departure_time < ? + INTERVAL 1 DAY';
            array_push($values, $criteria['date'], $criteria['date']);
        }

        $stmt = $this->db->prepare("
            SELECT c.*, u.name AS driver_name, u.driver_rating, v.make, v.model, v.energy_type
            FROM carpools c
            JOIN users    u ON c.driver_id  = u.id
            JOIN vehicles v ON c.vehicle_id = v.id
            WHERE $where
            ORDER BY c.departure_time, c.id
            LIMIT " . self::MAX_RESULTS);
        $stmt->execute($values);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Le jour le plus proche de celui demandé, avant ou après, qui a des trajets
     * pour les mêmes critères. À égalité, le plus tôt.
     * EN: closest day, before or after, with matching trips; earliest on a tie.
     *
     * @return array{day: string, trips: int}|null
     */
    public function nearestDay(array $criteria): ?array
    {
        [$where, $values] = self::searchConditions($criteria);
        $stmt = $this->db->prepare("
            SELECT day, trips
              FROM (SELECT DATE(c.departure_time) AS day, COUNT(*) AS trips
                      FROM carpools c
                      JOIN users    u ON c.driver_id  = u.id
                      JOIN vehicles v ON c.vehicle_id = v.id
                     WHERE $where
                     GROUP BY DATE(c.departure_time)) AS days
             ORDER BY ABS(DATEDIFF(day, ?)), day
             LIMIT 1
        ");
        $stmt->execute([...$values, $criteria['date']]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Les conditions communes à la recherche et au jour le plus proche, sans la
     * date. Le texte SQL ne reçoit que des « ? » : les valeurs tapées par le
     * visiteur partent à part et ne peuvent pas devenir du SQL.
     * EN: conditions shared by both queries. Typed values are only ever bound.
     *
     * @return array{0: string, 1: array}
     */
    private static function searchConditions(array $criteria): array
    {
        $where = "c.status = 'upcoming' AND c.departure_time > ? AND c.occupied_seats < c.total_seats";
        $values = [self::parisNow()];

        $conditions = [
            'pickup'       => 'c.pickup_location LIKE ?',
            'dropoff'      => 'c.dropoff_location LIKE ?',
            // Addition et non soustraction : une colonne UNSIGNED ne peut pas
            // donner un résultat négatif.
            'min_seats'    => 'c.occupied_seats + ? <= c.total_seats',
            'max_price'    => 'c.price_per_seat <= ?',
            // Durée ou note inconnue : NULL <= ? n'est pas vrai, le trajet est
            // écarté. EN: an unknown duration or rating does not match.
            'max_duration' => 'c.duration_min <= ? * 60',
            'min_rating'   => 'u.driver_rating >= ?',
        ];
        foreach ($conditions as $field => $condition) {
            if (!isset($criteria[$field])) {
                continue;
            }
            $where .= ' AND ' . $condition;
            // « % » et « _ » veulent dire « n'importe quoi » dans un LIKE : ici
            // ce sont des caractères comme les autres.
            $values[] = in_array($field, ['pickup', 'dropoff'], true)
                ? '%' . addcslashes($criteria[$field], '\\%_') . '%'
                : $criteria[$field];
        }
        if (isset($criteria['eco'])) {
            $where .= " AND v.energy_type IN ('electric', 'hybrid')";
        }

        return [$where, $values];
    }

    /**
     * Un trajet avec son conducteur et son véhicule, pour la page de détail.
     * EN: one carpool with its driver and vehicle, for the detail page.
     */
    public function findWithDetails(int $id): ?array
    {
        $stmt = $this->db->prepare('
            SELECT c.*, u.name AS driver_name, u.driver_rating,
                   v.make, v.model, v.energy_type
            FROM carpools c
            JOIN users    u ON c.driver_id  = u.id
            JOIN vehicles v ON c.vehicle_id = v.id
            WHERE c.id = ?
        ');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * EN: stores a new upcoming carpool. Values are checked by the service.
     */
    public function create(array $data): void
    {
        $this->db->prepare("
            INSERT INTO carpools
                (driver_id, vehicle_id, pickup_location, dropoff_location, departure_time,
                 distance_km, duration_min, price_per_seat, total_seats, occupied_seats, status)
            VALUES (:driver_id, :vehicle_id, :pickup_location, :dropoff_location, :departure_time,
                    :distance_km, :duration_min, :price_per_seat, :total_seats, 0, 'upcoming')
        ")->execute($data);
    }

    /**
     * Remplace les informations d'un trajet. L'appelant tient le verrou.
     * EN: replaces a carpool's details. The caller holds the lock.
     */
    public function update(int $id, array $data): void
    {
        $this->db->prepare('
            UPDATE carpools
               SET vehicle_id = :vehicle_id, pickup_location = :pickup_location,
                   dropoff_location = :dropoff_location, departure_time = :departure_time,
                   distance_km = :distance_km, duration_min = :duration_min,
                   price_per_seat = :price_per_seat, total_seats = :total_seats
             WHERE id = :id
        ')->execute(['id' => $id] + $data);
    }

    /**
     * Lit un trajet et le verrouille jusqu'à la fin de la transaction : une
     * autre réservation du même trajet attend ici, puis lit des places à jour.
     * EN: reads and locks the row until the transaction ends.
     */
    public function lock(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM carpools WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Ajoute des places réservées. L'appelant tient le verrou et a vérifié.
     * EN: adds booked seats. The caller holds the lock and has checked them.
     */
    public function takeSeats(int $id, int $seats): void
    {
        $this->db->prepare('UPDATE carpools SET occupied_seats = occupied_seats + ? WHERE id = ?')
            ->execute([$seats, $id]);
    }

    /**
     * Rend des places annulées. L'appelant tient le verrou.
     * EN: gives cancelled seats back. The caller holds the lock.
     */
    public function releaseSeats(int $id, int $seats): void
    {
        $this->db->prepare('UPDATE carpools SET occupied_seats = occupied_seats - ? WHERE id = ?')
            ->execute([$seats, $id]);
    }

    /**
     * Annule un trajet et libère toutes ses places. L'appelant tient le verrou.
     * EN: cancels a carpool and frees every seat. The caller holds the lock.
     */
    public function cancel(int $id): void
    {
        $this->db->prepare("UPDATE carpools SET status = 'canceled', occupied_seats = 0 WHERE id = ?")
            ->execute([$id]);
    }

    /**
     * Change un statut seulement s'il vaut encore $from. Pour les passages qui
     * ne dépendent pas du conducteur : le litige et sa résolution.
     * EN: changes the status only if it is still $from.
     */
    public function transition(int $id, string $from, string $to): bool
    {
        $stmt = $this->db->prepare('UPDATE carpools SET status = ? WHERE id = ? AND status = ?');
        $stmt->execute([$to, $id, $from]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Fait passer un trajet d'un statut au suivant, pour son conducteur.
     *
     * Les conditions sont dans l'UPDATE, pas dans une lecture faite avant :
     * entre les deux, une autre requête pourrait changer le statut. La réponse
     * dit si c'est CETTE requête qui a changé le trajet : sur dix arrivées
     * simultanées, une seule obtient true.
     *
     * EN: moves a carpool to its next status. The conditions live in the UPDATE
     * itself; only the request that really changed the row gets true.
     */
    public function changeStatus(int $id, int $driverId, string $from, string $to): bool
    {
        // Un trajet sans passager ne démarre pas ; un trajet en cours en a
        // toujours au moins un, la condition vaut donc pour les deux étapes.
        $stmt = $this->db->prepare('
            UPDATE carpools
               SET status = :to
             WHERE id = :id
               AND driver_id = :driver_id
               AND status = :from
               AND occupied_seats > 0
        ');
        $stmt->execute(['to' => $to, 'id' => $id, 'driver_id' => $driverId, 'from' => $from]);

        return $stmt->rowCount() === 1;
    }

    /*--------------------------------------------------------------------
      decrementOccupiedSeats()
      FR : Libère des sièges puis vérifie si le covoiturage peut passer
           à « completed ».
      EN : Frees seats and then checks whether the carpool can move to
           “completed” status.
    --------------------------------------------------------------------*/
    public function decrementOccupiedSeats(int $carpoolId, int $seatsToFree): void
    {
        $this->db->prepare("
            UPDATE carpools
               SET occupied_seats = GREATEST(0, occupied_seats - :seats),
                   updated_at     = NOW()
             WHERE id = :id
        ")->execute(['seats' => $seatsToFree, 'id' => $carpoolId]);

        // Vérifie ensuite si le trajet doit être marqué « completed »
        $this->checkAndMarkAsCompleted($carpoolId);
    }

    /*--------------------------------------------------------------------
      checkAndMarkAsCompleted()
      FR : Marque le covoiturage terminé s’il n’y a plus de sièges occupés
           et plus de trajets actifs.
      EN : Marks carpool completed if no occupied seats and no active rides
    --------------------------------------------------------------------*/
    private function checkAndMarkAsCompleted(int $carpoolId): void
    {
        // Récupère driver_id & occupied_seats
        $driverStmt = $this->db->prepare("
            SELECT driver_id, occupied_seats
            FROM carpools
            WHERE id = :id
        ");
        $driverStmt->execute(['id' => $carpoolId]);
        $carpoolData = $driverStmt->fetch(PDO::FETCH_ASSOC);
        if (!$carpoolData) return;

        $driverId      = $carpoolData['driver_id'];
        $occupiedSeats = (int)$carpoolData['occupied_seats'];

        // Compte rides encore actifs (≠ completed / cancelled)
        $checkStmt = $this->db->prepare("
            SELECT COUNT(*) AS count
            FROM rides
            WHERE driver_id = :driver_id
              AND status NOT IN ('completed','cancelled')
        ");
        $checkStmt->execute(['driver_id' => $driverId]);
        $remaining = $checkStmt->fetch(PDO::FETCH_ASSOC);

        // Si plus de rides actifs et 0 seat occupé → status completed
        if ((int)$remaining['count'] === 0 && $occupiedSeats === 0) {
            $this->db->prepare("
                UPDATE carpools
                   SET status = 'completed',
                       updated_at = NOW()
                 WHERE id = :id
            ")->execute(['id' => $carpoolId]);
        }
    }

    /*--------------------------------------------------------------------
      markAsCompletedIfEligible()
      FR : API publique – délègue à checkAndMarkAsCompleted
      EN : Public wrapper – delegates to checkAndMarkAsCompleted
    --------------------------------------------------------------------*/
    public function markAsCompletedIfEligible(int $carpoolId, int $driverId): void
    {
        // La logique est centralisée dans checkAndMarkAsCompleted()
        $this->checkAndMarkAsCompleted($carpoolId);
    }

    /*--------------------------------------------------------------------
      getActiveCarpoolId()
      FR : Renvoie l’ID du covoiturage ‘upcoming’ du conducteur
      EN : Return driver’s ‘upcoming’ carpool ID
    --------------------------------------------------------------------*/
    public function getActiveCarpoolId(int $driverId): ?int
    {
        $stmt = $this->db->prepare("
            SELECT id
            FROM carpools
            WHERE driver_id = :driver_id
              AND status = 'upcoming'
            LIMIT 1
        ");
        $stmt->execute(['driver_id' => $driverId]);
        $carpool = $stmt->fetch(PDO::FETCH_ASSOC);
        return $carpool ? (int)$carpool['id'] : null;
    }

    /*--------------------------------------------------------------------
      updateCarpoolStatusByRide()
      FR : Appelé lorsqu’un ride change de statut ; met à jour seats et
           potentiellement le statut du covoiturage.
      EN : Called when a ride’s status changes; updates seats and possibly
           carpool status.
    --------------------------------------------------------------------*/
    public function updateCarpoolStatusByRide(int $rideId): void
    {
        // Passenger_count + driver_id via jointure ride / ride_requests
        $stmt = $this->db->prepare("
            SELECT r.driver_id, rr.passenger_count
            FROM rides r
            JOIN ride_requests rr ON r.passenger_id = rr.passenger_id
            WHERE r.id = :ride_id
        ");
        $stmt->execute(['ride_id' => $rideId]);
        $rideInfo = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$rideInfo) return;

        $carpoolId = $this->getActiveCarpoolId($rideInfo['driver_id']);
        if ($carpoolId !== null) {
            $this->decrementOccupiedSeats($carpoolId, (int)$rideInfo['passenger_count']);
            // checkAndMarkAsCompleted appelé dans decrementOccupiedSeats
        }
    }
}
