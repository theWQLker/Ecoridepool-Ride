<?php

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;
use Slim\Views\Twig;
use App\Models\Carpool;
use App\Models\Review;
use App\Models\RideRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AccountService;
use App\Services\CarpoolSearch;
use App\Services\CarpoolService;
use App\Services\CreditRules;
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

    /**
     * Liste des trajets à venir, selon les critères de l'URL. Un critère illisible
     * donne 400 et une phrase, sans chercher : une liste faite avec la moitié des
     * filtres serait trompeuse.
     * EN: upcoming trips matching the URL. An unreadable criterion answers 400 and
     * nothing is searched.
     */
    public function listAvailable(Request $request, Response $response): Response
    {
        $search   = new CarpoolSearch($request->getQueryParams());
        $criteria = $search->criteria;
        $carpools = $search->errors ? [] : $this->carpools->search($criteria);

        // Rien ce jour-là : proposer le jour le plus proche, avec les mêmes filtres.
        $nearest = !$search->errors && !$carpools && isset($criteria['date'])
            ? $this->carpools->nearestDay($criteria)
            : null;

        return $this->view->render($response, 'carpool-list.twig', [
            'carpools'        => $carpools,
            'criteria'        => $criteria,
            'typed'           => $search->typed,
            'errors'          => $search->errors,
            'nearest'         => $nearest,
            'filter_count'    => $search->filterCount(),
            'without_filters' => $search->withoutFilters(),
        ])->withStatus($search->errors ? 400 : 200);
    }

    /**
     * Détail d'un trajet. Avec « confirmer=1 », la page demande la deuxième
     * confirmation : c'est le chemin sans JavaScript. Rien n'est débité par un GET.
     * EN: trip detail. confirmer=1 shows the second confirmation step (no-JS path).
     */
    public function viewDetail(Request $request, Response $response, array $args): Response
    {
        return $this->renderDetail($request, $response, (int) $args['id']);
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
            return $this->renderDetail($request, $response, $carpoolId, 'Un compte employé ou administrateur ne réserve pas de trajet.')
                ->withStatus(403);
        }

        // Pas de (int) direct : « 2abc » deviendrait 2 et serait débité. Ici,
        // tout ce qui n'est pas un entier donne 0, que la règle refuse.
        $seats = (int) filter_var($data['passenger_count'] ?? 1, FILTER_VALIDATE_INT);

        try {
            $booking = $this->service->book($carpoolId, (int) $_SESSION['user']['id'], $seats);
        } catch (Refusal $refusal) {
            return $this->renderDetail($request, $response, $carpoolId, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        // Une redirection : recharger l'écran de confirmation ne renvoie pas la
        // réservation. EN: redirect after POST, so a reload never books again.
        return $response->withHeader('Location', "/rides/{$booking['id']}/confirmation")->withStatus(302);
    }

    /**
     * Le conducteur démarre son trajet.
     * EN: the driver starts their carpool.
     */
    public function startCarpool(Request $request, Response $response, array $args): Response
    {
        return $this->driverAction($request, $response, (int) $args['id'], $this->service->start(...));
    }

    /**
     * Le conducteur indique l'arrivée. Il sera payé quand ses passagers valident.
     * EN: the driver marks the arrival. Payment comes when passengers confirm.
     */
    public function completeCarpool(Request $request, Response $response, array $args): Response
    {
        return $this->driverAction($request, $response, (int) $args['id'], function (int $carpoolId, int $driverId): void {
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
        return $this->driverAction($request, $response, (int) $args['id'], function (int $carpoolId, int $driverId): void {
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
    private function driverAction(Request $request, Response $response, int $carpoolId, callable $action): Response
    {
        try {
            $action($carpoolId, (int) $_SESSION['user']['id']);
        } catch (Refusal $refusal) {
            return $this->renderDetail($request, $response, $carpoolId, $refusal->getMessage())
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

        return $this->saveForm($response, $form, null, function () use ($form): void {
            $this->service->publish((int) $_SESSION['user']['id'], $form);
            $_SESSION['flash'] = 'Trajet publié.';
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
            return $this->renderDetail($request, $response, $carpoolId, $refusal->getMessage())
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

        return $this->saveForm($response, $form, $carpoolId, function () use ($carpoolId, $form): void {
            $this->service->edit($carpoolId, (int) $_SESSION['user']['id'], $form);
            $_SESSION['flash'] = 'Trajet modifié.';
        });
    }

    /**
     * Publier et modifier répondent de la même façon : « Mes trajets » si c'est fait,
     * le formulaire avec la raison si c'est refusé.
     */
    private function saveForm(Response $response, array $form, ?int $carpoolId, callable $save): Response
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

        return $response->withHeader('Location', '/driver/dashboard')->withStatus(302);
    }

    /**
     * @param array    $form      Valeurs déjà saisies, pour ne pas les faire retaper.
     * @param int|null $carpoolId Trajet à modifier, null pour en publier un.
     */
    private function renderForm(Response $response, array $form = [], ?string $error = null, ?int $carpoolId = null): Response
    {
        // Le prix conseillé vient de CreditRules, déjà calculé si la distance est connue :
        // la page est juste même sans JavaScript.
        // EN: computed here, so the page is right without JavaScript.
        $distance = filter_var($form['distance_km'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $this->view->render($response, 'carpool-form.twig', [
            'suggested'  => $distance === false ? null : CreditRules::suggestedPrice($distance),
            'vehicles'   => $this->vehicles->findAllByDriver((int) $_SESSION['user']['id']),
            'form'       => $form,
            'error'      => $error,
            'carpool_id' => $carpoolId,
        ]);
    }

    /**
     * Page de détail d'un trajet, avec la raison d'un refus éventuel.
     * EN: carpool detail page, with an optional refusal message.
     */
    private function renderDetail(Request $request, Response $response, int $carpoolId, ?string $error = null): Response
    {
        $carpool = $this->carpools->findWithDetails($carpoolId);

        if ($carpool === null) {
            return $this->view->render($response, 'message.twig', [
                'titre'    => 'Trajet introuvable',
                'texte'    => "Ce trajet n'existe pas, ou n'existe plus.",
                'lien'     => '/carpools',
                'lien_nom' => 'Voir les trajets à venir',
            ])->withStatus(404);
        }

        $query  = $request->getQueryParams();
        $search = (new CarpoolSearch($query))->criteria;
        $userId = (int) ($_SESSION['user']['id'] ?? 0);

        // Le nombre de places choisi, sinon celui de la recherche, ramené à ce qui
        // reste : seulement pour l'affichage, book() refuse un nombre incorrect.
        $asked = ((array) $request->getParsedBody())['passenger_count'] ?? $query['passenger_count'] ?? $search['min_seats'] ?? 1;
        $free  = (int) $carpool['total_seats'] - (int) $carpool['occupied_seats'];
        $asked = (int) filter_var($asked, FILTER_VALIDATE_INT);
        $seats = max(1, min($free, $asked));

        $balance = $userId ? (int) (new User($this->db))->find($userId)['credits'] : 0;
        $state   = $this->bookingState($carpool, $userId, $balance, $seats);
        if (in_array($state, ['ouvert', 'solde'], true) && ($query['confirmer'] ?? '') === '1') {
            // On ne confirme pas un autre nombre que celui demandé, sans le dire.
            // EN: never confirm a silently reduced number of seats.
            if ($asked !== $seats) {
                $error ??= "Choisissez un nombre de places entre 1 et {$free}.";
            } elseif ($state === 'ouvert') {
                $state = 'confirmer';
            }
        }

        // Préférences du conducteur (MongoDB) : si la base est injoignable, le
        // trajet s'affiche quand même, sans elles.
        $preferences = $this->prefs->getPreferences((int) $carpool['driver_id']);

        return $this->view->render($response, 'carpool-detail.twig', [
            'carpool'           => $carpool,
            'reviews'           => (new Review($this->db))->findApprovedFor((int) $carpool['driver_id']),
            'preferences'       => $preferences,
            'prefs_unavailable' => $this->prefs->isUnavailable(),
            'state'             => $state,
            'seats'             => $seats,
            'balance'           => $balance,
            'eco_bonus'         => CreditRules::ecoBonus(
                $seats * (int) $carpool['price_per_seat'],
                $carpool['energy_type'],
                CreditRules::commission($seats)
            ),
            'criteria'          => $search,
            'error'             => $error,
        ]);
    }

    /**
     * Ce que la carte « Réserver » propose à cette personne. La page n'affiche pas
     * un bouton que CarpoolService::book refuserait ; lui seul décide.
     * EN: what the booking card shows. CarpoolService::book remains the authority.
     */
    private function bookingState(array $carpool, int $userId, int $balance, int $seats): string
    {
        $closed = $carpool['status'] !== 'upcoming' || Carpool::hasLeft($carpool);
        $booking = $userId ? (new RideRequest($this->db))->findFor($userId, (int) $carpool['id']) : null;

        return match (true) {
            $userId === (int) $carpool['driver_id']                      => 'proprietaire',
            $booking !== null && $booking['status'] !== 'canceled'       => 'reserve',
            $closed                                                      => 'ferme',
            $carpool['occupied_seats'] >= $carpool['total_seats']        => 'complet',
            $userId === 0                                                => 'visiteur',
            !AccountService::travels($_SESSION['user']['role'])          => 'autre',
            $balance < $seats * (int) $carpool['price_per_seat']         => 'solde',
            default                                                      => 'ouvert',
        };
    }
}
