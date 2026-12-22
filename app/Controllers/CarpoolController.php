<?php

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;
use Slim\Views\Twig;
use App\Services\PrefsService;

class CarpoolController
{
    /** @var Twig        Vue Twig • Twig view engine */
    protected Twig $view;

    /** @var PDO         Connexion MySQL • MySQL connection */
    protected PDO $db;

    /** @var PrefsService  Préférences Mongo (lazy) • Mongo prefs (lazy) */
    protected PrefsService $prefs;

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
    }

    /*--------------------------------------------------------------------
      listAvailable()
      FR : Retourne la liste filtrée des covoiturages « upcoming »
      EN : Return filtered list of upcoming carpools
    --------------------------------------------------------------------*/
    public function listAvailable(Request $request, Response $response): Response
    {
        // --- 1. Récupère les filtres GET • Fetch query filters -----------
        $params   = $request->getQueryParams();
        $pickup   = $params['pickup']    ?? null;
        $dropoff  = $params['dropoff']   ?? null;
        $minSeats = $params['min_seats'] ?? null;
        $energy   = $params['energy']    ?? null;
        $eco      = $params['eco']       ?? null;

        // --- 2. Requête de base (trajets à venir + places libres) -------
        $sql = "
            SELECT c.*, u.name AS driver_name, v.energy_type
            FROM carpools c
            JOIN users    u ON c.driver_id  = u.id
            JOIN vehicles v ON c.vehicle_id = v.id
            WHERE c.status = 'upcoming'
              AND (c.total_seats - c.occupied_seats) > 0
        ";

        // --- 3. Ajoute conditions dynamiques selon filtres --------------
        $conditions = [];
        $values     = [];

        if ($pickup) {
            $conditions[] = 'c.pickup_location LIKE ?';   // FR : filtre départ • EN : pickup filter
            $values[]     = "%$pickup%";
        }
        if ($dropoff) {
            $conditions[] = 'c.dropoff_location LIKE ?';  // filtre destination
            $values[]     = "%$dropoff%";
        }
        if ($minSeats) {
            $conditions[] = '(c.total_seats - c.occupied_seats) >= ?'; // places min
            $values[]     = (int)$minSeats;
        }
        if ($energy) {
            $conditions[] = 'v.energy_type = ?';          // type énergie
            $values[]     = $energy;
        }
        if ($eco === '1') {
            $conditions[] = "(v.energy_type IN ('electric','hybrid'))"; // option éco
        }

        if ($conditions) {
            $sql .= ' AND ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY c.departure_time ASC';

        // --- 4. Exécute la requête et rend la vue -----------------------
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
        $carpools = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->view->render($response, 'carpool-list.twig', [
            'carpools' => $carpools,
            'filters'  => compact('pickup', 'dropoff', 'minSeats', 'energy', 'eco'),
        ]);
    }

    /*--------------------------------------------------------------------
      viewDetail()
      FR : Affiche détail d’un covoiturage + prefs conducteur
      EN : Show carpool detail with driver preferences
    --------------------------------------------------------------------*/
    public function viewDetail(Request $request, Response $response, array $args): Response
    {
        $carpoolId = (int)$args['id'];

        // Chargement trajet + véhicule + conducteur
        $stmt = $this->db->prepare("
            SELECT c.*, u.name AS driver_name, u.driver_rating,
                   v.make, v.model, v.energy_type
            FROM carpools c
            JOIN users    u ON c.driver_id  = u.id
            JOIN vehicles v ON c.vehicle_id = v.id
            WHERE c.id = ?
        ");
        $stmt->execute([$carpoolId]);
        $carpool = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$carpool) {
            $response->getBody()->write("Carpool not found.");
            return $response->withStatus(404);
        }

        // Préférences conducteur stockées dans Mongo (lazy, dégradation douce)
        // FR : Si Atlas est injoignable, le détail du trajet (MySQL) se rend
        //      quand même ; seules les préférences disparaissent.
        // EN : If Atlas is unreachable, the (MySQL) trip detail still renders;
        //      only the preferences degrade.
        $driverId         = (int)$carpool['driver_id'];
        $preferences      = $this->prefs->getPreferences($driverId);
        $prefsUnavailable = $this->prefs->isUnavailable();

        return $this->view->render($response, 'carpool-detail.twig', [
            'carpool'           => $carpool,
            'preferences'       => $preferences,
            'prefs_unavailable' => $prefsUnavailable,
        ]);
    }

    /*--------------------------------------------------------------------
      joinCarpool()
      FR : Passager réserve des places, débit crédits, maj sièges
      EN : Passenger books seats, debits credits, updates seats
    --------------------------------------------------------------------*/
    public function joinCarpool(Request $request, Response $response, array $args): Response
    {
        /* --- Session & contexte utilisateur ---------------------------
           FR : On s’assure que la session existe puis on récupère
                l’identifiant et le rôle de l’utilisateur courant.
           EN : Ensure session started, fetch current user id / role.
        ----------------------------------------------------------------*/
        if (session_status() === PHP_SESSION_NONE) session_start();
        $carpoolId      = (int)$args['id'];
        $user           = $_SESSION['user'] ?? null;
        $userId         = $user['id']   ?? null;
        $role           = $user['role'] ?? null;

        // Redirection si non connecté • Redirect if not logged in
        if (!$userId) {
            return $response
                ->withHeader('Location', "/register?redirect=/carpools/{$carpoolId}")
                ->withStatus(302);
        }
        // Un conducteur ne peut pas se joindre à son propre trajet
        if ($role === 'driver') {
            return $this->reloadCarpoolWithMessage(
                $response,
                $carpoolId,
                "Drivers cannot join carpools."
            );
        }

        /* --- Lecture des données formulaire ---------------------------
           FR : Nombre de places demandées, coût et commission par place
           EN : Seats requested, seat cost, platform commission
        ----------------------------------------------------------------*/
        $data           = $request->getParsedBody();
        $requestedSeats = max(1, (int)($data['passenger_count'] ?? 1));
        $costPerSeat    = 5;
        $commissionPerSeat = 2;

        $totalCost   = $requestedSeats * $costPerSeat;      // prix total
        $commission  = $requestedSeats * $commissionPerSeat; // part plateforme
        // (le net conducteur sera versé lors de la complétion)

        /* --- Chargement du covoiturage ------------------------------- */
        $stmt = $this->db->prepare("SELECT * FROM carpools WHERE id = ?");
        $stmt->execute([$carpoolId]);
        $carpool = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$carpool) {
            $response->getBody()->write("Carpool not found.");
            return $response->withStatus(404);
        }

        /* --- Vérification des places disponibles --------------------- */
        $availableSeats = $carpool['total_seats'] - $carpool['occupied_seats'];
        if ($requestedSeats > $availableSeats) {
            return $this->reloadCarpoolWithMessage(
                $response,
                $carpoolId,
                "Not enough available seats. Only {$availableSeats} left."
            );
        }

        /* --- Vérification des crédits passager ----------------------- */
        $stmt = $this->db->prepare("SELECT credits FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $userCredits = $stmt->fetchColumn();
        if ($userCredits === false || $userCredits < $totalCost) {
            return $this->reloadCarpoolWithMessage(
                $response,
                $carpoolId,
                "You need {$totalCost} credits to join. You have " . ($userCredits ?? 0) . "."
            );
        }

        /* --- Prévention des doubles réservations --------------------- */
        $stmt = $this->db->prepare("
            SELECT id FROM ride_requests
            WHERE passenger_id = ? AND carpool_id = ?
        ");
        $stmt->execute([$userId, $carpoolId]);
        if ($stmt->fetch()) {
            return $this->reloadCarpoolWithMessage(
                $response,
                $carpoolId,
                "You have already joined this ride."
            );
        }

        // La base peut refuser l'une des trois écritures : réservation déjà
        // faite, plus de place, solde insuffisant. Les contrôles ci-dessus ont
        // déjà répondu dans le cas normal ; ici, une autre requête est passée
        // entre le contrôle et l'écriture.
        // EN: the database may refuse any of the three writes when another
        // request got in between the checks above and the write.
        $reservationId = null;
        $placesPrises  = false;
        try {
            /* --- INSERT réservation + commission ------------------------- */
            $this->db->prepare("
                INSERT INTO ride_requests
                   (passenger_id, driver_id, carpool_id,
                    pickup_location, dropoff_location,
                    passenger_count, status, created_at, commission)
                VALUES (?, ?, ?, ?, ?, ?, 'accepted', NOW(), ?)
            ")->execute([
                $userId,
                $carpool['driver_id'],
                $carpoolId,
                $carpool['pickup_location'],
                $carpool['dropoff_location'],
                $requestedSeats,
                $commission
            ]);
            $reservationId = (int)$this->db->lastInsertId();

            /* ---------------------------------------------------------------
               FR : Incrémente le nombre de sièges occupés
               EN : Increment occupied seat count
            --------------------------------------------------------------- */
            $this->db->prepare("
                UPDATE carpools
                   SET occupied_seats = occupied_seats + ?
                 WHERE id = ?
            ")->execute([$requestedSeats, $carpoolId]);
            $placesPrises = true;

            /* ---------------------------------------------------------------
               FR : Débite le passager du montant total
               EN : Debit passenger’s credits
            --------------------------------------------------------------- */
            $this->db->prepare("
                UPDATE users
                   SET credits = credits - ?
                 WHERE id = ?
            ")->execute([$totalCost, $userId]);
        } catch (\PDOException $e) {
            // On défait ce qui est déjà écrit, sinon il resterait une
            // réservation non payée. À remplacer par une transaction quand la
            // réservation passera dans la couche modèle.
            if ($placesPrises) {
                $this->db->prepare("UPDATE carpools SET occupied_seats = occupied_seats - ? WHERE id = ?")
                    ->execute([$requestedSeats, $carpoolId]);
            }
            if ($reservationId !== null) {
                $this->db->prepare("DELETE FROM ride_requests WHERE id = ?")->execute([$reservationId]);
            }

            error_log('joinCarpool : ' . $e->getMessage());

            // 1062 : unicité ; 3819 : CHECK ; 1690 et 1264 : nombre négatif
            // dans une colonne UNSIGNED. Le reste est une vraie panne.
            $message = match ($e->errorInfo[1] ?? null) {
                1062       => "Vous avez déjà réservé ce trajet.",
                3819       => "Réservation impossible : il n'y a plus assez de places.",
                1690, 1264 => "Réservation impossible : votre solde est insuffisant.",
                default    => null,
            };
            if ($message === null) {
                throw $e;
            }

            return $this->reloadCarpoolWithMessage($response, $carpoolId, $message)->withStatus(409);
        }

        // Retourne la page détail avec message de succès
        return $this->reloadCarpoolWithMessage(
            $response,
            $carpoolId,
            "Successfully joined. {$totalCost} credits deducted (platform cut: {$commission})."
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
            return $this->reloadCarpoolWithMessage(
                $response,
                $carpoolId,
                "Action refusée : ce trajet appartient à un autre conducteur."
            )->withStatus(403);
        }

        if ($statutAttendu === 'upcoming' && $carpool['status'] === 'upcoming' && (int)$carpool['occupied_seats'] === 0) {
            return $this->reloadCarpoolWithMessage(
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
        return $this->reloadCarpoolWithMessage(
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

    /* ------------------------------------------------------------------
          reloadCarpoolWithMessage()
          FR : Helper – recharge la page détail avec un message flash
          EN : Helper – re-render carpool detail with flash message
       ------------------------------------------------------------------ */
    private function reloadCarpoolWithMessage(Response $response, int $carpoolId, string $joinMessage): Response
    {
        // Re-charge les infos trajet + véhicule + conducteur
        $stmt = $this->db->prepare("
               SELECT c.*, u.name AS driver_name, u.driver_rating,
                      v.make, v.model, v.energy_type
               FROM carpools c
               JOIN users    u ON c.driver_id  = u.id
               JOIN vehicles v ON c.vehicle_id = v.id
               WHERE c.id = ?
           ");
        $stmt->execute([$carpoolId]);
        $carpool = $stmt->fetch(PDO::FETCH_ASSOC);

        // Préférences conducteur (Mongo, lazy, dégradation douce)
        $preferences      = null;
        $prefsUnavailable = false;
        if ($carpool) {
            $preferences      = $this->prefs->getPreferences((int)$carpool['driver_id']);
            $prefsUnavailable = $this->prefs->isUnavailable();
        }

        // Rend la vue détail avec le message
        return $this->view->render($response, 'carpool-detail.twig', [
            'carpool'           => $carpool,
            'preferences'       => $preferences,
            'prefs_unavailable' => $prefsUnavailable,
            'join_message'      => $joinMessage,
        ]);
    }
}
