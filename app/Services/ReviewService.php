<?php

namespace App\Services;

use App\Models\RideRequest;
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
    /** Longueur maximum d'un commentaire. EN: longest comment accepted. */
    public const MAX_COMMENT_LENGTH = 1000;

    private Review $reviews;
    private User $users;
    private RideRequest $bookings;

    public function __construct(private PDO $db)
    {
        $this->reviews = new Review($db);
        $this->users = new User($db);
        $this->bookings = new RideRequest($db);
    }

    /**
     * Un passager note le conducteur, une fois sa réservation payée.
     * EN: a passenger rates the driver, once the booking has been paid.
     *
     * @throws Refusal
     */
    public function submit(int $bookingId, int $passengerId, ?int $rating, string $comment): void
    {
        // Aussi vérifié par la base, sauf si elle ignore ses CHECK (TiDB).
        if ($rating === null || $rating < 1 || $rating > 5) {
            throw new Refusal('Avis refusé : la note est un nombre entier de 1 à 5.', 400);
        }
        // Déjà obligatoire dans la page. Trop long, il provoquait une erreur 500.
        // EN: required by the page too; an oversized comment used to end in a 500.
        if ($comment === '' || mb_strlen($comment) > self::MAX_COMMENT_LENGTH) {
            throw new Refusal('Avis refusé : écrivez un commentaire de ' . self::MAX_COMMENT_LENGTH . ' caractères au maximum.', 400);
        }

        try {
            Transaction::run($this->db, function () use ($bookingId, $passengerId, $rating, $comment): void {
                $booking = $this->bookings->lock($bookingId);
                if ($booking === null || (int) $booking['passenger_id'] !== $passengerId) {
                    throw new Refusal('Avis refusé : vous ne pouvez noter que vos trajets terminés.', 403);
                }

                // Écrire l'avis verrouille les deux comptes par les clés
                // étrangères : on les prend avant, dans l'ordre commun, sinon un
                // paiement au même moment pourrait bloquer les deux.
                // EN: the insert locks both accounts through foreign keys.
                $this->users->lockBalances([$passengerId, (int) $booking['driver_id']]);

                if (!$this->reviews->create($bookingId, $passengerId, $rating, $comment)) {
                    throw new Refusal('Avis refusé : vous ne pouvez noter que vos trajets terminés.', 403);
                }
            });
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
        $this->moderate($reviewId, 'approved');
    }

    /** EN: an employee rejects a review; it is neither shown nor counted. */
    public function reject(int $reviewId): void
    {
        $this->moderate($reviewId, 'rejected');
    }

    /**
     * Un avis se relit une seule fois. Sans ce refus, l'employé lirait « Avis publié »
     * alors qu'un collègue l'avait déjà refusé.
     * EN: a review is moderated once; a second decision is refused.
     *
     * @throws Refusal
     */
    private function moderate(int $reviewId, string $status): void
    {
        $done = false;
        $this->changeAndRate($reviewId, function () use ($reviewId, $status, &$done): void {
            $done = $this->reviews->moderate($reviewId, $status);
        });
        if (!$done) {
            throw new Refusal('Décision impossible : cet avis est déjà relu, ou supprimé.');
        }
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
