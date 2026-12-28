<?php

namespace App\Controllers;

use App\Models\Carpool;
use App\Models\CreditMovement;
use App\Models\RideRequest;
use App\Models\User;
use App\Services\AccountRules;
use App\Services\AccountService;
use App\Services\PlatformStats;
use App\Services\Refusal;
use App\Services\UserSearch;
use PDO;
use PDOException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * L'administration : statistiques, utilisateurs, employés.
 *
 * Le groupe /admin est fermé par RoleMiddleware (admin seulement). Le contrôleur lit la
 * demande et montre le résultat ; les règles sont dans AccountService.
 *
 * EN: admin area. RoleMiddleware lets admins in only; the rules live in AccountService.
 */
class AdminController
{
    private PDO $db;
    private Twig $view;
    private User $users;

    public function __construct(ContainerInterface $container)
    {
        $this->db = $container->get('db');
        $this->view = $container->get('view');
        $this->users = new User($this->db);
    }

    /**
     * Statistiques : totaux depuis le lancement, derniers jours, tous les jours.
     * EN: platform totals, last days as charts, every day as a table.
     */
    public function stats(Request $request, Response $response): Response
    {
        $perDay = (new PlatformStats($this->db))->perDay();
        // La plage vaut pour les graphiques ; le tableau garde tous les jours.
        $range = PlatformStats::range($request->getQueryParams()['jours'] ?? null);
        // Les dates viennent de l'horloge de la base, en UTC : « aujourd'hui » aussi.
        $lastDays = PlatformStats::lastDays($perDay, $range, gmdate('Y-m-d'));

        return $this->render($response, 'admin-stats.twig', [
            'totals'    => (new CreditMovement($this->db))->platformTotals(),
            'per_day'   => $perDay,
            'last_days' => $lastDays,
            'reports'   => (new RideRequest($this->db))->openReportsSummary(),
        ]);
    }

    /**
     * Les comptes, avec la recherche et les filtres de l'URL.
     * EN: accounts, filtered by the URL.
     */
    public function users(Request $request, Response $response): Response
    {
        $accountId = (int) filter_var($request->getQueryParams()['compte'] ?? 0, FILTER_VALIDATE_INT);

        return $this->renderUsers($request, $response, $accountId);
    }

    /**
     * Changer un rôle. EN: changes a role.
     */
    public function changeRole(Request $request, Response $response, array $args): Response
    {
        $role = ((array) $request->getParsedBody())['role'] ?? null;

        return $this->settle($request, $response, (int) $args['id'], function (int $id) use ($role): string {
            (new AccountService($this->db))->changeRole($id, $role, (int) $_SESSION['user']['id']);
            return 'Rôle enregistré.';
        });
    }

    /**
     * Suspendre ou réactiver un compte.
     *
     * Le formulaire envoie l'état voulu (1 ou 0) plutôt qu'un « inverser » : deux clics,
     * ou un formulaire resté ouvert dans un autre onglet, donnent le même résultat.
     *
     * EN: sets the requested state (idempotent, no toggle).
     */
    public function suspendUser(Request $request, Response $response, array $args): Response
    {
        $state = ((array) $request->getParsedBody())['suspended'] ?? null;

        return $this->settle($request, $response, (int) $args['id'], function (int $id) use ($state): string {
            // Seulement « 1 » ou « 0 » : toute autre valeur réactiverait le compte.
            if ($state !== '1' && $state !== '0') {
                throw new Refusal('État demandé inconnu.', 400);
            }
            (new AccountService($this->db))->setSuspended($id, $state === '1');
            return $state === '1' ? 'Compte suspendu.' : 'Compte réactivé.';
        });
    }

    /**
     * Supprimer un compte sans historique. EN: deletes an account with no history.
     */
    public function deleteUser(Request $request, Response $response, array $args): Response
    {
        return $this->settle($request, $response, (int) $args['id'], function (int $id): string {
            (new AccountService($this->db))->delete($id);
            return 'Compte supprimé.';
        });
    }

    /**
     * Les comptes employés, et le formulaire pour en créer un.
     * EN: employee accounts, with the creation form.
     */
    public function employees(Request $request, Response $response): Response
    {
        return $this->renderEmployees($response);
    }

