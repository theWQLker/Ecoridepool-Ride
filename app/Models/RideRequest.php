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
     * Ce passager a-t-il déjà une réservation sur ce trajet ?
     * EN: does this passenger already have a booking on this carpool?
     */
    public function existsFor(int $passengerId, int $carpoolId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM ride_requests WHERE passenger_id = ? AND carpool_id = ?');
        $stmt->execute([$passengerId, $carpoolId]);

        return $stmt->fetchColumn() !== false;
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
