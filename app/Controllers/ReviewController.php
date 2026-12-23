<?php

namespace App\Controllers;

use App\Models\RideRequest;
use App\Services\Input;
use App\Services\Refusal;
use App\Services\ReviewService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;

class ReviewController
{
    protected $db;
    protected $view;
    private ReviewService $reviews;

    public function __construct(ContainerInterface $container)
    {
        $this->db = $container->get('db');
        $this->view = $container->get('view');
        $this->reviews = new ReviewService($this->db);
    }

    /**
     * Submit a new review (User)
     * Soumettre un nouvel avis (Utilisateur)
     */
    public function submit(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        // Pas de conducteur dans le formulaire : il est lu dans la réservation.
        // Un tableau donne 0, donc « introuvable » : (int) le transformait en 1.
        $bookingId = (int) filter_var($data['ride_request_id'] ?? 0, FILTER_VALIDATE_INT);
        $rating = filter_var($data['rating'] ?? null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        try {
            $this->reviews->submit($bookingId, (int) $_SESSION['user']['id'], $rating, Input::text($data['comment'] ?? null));
        } catch (Refusal $refusal) {
            // Avis déjà donné (double envoi) : retour à l'historique, comme
            // après un envoi réussi.
            if ($refusal->getCode() !== 409) {
                $response->getBody()->write($refusal->getMessage());
                return $response->withStatus($refusal->getCode());
            }
        }

        return $response->withHeader('Location', '/rides')->withStatus(302);
    }


    /**
     * View reviews awaiting approval (Employee)
     * Voir les avis en attente de validation (Employé)
     */
    public function moderate(Request $request, Response $response): Response
    {
        $stmt = $this->db->query("SELECT rr.*, u.name AS author_name, r.pickup_location, r.dropoff_location
                                   FROM ride_reviews rr
                                   JOIN users u ON rr.user_id = u.id
                                   JOIN rides r ON rr.ride_id = r.id
                                   WHERE rr.status = 'pending'");

        $reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->view->render($response, 'moderate-reviews.twig', [
            'reviews' => $reviews
        ]);
    }

    public function showReviewForm(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) session_start();

        $userId = $_SESSION['user']['id'] ?? null;
        $rideRequestId = (int) $args['id'];

        $ride = (new RideRequest($this->db))->findCompleted($rideRequestId, (int) $userId);

        if (!$ride) {
            $response->getBody()->write("Unauthorized or invalid ride.");
            return $response->withStatus(403);
        }

        return $this->view->render($response, 'review.twig', [
            'ride' => $ride,
            'ride_request_id' => $ride['id']
        ]);
    }

    /**
     * Delete a review (Admin/Employee)
     * Supprimer un avis (Admin/Employé)
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $this->reviews->delete((int) $args['id']);

        return $response->withHeader('Location', '/employee')->withStatus(302);
    }
}
