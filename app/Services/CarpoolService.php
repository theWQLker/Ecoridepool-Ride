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

    /**
     * Le conducteur démarre son trajet (upcoming → in progress).
     * EN: the driver starts their own carpool.
     *
     * @throws Refusal
     */
    public function start(int $carpoolId, int $driverId): void
    {
        if (!$this->carpools->changeStatus($carpoolId, $driverId, 'upcoming', 'in progress')) {
            throw $this->explainRefusal($carpoolId, $driverId, 'démarrer');
        }
    }

    /**
     * Le conducteur clôture son trajet : chaque réservation se termine et se
     * partage. 24 crédits payés = 22 au conducteur + 2 à la plateforme, puis en
     * électrique 1 crédit passe de la plateforme au passager. La somme des
     * mouvements d'une réservation terminée vaut donc toujours 0.
     *
     * EN: the driver closes their carpool. Each booking is split between driver
     * and platform, then the eco bonus moves from platform to passenger.
     *
     * @throws Refusal
     */
    public function close(int $carpoolId, int $driverId): void
    {
        Transaction::run($this->db, function () use ($carpoolId, $driverId): void {
            // Première écriture de la transaction : elle verrouille le trajet.
            // Une deuxième clôture attend ici, puis ne trouve plus « in
            // progress » et ne paie rien.
            if (!$this->carpools->changeStatus($carpoolId, $driverId, 'in progress', 'completed')) {
                throw $this->explainRefusal($carpoolId, $driverId, 'clôturer');
            }

            $energy = $this->carpools->findWithDetails($carpoolId)['energy_type'];
            $bookings = $this->bookings->lockAccepted($carpoolId);

            foreach ($bookings as $booking) {
                $bookingId = (int) $booking['id'];
                $this->bookings->complete($bookingId);
                $this->movements->recordForPlatform('commission', (int) $booking['commission'], $bookingId);

                $bonus = CreditRules::ecoBonus(self::paid($booking), $energy);
                if ($bonus > 0) {
                    $this->movements->record((int) $booking['passenger_id'], 'eco_bonus', $bonus, $bookingId);
                    $this->movements->recordForPlatform('eco_bonus', -$bonus, $bookingId);
                }
            }

            // Le conducteur en dernier, dans une boucle à part : une réservation
            // verrouille le passager puis le conducteur, on garde cet ordre.
            foreach ($bookings as $booking) {
                $earning = self::paid($booking) - (int) $booking['commission'];
                $this->movements->record($driverId, 'earning', $earning, (int) $booking['id']);
            }
        });
    }

    /**
     * Ce que le passager a payé, au prix figé le jour de sa réservation.
     */
    private static function paid(array $booking): int
    {
        return $booking['passenger_count'] * $booking['price_per_seat'];
    }

    /**
     * Pourquoi le trajet n'a pas changé de statut. Cette lecture vient après le
     * refus et ne sert qu'au message : l'UPDATE a déjà décidé.
     * EN: reads the carpool after the refusal, only to explain it.
     */
    private function explainRefusal(int $carpoolId, int $driverId, string $action): Refusal
    {
        $carpool = $this->carpools->findWithDetails($carpoolId);

        if ($carpool === null) {
            return new Refusal("Ce trajet n'existe pas.", 404);
        }

        // Avant tout message sur le statut : l'état du trajet d'un autre
        // conducteur ne regarde pas celui qui demande.
        if ((int) $carpool['driver_id'] !== $driverId) {
            return new Refusal('Action refusée : ce trajet appartient à un autre conducteur.', 403);
        }

        if ($action === 'démarrer' && $carpool['status'] === 'upcoming') {
            return new Refusal("Impossible de démarrer : aucun passager n'a réservé ce trajet.", 400);
        }

        $reason = match ($carpool['status']) {
            'upcoming'    => "ce trajet n'a pas encore démarré.",
            'in progress' => 'ce trajet est déjà en cours.',
            'completed'   => 'ce trajet est déjà terminé.',
            'disputed'    => "ce trajet fait l'objet d'un litige.",
            'resolved'    => 'ce trajet est clos, son litige est résolu.',
            'canceled'    => 'ce trajet est annulé.',
        };

        // 409 Conflict : la demande est correcte et vient du bon conducteur,
        // c'est l'état du trajet qui s'y oppose.
        return new Refusal("Impossible de {$action} : {$reason}", 409);
    }
}
