<?php

namespace Tests\Database;

use App\Services\DriverApplicationService;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * Qui a le droit de faire quoi, et comment un passager devient conducteur.
 * EN: who may do what, and how a passenger becomes a driver.
 */
final class AccessTest extends DatabaseTestCase
{
    #[TestDox('Un passager reçoit 403 dans les espaces conducteur, employé et admin')]
    public function testPassengerIsKeptOut(): void
    {
        $this->actAs($this->createAccount());

        $this->assertSame(403, $this->send('POST', '/driver/carpools')->getStatusCode());
        $this->assertSame(403, $this->send('GET', '/employee')->getStatusCode());
        $this->assertSame(403, $this->send('DELETE', '/admin/delete-user/1')->getStatusCode());
    }

    #[TestDox('Un visiteur est renvoyé vers la connexion')]
    public function testVisitorIsSentToLogin(): void
    {
        $response = $this->send('GET', '/admin');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringStartsWith('/login', $response->getHeaderLine('Location'));
    }

    #[TestDox('Demande de conducteur : passager pendant l’attente, conducteur après l’accord')]
    public function testDriverApplicationNeedsAnEmployee(): void
    {
        $userId = $this->createAccount();
        $service = new DriverApplicationService($this->db);
        $service->apply($userId, self::vehicleForm());

        $this->assertSame('user', $this->value('SELECT role FROM users WHERE id = ?', [$userId]));

        $applicationId = (int) $this->value('SELECT id FROM driver_applications WHERE user_id = ?', [$userId]);
        $service->approve($applicationId, $this->createAccount('employee'));

        $this->assertSame('driver', $this->value('SELECT role FROM users WHERE id = ?', [$userId]));
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM vehicles WHERE driver_id = ?', [$userId]));
    }

    #[TestDox('Une demande sans la case d’engagement est refusée')]
    public function testDriverApplicationNeedsTheCommitment(): void
    {
        $userId = $this->createAccount();
        $form = ['driver_commitment' => null] + self::vehicleForm();

        $this->assertRefused(400, 'cochez la case', fn () => (new DriverApplicationService($this->db))->apply($userId, $form));
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM driver_applications WHERE user_id = ?', [$userId]));
    }
}
