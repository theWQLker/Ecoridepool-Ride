<?php

namespace App\Services;

use App\Models\Carpool;
use App\Models\CreditMovement;
use App\Models\RideRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Twig\FrenchExtension;
use PDO;

/**
 * Les actions sur un trajet qui touchent plusieurs tables à la fois.
 *
 * Les verrous sont toujours pris dans le même ordre : le trajet, la réservation,
 * puis les comptes du plus petit id au plus grand (User::lockBalances). Deux
 * actions qui se croisent s'attendent ; si l'ordre variait, chacune pourrait
 * attendre l'autre sans fin (interblocage).
 *
 * EN: carpool actions spanning several tables. Locks are always taken in the
 * same order (carpool, booking, accounts by ascending id) to avoid deadlocks.
 */
class CarpoolService
{
    /** Longueur maximum d'un signalement, celle de la colonne report_comment. */
    public const MAX_REPORT_LENGTH = 500;

    /** Longueur maximum d'un lieu, celle de sa colonne. EN: column length. */
    private const MAX_PLACE_LENGTH = 255;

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
        $trip = $this->checkForm($driverId, $form);

        Transaction::run($this->db, function () use ($driverId, $trip): void {
            // Le compte est verrouillé avant de lire ses trajets : deux
            // publications en même temps passent l'une après l'autre, et la
            // deuxième voit le trajet de la première.
            $this->users->lockBalances([$driverId]);
            $this->requireFree($driverId, $trip, 0, "Changez l'heure ou la durée");
            $this->carpools->create(['driver_id' => $driverId] + $trip);
        });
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
            $carpool = $this->lockEditable($carpoolId, $driverId);
            $trip = $this->checkForm($driverId, $form);

            // Sans changement d'heure ni de durée, rien à revérifier : un trajet
            // d'avant cette règle peut encore corriger son prix ou son lieu.
            if ($trip['departure_time'] !== $carpool['departure_time']
                || $trip['duration_min'] !== (int) $carpool['duration_min']) {
                $this->users->lockBalances([$driverId]);
                $this->requireFree($driverId, $trip, $carpoolId, "Changez l'heure ou la durée");
            }
            $this->carpools->update($carpoolId, $trip);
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
     * Refuse un trajet si cette personne en a déjà un, comme conductrice ou comme
     * passagère, aux mêmes heures. L'appelant tient le verrou de son compte.
     *
     * EN: refuses a trip overlapping another one of this person's. The caller holds
     * the account lock.
     *
     * @param array  $trip     Départ et durée du trajet demandé.
     * @param int    $exceptId Trajet à ne pas compter : celui qu'on modifie.
     * @param string $advice   Ce que la personne peut changer sur cette page.
     * @throws Refusal
     */
    private function requireFree(int $userId, array $trip, int $exceptId, string $advice): void
    {
        $minutes = $trip['duration_min'] === null ? null : (int) $trip['duration_min'];
        $other = $this->carpools->findOverlap($userId, $trip['departure_time'], $minutes, $exceptId);
        if ($other === null) {
            return;
        }

        $day = FrenchExtension::day($other['departure_time'], 'sans annee');
        $start = date('H:i', strtotime($other['departure_time']));
        $hours = $other['duration_min'] === null
            ? "à {$start}"
            : "de {$start} à " . FrenchExtension::arrival($other['departure_time'], (int) $other['duration_min']);

        $drives = (int) $other['driver_id'] === $userId;
        // Un trajet en cours ne s'annule plus : ne pas le proposer.
        if ($other['status'] === 'upcoming') {
            $advice .= $drives ? ", ou annulez d'abord celui que vous conduisez" : ", ou annulez d'abord cette réservation";
        }

        throw new Refusal("Horaire impossible : le {$day} {$hours}, "
            . ($drives ? 'vous conduisez déjà' : 'vous avez déjà réservé')
            . " {$other['pickup_location']} – {$other['dropoff_location']}. {$advice}.");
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
        $pickup = Input::text($form['pickup_location'] ?? null);
        $dropoff = Input::text($form['dropoff_location'] ?? null);
        if ($pickup === '' || $dropoff === '') {
            throw new Refusal("Indiquez le lieu de départ et le lieu d'arrivée.", 400);
        }
        if (mb_strlen($pickup) > self::MAX_PLACE_LENGTH || mb_strlen($dropoff) > self::MAX_PLACE_LENGTH) {
            throw new Refusal('Lieu trop long : ' . self::MAX_PLACE_LENGTH . ' caractères au maximum.', 400);
        }

        $departure = self::futureDeparture($form['departure_time'] ?? null);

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
        $vehicle = $vehicleId === null ? null : $this->vehicles->findOwn($vehicleId, $driverId);
        if ($vehicle === null) {
            throw new Refusal('Choisissez un de vos véhicules.', 403);
        }

        // vehicles.seats compte les places des passagers, sans le conducteur,
        // comme total_seats : les deux nombres se comparent directement.
        if ($seats > (int) $vehicle['seats']) {
            throw new Refusal(
                "Trop de places : votre {$vehicle['make']} {$vehicle['model']} a {$vehicle['seats']} place"
                . ($vehicle['seats'] > 1 ? 's' : '') . ' pour les passagers. Baissez le nombre de places ou changez de véhicule.',
                400
            );
        }

        return [
            'vehicle_id'       => $vehicleId,
            'pickup_location'  => $pickup,
            'dropoff_location' => $dropoff,
            'departure_time'   => $departure,
            'distance_km'      => $distance,
            'duration_min'     => $duration,
            'price_per_seat'   => $price,
            'total_seats'      => $seats,
        ];
    }