    /**
     * Créer un compte employé.
     *
     * Le rôle est fixé ici, côté serveur, et jamais lu dans le formulaire : cette route
     * ne peut créer qu'un employé, même si on modifie la requête. Mêmes règles et même
     * service que l'inscription, mais sans crédits : un employé ne voyage pas.
     *
     * EN: creates an employee account. The role is set server-side, never taken from the
     * form, so this route can only ever create an employee.
     */
    public function createEmployee(Request $request, Response $response): Response
    {
        $form = (array) $request->getParsedBody();

        try {
            $account = AccountRules::check($form, phoneRequired: false);
            (new AccountService($this->db))->register($account + ['role' => 'employee']);
        } catch (Refusal $refusal) {
            return $this->renderEmployees($response, 'Compte employé non créé. ' . $refusal->getMessage(), $form)
                ->withStatus($refusal->getCode());
        } catch (PDOException $e) {
            // Le détail SQL reste dans le journal, jamais à l'écran.
            error_log('createEmployee : ' . $e->getMessage());
            return $this->renderEmployees($response, 'Compte employé non créé : erreur de base de données.', $form)
                ->withStatus(500);
        }

        $_SESSION['flash'] = 'Compte employé créé pour ' . $account['email'] . '.';

        return $response->withHeader('Location', '/admin/employees')->withStatus(302);
    }

    /**
     * Fait une action sur un compte, puis revient à la liste avec les mêmes filtres. Un
     * refus réaffiche la page, avec la raison et le compte concerné.
     * EN: runs an action on an account, then goes back to the same filtered list.
     *
     * @param callable(int): string $action Rend la phrase de réussite.
     */
    private function settle(Request $request, Response $response, int $accountId, callable $action): Response
    {
        try {
            $_SESSION['flash'] = $action($accountId);
        } catch (Refusal $refusal) {
            return $this->renderUsers($request, $response, $accountId, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        } catch (PDOException $e) {
            error_log('admin, compte ' . $accountId . ' : ' . $e->getMessage());
            return $this->renderUsers($request, $response, $accountId, 'Action impossible : erreur de base de données.')
                ->withStatus(500);
        }

        $query = (new UserSearch($request->getQueryParams()))->criteria;
        if ($this->users->findForAdmin($accountId) !== null) {
            $query['compte'] = $accountId;
        }

        return $response
            ->withHeader('Location', '/admin/users' . ($query ? '?' . http_build_query($query) : ''))
            ->withStatus(302);
    }

    private function renderUsers(Request $request, Response $response, int $accountId, ?string $error = null): Response
    {
        $search = new UserSearch($request->getQueryParams());
        $account = $accountId > 0 ? $this->users->findForAdmin($accountId) : null;

        $page = $this->render($response, 'admin-users.twig', [
            'accounts'  => $search->error ? [] : $this->users->search($search->criteria, UserSearch::MAX_RESULTS),
            'found'     => $search->error ? 0 : $this->users->countMatching($search->criteria),
            'criteria'  => $search->criteria,
            'account'   => $account,
            // Un conducteur qui a des trajets garde son rôle : la page ne propose pas un
            // changement que le serveur refuserait.
            'has_trips' => $account !== null && (new Carpool($this->db))->existsForDriver($accountId),
            'error'     => $error ?? $search->error,
        ]);

        return $search->error ? $page->withStatus(400) : $page;
    }

    private function renderEmployees(Response $response, ?string $error = null, array $form = []): Response
    {
        // Un champ envoyé en tableau ne peut pas être réaffiché ; un mot de passe ne
        // l'est jamais. EN: never send a password back to the page.
        $form = array_filter($form, 'is_string');
        unset($form['password']);

        return $this->render($response, 'admin-employees.twig', [
            'accounts' => $this->users->search(['role' => 'employee'], UserSearch::MAX_RESULTS),
            'form'     => $form,
            'error'    => $error,
        ]);
    }

    /**
     * Une page de l'administration, avec les nombres du menu et le message laissé par
     * l'action précédente. EN: an admin page, with menu counters and flash message.
     */
    private function render(Response $response, string $template, array $data): Response
    {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);

        return $this->view->render($response, $template, $data + [
            'flash'    => $flash,
            'counters' => [
                'users'     => $this->users->countMatching(),
                'employees' => $this->users->countMatching(['role' => 'employee']),
            ],
        ]);
    }
}
