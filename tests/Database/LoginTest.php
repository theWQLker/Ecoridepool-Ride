<?php

namespace Tests\Database;

use App\Controllers\UserController;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * La connexion ne dit pas si un compte existe.
 * EN: login never reveals whether an account exists.
 */
final class LoginTest extends DatabaseTestCase
{
    #[TestDox('Email inconnu ou mauvais mot de passe : exactement la même réponse')]
    public function testSameAnswerForKnownAndUnknownAccount(): void
    {
        $email = self::newEmail();
        $this->createAccount(email: $email);

        $known = $this->send('POST', '/login', ['email' => $email, 'password' => 'Mauvais#Passe26']);
        $unknown = $this->send('POST', '/login', ['email' => self::newEmail(), 'password' => 'Mauvais#Passe26']);

        $this->assertSame(401, $known->getStatusCode());
        $this->assertSame(401, $unknown->getStatusCode());
        $this->assertSame((string) $known->getBody(), (string) $unknown->getBody());
        $this->assertSame($known->getHeaders(), $unknown->getHeaders());
        $this->assertSame(['error' => UserController::MESSAGE_CONNEXION_REFUSEE], json_decode((string) $known->getBody(), true));
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    #[TestDox('Un échec n’écrit l’email ni dans la réponse, ni dans le journal')]
    public function testFailedLoginKeepsTheEmailOut(): void
    {
        $email = self::newEmail();
        $this->createAccount(email: $email);

        $log = $this->readLog(function () use ($email): void {
            foreach ([$email, 'inconnu-' . $email] as $tried) {
                $response = $this->send('POST', '/login', ['email' => $tried, 'password' => 'Mauvais#Passe26']);
                $this->assertStringNotContainsString($email, (string) $response->getBody());
            }
        });

        $this->assertStringNotContainsString($email, $log);
        $this->assertStringNotContainsString('Mauvais#Passe26', $log);
    }

    /** Ce qu'une action écrit dans le journal. EN: what an action logs. */
    private function readLog(callable $action): string
    {
        $file = tempnam(sys_get_temp_dir(), 'journal');
        $previous = ini_set('error_log', $file);
        try {
            $action();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        return (string) file_get_contents($file);
    }

    #[TestDox('Un email inconnu coûte aussi une comparaison bcrypt')]
    public function testUnknownAccountTakesAsLongAsAKnownOne(): void
    {
        $email = self::newEmail();
        $this->createAccount(email: $email);

        // Sans le faux hash, la réponse est 10 fois plus rapide ou davantage. La
        // moitié laisse de la marge pour une machine chargée.
        $this->assertGreaterThan($this->loginTime($email) / 2, $this->loginTime(self::newEmail()));
    }

    /** Le temps le plus court de 5 essais : le moins gêné par le reste. */
    private function loginTime(string $email): int
    {
        $times = [];
        for ($i = 0; $i < 5; $i++) {
            $start = hrtime(true);
            $this->send('POST', '/login', ['email' => $email, 'password' => 'Mauvais#Passe26']);
            $times[] = hrtime(true) - $start;
        }

        return min($times);
    }

    #[TestDox('Le bon mot de passe ouvre la session, même avec l’email en majuscules')]
    public function testCorrectPasswordOpensASession(): void
    {
        $email = self::newEmail();
        $userId = $this->createAccount(email: $email);

        $response = $this->send('POST', '/login', ['email' => ' ' . strtoupper($email), 'password' => self::password()]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($userId, (int) $_SESSION['user']['id']);
    }

    #[TestDox('Un ancien compte garde son mot de passe court')]
    public function testOldShortPasswordStillWorks(): void
    {
        $email = self::newEmail();
        $userId = $this->createAccount(email: $email);
        $this->db->prepare('UPDATE users SET password = ? WHERE id = ?')
            ->execute([password_hash('ancien', PASSWORD_BCRYPT), $userId]);

        $this->assertSame(200, $this->send('POST', '/login', ['email' => $email, 'password' => 'ancien'])->getStatusCode());
    }

    #[TestDox('La suspension n’est annoncée qu’après le bon mot de passe')]
    public function testSuspensionIsOnlyToldToTheOwner(): void
    {
        $email = self::newEmail();
        $userId = $this->createAccount(email: $email);
        $this->db->prepare('UPDATE users SET suspended = 1 WHERE id = ?')->execute([$userId]);

        $stranger = $this->send('POST', '/login', ['email' => $email, 'password' => 'Mauvais#Passe26']);
        $log = $this->readLog(function () use ($email, &$owner): void {
            $owner = $this->send('POST', '/login', ['email' => $email, 'password' => self::password()]);
        });

        $this->assertSame(401, $stranger->getStatusCode());
        $this->assertStringNotContainsString('suspend', (string) $stranger->getBody());
        $this->assertSame(403, $owner->getStatusCode());
        $this->assertStringContainsString('suspend', (string) $owner->getBody());
        // Le journal garde le numéro du compte, pas son email.
        $this->assertStringContainsString((string) $userId, $log);
        $this->assertStringNotContainsString($email, $log);
    }
}
