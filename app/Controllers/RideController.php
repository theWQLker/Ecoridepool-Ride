<?php

namespace App\Controllers;

use App\Models\Ride;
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
 * FR : Gère les opérations côté passager & conducteur (historique, acceptation, annulation…)
 * EN : Handles passenger & driver ride operations (history, accept, cancel…)
 */
class RideController
{
    /** @var PDO Connexion base MySQL • MySQL DB connection */
    private $db;
    /** @var \Slim\Views\Twig Vue Twig • Twig view engine */
    private $view;
    /** @var Ride        Modèle Ride • Ride model */
    private Ride $rideModel;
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
        $this->rideModel    = new Ride($this->db);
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

    /*--------------------------------------------------------------------
      acceptRide()
      FR : Le conducteur accepte une demande et réserve les sièges
      EN : Driver accepts ride request, reserves seats
    --------------------------------------------------------------------*/
    public function acceptRide(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) session_start();
        if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'driver') {
            return $this->jsonResponse($response, ['error' => 'Unauthorized'], 403);
        }

        $driverId      = $_SESSION['user']['id'];
        $rideRequestId = $args['id'] ?? null;
        if (!$rideRequestId) {
            return $this->jsonResponse($response, ['error' => 'Missing ride request ID'], 400);
        }

        try {
            $this->db->beginTransaction();

            /* A. Charge la demande ‘pending’ */
            $stmt = $this->db->prepare("SELECT * FROM ride_requests WHERE id = :id AND status = 'pending'");
            $stmt->execute(['id' => $rideRequestId]);
            $request = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$request) {
                $this->db->rollBack();
                return $this->jsonResponse(
                    $response,
                    ['error' => 'Ride request not found or already accepted'],
                    404
                );
            }

            /* B. Véhicule du conducteur */
            $vehicleStmt = $this->db->prepare("SELECT id, seats FROM vehicles WHERE driver_id = :driver_id");
            $vehicleStmt->execute(['driver_id' => $driverId]);
            $vehicle = $vehicleStmt->fetch(PDO::FETCH_ASSOC);
            if (!$vehicle) {
                $this->db->rollBack();
                return $this->jsonResponse(
                    $response,
                    ['error' => 'No registered vehicle found for this driver'],
                    400
                );
            }

            $requestedSeats = (int)$request['passenger_count'];

            /* C. Covoiturage ‘upcoming’ sinon création */
            $carpoolStmt = $this->db->prepare("
                SELECT * FROM carpools
                WHERE driver_id = :driver_id AND status = 'upcoming'
                ORDER BY id DESC LIMIT 1
            ");
            $carpoolStmt->execute(['driver_id' => $driverId]);
            $carpool = $carpoolStmt->fetch(PDO::FETCH_ASSOC);

            if (!$carpool) {
                $create = $this->db->prepare("
                    INSERT INTO carpools
                        (driver_id, vehicle_id, total_seats, occupied_seats, status, created_at, updated_at)
                    VALUES (:driver, :vehicle, :seats, 0, 'upcoming', NOW(), NOW())
                ");
                $create->execute([
                    'driver'  => $driverId,
                    'vehicle' => $vehicle['id'],
                    'seats'   => $vehicle['seats']
                ]);
                $carpool = [
                    'id'             => $this->db->lastInsertId(),
                    'total_seats'    => $vehicle['seats'],
                    'occupied_seats' => 0
                ];
            }

            /* D. Vérifie disponibilité sièges */
            $available = $carpool['total_seats'] - $carpool['occupied_seats'];
            if ($requestedSeats > $available) {
                $this->db->rollBack();
                return $this->jsonResponse(
                    $response,
                    ['error' => 'Not enough seats available'],
                    400
                );
            }

            /* E. Insère ride + met à jour tables */
            $this->db->prepare("
                INSERT INTO rides (
                    passenger_id, driver_id, vehicle_id,
                    pickup_location, dropoff_location,
                    status, ride_request_id
                ) VALUES (
                    :passenger, :driver, :vehicle,
                    :pickup, :dropoff, 'accepted', :req_id
                )
            ")->execute([
                'passenger' => $request['passenger_id'],
                'driver'    => $driverId,
                'vehicle'   => $vehicle['id'],
                'pickup'    => $request['pickup_location'],
                'dropoff'   => $request['dropoff_location'],
                'req_id'    => $rideRequestId
            ]);

            $this->db->prepare("
                UPDATE ride_requests
                   SET status='accepted', driver_id=:driver
                 WHERE id=:id
            ")->execute(['driver' => $driverId, 'id' => $rideRequestId]);

            $this->db->prepare("
                UPDATE carpools
                   SET occupied_seats = occupied_seats + :taken,
                       updated_at     = NOW()
                 WHERE id = :cid
            ")->execute(['taken' => $requestedSeats, 'cid' => $carpool['id']]);

            $this->db->commit();
            return $this->jsonResponse(
                $response,
                ['message' => 'Ride accepted successfully']
            );
        } catch (\PDOException $e) {
            $this->db->rollBack();
            return $this->jsonResponse(
                $response,
                ['error' => 'Database error', 'details' => $e->getMessage()],
                500
            );
        }
    }

    /*--------------------------------------------------------------------
      completeRide()
      FR : Marque la course terminée et libère les sièges dans le carpool
      EN : Mark ride completed & release seats in carpool
    --------------------------------------------------------------------*/
    public function completeRide(Request $request, Response $response, array $args): Response
    {
        $rideId = $args['id'];

        try {
            $this->db->beginTransaction();

            // Détails ride + passenger_count via jointure
            $stmt = $this->db->prepare("
                SELECT r.*, rr.passenger_count
                FROM rides r
                JOIN ride_requests rr ON r.ride_request_id = rr.id
                WHERE r.id = :ride_id
            ");
            $stmt->execute(['ride_id' => $rideId]);
            $ride = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$ride) {
                $this->db->rollBack();
                return $this->jsonResponse($response, ['error' => 'Ride not found'], 404);
            }

            /* 1) Statut completed */
            $this->rideModel->updateStatus($rideId, 'completed');

            /* 2) Carpool actif du driver */
            $carpoolId = $this->carpoolModel->getActiveCarpoolId($ride['driver_id']);
            if ($carpoolId !== null) {
                /* 3) Libère sièges */
                $this->carpoolModel->decrementOccupiedSeats($carpoolId, (int)$ride['passenger_count']);
            }

            $this->db->commit();
            return $this->jsonResponse($response, ['message' => 'Ride completed successfully']);
        } catch (\PDOException $e) {
            $this->db->rollBack();
            return $this->jsonResponse(
                $response,
                ['error' => 'Database error', 'details' => $e->getMessage()],
                500
            );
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
      listAvailableCarpools()
      FR : Liste des covoiturages à venir (places dispo)
      EN : List upcoming carpools with seats available
    --------------------------------------------------------------------*/
    public function listAvailableCarpools(Request $request, Response $response): Response
    {
        $stmt = $this->db->prepare("
            SELECT c.*, u.name AS driver_name, v.energy_type
            FROM carpools c
            JOIN users    u ON c.driver_id  = u.id
            JOIN vehicles v ON c.vehicle_id = v.id
            WHERE c.status = 'upcoming'
              AND (c.total_seats - c.occupied_seats) > 0
            ORDER BY c.created_at DESC
        ");
        $stmt->execute();
        $carpools = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->view->render($response, 'carpool-list.twig', [
            'carpools' => $carpools
        ]);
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
