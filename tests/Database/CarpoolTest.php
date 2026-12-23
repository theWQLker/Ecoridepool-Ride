<?php

namespace Tests\Database;

use App\Services\CarpoolService;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * Publier un trajet, puis réserver des places.
 * EN: publishing a carpool, then booking seats.
 */
final class CarpoolTest extends DatabaseTestCase
{
    private CarpoolService $service;
    private int $driverId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CarpoolService($this->db);
        $this->driverId = $this->createAccount('driver');
    }

    /** Publie un trajet et rend son numéro. EN: publishes a trip, returns its id. */
    private function publish(array $changes = []): int
    {
        $this->service->publish($this->driverId, $this->tripForm($this->driverId, $changes));

        return (int) $this->value('SELECT MAX(id) FROM carpools WHERE driver_id = ?', [$this->driverId]);
    }

    #[TestDox('Publier : une date passée ou impossible est refusée')]
    public function testCannotPublishInThePast(): void
    {
        // Il y a 30 minutes à Paris est encore « dans le futur » pour un serveur en
        // UTC, en retard d'une ou deux heures.
        foreach ([self::parisTime('-30 minutes'), '2020-01-01T08:00', '2099-02-31T08:00', 'demain', '', "2099-01-01T08:00\0", ['2099-01-01T08:00']] as $date) {
            $this->assertRefused(400, 'Date refusée', fn () => $this->publish(['departure_time' => $date]));
        }

        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM carpools WHERE driver_id = ?', [$this->driverId]));
    }

    #[TestDox('Publier dans 30 minutes est accepté')]
    public function testCanPublishSoon(): void
    {
        $this->assertGreaterThan(0, $this->publish(['departure_time' => self::parisTime('+30 minutes')]));
    }

    #[TestDox('Modifier : une date passée est refusée et le trajet ne change pas')]
    public function testCannotMoveATripToThePast(): void
    {
        $tripId = $this->publish();
        $before = $this->value('SELECT departure_time FROM carpools WHERE id = ?', [$tripId]);
        $form = $this->tripForm($this->driverId, ['departure_time' => self::parisTime('-30 minutes')]);

        $this->assertRefused(400, 'Date refusée', fn () => $this->service->edit($tripId, $this->driverId, $form));
        $this->assertSame($before, $this->value('SELECT departure_time FROM carpools WHERE id = ?', [$tripId]));
    }

    #[TestDox('Réserver débite le passager, prend la place et écrit le mouvement')]
    public function testBookingDebitsThePassenger(): void
    {
        $tripId = $this->publish();
        $passengerId = $this->createAccount();

        $this->service->book($tripId, $passengerId, 1);

        $this->assertSame(10, $this->credits($passengerId)); // 20 - 10
        $this->assertSame(1, (int) $this->value('SELECT occupied_seats FROM carpools WHERE id = ?', [$tripId]));
        $this->assertSame(-10, (int) $this->value(
            "SELECT amount FROM credit_movements WHERE user_id = ? AND type = 'booking'",
            [$passengerId]
        ));
    }

    #[TestDox('Réserver sans assez de crédits est refusé, rien n’est écrit')]
    public function testCannotBookWithoutEnoughCredits(): void
    {
        $tripId = $this->publish();
        $passengerId = $this->createAccount();

        $this->assertRefused(409, 'Il vous faut 30 crédits', fn () => $this->service->book($tripId, $passengerId, 3));

        $this->assertNothingBooked($tripId, $passengerId, 0);
    }

    #[TestDox('Réserver un trajet complet est refusé, rien n’est écrit')]
    public function testCannotBookAFullTrip(): void
    {
        $tripId = $this->publish(['total_seats' => '1']);
        $this->service->book($tripId, $this->createAccount(), 1);
        $lateId = $this->createAccount();

        $this->assertRefused(409, 'places restantes : 0', fn () => $this->service->book($tripId, $lateId, 1));

        $this->assertNothingBooked($tripId, $lateId, 1);
    }

    private function assertNothingBooked(int $tripId, int $passengerId, int $seatsTaken): void
    {
        $this->assertSame(20, $this->credits($passengerId));
        $this->assertSame($seatsTaken, (int) $this->value('SELECT occupied_seats FROM carpools WHERE id = ?', [$tripId]));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM ride_requests WHERE passenger_id = ?', [$passengerId]));
    }
}
