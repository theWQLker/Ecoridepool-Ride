<?php

namespace App\Controllers;

use App\Models\DriverApplication;
use App\Models\Review;
use App\Models\RideRequest;
use App\Services\CarpoolService;
use App\Services\DriverApplicationService;
use App\Services\Refusal;
use App\Services\ReviewService;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * L'espace employé : une page par travail, avec la liste à gauche et le dossier choisi
 * à droite. Le groupe /employee est fermé par RoleMiddleware (employé seulement).
 *
 * EN: employee area, one page per task: a list and the selected case. RoleMiddleware
 * lets employees in only.
 */
class EmployeeController
{
    /** Adresse et vue de chaque page. EN: URL and template of each page. */
    private const PAGES = [
        'applications' => ['/employee', 'employee-drivers.twig'],
        'reports'      => ['/employee/reports', 'employee-bookings.twig'],
        'unanswered'   => ['/employee/unanswered', 'employee-bookings.twig'],
        'reviews'      => ['/employee/reviews', 'employee-reviews.twig'],
        'decisions'    => ['/employee/decisions', 'employee-decisions.twig'],
    ];

    private PDO $db;
    private Twig $view;

    public function __construct(ContainerInterface $container)
    {
        $this->db = $container->get('db');
        $this->view = $container->get('view');
    }

    /** Conducteurs à valider. EN: driver applications. */
    public function applications(Request $request, Response $response): Response
    {
        return $this->show($request, $response, 'applications');
    }

    /** Litiges ouverts. EN: reported trips. */
    public function reports(Request $request, Response $response): Response
    {
        return $this->show($request, $response, 'reports');
    }

    /** Trajets sans réponse du passager. EN: trips the passenger never answered about. */
    public function unanswered(Request $request, Response $response): Response
    {
        return $this->show($request, $response, 'unanswered');
    }

    /** Avis à relire. EN: reviews to moderate. */
    public function reviews(Request $request, Response $response): Response
    {
        return $this->show($request, $response, 'reviews');
    }

    /** Décisions déjà prises, en lecture seule. EN: past decisions, read only. */
    public function decisions(Request $request, Response $response): Response
    {
        return $this->show($request, $response, 'decisions');
    }

    /** EN: the employee publishes a review; it now counts in the driver's rating. */
    public function approveReview(Request $request, Response $response, array $args): Response
    {
        return $this->settle($response, 'reviews', (int) $args['id'], 'Avis publié : il compte dans la note du conducteur.', function (int $reviewId): void {
            (new ReviewService($this->db))->approve($reviewId);
        });
    }

    /** EN: the employee rejects a review; it is never shown. */
    public function rejectReview(Request $request, Response $response, array $args): Response
    {
        return $this->settle($response, 'reviews', (int) $args['id'], 'Avis refusé : il ne sera pas affiché.', function (int $reviewId): void {
            (new ReviewService($this->db))->reject($reviewId);
        });
    }

    /** L'employé paie le conducteur d'une réservation. EN: pays the driver. */
    public function payDriver(Request $request, Response $response, array $args): Response
    {
        return $this->decide($response, (int) $args['id'], true, 'Décision enregistrée : le conducteur est payé.');
    }

