<?php

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;
use Slim\Views\Twig;
use App\Models\Carpool;
use App\Services\CarpoolService;
use App\Services\PrefsService;
use App\Services\Refusal;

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
     * Un passager réserve des places.
     *
     * Le contrôleur lit la demande et montre le résultat ; les règles, les
     * verrous et les écritures sont dans CarpoolService::book.
     *
     * EN: a passenger books seats. All rules live in CarpoolService::book.
     */
    public function joinCarpool(Request $request, Response $response, array $args): Response
    {
        $carpoolId = (int) $args['id'];
        $data      = (array) $request->getParsedBody();

        // La session existe : la route exige un compte connecté et actif.
        // Le rôle y est relu en base à chaque requête (RoleMiddleware).
        if ($_SESSION['user']['role'] !== 'user') {
            return $this->renderDetail($response, $carpoolId, 'Seul un compte passager peut réserver.')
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

    /* ------------------------------------------------------------------
       startCarpool()
       FR : Le conducteur démarre son trajet (upcoming → in progress, et
            depuis aucun autre statut)
       EN : Driver starts their own carpool (upcoming → in progress, and
            from no other status)
    ------------------------------------------------------------------ */
    public function startCarpool(Request $request, Response $response, array $args): Response
    {
        $carpoolId = (int)$args['id'];
        $driverId  = $_SESSION['user']['id'] ?? null;

        // Les conditions sont dans l'UPDATE, pas dans un SELECT fait avant :
        // entre une lecture et une écriture, une autre requête peut changer le
        // statut. Sans « upcoming » ici, un trajet terminé redémarrait, se
        // clôturait de nouveau, et le conducteur était payé à chaque tour.
        // EN: the conditions live in the UPDATE itself, so nothing can change
        // between the check and the write. A completed ride cannot restart.
        $stmt = $this->db->prepare("
            UPDATE carpools
               SET status = 'in progress'
             WHERE id = :id
               AND driver_id = :driver_id
               AND status = 'upcoming'
               AND occupied_seats > 0
        ");
        $stmt->execute(['id' => $carpoolId, 'driver_id' => $driverId]);

        // rowCount() est le verdict : 0 ligne modifiée, rien n'a changé en base.
        if ($stmt->rowCount() === 0) {
            return $this->refuserTransition($response, $carpoolId, 'upcoming');
        }

        return $response->withHeader('Location', '/driver/dashboard')->withStatus(302);
    }

    /**
     * refuserTransition()
     * FR : Explique au conducteur pourquoi son trajet n'a pas changé de statut.
     *      Cette lecture vient après le refus et ne sert qu'au message : la
     *      décision est déjà prise par l'UPDATE conditionnel.
     * EN : Tells the driver why the ride did not change status. This read only
     *      feeds the message; the conditional UPDATE already decided.
     *
     * @param string $statutAttendu Statut exigé par l'action refusée.
     */
    private function refuserTransition(Response $response, int $carpoolId, string $statutAttendu): Response
    {
        $stmt = $this->db->prepare("SELECT driver_id, status, occupied_seats FROM carpools WHERE id = ?");
        $stmt->execute([$carpoolId]);
        $carpool = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$carpool) {
            $response->getBody()->write("Ce trajet n'existe pas.");
            return $response->withStatus(404);
        }

        // Avant tout message sur le statut : l'état du trajet d'un autre
        // conducteur ne regarde pas celui qui demande.
        if (!$this->estAuConducteurConnecte($carpool)) {
            return $this->renderDetail(
                $response,
                $carpoolId,
                "Action refusée : ce trajet appartient à un autre conducteur."
            )->withStatus(403);
        }

        if ($statutAttendu === 'upcoming' && $carpool['status'] === 'upcoming' && (int)$carpool['occupied_seats'] === 0) {
            return $this->renderDetail(
                $response,
                $carpoolId,
                "Impossible de démarrer : aucun passager n'a réservé ce trajet."
            )->withStatus(400);
        }

        $raison = match ($carpool['status']) {
            'upcoming'    => "ce trajet n'a pas encore démarré.",
            'in progress' => "ce trajet est déjà en cours.",
            'completed'   => "ce trajet est déjà terminé.",
            'disputed'    => "ce trajet fait l'objet d'un litige.",
            'resolved'    => "ce trajet est clos, son litige est résolu.",
            'canceled'    => "ce trajet est annulé.",
            default       => "le statut de ce trajet ne le permet pas.",
        };
        $action = $statutAttendu === 'upcoming' ? 'démarrer' : 'clôturer';

        // 409 Conflict : la demande est correcte et vient du bon conducteur,
        // c'est l'état actuel du trajet qui s'y oppose.
        return $this->renderDetail(
            $response,
            $carpoolId,
            "Impossible de {$action} : {$raison}"
        )->withStatus(409);
    }

    /**
     * Ce trajet appartient-il au conducteur connecté ?
     *
     * EN: does this ride belong to the logged-in driver? The role middleware
     * only proves "a driver"; this check proves "the driver of THIS ride".
     */
    private function estAuConducteurConnecte(array $carpool): bool
    {
        // Pas de nouvelle requête : l'appelant a déjà lu le trajet en base.
        $idSession = $_SESSION['user']['id'] ?? null;

        // Sans session, on n'est jamais propriétaire.
        if ($idSession === null) {
            return false;
        }

        // La base renvoie "3" (chaîne), la session peut contenir 3 (entier) :
        // on ramène les deux en entier, puis comparaison stricte.
        return (int) $carpool['driver_id'] === (int) $idSession;
    }

    /**
     * completeCarpool()
     * FR : Le conducteur clôture le trajet, la plateforme prélève sa
     *      commission et crédite le net du conducteur.
     * EN : Driver completes the ride; platform keeps commission and
     *      credits driver’s net earnings.
     */
    public function completeCarpool(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) session_start();
        $driverId  = $_SESSION['user']['id'] ?? null;
        $carpoolId = (int)$args['id'];

        try {
            $this->db->beginTransaction();

            /* 1) Met le covoiturage à “completed”, seulement s'il est à ce
                  conducteur et encore « in progress ».
                  Le contrôle est dans l'UPDATE, première requête de la
                  transaction : MySQL verrouille la ligne. Une deuxième clôture
                  envoyée en même temps attend le commit, relit le statut
                  « completed » et ne modifie rien, donc ne paie rien.
                  EN: the check is the UPDATE itself. It locks the row, so a
                  simultaneous request waits for the commit, then matches no
                  row and pays nothing. */
            $cloture = $this->db->prepare("
                UPDATE carpools
                SET status = 'completed',
                    updated_at = NOW()
                WHERE id = :id
                  AND driver_id = :driver_id
                  AND status = 'in progress'
            ");
            $cloture->execute(['id' => $carpoolId, 'driver_id' => $driverId]);

            // rowCount() dit si c'est CETTE requête qui a clôturé le trajet :
            // une seule obtient 1, et elle seule continue jusqu'au paiement.
            if ($cloture->rowCount() === 0) {
                $this->db->rollBack();
                return $this->refuserTransition($response, $carpoolId, 'in progress');
            }

            /* 2) Lit les réservations que cette clôture va terminer.
                  Avant, le total portait sur toutes les réservations
                  « completed » du trajet, même celles d'une clôture passée.
                  FOR UPDATE : la lecture et l'écriture qui suit portent sur les
                  mêmes lignes, personne ne les modifie entre les deux.
                  EN: read and lock only the bookings this closing completes,
                  not every booking already completed on the ride. */
            $aTerminer = $this->db->prepare("
                SELECT id, passenger_count, commission
                FROM ride_requests
                WHERE carpool_id = :id
                  AND status     = 'accepted'
                FOR UPDATE
            ");
            $aTerminer->execute(['id' => $carpoolId]);

            /* 3) Termine chacune par son id et cumule la part du conducteur
                  (5 crédits par place, moins la commission enregistrée).
                  Par id : ce qui est payé est exactement ce qui est terminé,
                  même si une réservation arrive pendant la clôture. */
            $terminer = $this->db->prepare("
                UPDATE ride_requests
                SET status = 'completed',
                    completed_at = NOW()
                WHERE id = ?
            ");
            $driverNet = 0;
            foreach ($aTerminer->fetchAll(PDO::FETCH_ASSOC) as $reservation) {
                $terminer->execute([$reservation['id']]);
                $driverNet += (int)$reservation['passenger_count'] * 5 - (int)$reservation['commission'];
            }

            /* 4) Crédite le conducteur si net > 0 */
            if ($driverNet > 0) {
                $this->db->prepare("
                    UPDATE users
                    SET credits = credits + :amount
                    WHERE id    = :driver_id
                ")->execute([
                    'amount'    => $driverNet,
                    'driver_id' => $driverId
                ]);
            }

            /* 5) Commit transaction et redirection tableau de bord
               5) Commit transaction and redirect to driver dashboard */
            $this->db->commit();
            return $response
                ->withHeader('Location', '/driver/dashboard')
                ->withStatus(302);
        } catch (\PDOException $e) {
            /* Rollback + retour JSON 500 en cas d’erreur SQL
                  Rollback + return JSON 500 on DB error */
            $this->db->rollBack();
            $payload = json_encode([
                'error'   => 'Database error',
                'details' => $e->getMessage()
            ]);
            $response->getBody()->write($payload);
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(500);
        }
    }

    /* ------------------------------------------------------------------
          createForm()
          FR : Affiche le formulaire “Offrir un covoiturage” (liste véhicules)
          EN : Show “Offer a carpool” form (driver vehicles list)
       ------------------------------------------------------------------ */
    public function createForm(Request $request, Response $response, array $args = [], ?string $erreur = null): Response
    {
        $userId = $_SESSION['user']['id'] ?? null;
        $stmt   = $this->db->prepare("SELECT * FROM vehicles WHERE driver_id = ?");
        $stmt->execute([$userId]);
        $vehicles = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->view->render($response, 'carpool-create.twig', [
            'vehicles' => $vehicles,
            'erreur'   => $erreur
        ]);
    }

    /* ------------------------------------------------------------------
          storeCarpool()
          FR : Enregistre un nouveau trajet (status = ‘upcoming’)
          EN : Persist a new upcoming carpool
       ------------------------------------------------------------------ */
    public function storeCarpool(Request $request, Response $response): Response
    {
        $data   = $request->getParsedBody();
        $userId = $_SESSION['user']['id'] ?? null;

        try {
            $stmt = $this->db->prepare("
                   INSERT INTO carpools
                       (driver_id, vehicle_id, pickup_location, dropoff_location,
                        departure_time, total_seats, occupied_seats, status)
                   VALUES (?, ?, ?, ?, ?, ?, 0, 'upcoming')
               ");
            $stmt->execute([
                $userId,
                $data['vehicle_id'] ?? null,
                $data['pickup_location'] ?? null,
                $data['dropoff_location'] ?? null,
                $data['departure_time'] ?? null,
                $data['total_seats'] ?? null
            ]);
        } catch (\PDOException $e) {
            // La base refuse un trajet sans lieu ni date, avec 0 place ou plus
            // de 8, ou un véhicule inconnu. Le formulaire revient avec une
            // explication au lieu d'une page d'erreur ; le détail SQL reste
            // dans le journal.
            error_log('storeCarpool : ' . $e->getMessage());
            return $this->createForm(
                $request,
                $response,
                [],
                "Trajet non publié : vérifiez les lieux, la date, le véhicule et le nombre de places (1 à 8)."
            )->withStatus(400);
        }

        return $response->withHeader('Location', '/carpools')->withStatus(302);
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
