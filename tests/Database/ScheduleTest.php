<?php

namespace Tests\Database;

use App\Services\CarpoolService;
use App\Services\VehicleService;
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
