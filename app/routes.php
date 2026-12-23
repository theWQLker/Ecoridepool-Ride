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
use App\Services\ReturnPath;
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
        return $twig->render($response, 'home.twig', [
            'user'  => $_SESSION['user'] ?? null,
            'flash' => isset($request->getQueryParams()['deconnecte']) ? 'Vous êtes déconnecté.' : null,
        ]);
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
    // Ces deux formulaires n'ouvrent pas MySQL : ils s'affichent même en panne.
    $app->get('/login', function ($request, $response) use ($twig) {
        $query = $request->getQueryParams();
        $flash = $_SESSION['flash'] ?? null; // « Compte créé », après l'inscription
        unset($_SESSION['flash']);

        return $twig->render($response, 'login.twig', [
            'error'    => ($query['compte'] ?? '') === 'suspendu' ? UserController::MESSAGE_SUSPENSION : null,
            'flash'    => $flash,
            'redirect' => ReturnPath::clean($query['redirect'] ?? null),
        ]);
    });
    $app->post('/login', [UserController::class, 'login']);
    // Pas de GET /logout : une action qui change l'état se fait en POST, avec
    // jeton CSRF ; un simple lien ou une image ne doit pas déconnecter.
    $app->post('/logout', [UserController::class, 'logout']);

    // =========================
    // REGISTRATION
    // =========================
    $app->get('/register', fn($req, $res) => $twig->render($res, 'register.twig', [
        'redirect' => ReturnPath::clean($req->getQueryParams()['redirect'] ?? null),
    ]));
    $app->post('/register', [UserController::class, 'register']);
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
        $group->get('/profile/credits', [ProfileController::class, 'showCredits']);
        $group->post('/profile/free-km', [ProfileController::class, 'activateFreeKm']);
        $group->post('/profile/top-up', [ProfileController::class, 'topUp']);
        // Hors du groupe /driver, réservé aux conducteurs : c'est ici qu'un
        // passager demande à le devenir. Un employé décide.
        $group->post('/profile/become-driver', [ProfileController::class, 'applyToDrive']);
        // GET /rides lisait $_SESSION['user']['id'] sans vérifier la connexion.
        $group->get('/rides', [RideController::class, 'getPassengerRideHistory']);
        $group->get('/rides/{id}/confirmation', [RideController::class, 'showConfirmation']);
        $group->post('/rides/{id}/cancel', [RideController::class, 'cancelBooking']);
        $group->post('/rides/{id}/validate', [RideController::class, 'validateBooking']);
        $group->post('/rides/{id}/report', [RideController::class, 'reportBooking']);
        $group->post('/carpools/{id}/join', CarpoolController::class . ':joinCarpool');
        $group->get('/review/{id}', [ReviewController::class, 'showReviewForm']);
        $group->post('/review/submit', [ReviewController::class, 'submit']);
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
        $group->get('/carpools/{id}/edit', [CarpoolController::class, 'editForm']);
        $group->post('/carpools/{id}/edit', [CarpoolController::class, 'updateCarpool']);
        $group->post('/carpools/{id}/start', [CarpoolController::class, 'startCarpool']);
        $group->post('/carpools/{id}/complete', [CarpoolController::class, 'completeCarpool']);
        $group->post('/carpools/{id}/cancel', [CarpoolController::class, 'cancelCarpool']);
        $group->post('/vehicles', [ProfileController::class, 'addVehicle']);
        $group->post('/vehicles/{id}/delete', [ProfileController::class, 'deleteVehicle']);
    })->add(new RoleMiddleware($container, ['driver']));

    // =========================
    // CARPOOL BROWSING (PASSENGER)
    // =========================
    $app->get('/carpools', CarpoolController::class . ':listAvailable');
    $app->get('/carpools/{id}', CarpoolController::class . ':viewDetail');

    // =========================
    // EMPLOYEE (MODERATION PANEL)
    // =========================
    $app->group('/employee', function ($group) {
        $group->get('', EmployeeController::class . ':applications');
        $group->get('/reports', EmployeeController::class . ':reports');
        $group->get('/unanswered', EmployeeController::class . ':unanswered');
        $group->get('/reviews', EmployeeController::class . ':reviews');
        $group->get('/decisions', EmployeeController::class . ':decisions');
        $group->post('/driver-applications/{id}/approve', EmployeeController::class . ':approveApplication');
        $group->post('/driver-applications/{id}/reject', EmployeeController::class . ':rejectApplication');
        $group->post('/bookings/{id}/pay', EmployeeController::class . ':payDriver');
        $group->post('/bookings/{id}/refund', EmployeeController::class . ':refundPassenger');
        $group->map(['POST', 'DELETE'], '/reviews/delete/{id}', [ReviewController::class, 'delete']);
        $group->post('/reviews/{id}/approve', EmployeeController::class . ':approveReview');
        $group->post('/reviews/{id}/reject', EmployeeController::class . ':rejectReview');
    })->add(new RoleMiddleware($container, ['employee']));

    // =========================
    // ADMIN PANEL
    // =========================
    $app->group('/admin', function ($group) {
        $group->get('', [AdminController::class, 'stats']);
        $group->get('/users', [AdminController::class, 'users']);
        // Des formulaires POST, plus de fetch en PUT ou DELETE : les actions marchent sans
        // JavaScript, et il n'y a qu'un chemin à protéger.
        // EN: plain POST forms only, so actions work without JavaScript.
        $group->post('/users/{id}/role', [AdminController::class, 'changeRole']);
        $group->post('/users/{id}/suspend', [AdminController::class, 'suspendUser']);
        $group->post('/users/{id}/delete', [AdminController::class, 'deleteUser']);
        // delete-ride retirée : deleteRide n'a jamais existé (500), aucun
        // bouton ni script ne l'appelait, et le sujet ne donne pas à l'admin
        // la suppression de trajets. Une route absente ne peut pas planter.
        $group->get('/employees', [AdminController::class, 'employees']);
        $group->post('/employees', [AdminController::class, 'createEmployee']);
    })->add(new RoleMiddleware($container, ['admin']));

    // =========================
    // STATIC PAGES
    // =========================
    $app->get('/menu', fn($req, $res) => $container->get('view')->render($res, 'menu.twig', ['user' => $_SESSION['user'] ?? null]));
    // /maps/route retirée : getRouteData n'a jamais existé (500) et aucune
    // page n'y menait. Le tracé d'itinéraire ne fait pas partie du sujet.
    $app->get('/contact', fn($req, $res) => $container->get('view')->render($res, 'contact.twig'));
    $app->get('/legal', fn($req, $res) => $container->get('view')->render($res, 'legal.twig'));
};
