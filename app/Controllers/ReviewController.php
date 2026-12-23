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
            $_SESSION['flash'] = 'Avis envoyé. Un employé va le relire avant de le publier.';
        } catch (Refusal $refusal) {
            // Avis déjà donné (double envoi) : retour à l'historique, comme
            // après un envoi réussi.
            if ($refusal->getCode() !== 409) {
                return $this->renderForm($response, $bookingId, $refusal->getMessage(), array_filter($data, 'is_string'))
                    ->withStatus($refusal->getCode());
            }
            $_SESSION['flash'] = $refusal->getMessage();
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

    /**
     * Formulaire d'avis pour un trajet terminé.
     * EN: review form for a completed ride.
     */
    public function showReviewForm(Request $request, Response $response, array $args): Response
    {
        return $this->renderForm($response, (int) $args['id']);
    }

    /**
     * Le formulaire, avec la raison d'un refus et ce qui était écrit ; ou une page
     * 403 si ce trajet n'est pas à noter par ce compte.
     * EN: the form, with the refusal and typed text, or a 403 page.
     */
    private function renderForm(Response $response, int $bookingId, ?string $error = null, array $form = []): Response
    {
        $ride = (new RideRequest($this->db))->findCompleted($bookingId, (int) $_SESSION['user']['id']);

        if ($ride === null) {
            return $this->view->render($response, 'message.twig', [
                'titre'    => 'Avis impossible',
                'texte'    => 'Vous ne pouvez noter que vos trajets terminés.',
                'lien'     => '/rides',
                'lien_nom' => 'Voir mes trajets',
            ])->withStatus(403);
        }

        return $this->view->render($response, 'review.twig', ['ride' => $ride, 'error' => $error, 'form' => $form]);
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
