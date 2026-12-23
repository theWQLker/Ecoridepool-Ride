<?php

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;
use Slim\Views\Twig;
use App\Models\Carpool;
use App\Models\Vehicle;
use App\Services\AccountService;
use App\Services\CarpoolService;
use App\Services\PrefsService;
use App\Services\Refusal;
use App\Services\TripMailer;

class CarpoolController
{
    /** @var Twig        Vue Twig • Twig view engine */
    protected Twig $view;

    /** @var PDO         Connexion MySQL • MySQL connection */
    protected PDO $db;

    /** @var PrefsService  Préférences Mongo (lazy) • Mongo prefs (lazy) */
    protected PrefsService $prefs;

    /** Lecture des trajets • Carpool reads */
    private Carpool $carpools;
    private Vehicle $vehicles;

    /** Règles et écritures • Rules and writes */
    private CarpoolService $service;

    /*--------------------------------------------------------------------
      __construct()
      FR : Injecte vue / BDD / service de préférences (lazy) via le conteneur.
           Aucune connexion Mongo n'est ouverte ici.
      EN : Inject view, DB and (lazy) preferences service from the container.
           No Mongo connection is opened here.
    --------------------------------------------------------------------*/
    public function __construct(ContainerInterface $container)
    {
        $this->view  = $container->get('view');
        $this->db    = $container->get('db');
        $this->prefs = $container->get('prefs');
        $this->carpools = new Carpool($this->db);
        $this->vehicles = new Vehicle($this->db);
        $this->service  = new CarpoolService($this->db);
    }

    /*--------------------------------------------------------------------
      listAvailable()
      FR : Retourne la liste filtrée des covoiturages « upcoming »
      EN : Return filtered list of upcoming carpools
    --------------------------------------------------------------------*/
    public function listAvailable(Request $request, Response $response): Response
    {
        $params  = $request->getQueryParams();
        $filters = [
            'pickup'   => $params['pickup']    ?? null,
            'dropoff'  => $params['dropoff']   ?? null,
            'minSeats' => $params['min_seats'] ?? null,
            'energy'   => $params['energy']    ?? null,
            'eco'      => $params['eco']       ?? null,
        ];

        return $this->view->render($response, 'carpool-list.twig', [
            'carpools' => $this->carpools->search($filters),
            'filters'  => $filters,
        ]);
    }

    /*--------------------------------------------------------------------
      viewDetail()
      FR : Affiche détail d’un covoiturage + prefs conducteur
      EN : Show carpool detail with driver preferences
    --------------------------------------------------------------------*/
    public function viewDetail(Request $request, Response $response, array $args): Response
    {
        return $this->renderDetail($response, (int) $args['id']);
    }

