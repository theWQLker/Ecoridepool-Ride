<?php

namespace App\Controllers;

use App\Models\Carpool;
use App\Models\Review;
use App\Services\CarpoolService;
use App\Services\Refusal;
use App\Services\ReviewService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;

class EmployeeController
{
    protected $view;
    protected $db;
    private ReviewService $reviews;

    public function __construct(ContainerInterface $container)
    {
        $this->db = $container->get('db');
        $this->view = $container->get('view');
        $this->reviews = new ReviewService($this->db);
    }

    /**
     * Tableau de bord employé : litiges ouverts, litiges résolus, avis à relire.
     * EN: employee dashboard: open disputes, resolved ones, pending reviews.
     */
    public function index(Request $request, Response $response): Response
    {
        return $this->renderDashboard($response);
    }

    private function renderDashboard(Response $response, ?string $error = null): Response
    {
        $carpools = new Carpool($this->db);

        return $this->view->render($response, 'employee.twig', [
            'disputes' => $carpools->findDisputes('disputed'),
            'resolved' => $carpools->findDisputes('resolved'),
            'reviews'  => (new Review($this->db))->findPending(),
            'error'    => $error,
        ]);
    }

    /**
     * View detailed dispute info for a carpool
     * Affiche les détails d’un trajet contesté
     */
    public function viewDispute(Request $request, Response $response, array $args): Response
    {
        $carpoolId = $args['id'];

        try {
            // Get carpool and driver details
            // Récupère les infos conducteur + covoiturage
            $stmt = $this->db->prepare("
                SELECT c.*, u.name AS driver_name
                FROM carpools c
                JOIN users u ON c.driver_id = u.id
                WHERE c.id = ?
            ");
            $stmt->execute([$carpoolId]);
            $carpool = $stmt->fetch(PDO::FETCH_ASSOC);

            // Get users who flagged this carpool
            // Récupère les utilisateurs ayant signalé ce trajet
            $passengersStmt = $this->db->prepare("
                SELECT rr.passenger_id, u.name
                FROM ride_requests rr
                JOIN users u ON rr.passenger_id = u.id
                WHERE rr.carpool_id = ? AND rr.status = 'disputed'
            ");
            $passengersStmt->execute([$carpoolId]);
            $flaggers = $passengersStmt->fetchAll(PDO::FETCH_ASSOC);

            return $this->view->render($response, 'dispute-detail.twig', [
                'carpool' => $carpool,
                'flaggers' => $flaggers
            ]);
        } catch (\PDOException $e) {
            return $response->withStatus(500);
        }
    }

    /**
     * Approve a pending review (statut = approved)
     * Approuve un avis en attente
     */
    public function approveReview(Request $request, Response $response, array $args): Response
    {
        $this->reviews->approve((int) $args['id']);

        return $response->withHeader('Location', '/employee')->withStatus(302);
    }

    /**
     * Reject a pending review (statut = rejected)
     * Rejette un avis en attente
     */
    public function rejectReview(Request $request, Response $response, array $args): Response
    {
        $this->reviews->reject((int) $args['id']);

        return $response->withHeader('Location', '/employee')->withStatus(302);
    }

    /**
     * Clôt un litige, ou réaffiche la page avec la raison du refus.
     * EN: closes a dispute, or shows the page again with the reason.
     */
    public function resolve(Request $request, Response $response, array $args): Response
    {
        try {
            (new CarpoolService($this->db))->resolve((int) $args['id']);
        } catch (Refusal $refusal) {
            return $this->renderDashboard($response, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        return $response->withHeader('Location', '/employee')->withStatus(302);
    }
}