    /**
     * La date de départ, lisible et pas encore passée, au format de la base.
     *
     * Le navigateur envoie « 2027-01-15T08:00 », avec les secondes dans certains
     * cas. Relire la date après l'avoir comprise refuse un 31 février, que PHP
     * transformerait en 3 mars. Carpool::hasLeft compare à l'heure de Paris, alors
     * que le serveur est réglé en UTC : la même règle que pour réserver.
     *
     * EN: a real departure time, still in the future in Paris time. Same rule as
     * for booking.
     *
     * @throws Refusal
     */
    private static function futureDeparture(mixed $value): string
    {
        $text = Input::text($value);
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
            // « ! » met à zéro ce qui n'est pas écrit, ici les secondes.
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $text);
            if ($date === false || $date->format($format) !== $text) {
                continue;
            }

            $departure = $date->format('Y-m-d H:i:s');
            if (Carpool::hasLeft(['departure_time' => $departure])) {
                throw new Refusal('Date refusée : le départ doit être dans le futur.', 400);
            }

            return $departure;
        }

        throw new Refusal("Date refusée : indiquez le jour et l'heure du départ.", 400);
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
     * @return array{id: int, cost: int, commission: int}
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

                // Le conducteur aussi, même si son solde ne bouge pas : écrire
                // la réservation le verrouille par la clé étrangère. Un paiement
                // qui les prend dans l'autre ordre bloquerait les deux.
                // EN: the insert locks the driver row through its foreign key.
                $balance = $this->users->lockBalances([$passengerId, (int) $carpool['driver_id']])[$passengerId];

                $previous = $this->bookings->findFor($passengerId, $carpoolId);
                if ($previous !== null && $previous['status'] !== 'canceled') {
                    throw new Refusal('Vous avez déjà réservé ce trajet.');
                }

                // Le compte est verrouillé juste au-dessus : aucune autre
                // réservation ni publication de cette personne ne passe entre
                // cette lecture et l'écriture.
                $this->requireFree($passengerId, $carpool, $carpoolId, 'Choisissez un autre trajet');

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

                return ['id' => $bookingId, 'cost' => $cost, 'commission' => $commission];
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
     * Tout lui est rendu, commission comprise : la plateforme ne la gagne qu'au
     * paiement du conducteur.
     *
     * EN: a passenger cancels their booking before the trip starts and gets a
     * full refund. The platform only earns its fee when the driver is paid.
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

            return $this->refund($booking, 'canceled');
        });
    }

    /**
     * Le conducteur annule son trajet : chaque passager est remboursé en
     * entier. Si un seul remboursement échoue, rien n'est annulé.
     *
     * EN: a driver cancels their upcoming carpool. Every passenger is fully
     * refunded, all or nothing.
     *
     * @return int[] Les réservations remboursées.
     * @throws Refusal
     */
    public function cancel(int $carpoolId, int $driverId): array
    {
        return Transaction::run($this->db, function () use ($carpoolId, $driverId): array {
            $this->lockOwnUpcoming($carpoolId, $driverId, "d'annuler");

            $bookings = $this->bookings->lockAccepted($carpoolId);
            $this->users->lockBalances(array_map('intval', array_column($bookings, 'passenger_id')));
            foreach ($bookings as $booking) {
                $this->refund($booking, 'canceled');
            }
            $this->carpools->cancel($carpoolId);

            return array_column($bookings, 'id');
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
        [$carpool, $booking] = $this->lockBooking($bookingId);
        if ((int) $booking['passenger_id'] !== $passengerId) {
            throw new Refusal('Action refusée : cette réservation appartient à un autre passager.', 403);
        }

        return [$carpool, $booking];
    }

    /**
     * Verrouille un trajet, puis une de ses réservations.
     * EN: locks a carpool, then one of its bookings.
     *
     * @return array{0: array, 1: array} Le trajet et la réservation.
     * @throws Refusal
     */
    private function lockBooking(int $bookingId): array
    {
        // Première lecture sans verrou, pour savoir quel trajet verrouiller. Le
        // trajet d'une réservation ne change jamais.
        $booking = $this->bookings->find($bookingId);
        if ($booking === null) {
            throw new Refusal("Cette réservation n'existe pas.", 404);
        }

        $carpool = $this->carpools->lock((int) $booking['carpool_id']);

        // Relue sous verrou : le statut, les places et le prix ont pu changer
        // pendant l'attente.
        return [$carpool, $this->bookings->lock($bookingId)];
    }

    /**
     * Rend au passager ce qu'il a payé, commission comprise. L'appelant tient les
     * verrous et s'occupe des places.
     *
     * @param string $status « canceled » avant le trajet, « refunded » après.
     */
    private function refund(array $booking, string $status): int
    {
        $amount = self::paid($booking);
        $this->bookings->setStatus((int) $booking['id'], $status);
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
     * Le conducteur est arrivé : le trajet est clos, mais personne n'est payé.
     * Chaque passager répond ensuite pour sa réservation.
     *
     * EN: the driver has arrived. The trip is closed but no credits move until
     * each passenger answers.
     *
     * @return int[] Les réservations qui attendent une réponse.
     * @throws Refusal
     */
    public function arrive(int $carpoolId, int $driverId): array
    {
        return Transaction::run($this->db, function () use ($carpoolId, $driverId): array {
            // Première écriture de la transaction : elle verrouille le trajet.
            // Une deuxième demande attend ici, puis ne trouve plus « in
            // progress » : l'heure d'arrivée n'est écrite qu'une fois.
            if (!$this->carpools->changeStatus($carpoolId, $driverId, 'in progress', 'completed')) {
                throw $this->explainRefusal($carpoolId, $driverId, "d'indiquer l'arrivée");
            }
            $bookings = $this->bookings->lockAccepted($carpoolId);
            $this->bookings->markArrived($carpoolId);

            return array_column($bookings, 'id');
        });
    }

    /**
     * Le passager valide : le conducteur est payé pour cette réservation.
     * EN: the passenger confirms the trip, which pays the driver.
     *
     * @throws Refusal
     */
    public function validate(int $bookingId, int $passengerId): void
    {
        Transaction::run($this->db, function () use ($bookingId, $passengerId): void {
            [$carpool, $booking] = $this->lockAwaitingAnswer($bookingId, $passengerId);
            $this->requireUnpaid($bookingId);
            $this->pay($carpool, $booking);
        });
    }

    /**
     * Le passager signale un problème. Aucun crédit ne bouge avant la décision
     * d'un employé. La réservation dit qui a signalé et quoi, le trajet dit
     * qu'un employé doit regarder : les deux changent ensemble.
     *
     * EN: the passenger reports a problem. No credits move until an employee
     * decides. Booking (who, what) and carpool (to review) change together.
     *
     * @throws Refusal
     */
    public function report(int $bookingId, int $passengerId, string $comment): void
    {
        // Le navigateur envoie un retour à la ligne en deux caractères, mais le
        // champ n'en compte qu'un : sans cela, un texte accepté par la page
        // serait refusé ici.
        $comment = trim(str_replace("\r\n", "\n", $comment));
        // Un texte mal encodé ferait échouer l'écriture en base (erreur 500).
        if ($comment === '' || !mb_check_encoding($comment, 'UTF-8')) {
            throw new Refusal('Décrivez le problème : le commentaire est obligatoire.', 400);
        }
        if (mb_strlen($comment, 'UTF-8') > self::MAX_REPORT_LENGTH) {
            throw new Refusal('Commentaire trop long : ' . self::MAX_REPORT_LENGTH . ' caractères au maximum.', 400);
        }

        Transaction::run($this->db, function () use ($bookingId, $passengerId, $comment): void {
            [$carpool] = $this->lockAwaitingAnswer($bookingId, $passengerId);
            $this->bookings->report($bookingId, $comment);
            // Un trajet déjà « résolu » se rouvre : la décision portait sur la
            // réservation d'un autre passager.
            $this->carpools->transition((int) $carpool['id'], $carpool['status'], 'disputed');
        });
    }

    /**
     * Un employé tranche pour UNE réservation : signalée, ou sans réponse depuis
     * trop longtemps. Il paie le conducteur ou rembourse le passager en entier.
     *
     * EN: an employee settles one booking, reported or left unanswered: pay the
     * driver, or fully refund the passenger.
     *
     * @throws Refusal
     */
    public function decide(int $bookingId, int $employeeId, bool $payDriver): void
    {
        Transaction::run($this->db, function () use ($bookingId, $employeeId, $payDriver): void {
            [$carpool, $booking] = $this->lockBooking($bookingId);

            // Un admin peut changer le rôle d'un compte : un ancien passager
            // devenu employé ne doit pas juger son propre trajet.
            if (in_array($employeeId, [(int) $booking['passenger_id'], (int) $booking['driver_id']], true)) {
                throw new Refusal('Action refusée : vous avez participé à ce trajet.', 403);
            }
            if ($booking['status'] !== 'disputed' && !$this->bookings->isUnanswered($bookingId)) {
                throw new Refusal("Décision impossible : cette réservation n'attend pas de décision.");
            }
            $this->requireUnpaid($bookingId);

            // L'employé aussi : écrire « décidé par » le verrouille par la clé
            // étrangère. Pris à son rang, il ne croise pas l'accord d'une demande
            // de conducteur, qui verrouille les mêmes comptes.
            // EN: the employee row is locked too, in the same ascending order.
            $this->users->lockBalances([(int) $booking['passenger_id'], (int) $booking['driver_id'], $employeeId]);

            if ($payDriver) {
                $this->pay($carpool, $booking);
            } else {
                $this->refund($booking, 'refunded');
            }
            $this->bookings->recordDecision($bookingId, $employeeId);

            if ($carpool['status'] === 'disputed' && !$this->bookings->hasOpenReport((int) $carpool['id'])) {
                $this->carpools->transition((int) $carpool['id'], 'disputed', 'resolved');
            }
        });
    }

    /**
     * Verrouille une réservation qui attend la réponse de son passager.
     * EN: locks a booking still waiting for its passenger's answer.
     *
     * @return array{0: array, 1: array} Le trajet et la réservation.
     * @throws Refusal
     */
    private function lockAwaitingAnswer(int $bookingId, int $passengerId): array
    {
        [$carpool, $booking] = $this->lockOwnBooking($bookingId, $passengerId);

        if ($booking['status'] === 'canceled') {
            throw new Refusal('Réponse impossible : cette réservation est annulée.');
        }
        if ($booking['status'] !== 'accepted') {
            throw new Refusal('Réponse impossible : cette réservation a déjà une réponse ou une décision.');
        }
        if ($booking['completed_at'] === null) {
            throw new Refusal("Réponse impossible : le conducteur n'a pas encore indiqué l'arrivée.");
        }

        return [$carpool, $booking];
    }

    /**
     * Refuse une réservation dont le conducteur a déjà le gain. Le statut suffit
     * d'habitude ; ceci protège un ancien litige, payé à la clôture, que la
     * migration n'aurait pas encore repris.
     * EN: extra guard for old disputes, paid before this rule existed.
     */
    private function requireUnpaid(int $bookingId): void
    {
        if ($this->movements->isPaid($bookingId)) {
            throw new Refusal('Action impossible : le conducteur a déjà été payé pour cette réservation.');
        }
    }

    /**
     * Partage une réservation : 24 crédits payés = 22 au conducteur + 2 à la
     * plateforme, puis en électrique 1 crédit passe de la plateforme au
     * passager. La somme des mouvements d'une réservation payée vaut donc
     * toujours 0. L'appelant tient les verrous du trajet et de la réservation.
     *
     * EN: splits one booking between driver and platform, then moves the eco
     * bonus from platform to passenger. The movements of a paid booking add up
     * to 0.
     */
    private function pay(array $carpool, array $booking): void
    {
        $bookingId = (int) $booking['id'];
        $passengerId = (int) $booking['passenger_id'];
        $driverId = (int) $booking['driver_id'];
        $commission = (int) $booking['commission'];
        $energy = $this->carpools->findWithDetails((int) $carpool['id'])['energy_type'];

        $this->users->lockBalances([$passengerId, $driverId]);

        $this->bookings->setStatus($bookingId, 'completed');
        $this->movements->record($driverId, 'earning', self::paid($booking) - $commission, $bookingId);
        $this->movements->recordForPlatform('commission', $commission, $bookingId);

        $bonus = CreditRules::ecoBonus(self::paid($booking), $energy, $commission);
        if ($bonus > 0) {
            $this->movements->record($passengerId, 'eco_bonus', $bonus, $bookingId);
            $this->movements->recordForPlatform('eco_bonus', -$bonus, $bookingId);
        }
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
