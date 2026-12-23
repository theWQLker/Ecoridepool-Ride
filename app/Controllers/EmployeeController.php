<?php

namespace App\Controllers;

use App\Models\DriverApplication;
use App\Models\Review;
use App\Models\RideRequest;
use App\Services\CarpoolService;
use App\Services\DriverApplicationService;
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
     * Tableau de bord employé : demandes pour conduire, signalements, trajets
     * sans réponse, décisions prises et avis à relire.
     * EN: employee dashboard: driver applications, reports, unanswered trips,
     * past decisions, reviews.
     */
    public function index(Request $request, Response $response): Response
    {
        return $this->renderDashboard($response);
    }

    private function renderDashboard(Response $response, ?string $error = null): Response
    {
        $bookings = new RideRequest($this->db);
        $applications = new DriverApplication($this->db);

        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);

        return $this->view->render($response, 'employee.twig', [
            'applications'         => $applications->findPending(),
            'decided_applications' => $applications->findDecided(),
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

    /**
     * L'employé accepte une demande : le passager devient aussi conducteur.
     * EN: the employee approves an application; the passenger can now drive.
     */
    public function approveApplication(Request $request, Response $response, array $args): Response
    {
        return $this->settle($response, 'Demande acceptée : ce compte peut maintenant conduire.', function (int $employeeId) use ($args): void {
            (new DriverApplicationService($this->db))->approve((int) $args['id'], $employeeId);
        });
    }

    /**
     * L'employé refuse une demande, avec un motif.
     * EN: the employee rejects an application, with a reason.
     */
    public function rejectApplication(Request $request, Response $response, array $args): Response
    {
        $reason = ((array) $request->getParsedBody())['reason'] ?? null;

        return $this->settle($response, 'Demande refusée : le demandeur lira le motif dans son profil.', function (int $employeeId) use ($args, $reason): void {
            (new DriverApplicationService($this->db))->reject((int) $args['id'], $employeeId, $reason);
        });
    }

    private function decide(Response $response, int $bookingId, bool $payDriver, string $message): Response
    {
        return $this->settle($response, $message, function (int $employeeId) use ($bookingId, $payDriver): void {
            (new CarpoolService($this->db))->decide($bookingId, $employeeId, $payDriver);
        });
    }

    /**
     * Fait l'action au nom de l'employé connecté, puis revient à son espace. Un
     * refus réaffiche la page avec la raison.
     *
     * @param callable(int): void $action
     */
    private function settle(Response $response, string $message, callable $action): Response
    {
        try {
            $action((int) $_SESSION['user']['id']);
        } catch (Refusal $refusal) {
            return $this->renderDashboard($response, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        $_SESSION['flash'] = $message;

        return $response->withHeader('Location', '/employee')->withStatus(302);
    }
}
