<?php

namespace App\Services;

use App\Models\Carpool;
use App\Models\CreditMovement;
use App\Models\RideRequest;
use App\Models\User;
use App\Models\Vehicle;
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
    private Vehicle $vehicles;
    private CreditMovement $movements;

    public function __construct(private PDO $db)
    {
        $this->carpools = new Carpool($db);
        $this->bookings = new RideRequest($db);
        $this->users = new User($db);
        $this->vehicles = new Vehicle($db);
        $this->movements = new CreditMovement($db);
    }

    /**
     * Publie un trajet à venir.
     * EN: publishes an upcoming carpool.
     *
     * @param array $form Champs du formulaire, tels que reçus.
     * @throws Refusal
     */
    public function publish(int $driverId, array $form): void
    {
        $this->carpools->create(['driver_id' => $driverId] + $this->checkForm($driverId, $form));
    }

    /**
     * Modifie un trajet à venir que personne n'a réservé. Les contrôles sont
     * ceux de la publication.
     * EN: edits an upcoming carpool nobody has booked, with the same checks.
     *
     * @param array $form Champs du formulaire, tels que reçus.
     * @throws Refusal
     */
    public function edit(int $carpoolId, int $driverId, array $form): void
    {
        Transaction::run($this->db, function () use ($carpoolId, $driverId, $form): void {
            $this->lockEditable($carpoolId, $driverId);
            $this->carpools->update($carpoolId, $this->checkForm($driverId, $form));
        });
    }

    /**
     * Le trajet à montrer dans le formulaire de modification.
     * EN: the carpool to show in the edit form.
     *
     * @throws Refusal
     */
    public function findEditable(int $carpoolId, int $driverId): array
    {
        return Transaction::run($this->db, fn (): array => $this->lockEditable($carpoolId, $driverId));
    }

    /**
     * Un trajet réservé ne se modifie pas : le passager a accepté cette date,
     * ce lieu et ce prix. Le verrou empêche une réservation d'arriver entre ce
     * contrôle et l'écriture.
     * EN: a booked carpool cannot change. The lock keeps a booking from
     * slipping in between this check and the write.
     */
    private function lockEditable(int $carpoolId, int $driverId): array
    {
        $carpool = $this->lockOwnUpcoming($carpoolId, $driverId, 'de modifier');
        if ($carpool['occupied_seats'] > 0) {
            throw new Refusal('Impossible de modifier : un passager a déjà réservé ce trajet.');
        }

        return $carpool;
    }

    /**
     * Contrôle un trajet reçu d'un formulaire, à la publication comme à la
     * modification. Le formulaire guide le conducteur, mais une requête directe
     * passe à côté : chaque valeur est donc revérifiée ici.
     *
     * EN: validates submitted carpool data (publishing and editing). Checked on
     * the server, since a direct request bypasses the form.
     *
     * @throws Refusal
     */
    private function checkForm(int $driverId, array $form): array
    {
        $pickup = trim((string) ($form['pickup_location'] ?? ''));
        $dropoff = trim((string) ($form['dropoff_location'] ?? ''));
        if ($pickup === '' || $dropoff === '') {
            throw new Refusal("Indiquez le lieu de départ et le lieu d'arrivée.", 400);
        }

        $distance = self::positiveInt($form['distance_km'] ?? null);
        $duration = self::positiveInt($form['duration_min'] ?? null);
        if ($distance === null || $duration === null) {
            throw new Refusal('Indiquez la distance en kilomètres et la durée en minutes.', 400);
        }

        // Aussi vérifié par la base, sauf si elle ignore ses CHECK (TiDB).
        $seats = self::positiveInt($form['total_seats'] ?? null);
        if ($seats === null || $seats > Carpool::MAX_SEATS) {
            throw new Refusal('Le nombre de places va de 1 à ' . Carpool::MAX_SEATS . '.', 400);
        }

        // Prix laissé vide : le prix conseillé.
        $max = CreditRules::suggestedPrice($distance);
        $price = ($form['price_per_seat'] ?? '') === '' ? $max : self::positiveInt($form['price_per_seat']);
        if ($price === null || !CreditRules::isPriceAllowed($price, $distance)) {
            throw new Refusal(
                "Prix refusé : pour {$distance} km, une place coûte de " . CreditRules::MIN_PRICE . " à {$max} crédits.",
                400
            );
        }

        // L'identifiant du véhicule vient du formulaire : sans ce contrôle, un
        // conducteur publierait avec la voiture électrique d'un autre et ferait
        // verser un bonus qui n'a pas lieu d'être.
        $vehicleId = self::positiveInt($form['vehicle_id'] ?? null);
        if ($vehicleId === null || !$this->vehicles->belongsTo($vehicleId, $driverId)) {
            throw new Refusal('Choisissez un de vos véhicules.', 403);
        }

        return [
            'vehicle_id'       => $vehicleId,
            'pickup_location'  => $pickup,
            'dropoff_location' => $dropoff,
            'departure_time'   => $form['departure_time'] ?? null,
            'distance_km'      => $distance,
            'duration_min'     => $duration,
            'price_per_seat'   => $price,
            'total_seats'      => $seats,
        ];
    }

    /**
     * Un entier d'au moins 1, ou null. « 12abc », « 1.5 » et « -3 » sont
     * refusés, alors que (int) les transformerait en nombres.
     */
    private static function positiveInt(mixed $value): ?int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $int === false ? null : $int;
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
                // La recherche ne le montre plus, mais une page restée ouverte
                // ou une requête directe arrive encore ici.
                if (Carpool::hasLeft($carpool)) {
                    throw new Refusal("Réservation impossible : l'heure de départ est passée.");
                }

                $balance = $this->users->lockBalance($passengerId);

                $previous = $this->bookings->findFor($passengerId, $carpoolId);
                if ($previous !== null && $previous['status'] !== 'canceled') {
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
                if ($previous === null) {
                    $bookingId = $this->bookings->book($carpool, $passengerId, $seats, $commission);
                } else {
                    $bookingId = (int) $previous['id'];
                    $this->bookings->rebook($bookingId, $carpool, $seats, $commission);
                }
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
     * Le passager annule sa réservation tant que le trajet n'a pas démarré.
     * Tout lui est rendu, commission comprise : la plateforme ne la gagne qu'à
     * la clôture.
     *
     * EN: a passenger cancels their booking before the trip starts and gets a
     * full refund. The platform only earns its fee when the trip is closed.
     *
     * @return int Crédits remboursés.
     * @throws Refusal
     */
    public function cancelBooking(int $bookingId, int $passengerId): int
    {
        return Transaction::run($this->db, function () use ($bookingId, $passengerId): int {
            [$carpool, $booking] = $this->lockOwnBooking($bookingId, $passengerId);

            if ($carpool['status'] !== 'upcoming') {
                throw new Refusal("Annulation impossible : ce trajet n'est plus à venir.");
            }
            if ($booking['status'] !== 'accepted') {
                throw new Refusal('Cette réservation est déjà annulée.');
            }

            $this->carpools->releaseSeats((int) $carpool['id'], (int) $booking['passenger_count']);

            return $this->refund($booking);
        });
    }

    /**
     * Le conducteur annule son trajet : chaque passager est remboursé en
     * entier. Si un seul remboursement échoue, rien n'est annulé.
     *
     * EN: a driver cancels their upcoming carpool. Every passenger is fully
     * refunded, all or nothing.
     *
     * @return int Nombre de réservations remboursées.
     * @throws Refusal
     */
    public function cancel(int $carpoolId, int $driverId): int
    {
        return Transaction::run($this->db, function () use ($carpoolId, $driverId): int {
            $this->lockOwnUpcoming($carpoolId, $driverId, "d'annuler");

            // Triées par passager, comme à la clôture : l'ordre des verrous.
            $bookings = $this->bookings->lockAccepted($carpoolId);
            foreach ($bookings as $booking) {
                $this->refund($booking);
            }
            $this->carpools->cancel($carpoolId);

            return count($bookings);
        });
    }

    /**
     * Verrouille un trajet à venir de ce conducteur, ou refuse.
     * EN: locks this driver's upcoming carpool, or refuses.
     *
     * @throws Refusal
     */
    private function lockOwnUpcoming(int $carpoolId, int $driverId, string $action): array
    {
        $carpool = $this->carpools->lock($carpoolId);

        if ($carpool === null || (int) $carpool['driver_id'] !== $driverId || $carpool['status'] !== 'upcoming') {
            throw $this->explainRefusal($carpoolId, $driverId, $action);
        }

        return $carpool;
    }

    /**
     * Verrouille le trajet puis la réservation de ce passager, dans cet ordre.
     * EN: locks the carpool, then this passenger's own booking.
     *
     * @return array{0: array, 1: array} Le trajet et la réservation.
     * @throws Refusal
     */
    private function lockOwnBooking(int $bookingId, int $passengerId): array
    {
        // Première lecture sans verrou, pour savoir quel trajet verrouiller. Le
        // trajet et le passager d'une réservation ne changent jamais.
        $booking = $this->bookings->find($bookingId);
        if ($booking === null) {
            throw new Refusal("Cette réservation n'existe pas.", 404);
        }
        if ((int) $booking['passenger_id'] !== $passengerId) {
            throw new Refusal('Action refusée : cette réservation appartient à un autre passager.', 403);
        }

        $carpool = $this->carpools->lock((int) $booking['carpool_id']);

        // Relue sous verrou : le statut, les places et le prix ont pu changer
        // pendant l'attente.
        return [$carpool, $this->bookings->lock($bookingId)];
    }

    /**
     * Annule une réservation et rend ce qui a été payé. L'appelant tient les
     * verrous et s'occupe des places.
     */
    private function refund(array $booking): int
    {
        $amount = self::paid($booking);
        $this->bookings->setStatus((int) $booking['id'], 'canceled');
        $this->movements->record((int) $booking['passenger_id'], 'refund', $amount, (int) $booking['id']);

        return $amount;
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
            throw $this->explainRefusal($carpoolId, $driverId, 'de démarrer');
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
                throw $this->explainRefusal($carpoolId, $driverId, 'de clôturer');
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
     * Un passager signale un problème sur un trajet terminé. Sa réservation dit
     * qui a signalé, le trajet dit qu'un employé doit regarder : les deux
     * changent ensemble. Aucun crédit ne bouge.
     *
     * EN: a passenger reports a problem. The booking (who) and the carpool
     * (what to review) change together. No credits move.
     *
     * @throws Refusal
     */
    public function dispute(int $bookingId, int $passengerId): void
    {
        Transaction::run($this->db, function () use ($bookingId, $passengerId): void {
            [$carpool, $booking] = $this->lockOwnBooking($bookingId, $passengerId);

            if ($booking['status'] === 'disputed') {
                throw new Refusal('Vous avez déjà signalé ce trajet.');
            }
            if ($booking['status'] !== 'completed') {
                throw new Refusal('Signalement impossible : seul un trajet terminé peut être signalé.');
            }
            // « disputed » : un autre passager a signalé avant.
            if (!in_array($carpool['status'], ['completed', 'disputed'], true)) {
                throw new Refusal('Signalement impossible : le litige de ce trajet est déjà résolu.');
            }

            $this->bookings->setStatus($bookingId, 'disputed');
            $this->carpools->transition((int) $carpool['id'], 'completed', 'disputed');
        });
    }

    /**
     * Un employé clôt un litige. Une seule écriture, avec sa condition : pas
     * besoin de transaction.
     * EN: an employee closes a dispute, only from the disputed status.
     *
     * @throws Refusal
     */
    public function resolve(int $carpoolId): void
    {
        if ($this->carpools->transition($carpoolId, 'disputed', 'resolved')) {
            return;
        }

        if ($this->carpools->findWithDetails($carpoolId) === null) {
            throw new Refusal("Ce trajet n'existe pas.", 404);
        }
        throw new Refusal("Résolution impossible : ce trajet n'est pas en litige.");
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

        if ($action === 'de démarrer' && $carpool['status'] === 'upcoming') {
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
        return new Refusal("Impossible {$action} : {$reason}", 409);
    }
}
