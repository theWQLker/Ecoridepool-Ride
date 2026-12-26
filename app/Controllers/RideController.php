<?php

namespace App\Controllers;

use App\Models\RideRequest;
use App\Models\Carpool;
use App\Models\Review;
use App\Models\User;
use App\Services\CarpoolService;
use App\Services\Refusal;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;

/**
 * RideController
 * FR : Gère les trajets côté passager & conducteur (historique, confirmation, annulation…)
 * EN : Handles passenger & driver trips (history, confirmation, cancel…)
 */
class RideController
{
    /** @var PDO Connexion base MySQL • MySQL DB connection */
    private $db;
    /** @var \Slim\Views\Twig Vue Twig • Twig view engine */
    private $view;
    /** @var RideRequest Modèle RideRequest • RideRequest model */
    private RideRequest $requestModel;
    /** @var Carpool     Modèle Carpool • Carpool model */
    private Carpool $carpoolModel;
    /** @var CarpoolService Règles des trajets • Carpool rules */
    private CarpoolService $service;

    /*--------------------------------------------------------------------
      __construct()
      FR : Récupère DB, vue et instancie les modèles
      EN : Pull DB, view and instantiate models
    --------------------------------------------------------------------*/
    public function __construct(ContainerInterface $container)
    {
        $this->db    = $container->get('db');
        $this->view  = $container->get('view');
        $this->requestModel = new RideRequest($this->db);
        $this->carpoolModel = new Carpool($this->db);
        $this->service      = new CarpoolService($this->db);
    }

    /**
     * Historique du passager.
     * EN: passenger ride history.
     */
    public function getPassengerRideHistory(Request $request, Response $response): Response
    {
        return $this->renderPassengerHistory($response);
    }

    /**
     * Écran de confirmation d'une réservation, lu en base : la page ne répète pas ce
     * que le navigateur a envoyé.
     * EN: booking confirmation screen, read from the database.
     */
    public function showConfirmation(Request $request, Response $response, array $args): Response
    {
        $userId  = (int) $_SESSION['user']['id'];
        $booking = $this->requestModel->findActive((int) $args['id'], $userId);
        if ($booking !== null) {
            return $this->view->render($response, 'booking-confirmed.twig', [
                'booking' => $booking,
                'balance' => (int) (new User($this->db))->find($userId)['credits'],
            ]);
        }

        // Annulée ou terminée depuis : la page n'est plus vraie, « Mes trajets » l'est.
        $booking = $this->requestModel->find((int) $args['id']);
        if ($booking !== null && (int) $booking['passenger_id'] === $userId) {
            return $response->withHeader('Location', '/rides')->withStatus(302);
        }

        // La même réponse pour la réservation d'un autre et pour un numéro qui
        // n'existe pas. EN: same answer for someone else's booking and a missing one.
        return $this->view->render($response, 'message.twig', [
            'titre'    => 'Réservation introuvable',
            'texte'    => "Cette réservation n'existe pas dans votre compte.",
            'lien'     => '/rides',
            'lien_nom' => 'Voir mes trajets',
        ])->withStatus(404);
    }

    /**
     * Les réservations du passager, rangées par statut, avec la raison d'un
     * refus éventuel.
     * EN: the passenger's bookings grouped by status, with an optional error.
     */
    private function renderPassengerHistory(Response $response, ?string $error = null): Response
    {
        // L'ordre des groupes est celui de la page : ce qui attend le passager
        // d'abord.
        $grouped = [
            'to validate' => [],
            'upcoming'    => [],
            'in progress' => [],
            'disputed'    => [],
            'completed'   => [],
            'refunded'    => [],
            'canceled'    => [],
        ];
        foreach ($this->requestModel->historyOf((int) $_SESSION['user']['id']) as $ride) {
            // C'est la réservation qui compte, pas le trajet : un autre passager
            // a pu signaler un problème sans que celui-ci soit concerné. Une
            // réservation active suit le trajet jusqu'à l'arrivée.
            $group = match (true) {
                $ride['status'] !== 'accepted'   => $ride['status'],
                $ride['completed_at'] !== null   => 'to validate',
                default                          => $ride['carpool_status'],
            };
            $grouped[$group][] = $ride;
        }

        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);