    /** L'employé rembourse le passager. EN: refunds the passenger. */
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
        return $this->settle($response, 'applications', (int) $args['id'], 'Demande acceptée : ce compte peut maintenant conduire.', function (int $id, int $employeeId): void {
            (new DriverApplicationService($this->db))->approve($id, $employeeId);
        });
    }

    /**
     * L'employé refuse une demande, avec un motif.
     * EN: the employee rejects an application, with a reason.
     */
    public function rejectApplication(Request $request, Response $response, array $args): Response
    {
        $reason = ((array) $request->getParsedBody())['reason'] ?? null;

        return $this->settle($response, 'applications', (int) $args['id'], 'Demande refusée : le demandeur lira le motif dans son compte.', function (int $id, int $employeeId) use ($reason): void {
            (new DriverApplicationService($this->db))->reject($id, $employeeId, $reason);
        }, ['reason' => is_string($reason) ? $reason : '']);
    }

    private function decide(Response $response, int $bookingId, bool $payDriver, string $message): Response
    {
        // Lu avant la décision, pour revenir à la bonne liste.
        $page = $this->findCase((new RideRequest($this->db))->findUnanswered(), $bookingId) ? 'unanswered' : 'reports';

        return $this->settle($response, $page, $bookingId, $message, function (int $id, int $employeeId) use ($payDriver): void {
            (new CarpoolService($this->db))->decide($id, $employeeId, $payDriver);
        });
    }

    /**
     * Fait l'action au nom de l'employé connecté, puis revient à la liste, où le dossier
     * suivant s'affiche. Un refus réaffiche la page avec la raison et la saisie.
     *
     * EN: runs the action, then goes back to the list, which opens the next case. A
     * refusal shows the page again with its reason and the typed text.
     *
     * @param callable(int, int): void $action Reçoit le dossier et l'employé.
     */
    private function settle(Response $response, string $page, int $caseId, string $message, callable $action, array $form = []): Response
    {
        try {
            $action($caseId, (int) $_SESSION['user']['id']);
        } catch (Refusal $refusal) {
            return $this->renderPage($response, $page, $caseId, $refusal->getMessage(), $form)
                ->withStatus($refusal->getCode());
        }

        $_SESSION['flash'] = $message;

        return $response->withHeader('Location', self::PAGES[$page][0])->withStatus(302);
    }

    private function show(Request $request, Response $response, string $page): Response
    {
        $query = $request->getQueryParams();

        return $this->renderPage(
            $response,
            $page,
            (int) filter_var($query['dossier'] ?? 0, FILTER_VALIDATE_INT),
            applicationId: (int) filter_var($query['demande'] ?? 0, FILTER_VALIDATE_INT)
        );
    }

    /**
     * @param int $caseId        Dossier demandé, 0 pour le premier de la liste.
     * @param int $applicationId Demande de conducteur déjà traitée, page des décisions.
     */
    private function renderPage(
        Response $response,
        string $page,
        int $caseId = 0,
        ?string $error = null,
        array $form = [],
        int $applicationId = 0
    ): Response {
        $bookings = new RideRequest($this->db);
        $applications = new DriverApplication($this->db);
        $lists = [
            'applications' => $applications->findPending(),
            'reports'      => $bookings->findOpenReports(),
            'unanswered'   => $bookings->findUnanswered(),
            'reviews'      => (new Review($this->db))->findPending(),
            'decisions'    => $bookings->findDecided(),
        ];
        $settledApplications = $applications->findDecided();

        $case = $this->findCase($lists[$page], $caseId);
        $settled = $page === 'decisions' ? $this->findCase($settledApplications, $applicationId) : null;

        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        // Un lien ancien, ou un collègue plus rapide : le dire, au lieu de montrer un
        // autre dossier sans explication.
        if ($caseId > 0 && $case === null && $error === null) {
            $flash = 'Ce dossier n\'est plus dans cette liste.';
        }

        return $this->view->render($response, self::PAGES[$page][1], [
            'page'         => $page,
            'cases'        => $lists[$page],
            // Le plus ancien s'ouvre tout seul : c'est le premier à traiter.
            'case'         => $case ?? ($settled ? null : $lists[$page][0] ?? null),
            'applications' => $settledApplications,
            'application'  => $settled,
            'answer_days'  => RideRequest::ANSWER_DAYS,
            'form'         => $form,
            'flash'        => $flash,
            'error'        => $error,
            'counters'     => ['decisions' => count($lists['decisions']) + count($settledApplications)]
                + array_map('count', $lists),
        ]);
    }

    /** Le dossier de cette liste qui porte cet id, ou null. EN: the case with this id. */
    private function findCase(array $cases, int $id): ?array
    {
        foreach ($cases as $case) {
            if ((int) $case['id'] === $id) {
                return $case;
            }
        }

        return null;
    }
}
