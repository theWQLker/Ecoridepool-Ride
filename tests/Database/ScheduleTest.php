<?php

namespace Tests\Database;

use App\Services\CarpoolService;
use App\Services\VehicleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * Les places de la voiture, et une personne dans un seul trajet à la fois.
 * EN: seats of the car, and one trip at a time per person.
 */
final class ScheduleTest extends DatabaseTestCase
{
    private CarpoolService $service;
    private int $driverId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CarpoolService($this->db);
        $this->driverId = $this->createAccount('driver');
    }

    // ── Places ─────────────────────────────────────────────────────────────

    #[TestDox('Places : autant que la voiture est accepté, une de plus est refusé')]
    public function testSeatsStopAtTheCar(): void
    {
        $this->assertRefused(400, '4 places pour les passagers', fn () => $this->publish($this->driverId, '10:00', 60, ['total_seats' => '5']));
        $this->assertSame(0, $this->countTrips($this->driverId));

        $trip = $this->publish($this->driverId, '10:00', 60, ['total_seats' => '4']);
        $this->assertSame(4, (int) $this->value('SELECT total_seats FROM carpools WHERE id = ?', [$trip]));
    }

    #[TestDox('Places : passer à une voiture plus petite est refusé tant que les places ne baissent pas')]
    public function testSmallerCarOnEdit(): void
    {
        $trip = $this->publish($this->driverId, '10:00', 60, ['total_seats' => '4']);
        $small = $this->addCar($this->driverId, 2);

        $this->assertRefused(400, '2 places pour les passagers', fn () => $this->edit($trip, '10:00', 60, ['vehicle_id' => $small, 'total_seats' => '3']));
        $this->assertNotSame($small, (string) $this->value('SELECT vehicle_id FROM carpools WHERE id = ?', [$trip]));

        $this->edit($trip, '10:00', 60, ['vehicle_id' => $small, 'total_seats' => '2']);
        $this->assertSame($small, (string) $this->value('SELECT vehicle_id FROM carpools WHERE id = ?', [$trip]));
        $this->assertRefused(400, '2 places pour les passagers', fn () => $this->edit($trip, '10:00', 60, ['vehicle_id' => $small, 'total_seats' => '3']));
    }

    #[TestDox('Places : une voiture à une seule place donne une phrase au singulier')]
    public function testSingleSeatMessage(): void
    {
        $tiny = $this->addCar($this->driverId, 1);

        $this->assertRefused(400, '1 place pour les passagers', fn () => $this->publish($this->driverId, '10:00', 60, ['vehicle_id' => $tiny, 'total_seats' => '2']));
    }

    // ── Horaires : les limites ─────────────────────────────────────────────

    /** Le trajet déjà là : de 10:00 à 12:00. EN: existing trip, 10:00 to 12:00. */
    #[TestDox('Horaires, contre un trajet de 10:00 à 12:00 : $_dataName')]
    #[DataProvider('slots')]
    public function testSlots(string $time, int $minutes, bool $allowed): void
    {
        $first = $this->publish($this->driverId, '10:00', 120);
        $other = $this->publish($this->createAccount('driver'), $time, $minutes);
        $passengerId = $this->createAccount();
        $this->service->book($first, $passengerId, 1);

        if ($allowed) {
            $this->publish($this->driverId, $time, $minutes);
            $this->service->book($other, $passengerId, 1);
            $this->assertSame(2, $this->countTrips($this->driverId));
            $this->assertSame(0, $this->credits($passengerId));
            return;
        }

        $this->assertRefused(409, 'vous conduisez déjà Lyon – Dijon', fn () => $this->publish($this->driverId, $time, $minutes));
        $this->assertRefused(409, 'vous avez déjà réservé Lyon – Dijon', fn () => $this->service->book($other, $passengerId, 1));
        $this->assertSame(1, $this->countTrips($this->driverId));
        $this->assertSame(10, $this->credits($passengerId));
        $this->assertSame(0, (int) $this->value('SELECT occupied_seats FROM carpools WHERE id = ?', [$other]));
    }

    public static function slots(): array
    {
        return [
            'finit quand il part' => ['09:00', 60, true],
            'part quand il arrive' => ['12:00', 60, true],
            'finit une minute trop tard' => ['09:00', 61, false],
            'part une minute trop tôt' => ['11:59', 60, false],
            'aux mêmes heures' => ['10:00', 120, false],
            'à l’intérieur' => ['10:30', 30, false],
            'tout autour' => ['09:00', 240, false],
        ];
    }

    #[TestDox('Horaires : un trajet qui passe minuit bloque le lendemain matin, pas après son arrivée')]
    public function testAcrossMidnight(): void
    {
        $this->publish($this->driverId, '23:00', 120); // arrive à 01:00

        $this->assertRefused(409, 'à 01:00 (', fn () => $this->publish($this->driverId, '00:59', 30, [], 6));
        $this->publish($this->driverId, '01:00', 30, [], 6);
        $this->assertSame(2, $this->countTrips($this->driverId));
    }

    #[TestDox('Horaires : une durée inconnue bloque la minute du départ, pas la suite')]
    public function testUnknownDuration(): void
    {
        $trip = $this->publish($this->driverId, '10:00', 120);
        $this->db->prepare('UPDATE carpools SET duration_min = NULL WHERE id = ?')->execute([$trip]);

        $this->assertRefused(409, 'à 10:00, vous conduisez déjà', fn () => $this->publish($this->driverId, '10:00', 30));
        $this->assertRefused(409, 'à 10:00, vous conduisez déjà', fn () => $this->publish($this->driverId, '09:00', 61));
        $this->publish($this->driverId, '09:00', 60);
        $this->publish($this->driverId, '10:01', 60);

        // Dans l'autre sens : c'est le trajet à réserver dont la durée manque.
        $other = $this->createAccount('driver');
        $this->publish($other, '09:30', 60);
        $this->assertRefused(409, 'vous conduisez déjà', fn () => $this->service->book($trip, $other, 1));
    }

    // ── Horaires : conducteur et passager ──────────────────────────────────

    #[TestDox('Horaires : un conducteur ne réserve pas pendant le trajet qu’il conduit')]
    public function testDriverCannotBookMeanwhile(): void
    {
        $this->publish($this->driverId, '10:00', 120);
        $other = $this->publish($this->createAccount('driver'), '11:00', 60);

        $this->assertRefused(409, 'vous conduisez déjà', fn () => $this->service->book($other, $this->driverId, 1));
        $this->assertSame(20, $this->credits($this->driverId));
    }

    #[TestDox('Horaires : un conducteur ne publie pas pendant le trajet où il est passager')]
    public function testPassengerCannotDriveMeanwhile(): void
    {
        $other = $this->publish($this->createAccount('driver'), '10:00', 120);
        $this->service->book($other, $this->driverId, 1);

        $this->assertRefused(409, 'vous avez déjà réservé', fn () => $this->publish($this->driverId, '11:00', 60));
        $trip = $this->publish($this->driverId, '14:00', 60);
        $this->assertRefused(409, 'vous avez déjà réservé', fn () => $this->edit($trip, '11:00', 60));
    }

    #[TestDox('Horaires : les trajets des autres ne gênent personne')]
    public function testOtherPeopleDoNotBlock(): void
    {
        $trip = $this->publish($this->driverId, '10:00', 120);
        $this->service->book($trip, $this->createAccount(), 1);

        $this->publish($this->createAccount('driver'), '10:00', 120);
        $this->service->book($trip, $this->createAccount(), 1);
        $this->assertSame(2, (int) $this->value('SELECT occupied_seats FROM carpools WHERE id = ?', [$trip]));
    }

    // ── Horaires : ce qui ne bloque pas ────────────────────────────────────

    /** Un trajet en cours occupe encore son conducteur et ses passagers. */
    #[TestDox('Horaires : un trajet « $status » bloque : $blocks')]
    #[DataProvider('statuses')]
    public function testStatuses(string $status, bool $blocks): void
    {
        $trip = $this->publish($this->driverId, '10:00', 120);
        $passengerId = $this->createAccount();
        $this->service->book($trip, $passengerId, 1);
        $this->db->prepare('UPDATE carpools SET status = ? WHERE id = ?')->execute([$status, $trip]);
        $other = $this->publish($this->createAccount('driver'), '10:00', 120);

        $actions = [
            fn () => $this->publish($this->driverId, '10:00', 120),
            fn () => $this->service->book($other, $passengerId, 1),
        ];
        foreach ($actions as $action) {
            $blocks ? $this->assertRefused(409, 'Horaire impossible', $action) : $action();
        }
        $this->assertSame($blocks ? 1 : 2, $this->countTrips($this->driverId));
    }

    public static function statuses(): array
    {
        return [
            ['upcoming', true],
            ['in progress', true],
            ['completed', false],
            ['disputed', false],
            ['resolved', false],
            ['canceled', false],
        ];
    }

    #[TestDox('Horaires : annuler un trajet ou une réservation libère le créneau')]
    public function testCancelingFreesTheSlot(): void
    {
        $trip = $this->publish($this->driverId, '10:00', 120);
        $other = $this->publish($this->createAccount('driver'), '10:30', 60);
        $passengerId = $this->createAccount();
        $booking = $this->service->book($trip, $passengerId, 1);

        $this->service->cancelBooking($booking['id'], $passengerId);
        $this->service->book($other, $passengerId, 1);
        // La première réservation ne repart pas non plus : le créneau est pris.
        $this->assertRefused(409, 'vous avez déjà réservé', fn () => $this->service->book($trip, $passengerId, 1));

        $this->service->cancel($trip, $this->driverId);
        $this->publish($this->driverId, '10:00', 120);
        $this->assertSame(2, $this->countTrips($this->driverId));
    }

    // ── Horaires : modifier ────────────────────────────────────────────────

    #[TestDox('Modifier : un trajet ne se bloque pas lui-même')]
    public function testEditIgnoresItself(): void
    {
        $trip = $this->publish($this->driverId, '10:00', 120);

        $this->edit($trip, '10:30', 150);

        $this->assertStringContainsString('10:30:00', $this->value('SELECT departure_time FROM carpools WHERE id = ?', [$trip]));
    }

    #[TestDox('Modifier : l’heure et la durée ne vont pas sur un autre trajet, et rien ne change')]
    public function testEditCannotReachAnotherTrip(): void
    {
        $this->publish($this->driverId, '14:00', 60);
        $trip = $this->publish($this->driverId, '10:00', 60);

        $this->assertRefused(409, 'de 14:00 à 15:00, vous conduisez déjà', fn () => $this->edit($trip, '13:30', 60));
        $this->assertRefused(409, 'de 14:00 à 15:00, vous conduisez déjà', fn () => $this->edit($trip, '10:00', 241));
        $this->assertSame(60, (int) $this->value('SELECT duration_min FROM carpools WHERE id = ?', [$trip]));
        $this->edit($trip, '10:00', 240);
        $this->assertSame(240, (int) $this->value('SELECT duration_min FROM carpools WHERE id = ?', [$trip]));
    }

    #[TestDox('Modifier un trajet réservé reste refusé : son passager ne peut pas être gêné')]
    public function testBookedTripStillCannotChange(): void
    {
        $trip = $this->publish($this->driverId, '10:00', 60);
        $this->service->book($trip, $this->createAccount(), 1);

        $this->assertRefused(409, 'un passager a déjà réservé', fn () => $this->edit($trip, '15:00', 60));
    }

    // ── Données d'avant les règles ─────────────────────────────────────────

    #[TestDox('Anciens trajets contraires aux règles : lisibles, corrigeables, démarrables et annulables')]
    public function testOldRowsStillWork(): void
    {
        $first = $this->publish($this->driverId, '10:00', 120);
        $second = $this->publish($this->driverId, '14:00', 60);
        $this->service->book($first, $this->createAccount(), 1);
        // Écrits directement en base : aujourd'hui, le site les refuserait.
        $this->db->prepare('UPDATE carpools SET departure_time = (SELECT d FROM (SELECT departure_time AS d FROM carpools WHERE id = ?) t), total_seats = 8 WHERE id = ?')
            ->execute([$first, $second]);
        $this->db->prepare('UPDATE carpools SET total_seats = 8 WHERE id = ?')->execute([$first]);

        $this->actAs($this->driverId);
        foreach (["/carpools/$first", "/carpools/$second", '/driver/dashboard', "/driver/carpools/$second/edit"] as $page) {
            $this->assertSame(200, $this->send('GET', $page)->getStatusCode(), $page);
        }
        // Sans toucher à l'heure, le prix se corrige encore.
        $this->edit($second, '10:00', 60, ['price_per_seat' => '7']);
        $this->assertSame(7, (int) $this->value('SELECT price_per_seat FROM carpools WHERE id = ?', [$second]));

        $this->service->start($first, $this->driverId);
        $this->service->arrive($first, $this->driverId);
        $this->service->cancel($second, $this->driverId);
        $this->assertSame('canceled', $this->value('SELECT status FROM carpools WHERE id = ?', [$second]));
    }

    // ── Pages ──────────────────────────────────────────────────────────────

    #[TestDox('Un refus répond 409, dit quel trajet gêne et garde la saisie')]
    public function testPagesKeepWhatWasTyped(): void
    {
        $this->publish($this->driverId, '10:00', 120);
        $other = $this->publish($this->createAccount('driver'), '11:00', 60);
        $this->actAs($this->driverId);

        $form = $this->form($this->driverId, '11:00', 60, ['pickup_location' => 'Mâcon', 'total_seats' => '4']);
        $response = $this->send('POST', '/driver/carpools', $form);
        $page = (string) $response->getBody();
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('vous conduisez déjà Lyon – Dijon', $page);
        $this->assertStringContainsString('value="Mâcon"', $page);
        $this->assertStringContainsString('value="' . $form['departure_time'] . '"', $page);
        $this->assertStringContainsString('value="' . $form['vehicle_id'] . '" data-places="4" selected', $page);

        $response = $this->send('POST', "/carpools/$other/join", ['passenger_count' => '2']);
        $page = (string) $response->getBody();
        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('vous conduisez déjà Lyon – Dijon', $page);
        $this->assertStringContainsString('required value="2"', $page);
    }

    // ── Aides ──────────────────────────────────────────────────────────────

    /** Le formulaire d'un trajet qui part à $time, dans $days jours. */
    private function form(int $driverId, string $time, int $minutes, array $changes = [], int $days = 5): array
    {
        return $this->tripForm($driverId, $changes + [
            'departure_time' => substr(self::parisTime("+$days days"), 0, 10) . 'T' . $time,
            'duration_min' => (string) $minutes,
        ]);
    }

    private function publish(int $driverId, string $time, int $minutes, array $changes = [], int $days = 5): int
    {
        $this->service->publish($driverId, $this->form($driverId, $time, $minutes, $changes, $days));

        return (int) $this->value('SELECT MAX(id) FROM carpools WHERE driver_id = ?', [$driverId]);
    }

    private function edit(int $trip, string $time, int $minutes, array $changes = []): void
    {
        $this->service->edit($trip, $this->driverId, $this->form($this->driverId, $time, $minutes, $changes));
    }

    /** Ajoute une voiture et rend son numéro, comme le formulaire l'enverrait. */
    private function addCar(int $driverId, int $seats): string
    {
        (new VehicleService($this->db))->add($driverId, ['seats' => (string) $seats] + self::vehicleForm());

        return (string) $this->value('SELECT MAX(id) FROM vehicles WHERE driver_id = ?', [$driverId]);
    }

    private function countTrips(int $driverId): int
    {
        return (int) $this->value('SELECT COUNT(*) FROM carpools WHERE driver_id = ?', [$driverId]);
    }
}
