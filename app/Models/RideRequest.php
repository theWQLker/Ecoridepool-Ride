<?php

namespace App\Models;

use PDO;

class RideRequest
{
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
    public function lock(int $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM ride_requests WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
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
            SELECT r.*, c.departure_time, c.status AS carpool_status,
                   EXISTS (SELECT 1 FROM ride_reviews a WHERE a.ride_request_id = r.id) AS review_exists
              FROM ride_requests r
              JOIN carpools c ON c.id = r.carpool_id
             WHERE r.passenger_id = ?
             ORDER BY c.departure_time DESC
        ');
        $stmt->execute([$passengerId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Nombre de trajets terminés d'un passager, ceux qu'il a signalés compris.
     * EN: completed trips count, reported ones included.
     */
    public function countCompleted(int $passengerId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM ride_requests WHERE passenger_id = ? AND status IN ('completed', 'disputed')");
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
     * Réservations encore à terminer sur un trajet, verrouillées.
     * Triées par passager : deux clôtures qui ont des passagers en commun les
     * créditent dans le même ordre et ne se bloquent pas l'une l'autre.
     * EN: bookings left to complete, locked, always in the same order.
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
     * Termine UNE réservation, par son id : ce qui est payé est exactement ce
     * qui est terminé.
     * EN: completes one booking by id, so what is paid is what is completed.
     */
    public function complete(int $id): void
    {
        $this->db->prepare("UPDATE ride_requests SET status = 'completed', completed_at = NOW() WHERE id = ?")
            ->execute([$id]);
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
