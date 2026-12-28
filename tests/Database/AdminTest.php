<?php

namespace Tests\Database;

use App\Models\User;
use App\Services\ReviewService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * L'administration : trouver un compte, le modifier par un formulaire, et tenir les
 * autres rôles dehors.
 * EN: admin area: finding accounts, acting on them through forms, keeping others out.
 */
final class AdminTest extends DatabaseTestCase
{
    #[TestDox('Un $role reçoit 403 sur chaque page et chaque action de l’administration')]
    #[DataProvider('otherRoles')]
    public function testOtherRolesAreKeptOut(string $role): void
    {
        $target = $this->createAccount();
        $this->actAs($this->createAccount($role));

        foreach (['/admin', '/admin?jours=7', '/admin/users', '/admin/employees'] as $page) {
            $this->assertSame(403, $this->send('GET', $page)->getStatusCode(), $page);
        }
        $actions = [
            "/admin/users/$target/role" => ['role' => 'admin'],
            "/admin/users/$target/suspend" => ['suspended' => '1'],
            "/admin/users/$target/delete" => [],
            '/admin/employees' => self::signUpForm(),
        ];
        foreach ($actions as $path => $form) {
            $this->assertSame(403, $this->send('POST', $path, $form)->getStatusCode(), $path);
        }

        $account = (new User($this->db))->findForAdmin($target);
        $this->assertSame(['user', 0], [$account['role'], (int) $account['suspended']]);
    }

    public static function otherRoles(): array
    {
        return [['user'], ['driver'], ['employee']];
    }

    #[TestDox('Statistiques « $query » : $days jours, une barre et une phrase par jour')]
    #[DataProvider('chartRanges')]
    public function testChartRange(string $query, int $days): void
    {
        $this->actAs($this->createAccount('admin'));

        $response = $this->send('GET', '/admin' . $query);
        $page = (string) $response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        // Deux graphiques : chaque jour y a sa phrase pour un lecteur d'écran.
        $this->assertSame($days, preg_match_all('~<span class="masque">[^<]+ : \d+ trajets?</span>~', $page));
        $this->assertSame($days, preg_match_all('~<span class="masque">[^<]+ : \d+ crédits?</span>~', $page));
        $this->assertStringContainsString("sur $days jours", $page);
        $this->assertSame(1, preg_match_all('~aria-current="page">\d+ jours~', $page));
        $this->assertStringContainsString("jours=$days#graphiques\" aria-current=\"page\">$days jours", $page);
    }

    public static function chartRanges(): array
    {
        return [['', 30], ['?jours=7', 7], ['?jours=15', 15], ['?jours=30', 30], ['?jours=8', 30], ['?jours[]=7', 30]];
    }

    #[TestDox('La recherche trouve un compte par son e-mail, et les filtres se cumulent')]
    public function testSearchAndFilters(): void
    {
        $users = new User($this->db);
        $email = self::newEmail();
        $id = $this->createAccount('user', $email);
        $found = fn (array $criteria): array => array_map('intval', array_column($users->search(['q' => $email] + $criteria, 50), 'id'));

        $this->assertSame([$id], $found([]));
        $this->assertSame([$id], $found(['role' => 'user']));
        $this->assertSame([], $found(['role' => 'driver']));
        $this->assertSame([], $found(['suspended' => '1']));

        $users->setSuspended($id, true);
        $this->assertSame([$id], $found(['role' => 'user', 'suspended' => '1']));
    }

    #[TestDox('Un % cherché est un signe comme un autre, pas « tous les comptes »')]
    public function testSearchEscapesWildcards(): void
    {
        $this->createAccount();

        $this->assertSame(0, (new User($this->db))->countMatching(['q' => '%@%']));
    }

    #[TestDox('Un filtre inconnu donne 400, pas la liste complète')]
    public function testUnknownFilterIsRefused(): void
    {
        $this->actAs($this->createAccount('admin'));

        $this->assertSame(400, $this->send('GET', '/admin/users?role=chef')->getStatusCode());
    }

    #[TestDox('Suspendre deux fois laisse le compte suspendu, puis il se réactive')]
    public function testSuspendIsNotAToggle(): void
    {
        $id = $this->createAccount();
        $this->actAs($this->createAccount('admin'));
        $suspended = fn (): int => (int) $this->value('SELECT suspended FROM users WHERE id = ?', [$id]);

        foreach (['1', '1'] as $state) {
            $this->assertSame(302, $this->send('POST', "/admin/users/$id/suspend", ['suspended' => $state])->getStatusCode());
            $this->assertSame(1, $suspended());
        }
        // Sans état clair, rien ne bouge : le compte ne doit pas se réactiver.
        $this->assertSame(400, $this->send('POST', "/admin/users/$id/suspend")->getStatusCode());
        $this->assertSame(1, $suspended());

        $this->send('POST', "/admin/users/$id/suspend", ['suspended' => '0']);
        $this->assertSame(0, $suspended());
    }