        return $this->view->render($response, 'rides.twig', [
            'grouped_rides' => array_filter($grouped),
            'flash'         => $flash,
            'error'         => $error,
        ]);
    }

    /**
     * Le passager valide son trajet : le conducteur est payé.
     * EN: the passenger confirms the trip, the driver is paid.
     */
    public function validateBooking(Request $request, Response $response, array $args): Response
    {
        return $this->passengerAction($response, function (int $passengerId) use ($args): string {
            $this->service->validate((int) $args['id'], $passengerId);

            return 'Merci, le conducteur est payé. Vous pouvez maintenant laisser un avis.';
        });
    }

    /**
     * Le passager signale un problème, avec un commentaire.
     * EN: the passenger reports a problem, with a comment.
     */
    public function reportBooking(Request $request, Response $response, array $args): Response
    {
        $data = (array) $request->getParsedBody();
        // Un champ envoyé en tableau (comment[]=…) n'est pas un texte.
        $comment = is_string($data['comment'] ?? null) ? $data['comment'] : '';

        return $this->passengerAction($response, function (int $passengerId) use ($args, $comment): string {
            $this->service->report((int) $args['id'], $passengerId, $comment);

            return 'Problème signalé. Aucun crédit ne bouge : un employé va étudier ce trajet.';
        });
    }

    /**
     * Annuler, valider et signaler répondent de la même façon : « Mes trajets »
     * avec un message si c'est fait, avec la raison si c'est refusé.
     *
     * @param callable(int): string $action Reçoit le passager, renvoie le message.
     */
    private function passengerAction(Response $response, callable $action): Response
    {
        try {
            $_SESSION['flash'] = $action((int) $_SESSION['user']['id']);
        } catch (Refusal $refusal) {
            return $this->renderPassengerHistory($response, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        return $response->withHeader('Location', '/rides')->withStatus(302);
    }

    /*--------------------------------------------------------------------
      getDriverRideHistory()
      FR : Historique conducteur : covoiturages + avis reçus
      EN : Driver ride history: carpools + received reviews
    --------------------------------------------------------------------*/
    public function getDriverRideHistory(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) session_start();
        if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'driver') {
            return $this->jsonResponse($response, ['error' => 'Unauthorized'], 401);
        }
        $driverId = $_SESSION['user']['id'];

        try {
            /* 1. Covoiturages créés */
            $carpools = $this->carpoolModel->findByDriver((int) $driverId);

            /* 2. Avis approuvés reçus */
            $reviews = (new Review($this->db))->findApprovedFor((int) $driverId);

            $flash = $_SESSION['flash'] ?? null;
            unset($_SESSION['flash']);

            return $this->view->render($response, 'driver-dashboard.twig', [
                'carpools' => $carpools,
                'reviews'  => $reviews,
                'flash'    => $flash
            ]);
        } catch (\PDOException $e) {
            // Le détail SQL reste dans le journal, jamais dans la réponse.
            error_log('getDriverRideHistory : ' . $e->getMessage());
            return $this->jsonResponse($response, ['error' => 'Tableau de bord indisponible pour le moment.'], 500);
        }
    }

    /**
     * Le passager annule sa réservation et récupère ses crédits.
     * EN: the passenger cancels their booking and is refunded.
     */
    public function cancelBooking(Request $request, Response $response, array $args): Response
    {
        return $this->passengerAction($response, function (int $passengerId) use ($args): string {
            $refund = $this->service->cancelBooking((int) $args['id'], $passengerId);

            return "Réservation annulée : {$refund} crédits remboursés.";
        });
    }

    /*--------------------------------------------------------------------
      jsonResponse()
      FR : Helper JSON générique
      EN : Generic JSON response helper
    --------------------------------------------------------------------*/
    private function jsonResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode($data));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Access-Control-Allow-Credentials', 'true')
            ->withStatus($statusCode);
    }
}
