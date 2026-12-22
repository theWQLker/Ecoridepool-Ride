<?php

namespace App\Services;

use App\Models\Review;
use App\Models\User;
use PDO;

/**
 * Les avis et la note du conducteur, qui en dépend.
 *
 * La note est recalculée à chaque relecture, à partir des avis approuvés.
 * Avant, elle était écrite une fois dans les données de test et ne bougeait
 * plus.
 *
 * EN: reviews, and the driver rating computed from the approved ones.
 */
class ReviewService
{
    private Review $reviews;
    private User $users;

    public function __construct(private PDO $db)
    {
        $this->reviews = new Review($db);
        $this->users = new User($db);
    }

    /**
     * Un passager note le conducteur d'un trajet terminé.
     * EN: a passenger rates the driver of a completed ride.
     *
     * @throws Refusal
     */
    public function submit(int $bookingId, int $passengerId, ?int $rating, string $comment): void
    {
        // Aussi vérifié par la base, sauf si elle ignore ses CHECK (TiDB).
        if ($rating === null || $rating < 1 || $rating > 5) {
            throw new Refusal('Avis refusé : la note est un nombre entier de 1 à 5.', 400);
        }

        try {
            if (!$this->reviews->create($bookingId, $passengerId, $rating, $comment)) {
                throw new Refusal('Avis refusé : vous ne pouvez noter que vos trajets terminés.', 403);
            }
        } catch (\PDOException $e) {
            // 1062 : un avis existe déjà pour cette réservation.
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new Refusal('Vous avez déjà noté ce trajet.');
            }
            throw $e;
        }
    }

    /** EN: an employee approves a review; it now counts in the rating. */
    public function approve(int $reviewId): void
    {
        $this->changeAndRate($reviewId, fn () => $this->reviews->setStatus($reviewId, 'approved'));
    }

    /** EN: an employee rejects a review; it is neither shown nor counted. */
    public function reject(int $reviewId): void
    {
        $this->changeAndRate($reviewId, fn () => $this->reviews->setStatus($reviewId, 'rejected'));
    }

    /** EN: an employee deletes a review. */
    public function delete(int $reviewId): void
    {
        $this->changeAndRate($reviewId, fn () => $this->reviews->delete($reviewId));
    }

    /**
     * L'avis change et la note suit, dans la même transaction : la moyenne
     * affichée correspond toujours aux avis affichés.
     */
    private function changeAndRate(int $reviewId, callable $change): void
    {
        Transaction::run($this->db, function () use ($reviewId, $change): void {
            $driverId = $this->reviews->findDriverId($reviewId);
            if ($driverId === null) {
                return; // Avis déjà supprimé : rien à faire.
            }

            // Verrou sur le conducteur : deux employés qui relisent deux avis du
            // même conducteur passent l'un après l'autre, le second calcul voit
            // le premier avis.
            $this->users->lockBalance($driverId);
            $change();
            $this->users->refreshRating($driverId);
        });
    }
}