    /**
     * Un passager, ou un conducteur chez un autre, réserve des places.
     *
     * Le contrôleur lit la demande et montre le résultat ; les règles, les
     * verrous et les écritures sont dans CarpoolService::book.
     *
     * EN: a passenger, or a driver on someone else's trip, books seats. All rules live in CarpoolService::book.
     */
    public function joinCarpool(Request $request, Response $response, array $args): Response
    {
        $carpoolId = (int) $args['id'];
        $data      = (array) $request->getParsedBody();

        // La session existe : la route exige un compte connecté et actif.
        // Le rôle y est relu en base à chaque requête (RoleMiddleware). Un
        // conducteur réserve aussi : seul son propre trajet lui est refusé,
        // dans CarpoolService::book.
        // EN: drivers may book too, except their own carpool.
        if (!AccountService::travels($_SESSION['user']['role'])) {
            return $this->renderDetail($response, $carpoolId, 'Un compte employé ou administrateur ne réserve pas de trajet.')
                ->withStatus(403);
        }

        // Pas de (int) direct : « 2abc » deviendrait 2 et serait débité. Ici,
        // tout ce qui n'est pas un entier donne 0, que la règle refuse.
        $seats = (int) filter_var($data['passenger_count'] ?? 1, FILTER_VALIDATE_INT);

        try {
            $booking = $this->service->book($carpoolId, (int) $_SESSION['user']['id'], $seats);
        } catch (Refusal $refusal) {
            return $this->renderDetail($response, $carpoolId, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        return $this->renderDetail(
            $response,
            $carpoolId,
            "Réservation confirmée : {$booking['cost']} crédits débités, dont {$booking['commission']} de commission."
        );
    }

    /**
     * Le conducteur démarre son trajet.
     * EN: the driver starts their carpool.
     */
    public function startCarpool(Request $request, Response $response, array $args): Response
    {
        return $this->driverAction($response, (int) $args['id'], $this->service->start(...));
    }

    /**
     * Le conducteur indique l'arrivée. Il sera payé quand ses passagers valident.
     * EN: the driver marks the arrival. Payment comes when passengers confirm.
     */
    public function completeCarpool(Request $request, Response $response, array $args): Response
    {
        return $this->driverAction($response, (int) $args['id'], function (int $carpoolId, int $driverId): void {
            $bookingIds = $this->service->arrive($carpoolId, $driverId);
            (new TripMailer($this->db))->arrived($bookingIds);
            $_SESSION['flash'] = 'Arrivée enregistrée. Vous serez payé quand vos passagers auront validé le trajet.';
        });
    }

    /**
     * Le conducteur annule son trajet et rembourse ses passagers.
     * EN: the driver cancels their carpool, passengers are refunded.
     */
    public function cancelCarpool(Request $request, Response $response, array $args): Response
    {
        return $this->driverAction($response, (int) $args['id'], function (int $carpoolId, int $driverId): void {
            $bookingIds = $this->service->cancel($carpoolId, $driverId);
            (new TripMailer($this->db))->canceled($bookingIds);
            $_SESSION['flash'] = 'Trajet annulé, réservations remboursées : ' . count($bookingIds) . '.';
        });
    }

    /**
     * Démarrer, arriver et annuler répondent de la même façon : le tableau de
     * bord si c'est fait, la page du trajet avec la raison si c'est refusé.
     *
     * @param callable(int, int): void $action
     */
    private function driverAction(Response $response, int $carpoolId, callable $action): Response
    {
        try {
            $action($carpoolId, (int) $_SESSION['user']['id']);
        } catch (Refusal $refusal) {
            return $this->renderDetail($response, $carpoolId, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        return $response->withHeader('Location', '/driver/dashboard')->withStatus(302);
    }

    /**
     * Formulaire de publication, avec les véhicules du conducteur.
     * EN: "offer a carpool" form, listing the driver's vehicles.
     */
    public function createForm(Request $request, Response $response): Response
    {
        return $this->renderForm($response);
    }

    /**
     * Publie un trajet, ou réaffiche le formulaire avec la raison du refus.
     * EN: publishes a carpool, or shows the form again with the reason.
     */
    public function storeCarpool(Request $request, Response $response): Response
    {
        $form = (array) $request->getParsedBody();

        return $this->saveForm($response, $form, '/carpools', null, function () use ($form): void {
            $this->service->publish((int) $_SESSION['user']['id'], $form);
        });
    }

    /**
     * Formulaire de modification, rempli avec le trajet actuel.
     * EN: edit form, filled with the current carpool.
     */
    public function editForm(Request $request, Response $response, array $args): Response
    {
        $carpoolId = (int) $args['id'];

        try {
            $carpool = $this->service->findEditable($carpoolId, (int) $_SESSION['user']['id']);
        } catch (Refusal $refusal) {
            return $this->renderDetail($response, $carpoolId, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        // Le champ datetime-local attend « 2027-01-15T08:00 ».
        $carpool['departure_time'] = date('Y-m-d\TH:i', strtotime($carpool['departure_time']));

        return $this->renderForm($response, $carpool, null, $carpoolId);
    }

    /**
     * Enregistre la modification d'un trajet.
     * EN: saves an edited carpool.
     */
    public function updateCarpool(Request $request, Response $response, array $args): Response
    {
        $form = (array) $request->getParsedBody();
        $carpoolId = (int) $args['id'];

        return $this->saveForm($response, $form, '/driver/dashboard', $carpoolId, function () use ($carpoolId, $form): void {
            $this->service->edit($carpoolId, (int) $_SESSION['user']['id'], $form);
            $_SESSION['flash'] = 'Trajet modifié.';
        });
    }

    /**
     * Publier et modifier répondent de la même façon : la page suivante si c'est
     * fait, le formulaire avec la raison si c'est refusé.
     */
    private function saveForm(Response $response, array $form, string $next, ?int $carpoolId, callable $save): Response
    {
        try {
            $save();
        } catch (Refusal $refusal) {
            // Un champ envoyé en tableau ne peut pas être réaffiché.
            $form = array_filter($form, 'is_scalar');
            return $this->renderForm($response, $form, $refusal->getMessage(), $carpoolId)
                ->withStatus($refusal->getCode());
        } catch (\PDOException $e) {
            // Nombre trop grand pour sa colonne : la base refuse. Le détail SQL
            // reste dans le journal.
            error_log('saveForm : ' . $e->getMessage());
            return $this->renderForm($response, $form, 'Trajet non enregistré : vérifiez la distance et la durée.', $carpoolId)
                ->withStatus(400);
        }

        return $response->withHeader('Location', $next)->withStatus(302);
    }

    /**
     * @param array    $form      Valeurs déjà saisies, pour ne pas les faire retaper.
     * @param int|null $carpoolId Trajet à modifier, null pour en publier un.
     */
    private function renderForm(Response $response, array $form = [], ?string $error = null, ?int $carpoolId = null): Response
    {
        return $this->view->render($response, 'carpool-form.twig', [
            'vehicles'   => $this->vehicles->findAllByDriver((int) $_SESSION['user']['id']),
            'form'       => $form,
            'erreur'     => $error,
            'carpool_id' => $carpoolId,
        ]);
    }

    /**
     * Page de détail d'un trajet, avec un message éventuel.
     * EN: carpool detail page, with an optional message.
     */
    private function renderDetail(Response $response, int $carpoolId, ?string $message = null): Response
    {
        $carpool = $this->carpools->findWithDetails($carpoolId);

        if ($carpool === null) {
            $response->getBody()->write("Ce trajet n'existe pas.");
            return $response->withStatus(404);
        }

        // Préférences du conducteur (MongoDB) : si la base est injoignable, le
        // trajet s'affiche quand même, sans elles.
        $preferences = $this->prefs->getPreferences((int) $carpool['driver_id']);

        return $this->view->render($response, 'carpool-detail.twig', [
            'carpool'           => $carpool,
            'preferences'       => $preferences,
            'prefs_unavailable' => $this->prefs->isUnavailable(),
            'join_message'      => $message,
        ]);
    }
}
