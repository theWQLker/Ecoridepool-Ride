<?php

namespace Tests\Database;

use App\Services\CarpoolService;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * L'écran de confirmation : après une réservation, pour son passager seulement.
 * EN: the confirmation screen, shown to the booking's passenger only.
 */
final class ConfirmationTest extends DatabaseTestCase
{
    private int $carpoolId;
    private int $passengerId;

    protected function setUp(): void
    {
        parent::setUp();
        $driverId = $this->createAccount('driver');
        (new CarpoolService($this->db))->publish($driverId, $this->tripForm($driverId));
        $this->carpoolId = (int) $this->value('SELECT id FROM carpools WHERE driver_id = ?', [$driverId]);
        $this->passengerId = $this->createAccount();
    }

    #[TestDox('Réserver mène à la confirmation, et la recharger ne débite pas une deuxième fois')]
    public function testBookingLeadsToTheConfirmation(): void
    {
        $url = $this->bookOneSeat();
        $this->assertMatchesRegularExpression('~^/rides/\d+/confirmation$~', $url);

        foreach ([1, 2] as $visit) {
            $page = $this->send('GET', $url);
            $this->assertSame(200, $page->getStatusCode());
            $this->assertStringContainsString('Réservation confirmée', (string) $page->getBody());
            $this->assertSame(10, $this->credits($this->passengerId), "visite {$visit}");
        }
    }

    #[TestDox('La confirmation d’un autre répond comme un numéro inconnu : 404')]
    public function testSomeoneElseGetsNothing(): void
    {
        $url = $this->bookOneSeat();
        $this->actAs($this->createAccount());

        $other = $this->send('GET', $url);
        $missing = $this->send('GET', '/rides/999999999/confirmation');

        $this->assertSame(404, $other->getStatusCode());
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertStringNotContainsString('Lyon', (string) $other->getBody());
    }

    #[TestDox('Un visiteur est renvoyé vers la connexion')]
    public function testVisitorIsSentToLogin(): void
    {
        $url = $this->bookOneSeat();
        $_SESSION = [];

        $this->assertStringStartsWith('/login', $this->send('GET', $url)->getHeaderLine('Location'));
    }

    #[TestDox('Après l’annulation, la confirmation n’est plus affichée')]
    public function testCanceledBookingIsNoLongerConfirmed(): void
    {
        $url = $this->bookOneSeat();
        (new CarpoolService($this->db))->cancelBooking((int) explode('/', $url)[2], $this->passengerId);

        $this->assertSame('/rides', $this->send('GET', $url)->getHeaderLine('Location'));
    }

    #[TestDox('Demander la confirmation par l’adresse ne débite rien')]
    public function testConfirmationStepDebitsNothing(): void
    {
        $this->actAs($this->passengerId);

        $page = $this->send('GET', "/carpools/{$this->carpoolId}?passenger_count=2&confirmer=1");

        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringContainsString('Confirmer et payer 20 crédits', (string) $page->getBody());
        $this->assertSame(20, $this->credits($this->passengerId));
    }

    #[TestDox('Plus de places que ce qui reste : la page le dit au lieu de réduire en silence')]
    public function testTooManySeatsAreNotSilentlyReduced(): void
    {
        $this->actAs($this->passengerId);

        $page = (string) $this->send('GET', "/carpools/{$this->carpoolId}?passenger_count=9&confirmer=1")->getBody();

        $this->assertStringContainsString('Choisissez un nombre de places entre 1 et', $page);
        $this->assertStringNotContainsString('class="etape"', $page);
    }

    /** Réserve par la vraie route et renvoie l'adresse de la confirmation. */
    private function bookOneSeat(): string
    {
        $this->actAs($this->passengerId);
        $response = $this->send('POST', "/carpools/{$this->carpoolId}/join", ['passenger_count' => '1']);
        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());

        return $response->getHeaderLine('Location');
    }
}
