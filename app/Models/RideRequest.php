<?php

namespace App\Models;

use PDO;

class RideRequest
{
    /** Jours laissés au passager pour répondre, avant qu'un employé puisse décider. */
    public const ANSWER_DAYS = 7;

    /**
     * Sans réponse depuis trop longtemps. completed_at et NOW() viennent de la
     * même horloge, celle de la base : aucun décalage à corriger.
     * EN: no answer within the delay, both times from the database clock.
     */
    private const UNANSWERED = "r.status = 'accepted' AND r.completed_at <= NOW() - INTERVAL " . self::ANSWER_DAYS . ' DAY';

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Enregistre une réservation acceptée. Le prix et la commission sont
     * recopiés : ils restent ceux du jour, même si le trajet change ensuite.
     * EN: stores an accepted booking, with its price and commission frozen.
     *
     * @param array $carpool Ligne du trajet, lue sous verrou.
     */
    public function book(array $carpool, int $passengerId, int $seats, int $commission): int
    {
        $this->db->prepare("
            INSERT INTO ride_requests
                (passenger_id, driver_id, carpool_id, pickup_location, dropoff_location,
                 passenger_count, price_per_seat, commission, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'accepted')
        ")->execute([
            $passengerId,
            $carpool['driver_id'],
            $carpool['id'],
            $carpool['pickup_location'],
            $carpool['dropoff_location'],
            $seats,
            $carpool['price_per_seat'],
            $commission,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * EN: one booking by id, or null.
     */
    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM ride_requests WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Relit une réservation et la verrouille. À appeler après Carpool::lock,
     * comme partout ailleurs.
     * EN: reads and locks a booking. The carpool must already be locked.
     */
    public function lock(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM ride_requests WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * EN: changes a booking's status. The caller holds the lock.
     */
    public function setStatus(int $id, string $status): void
    {
        $this->db->prepare('UPDATE ride_requests SET status = ? WHERE id = ?')->execute([$status, $id]);
    }

    /**
     * Réservations d'un passager avec leur trajet, et si l'avis est déjà donné.
     * Départ et arrivée viennent de la réservation : si elle est annulée, le
     * conducteur a pu modifier le trajet ensuite.
     * EN: a passenger's bookings with their trip and whether it was reviewed.
     */
    public function historyOf(int $passengerId): array
    {
        $stmt = $this->db->prepare('
            SELECT r.*, c.departure_time, c.status AS carpool_status, d.name AS driver_name,
                   EXISTS (SELECT 1 FROM ride_reviews a WHERE a.ride_request_id = r.id) AS review_exists
              FROM ride_requests r
              JOIN carpools c ON c.id = r.carpool_id
              JOIN users d ON d.id = r.driver_id
             WHERE r.passenger_id = ?
             ORDER BY c.departure_time DESC
        ');
        $stmt->execute([$passengerId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Nombre de trajets arrivés d'un passager, quelle que soit sa réponse.
     * EN: number of trips that reached their destination, whatever the answer.
     */
    public function countCompleted(int $passengerId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM ride_requests WHERE passenger_id = ? AND completed_at IS NOT NULL");
        $stmt->execute([$passengerId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Une réservation terminée de ce passager, avec le nom du conducteur ; null
     * si elle n'est pas à ce passager ou pas terminée.
     * EN: a passenger's own completed booking, or null.
     */
    public function findCompleted(int $id, int $passengerId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT r.*, u.name AS driver_name
              FROM ride_requests r
              JOIN users u ON u.id = r.driver_id
             WHERE r.id = ? AND r.passenger_id = ? AND r.status = 'completed'
        ");
        $stmt->execute([$id, $passengerId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Une réservation active de ce passager avec son trajet, pour l'écran de
     * confirmation. Le passager est dans la requête : changer le numéro dans l'URL
     * ne montre pas la réservation d'un autre.
     * EN: a passenger's own active booking with its trip, or null.
     */
    public function findActive(int $id, int $passengerId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT r.*, c.departure_time, d.name AS driver_name, d.driver_rating,
                   v.make, v.model, v.energy_type
              FROM ride_requests r
              JOIN carpools c ON c.id = r.carpool_id
              JOIN vehicles v ON v.id = c.vehicle_id
              JOIN users d ON d.id = r.driver_id
             WHERE r.id = ? AND r.passenger_id = ? AND r.status = 'accepted'
        ");
        $stmt->execute([$id, $passengerId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * La réservation de ce passager sur ce trajet, annulée comprise, ou null.
     * EN: this passenger's booking on this carpool, canceled or not, or null.
     */
    public function findFor(int $passengerId, int $carpoolId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, status FROM ride_requests WHERE passenger_id = ? AND carpool_id = ?');
        $stmt->execute([$passengerId, $carpoolId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Remet en service une réservation annulée, avec les conditions du jour. La
     * base n'accepte qu'une ligne par passager et par trajet : on ne peut pas
     * en ajouter une deuxième. L'ancien débit et son remboursement restent
     * dans les mouvements de crédits.
     * EN: reactivates a canceled booking with today's price. Only one row per
     * passenger and carpool is allowed; past movements keep the history.
     *
     * @param array $carpool Ligne du trajet, lue sous verrou.
     */
    public function rebook(int $id, array $carpool, int $seats, int $commission): void
    {
        $this->db->prepare("
            UPDATE ride_requests
               SET pickup_location = ?, dropoff_location = ?, passenger_count = ?,
                   price_per_seat = ?, commission = ?, status = 'accepted',
                   created_at = CURRENT_TIMESTAMP
             WHERE id = ?
        ")->execute([
            $carpool['pickup_location'],
            $carpool['dropoff_location'],
            $seats,
            $carpool['price_per_seat'],
            $commission,
            $id,
        ]);
    }

    /**
     * Réservations actives d'un trajet, verrouillées, toujours dans le même
     * ordre.
     * EN: active bookings of a carpool, locked, always in the same order.
     */
    public function lockAccepted(int $carpoolId): array
    {
        $stmt = $this->db->prepare("
            SELECT id, passenger_id, passenger_count, price_per_seat, commission
              FROM ride_requests
             WHERE carpool_id = ? AND status = 'accepted'
             ORDER BY passenger_id
               FOR UPDATE
        ");
        $stmt->execute([$carpoolId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Note l'heure d'arrivée sur chaque réservation active. Le statut ne change
     * pas : les crédits restent retenus jusqu'à la réponse du passager.
     * EN: stamps the arrival time. Credits stay held until the passenger answers.
     */
    public function markArrived(int $carpoolId): void
    {
        $this->db->prepare("UPDATE ride_requests SET completed_at = NOW() WHERE carpool_id = ? AND status = 'accepted'")
            ->execute([$carpoolId]);
    }

    /**
     * Enregistre un signalement. L'appelant tient le verrou.
     * EN: stores a passenger's report. The caller holds the lock.
     */
    public function report(int $id, string $comment): void
    {
        $this->db->prepare("UPDATE ride_requests SET status = 'disputed', report_comment = ? WHERE id = ?")
            ->execute([$comment, $id]);
    }

    /**
     * Note qui a tranché et quand. Le commentaire du passager reste.
     * EN: records who decided and when. The report itself is kept.
     */
    public function recordDecision(int $id, int $employeeId): void
    {
        $this->db->prepare('UPDATE ride_requests SET decided_by = ?, decided_at = NOW() WHERE id = ?')
            ->execute([$employeeId, $id]);
    }

    /**
     * EN: has this passenger been silent for longer than the allowed delay?
     */
    public function isUnanswered(int $id): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM ride_requests r WHERE r.id = ? AND ' . self::UNANSWERED);
        $stmt->execute([$id]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * EN: is there still a report waiting for a decision on this carpool?
     */
    public function hasOpenReport(int $carpoolId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM ride_requests WHERE carpool_id = ? AND status = 'disputed' LIMIT 1");
        $stmt->execute([$carpoolId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Adresse des passagers et description du trajet, pour leur écrire.
     * EN: passengers' addresses and trip details, for emails.
     *
     * @param int[] $ids
     */
    public function findContacts(array $ids): array
    {
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("
            SELECT p.email, r.pickup_location, r.dropoff_location, c.departure_time
              FROM ride_requests r
              JOIN users p ON p.id = r.passenger_id
              JOIN carpools c ON c.id = r.carpool_id
             WHERE r.id IN ($marks)
        ");
        $stmt->execute($ids);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** EN: reports waiting for an employee, oldest trip first. */
    public function findOpenReports(): array
    {
        return $this->findCases("r.status = 'disputed'", 'r.completed_at, r.id');
    }

    /**
     * Combien de litiges attendent, et depuis combien de jours le plus ancien trajet est
     * arrivé. Aucun nom : l'admin n'a pas la modération dans ses droits.
     * EN: number of open reports and age of the oldest one, without personal data.
     *
     * @return array{count: int, oldest_days: int}
     */
    public function openReportsSummary(): array
    {
        $row = $this->db->query("
            SELECT COUNT(*) AS count, COALESCE(MAX(DATEDIFF(NOW(), completed_at)), 0) AS oldest_days
              FROM ride_requests
             WHERE status = 'disputed'
        ")->fetch(PDO::FETCH_ASSOC);

        return array_map('intval', $row);
    }

    /** EN: trips the passenger never answered about, oldest first. */
    public function findUnanswered(): array
    {
        return $this->findCases(self::UNANSWERED, 'r.completed_at, r.id');
    }

    /** EN: what employees have decided, latest first. */
    public function findDecided(): array
    {
        return $this->findCases('r.decided_at IS NOT NULL', 'r.decided_at DESC, r.id DESC');
    }

    /**
     * Les dossiers de l'espace employé. Noms et mails des deux personnes : cette
     * lecture ne sert qu'à /employee, fermé aux autres rôles.
     * EN: cases for the employee area only, since it exposes names and emails.
     *
     * @param string $where Condition écrite dans cette classe, jamais reçue.
     */
    private function findCases(string $where, string $order): array
    {
        return $this->db->query("
            SELECT r.id, r.carpool_id, r.status, r.passenger_count, r.price_per_seat, r.commission,
                   r.pickup_location, r.dropoff_location, r.completed_at,
                   r.report_comment, r.decided_at, c.departure_time,
                   p.name AS passenger_name, p.email AS passenger_email,
                   d.name AS driver_name, d.email AS driver_email,
                   e.name AS decided_by_name
              FROM ride_requests r
              JOIN carpools c ON c.id = r.carpool_id
              JOIN users p ON p.id = r.passenger_id
              JOIN users d ON d.id = r.driver_id
              LEFT JOIN users e ON e.id = r.decided_by
             WHERE $where
             ORDER BY $order
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Store a new ride request (passenger)
     * Enregistrer une demande de trajet (passager)
     */
    public function create(array $data): bool
    {
        $stmt = $this->db->prepare("INSERT INTO ride_requests (passenger_id, pickup_location, dropoff_location, passenger_count, status) 
                                     VALUES (:passenger_id, :pickup, :dropoff, :passenger_count, 'pending')");

        return $stmt->execute([
            'passenger_id' => $data['passenger_id'],
            'pickup' => $data['pickup_location'],
            'dropoff' => $data['dropoff_location'],
            'passenger_count' => $data['passenger_count']
        ]);
    }

    /**
     * Get all pending ride requests
     * Obtenir toutes les demandes en attente
     */
    public function getPending(): array
    {
        $stmt = $this->db->query("SELECT * FROM ride_requests WHERE status = 'pending' ORDER BY created_at DESC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Update the status of a ride request
     * Mettre à jour le statut d'une demande
     */
    public function updateStatus(int $id, string $status): bool
    {
        $stmt = $this->db->prepare("UPDATE ride_requests SET status = :status WHERE id = :id");
        return $stmt->execute(['status' => $status, 'id' => $id]);
    }
} 
