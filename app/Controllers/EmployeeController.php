<?php

namespace App\Controllers;

use App\Models\Review;
use App\Models\RideRequest;
use App\Services\CarpoolService;
use App\Services\Refusal;
use App\Services\ReviewService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;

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
     * Tableau de bord employé : signalements, trajets sans réponse, décisions
     * prises et avis à relire.
     * EN: employee dashboard: reports, unanswered trips, past decisions, reviews.
     */
    public function index(Request $request, Response $response): Response
    {
        return $this->renderDashboard($response);
    }

    private function renderDashboard(Response $response, ?string $error = null): Response
    {
        $bookings = new RideRequest($this->db);

        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);

        return $this->view->render($response, 'employee.twig', [
            'reports'     => $bookings->findOpenReports(),
            'unanswered'  => $bookings->findUnanswered(),
            'decided'     => $bookings->findDecided(),
            'reviews'     => (new Review($this->db))->findPending(),
            'answer_days' => RideRequest::ANSWER_DAYS,
            'flash'       => $flash,
            'error'       => $error,
        ]);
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
     * L'employé paie le conducteur pour une réservation.
     * EN: the employee pays the driver for one booking.
     */
    public function payDriver(Request $request, Response $response, array $args): Response
    {
        return $this->decide($response, (int) $args['id'], true, 'Décision enregistrée : le conducteur est payé.');
    }

    /**
     * L'employé rembourse le passager d'une réservation.
     * EN: the employee refunds the passenger of one booking.
     */
    public function refundPassenger(Request $request, Response $response, array $args): Response
    {
        return $this->decide($response, (int) $args['id'], false, 'Décision enregistrée : le passager est remboursé.');
    }

    private function decide(Response $response, int $bookingId, bool $payDriver, string $message): Response
    {
        try {
            (new CarpoolService($this->db))->decide($bookingId, (int) $_SESSION['user']['id'], $payDriver);
        } catch (Refusal $refusal) {
            return $this->renderDashboard($response, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        $_SESSION['flash'] = $message;

        return $response->withHeader('Location', '/employee')->withStatus(302);
    }
}