    #[TestDox('Un administrateur ne peut être ni suspendu ni supprimé, même par lui-même')]
    public function testAdminAccountsAreProtected(): void
    {
        $admin = $this->createAccount('admin');
        $this->actAs($admin);

        foreach ([$admin, $this->createAccount('admin')] as $id) {
            $this->assertSame(403, $this->send('POST', "/admin/users/$id/suspend", ['suspended' => '1'])->getStatusCode());
            $this->assertSame(403, $this->send('POST', "/admin/users/$id/delete")->getStatusCode());
            $this->assertSame(0, (int) $this->value('SELECT suspended FROM users WHERE id = ?', [$id]));
        }
    }

    #[TestDox('L’admin change un rôle, mais ne nomme pas un conducteur')]
    public function testChangeRole(): void
    {
        $id = $this->createAccount();
        $this->actAs($this->createAccount('admin'));

        $this->assertSame(409, $this->send('POST', "/admin/users/$id/role", ['role' => 'driver'])->getStatusCode());
        $this->assertSame('user', $this->value('SELECT role FROM users WHERE id = ?', [$id]));

        $response = $this->send('POST', "/admin/users/$id/role?role=user", ['role' => 'employee']);
        $this->assertSame("/admin/users?role=user&compte=$id", $response->getHeaderLine('Location'));
        $this->assertSame('employee', $this->value('SELECT role FROM users WHERE id = ?', [$id]));
    }

    #[TestDox('Un admin ne change pas son propre rôle')]
    public function testAdminKeepsOwnRole(): void
    {
        $admin = $this->createAccount('admin');
        $this->actAs($admin);

        $this->assertSame(403, $this->send('POST', "/admin/users/$admin/role", ['role' => 'user'])->getStatusCode());
        $this->assertSame('admin', $this->value('SELECT role FROM users WHERE id = ?', [$admin]));
    }

    #[TestDox('Un compte neuf se supprime ; un compte qui a publié un trajet reste, avec ses crédits')]
    public function testDeleteKeepsHistory(): void
    {
        $new = $this->createAccount();
        $driver = $this->createAccount('driver');
        $this->actAs($driver);
        $this->assertSame(302, $this->send('POST', '/driver/carpools', $this->tripForm($driver))->getStatusCode());
        $this->actAs($this->createAccount('admin'));

        $this->assertSame(302, $this->send('POST', "/admin/users/$new/delete")->getStatusCode());
        $this->assertFalse($this->value('SELECT id FROM users WHERE id = ?', [$new]));

        $this->assertSame(409, $this->send('POST', "/admin/users/$driver/delete")->getStatusCode());
        $this->assertSame(20, $this->credits($driver));
        $this->assertSame(1, (int) $this->value('SELECT COUNT(*) FROM credit_movements WHERE user_id = ?', [$driver]));
    }

    #[TestDox('Le formulaire employé crée un employé sans crédits, même si un autre rôle est envoyé')]
    public function testCreateEmployee(): void
    {
        $this->actAs($this->createAccount('admin'));
        $form = self::signUpForm(['role' => 'admin']);

        $this->assertSame(302, $this->send('POST', '/admin/employees', $form)->getStatusCode());
        $this->assertSame('employee', $this->value('SELECT role FROM users WHERE email = ?', [$form['email']]));
        $this->assertSame(0, (int) $this->value('SELECT credits FROM users WHERE email = ?', [$form['email']]));

        // Un refus garde la saisie, jamais le mot de passe.
        $refused = $this->send('POST', '/admin/employees', $form);
        $this->assertSame(409, $refused->getStatusCode());
        $this->assertStringContainsString($form['email'], (string) $refused->getBody());
        $this->assertStringNotContainsString($form['password'], (string) $refused->getBody());
    }

    #[TestDox('Un avis se relit une seule fois')]
    public function testReviewIsModeratedOnce(): void
    {
        $driver = $this->createAccount('driver');
        $passenger = $this->createAccount();
        $this->actAs($driver);
        $this->send('POST', '/driver/carpools', $this->tripForm($driver));
        $trip = (int) $this->value('SELECT id FROM carpools WHERE driver_id = ?', [$driver]);
        $this->actAs($passenger);
        $this->assertSame(302, $this->send('POST', "/carpools/$trip/join", ['passenger_count' => '1'])->getStatusCode());
        $booking = (int) $this->value('SELECT id FROM ride_requests WHERE carpool_id = ?', [$trip]);
        $this->db->prepare("INSERT INTO ride_reviews (ride_request_id, reviewer_id, target_id, rating, comment, status) VALUES (?, ?, ?, 4, 'Bien', 'pending')")
            ->execute([$booking, $passenger, $driver]);
        $review = (int) $this->db->lastInsertId();
        $service = new ReviewService($this->db);

        $service->reject($review);
        $this->assertRefused(409, 'déjà relu', fn () => $service->approve($review));
        $this->assertSame('rejected', $this->value('SELECT status FROM ride_reviews WHERE id = ?', [$review]));
    }
}
