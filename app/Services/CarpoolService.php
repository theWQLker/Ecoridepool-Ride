<?php

namespace App\Services;

use App\Models\Carpool;
use App\Models\CreditMovement;
use App\Models\RideRequest;
use App\Models\User;
use PDO;

/**
 * Les actions sur un trajet qui touchent plusieurs tables à la fois.
 *
 * Les verrous sont toujours pris dans le même ordre : le trajet, puis les
 * passagers, puis le conducteur. Deux actions qui se croisent s'attendent ; si
 * l'ordre variait, chacune pourrait attendre l'autre sans fin (interblocage).
 *
 * EN: carpool actions spanning several tables. Locks are always taken in the
 * same order (carpool, passengers, driver) so that two actions never deadlock.
 */
class CarpoolService
{
    private Carpool $carpools;
    private RideRequest $bookings;
    private User $users;
    private CreditMovement $movements;

    public function __construct(private PDO $db)
    {
        $this->carpools = new Carpool($db);
        $this->bookings = new RideRequest($db);
        $this->users = new User($db);
        $this->movements = new CreditMovement($db);
    }

    /**
     * Réserve des places : la réservation, les places et le débit sont écrits
     * ensemble ou pas du tout.
     *
     * Les contrôles se font APRÈS les verrous. Avant, ils se faisaient sans :
     * deux passagers lisaient « 1 place libre » en même temps et la prenaient
     * tous les deux.
     *
     * EN: books seats in one transaction. Checks run after the locks, so what
     * was read cannot change before it is written.
     *
     * @return array{cost: int, commission: int}
     * @throws Refusal si une règle s'y oppose ; rien n'est alors écrit.
     */
    public function book(int $carpoolId, int $passengerId, int $seats): array
    {
        if ($seats < 1) {
            throw new Refusal('Indiquez au moins une place.', 400);
        }

        try {
            return Transaction::run($this->db, function () use ($carpoolId, $passengerId, $seats): array {
                $carpool = $this->carpools->lock($carpoolId);
                if ($carpool === null) {
                    throw new Refusal("Ce trajet n'existe pas.", 404);
                }
                if ((int) $carpool['driver_id'] === $passengerId) {
                    throw new Refusal('Vous ne pouvez pas réserver votre propre trajet.', 403);
                }
                if ($carpool['status'] !== 'upcoming') {
                    throw new Refusal("Réservation impossible : ce trajet n'est plus à venir.");
                }

                $balance = $this->users->lockBalance($passengerId);

                if ($this->bookings->existsFor($passengerId, $carpoolId)) {
                    throw new Refusal('Vous avez déjà réservé ce trajet.');
                }

                $free = $carpool['total_seats'] - $carpool['occupied_seats'];
                if ($seats > $free) {
                    throw new Refusal("Réservation impossible, places restantes : {$free}.");
                }

                // Prix relu en base, jamais reçu du formulaire.
                $cost = $seats * (int) $carpool['price_per_seat'];
                if ($balance < $cost) {
                    throw new Refusal("Il vous faut {$cost} crédits pour réserver, vous en avez {$balance}.");
                }

                $commission = CreditRules::commission($seats);
                $bookingId = $this->bookings->book($carpool, $passengerId, $seats, $commission);
                $this->carpools->takeSeats($carpoolId, $seats);
                $this->movements->record($passengerId, 'booking', -$cost, $bookingId);

                return ['cost' => $cost, 'commission' => $commission];
            });
        } catch (\PDOException $e) {
            // 1062 : unicité (passager, trajet). La base reste la dernière
            // garantie si une réservation échappe au contrôle ci-dessus.
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new Refusal('Vous avez déjà réservé ce trajet.');
            }
            throw $e;
        }
    }
}
