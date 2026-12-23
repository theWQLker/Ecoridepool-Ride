<?php

namespace App\Models;

use PDO;

/**
 * Table `ride_reviews` : l'avis d'un passager sur un trajet terminé.
 * EN: a passenger's review of a completed ride.
 */
class Review
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * Enregistre un avis, en attente de relecture.
     *
     * Le conducteur noté est lu dans la réservation, pas dans le formulaire :
     * un champ caché se modifie, et la note irait à quelqu'un d'autre. Si la
     * réservation n'est pas à ce passager ou pas terminée, le SELECT ne trouve
     * rien et rien n'est écrit.
     *
     * EN: the reviewed driver comes from the booking, never from the form.
     *
     * @return bool false si ce passager ne peut pas noter cette réservation.
     */
    public function create(int $bookingId, int $reviewerId, int $rating, string $comment): bool
    {
        $stmt = $this->db->prepare("
            INSERT INTO ride_reviews (ride_request_id, reviewer_id, target_id, rating, comment, status)
            SELECT id, passenger_id, driver_id, ?, ?, 'pending'
              FROM ride_requests
             WHERE id = ? AND passenger_id = ? AND status = 'completed'
        ");
        $stmt->execute([$rating, $comment, $bookingId, $reviewerId]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Le conducteur visé par un avis, ou null si l'avis n'existe pas.
     * EN: the driver a review is about, or null.
     */
    public function findDriverId(int $id): ?int
    {
        $stmt = $this->db->prepare('SELECT target_id FROM ride_reviews WHERE id = ?');
        $stmt->execute([$id]);
        $driverId = $stmt->fetchColumn();

        return $driverId === false ? null : (int) $driverId;
    }

    /**
     * Publie ou refuse un avis encore en attente. La condition est dans l'UPDATE : une
     * page restée ouverte ne change pas ce qu'un autre employé a déjà décidé.
     * EN: moderates a review only while it is still pending.
     */
    public function moderate(int $id, string $status): bool
    {
        $stmt = $this->db->prepare("UPDATE ride_reviews SET status = ? WHERE id = ? AND status = 'pending'");
        $stmt->execute([$status, $id]);

        return $stmt->rowCount() === 1;
    }

    /**
     * EN: deletes a review.
     */
    public function delete(int $id): void
    {
        $this->db->prepare('DELETE FROM ride_reviews WHERE id = ?')->execute([$id]);
    }

    /**
     * Avis à relire par un employé, avec leur auteur, le conducteur et le trajet. Le
     * plus ancien en premier.
     * EN: reviews waiting for moderation, oldest first.
     */
    public function findPending(): array
    {
        return $this->db->query("
            SELECT a.*, p.name AS author_name, d.name AS driver_name,
                   r.pickup_location, r.dropoff_location, c.departure_time
              FROM ride_reviews a
              JOIN users p ON p.id = a.reviewer_id
              JOIN users d ON d.id = a.target_id
              JOIN ride_requests r ON r.id = a.ride_request_id
              JOIN carpools c ON c.id = r.carpool_id
             WHERE a.status = 'pending'
             ORDER BY a.created_at, a.id
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Avis approuvés reçus par un conducteur : les seuls qui s'affichent, et
     * les seuls qui comptent dans sa note.
     * EN: approved reviews received by a driver.
     */
    public function findApprovedFor(int $driverId): array
    {
        $stmt = $this->db->prepare("
            SELECT a.rating, a.comment, a.created_at, u.name AS reviewer_name
              FROM ride_reviews a
              JOIN users u ON u.id = a.reviewer_id
             WHERE a.target_id = ? AND a.status = 'approved'
             ORDER BY a.created_at DESC
        ");
        $stmt->execute([$driverId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Avis écrits par un passager, sauf ceux qu'un employé a refusés.
     * EN: reviews written by a passenger, rejected ones excluded.
     */
    public function findWrittenBy(int $passengerId): array
    {
        $stmt = $this->db->prepare("
            SELECT a.rating, a.comment, u.name AS driver_name
              FROM ride_reviews a
              JOIN users u ON u.id = a.target_id
             WHERE a.reviewer_id = ? AND a.status <> 'rejected'
             ORDER BY a.created_at DESC
        ");
        $stmt->execute([$passengerId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
