<?php

namespace Tests;

use App\Services\AccountRules;
use App\Services\AccountService;
use App\Services\PrefsService;
use App\Services\Refusal;
use App\Services\VehicleService;
use App\Twig\CsrfExtension;
use App\Twig\FrenchExtension;
use DI\Container;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Views\Twig;

/**
 * Base commune des tests qui écrivent dans MySQL.
 *
 * Chaque test crée ses propres comptes, avec des emails jamais utilisés. Aucun
 * test ne dépend d'un autre, et il n'y a rien à effacer entre deux.
 *
 * EN: shared helpers for tests using MySQL. Each test creates its own accounts,
 * so tests are independent and nothing needs cleaning up.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected PDO $db;

    protected function setUp(): void
    {
        $this->db = TestDatabase::pdo();
        // Chaque test commence comme un visiteur, sans personne de connecté.
        $_SESSION = [];
    }

    // ── Données ────────────────────────────────────────────────────────────

    /** EN: an email no other test uses. */
    protected static function newEmail(): string
    {
        return 'test-' . bin2hex(random_bytes(6)) . '@exemple.fr';
    }

    /**
     * Un mot de passe conforme, tiré au hasard à chaque lancement : aucun mot de
     * passe n'est écrit dans le code.
     * EN: a valid random password, so none is written in the code.
     */
    protected static function password(): string
    {
        static $password = null;

        return $password ??= 'aA1#' . bin2hex(random_bytes(6));
    }

    /** Un formulaire d'inscription correct. $changes remplace des champs. */
    protected static function signUpForm(array $changes = []): array
    {
        return $changes + [
            'name' => 'Léa Martin',
            'email' => self::newEmail(),
            'password' => self::password(),
            'password_confirm' => self::password(),
            'phone_number' => '+33 6 39 98 00 07',
            'role' => 'user',
        ];
    }

    /** Un véhicule correct, avec l'engagement coché. EN: a valid vehicle. */
    protected static function vehicleForm(): array
    {
        return [
            'make' => 'Renault',
            'model' => 'Zoe',
            'year' => '2021',
            'plate' => strtoupper(bin2hex(random_bytes(5))),
            'seats' => '4',
            'energy_type' => 'electric',
            'driver_commitment' => '1',
        ];
    }

    /**
     * Crée un compte par le vrai service. Un passager ou un conducteur a donc ses
     * 20 crédits d'inscription.
     * EN: creates an account through the real service and returns its id.
     */
    protected function createAccount(string $role = 'user', ?string $email = null): int
    {
        $vehicle = $role === 'driver' ? self::vehicleForm() : null;
        $account = AccountRules::check(self::signUpForm(['email' => $email ?? self::newEmail()]));

        return (new AccountService($this->db))->register(
            $account + ['role' => $role, 'driver_commitment' => '1'],
            $vehicle
        );
    }

    /** Un formulaire de trajet correct : 200 km, donc 10 crédits la place au plus. */
    protected function tripForm(int $driverId, array $changes = []): array
    {
        return $changes + [
            'pickup_location' => 'Lyon',
            'dropoff_location' => 'Dijon',
            'departure_time' => self::parisTime('+2 days'),
            'distance_km' => '200',
            'duration_min' => '130',
            'price_per_seat' => '10',
            'total_seats' => '3',
            'vehicle_id' => (string) $this->value('SELECT id FROM vehicles WHERE driver_id = ?', [$driverId]),
        ];
    }

    /** Une heure de Paris, écrite comme le champ du navigateur. */
    protected static function parisTime(string $change): string
    {
        return (new \DateTimeImmutable($change, new \DateTimeZone('Europe/Paris')))->format('Y-m-d\TH:i');
    }

    // ── Lecture et vérification ────────────────────────────────────────────

    /** La première valeur d'une requête. EN: first column of the first row. */
    protected function value(string $sql, array $values = []): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);

        return $stmt->fetchColumn();
    }

    protected function credits(int $userId): int
    {
        return (int) $this->value('SELECT credits FROM users WHERE id = ?', [$userId]);
    }

    /**
     * Vérifie qu'une action est refusée, avec ce code HTTP et pour cette raison. Sans
     * la raison, un refus venu d'une autre règle ferait croire que tout va bien.
     * EN: asserts that the action is refused with this status, for this reason.
     */
    protected function assertRefused(int $status, string $reason, callable $action): void
    {
        try {
            $action();
        } catch (Refusal $refusal) {
            $this->assertSame($status, $refusal->getCode(), $refusal->getMessage());
            $this->assertStringContainsString($reason, $refusal->getMessage());
            return;
        }
        $this->fail("L'action aurait dû être refusée.");
    }

    // ── Requêtes HTTP ──────────────────────────────────────────────────────

    /**
     * Envoie une requête aux vraies routes de l'application, sans serveur web. Le
     * jeton CSRF n'est pas contrôlé ici : il l'est dans public/index.php.
     * EN: sends a request through the real routes, without a web server. The CSRF
     * check lives in public/index.php and is not covered here.
     */
    protected function send(string $method, string $path, array $data = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($data)));

        return $this->app()->handle($request);
    }

    /** Se connecter sans passer par le formulaire. EN: opens a session directly. */
    protected function actAs(int $userId): void
    {
        $_SESSION['user'] = [
            'id' => $userId,
            'role' => $this->value('SELECT role FROM users WHERE id = ?', [$userId]),
        ];
    }

    private function app(): App
    {
        $twig = Twig::create(__DIR__ . '/../app/templates');
        $tokens = [];
        $csrf = new Guard(new ResponseFactory(), 'csrf', $tokens);
        $csrf->generateToken();
        $twig->addExtension(new CsrfExtension($csrf));
        $twig->addExtension(new FrenchExtension());

        $container = new Container(['db' => $this->db, 'view' => $twig, 'prefs' => new PrefsService('')]);
        AppFactory::setContainer($container);
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        (require __DIR__ . '/../app/routes.php')($app);

        return $app;
    }
}
