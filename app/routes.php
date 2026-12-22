<?php

use Slim\App;
use Slim\Views\Twig;
use App\Controllers\UserController;
use App\Controllers\CarpoolController;
use App\Controllers\DriverController;
use App\Controllers\RideController;
use App\Controllers\AdminController;
use App\Controllers\ReviewController;
use App\Controllers\EmployeeController;
use App\Controllers\ProfileController;
use App\Controllers\HealthController;
use App\Middleware\RoleMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface     as Response;

return function (App $app) {
    $container = $app->getContainer();
    $twig = Twig::create(__DIR__ . '/../app/templates');
    $twig = $container->get('view');

    if (session_status() === PHP_SESSION_NONE) session_start();

    // Sur toutes les pages, publiques comprises : un compte suspendu ou
    // supprimé est déconnecté dès sa requête suivante, où qu'il soit.
    // EN: on every page, a suspended or deleted account is logged out.
    $app->add(RoleMiddleware::sessionValide($container));

    // =========================
    // HOME & LANDING – Page d'accueil générale
    // =========================
    $app->get('/', function ($request, $response) use ($twig) {
        if (isset($_SESSION['user']) && $_SESSION['user']['role'] === 'admin') {
            return $response->withHeader('Location', '/admin')->withStatus(302);
        }
        return $twig->render($response, 'home.twig', ['user' => $_SESSION['user'] ?? null]);
    });

    // =========================
    // HEALTH – état de l'application et des deux bases (sonde Render)
    // =========================
    $app->get('/health', HealthController::class);

    // =========================
    // AUTHENTICATION
    // =========================
    // ?compte=suspendu : posé par RoleMiddleware après une déconnexion
    // forcée ; la page dit pourquoi et quoi faire, au lieu d'un renvoi muet.
    $app->get('/login', fn($req, $res) => Twig::fromRequest($req)->render($res, 'login.twig', [
        'message_suspension' => ($req->getQueryParams()['compte'] ?? '') === 'suspendu'
            ? UserController::MESSAGE_SUSPENSION
            : null,
    ]));
    $app->post('/login', [UserController::class, 'login']);
    // Pas de GET /logout : une action qui change l'état se fait en POST, avec
    // jeton CSRF ; un simple lien ou une image ne doit pas déconnecter.
    $app->post('/logout', [UserController::class, 'logout']);

    // =========================
    // REGISTRATION
    // =========================
    $app->get('/register', fn($req, $res) => $twig->render($res, 'register.twig'));
    // Nom de route : url_for('register') dans register.twig le cherche,
    // une route sans nom ferait échouer le rendu de la page.
    $app->post('/register', [UserController::class, 'register'])->setName('register');
    $app->post('/register-driver', [DriverController::class, 'registerDriver']);

    // =========================
    // COMPTE CONNECTÉ ET ACTIF – profil, historique, réservation, avis
    // =========================
    // Toutes ces routes agissent au nom d'un compte : elles exigent une
    // session ET un compte non suspendu, relu en base à chaque requête. Un
    // compte suspendu pendant sa session ne peut donc plus réserver, modifier
    // son profil ni noter. Groupe sans préfixe : les URL ne changent pas.
    // EN: every route acting on behalf of an account requires a session and a
    // non-suspended account, re-read from the database on each request.
    $app->group('', function ($group) {
        $group->get('/profile', [ProfileController::class, 'show']);
        $group->post('/profile', [ProfileController::class, 'update']);
        $group->post('/profile/free-km', [ProfileController::class, 'activateFreeKm']);
        $group->post('/profile/top-up', [ProfileController::class, 'topUp']);
        // GET /rides lisait $_SESSION['user']['id'] sans vérifier la connexion.
        $group->get('/rides', [RideController::class, 'getPassengerRideHistory']);
        $group->post('/carpools/{id}/join', CarpoolController::class . ':joinCarpool');
        $group->get('/review/{id}', [ReviewController::class, 'showReviewForm']);
        $group->post('/review/submit', [ReviewController::class, 'submit']);
        $group->post('/dispute/{id}', [ReviewController::class, 'dispute']);
    })->add(RoleMiddleware::compteActif($container));

    // =========================
    // DRIVER ROUTES
    // =========================
    // Chaque groupe protégé reçoit la liste des rôles que la spécification
    // lui donne, ni plus ni moins (/employee : employé seulement, l'admin n'a
    // pas la modération dans ses droits).
    // EN: each protected group gets exactly the roles the specification gives it.
    $app->group('/driver', function ($group) {
        $group->get('/dashboard', [RideController::class, 'getDriverRideHistory']);
        $group->get('/carpools/create', CarpoolController::class . ':createForm');
        $group->post('/carpools', CarpoolController::class . ':storeCarpool');
        $group->post('/carpools/{id}/start', [CarpoolController::class, 'startCarpool']);
        $group->post('/carpools/{id}/complete', [CarpoolController::class, 'completeCarpool']);
        $group->post('/vehicles', [DriverController::class, 'addVehicle']);
        $group->post('/vehicles/{id}/delete', [DriverController::class, 'deleteVehicle']);
    })->add(new RoleMiddleware($container, ['driver']));

    // =========================
    // PASSENGER ROUTES
    // =========================
    // complete-ride et cancel-ride retirées (5 routes) : aucun template rendu ni
    // aucun JS ne les appelait (seul carpool.twig, que rien n'affiche), et
    // completeRide lit la table rides, absente des dumps. Une route supprimée
    // ne peut plus être attaquée ; cancelRide sera rebranché par
    // feature/cycle-de-vie-trajet avec la règle d'annulation.

    // =========================
    // CARPOOL BROWSING (PASSENGER)
    // =========================
    $app->get('/carpools', CarpoolController::class . ':listAvailable');
    $app->get('/carpools/{id}', CarpoolController::class . ':viewDetail');

    // =========================
    // EMPLOYEE (MODERATION PANEL)
    // =========================
    $app->group('/employee', function ($group) {
        $group->get('', EmployeeController::class . ':index');
        $group->post('/resolve/{id}', EmployeeController::class . ':resolve');
        $group->get('/dispute/{id}', EmployeeController::class . ':viewDispute');
        $group->map(['POST', 'DELETE'], '/reviews/delete/{id}', [ReviewController::class, 'delete']);
        $group->post('/reviews/{id}/approve', EmployeeController::class . ':approveReview');
        $group->post('/reviews/{id}/reject', EmployeeController::class . ':rejectReview');
    })->add(new RoleMiddleware($container, ['employee']));

    // =========================
    // ADMIN PANEL
    // =========================
    $app->group('/admin', function ($group) {
        $group->get('', [AdminController::class, 'dashboard']);
        $group->put('/update-user/{id}', [AdminController::class, 'updateUser']);
        $group->delete('/delete-user/{id}', [AdminController::class, 'deleteUser']);
        // delete-ride retirée : deleteRide n'a jamais existé (500), aucun
        // bouton ni script ne l'appelait, et le sujet ne donne pas à l'admin
        // la suppression de trajets. Une route absente ne peut pas planter.
        $group->post('/user/{id}/suspend', AdminController::class . ':suspendUser');
        $group->post('/employees', [AdminController::class, 'createEmployee']);
        $group->get('/graph-data', AdminController::class . ':getGraphData');
    })->add(new RoleMiddleware($container, ['admin']));

    // =========================
    // STATIC PAGES
    // =========================
    $app->get('/menu', fn($req, $res) => $container->get('view')->render($res, 'menu.twig', ['user' => $_SESSION['user'] ?? null]));
    // /maps/route retirée : getRouteData n'a jamais existé (500) et aucune
    // page n'y menait. Le tracé d'itinéraire ne fait pas partie du sujet.
    $app->get('/legal', fn($req, $res) => $container->get('view')->render($res, 'legal.twig'));
};
