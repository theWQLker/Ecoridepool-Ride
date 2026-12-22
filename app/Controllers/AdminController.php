<?php

namespace App\Controllers;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Services\AccountService;
use PDO;
use PDOException;

class AdminController
{
    protected $container;
    protected $db;
    protected $view;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
        $this->db = $container->get('db');
        $this->view = $container->get('view');
    }

    /**
     * Display the Admin Dashboard with Users and Ride Requests
     */
    /**
     * Display the Admin Dashboard with Users, Ride Requests, and Total Credits
     */
    public function dashboard(Request $request, Response $response): Response
    {
        if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
            return $this->jsonResponse($response, ['error' => 'Non autorisé / Unauthorized'], 403);
        }

        // Fetch all users
        $stmt = $this->db->query("
        SELECT id, name, email, role, phone_number, 
               COALESCE(license_number, '') AS license_number,
               COALESCE(suspended, 0) AS suspended
        FROM users
    ");
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        //  Fetch all ride requests
        $stmt = $this->db->query("
        SELECT r.id, r.passenger_id, r.driver_id, 
               r.pickup_location, r.dropoff_location, 
               r.status, r.created_at, 
               p.name AS passenger_name, 
               d.name AS driver_name
        FROM ride_requests r
        LEFT JOIN users p ON r.passenger_id = p.id
        LEFT JOIN users d ON r.driver_id = d.id
        ORDER BY r.created_at DESC
    ");
        $rideRequests = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch total platform credits (2 credits per completed ride)
        $totalQuery = $this->db->query("
        SELECT COUNT(*) * 2 AS total_credits
        FROM ride_requests
        WHERE status = 'completed'
    ");
        $total = $totalQuery->fetch(PDO::FETCH_ASSOC);

        // Message laissé par l'action précédente (suspension, création de
        // compte), affiché une seule fois : on le retire de la session.
        $flash = $_SESSION['flash_admin'] ?? null;
        unset($_SESSION['flash_admin']);

        // Render the admin dashboard with all required data
        return $this->view->render($response, 'admin.twig', [
            'flash' => $flash,
            'users' => $users,
            'rides' => $rideRequests,
            'total_credits' => $total['total_credits'] ?? 0
        ]);
    }

    /**
     * Update User Role and License Number
     */
    public function updateUser(Request $request, Response $response, array $args): Response
    {
        if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
            return $this->jsonResponse($response, ['error' => 'Non autorisé / Unauthorized'], 403);
        }

        $data = json_decode($request->getBody()->getContents(), true);
        $userId = $args['id'];

        if ($data['role'] === 'driver' && empty($data['license_number'])) {
            return $this->jsonResponse($response, ['error' => 'License number is required for drivers'], 400);
        }

        $stmt = $this->db->prepare("UPDATE users SET role = :role, license_number = :license WHERE id = :id");
        $stmt->execute([
            'role' => $data['role'],
            'license' => $data['license_number'] ?? null,
            'id' => $userId
        ]);

        return $this->jsonResponse($response, ['message' => 'User updated successfully']);
    }

    /**
     * Supprimer un compte sans historique.
     *
     * Un compte qui a voyagé, publié, noté ou bougé des crédits est refusé
     * (409) : l'effacer ferait disparaître les trajets et les paiements des
     * autres. L'admin le suspend à la place.
     *
     * EN: deletes an account with no history. Otherwise 409, suspend instead.
     */
    public function deleteUser(Request $request, Response $response, array $args): Response
    {
        if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
            return $this->jsonResponse($response, ['error' => 'Non autorisé / Unauthorized'], 403);
        }

        $userId = $args['id'];

        $this->db->beginTransaction();

        try {
            // Le crédit d'inscription ne compte pas comme un historique : chaque
            // compte en a un, et sans ce retrait aucun ne serait supprimable.
            // Tout autre mouvement reste et bloque la suppression.
            $this->db->prepare("DELETE FROM credit_movements WHERE user_id = ? AND type = 'signup'")
                ->execute([$userId]);

            // Pas de vérification avant : les clés étrangères décident. Un
            // trajet, une réservation, un avis ou un mouvement de crédits
            // suffit à refuser, même s'il arrive au dernier moment.
            // EN: foreign keys decide, so nothing can slip in between a check
            // and the delete.
            $deleteStmt = $this->db->prepare("DELETE FROM users WHERE id = ?");
            $deleteStmt->execute([$userId]);

            if ($deleteStmt->rowCount() === 0) {
                $this->db->rollBack();
                return $this->jsonResponse($response, ['error' => 'Compte introuvable'], 404);
            }

            $this->db->commit();

            return $this->jsonResponse($response, ['message' => 'Compte supprimé']);
        } catch (PDOException $e) {
            // Le crédit d'inscription revient avec le rollBack : un refus ne
            // change rien en base.
            $this->db->rollBack();

            // 1451 : une autre table cite encore ce compte.
            if (($e->errorInfo[1] ?? null) === 1451) {
                return $this->jsonResponse($response, [
                    'error' => 'Ce compte a un historique (trajets, réservations, avis ou crédits) : '
                        . 'il ne peut pas être supprimé. Vous pouvez le suspendre.'
                ], 409);
            }

            error_log('deleteUser : ' . $e->getMessage());
            return $this->jsonResponse($response, ['error' => 'Suppression impossible : erreur de base de données.'], 500);
        }
    }

    /**
     * Suspendre ou réactiver un compte.
     *
     * Le formulaire envoie l'état voulu (suspended = 1 ou 0) plutôt qu'un
     * « inverser » : deux clics ou un formulaire resté ouvert dans un autre
     * onglet donnent le même résultat, au lieu d'annuler la suspension.
     * L'effet est immédiat : RoleMiddleware relit suspended en base à chaque
     * requête, la session ouverte du compte suspendu ne sert plus à rien.
     *
     * EN: sets the requested state (idempotent, no toggle). The effect is
     * immediate, since RoleMiddleware re-reads `suspended` on every request.
     */
    public function suspendUser(Request $request, Response $response, array $args): Response
    {
        // Le groupe /admin est déjà fermé par RoleMiddleware (admin seulement).
        $userId = (int) $args['id'];
        $data = (array) $request->getParsedBody();
        $suspendre = ($data['suspended'] ?? '1') === '1';

        $stmt = $this->db->prepare('SELECT role FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $cible = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($cible === false) {
            return $this->jsonResponse($response, ['error' => 'Compte introuvable'], 404);
        }

        // Un admin ne se suspend pas et ne suspend pas un autre admin : sinon
        // un seul compte admin volé pourrait verrouiller tous les autres.
        // Le bouton est déjà masqué pour les admins ; ce contrôle vaut pour
        // une requête envoyée sans passer par la page.
        // EN: admins cannot be suspended, checked server-side, not only hidden.
        if ($cible['role'] === 'admin') {
            return $this->jsonResponse($response, ['error' => 'Un compte administrateur ne peut pas être suspendu'], 403);
        }

        $update = $this->db->prepare('UPDATE users SET suspended = ? WHERE id = ?');
        $update->execute([$suspendre ? 1 : 0, $userId]);

        $_SESSION['flash_admin'] = $suspendre ? 'Compte suspendu.' : 'Compte réactivé.';

        return $response->withHeader('Location', '/admin')->withStatus(302);
    }

    /**
     * Créer un compte employé.
     *
     * Le rôle est fixé ici, côté serveur, et jamais lu dans le formulaire :
     * cette route ne peut créer qu'un employé, même si on modifie la requête.
     * Même service que l'inscription, mais sans crédits : un employé ne voyage
     * pas.
     *
     * EN: creates an employee account. The role is set server-side, never
     * taken from the form, so this route can only ever create an employee.
     */
    public function createEmployee(Request $request, Response $response): Response
    {
        // Le groupe /admin est déjà fermé par RoleMiddleware (admin seulement).
        $data = (array) $request->getParsedBody();
        $name = trim((string) ($data['name'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $phone = trim((string) ($data['phone_number'] ?? ''));

        // Contrôles minimaux pour ne pas créer un compte inutilisable ; la
        // validation complète des entrées est l'objet d'une autre tranche.
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            $_SESSION['flash_admin'] = 'Compte employé non créé : nom, email valide et mot de passe de 8 caractères minimum requis.';
            return $response->withHeader('Location', '/admin')->withStatus(302);
        }

        try {
            (new AccountService($this->db))->register([
                'name' => $name,
                'email' => $email,
                // Haché avant d'entrer en base, comme à l'inscription.
                'password' => password_hash($password, PASSWORD_BCRYPT),
                'role' => 'employee',
                'phone_number' => $phone !== '' ? $phone : null,
            ]);
            $_SESSION['flash_admin'] = 'Compte employé créé pour ' . $email . '.';
        } catch (PDOException $e) {
            // 23000 : violation de contrainte, ici l'email déjà pris (UNIQUE).
            // Le détail SQL reste dans le journal, jamais à l'écran.
            error_log('createEmployee : ' . $e->getMessage());
            $_SESSION['flash_admin'] = $e->getCode() === '23000'
                ? 'Compte employé non créé : cet email est déjà utilisé.'
                : 'Compte employé non créé : erreur de base de données.';
        }

        return $response->withHeader('Location', '/admin')->withStatus(302);
    }

    /**
     * Return graph data for admin dashboard charts
     * Retourne les données pour les graphiques du tableau de bord admin
     */
    /**
     * Return graph data for admin dashboard charts
     * Retourne les données pour les graphiques du tableau de bord admin
     */
    public function getGraphData(Request $request, Response $response, array $args): Response
    {
        // Vérification d'accès : seul l'admin peut voir ces données
        if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
            return $this->jsonResponse($response, ['error' => 'Non autorisé / Unauthorized'], 403);
        }

        // 1) Carpools per day (inchangé)
        $carpoolsQuery = $this->db->query("
        SELECT DATE(created_at) AS date,
               COUNT(*)           AS count
          FROM carpools
         GROUP BY DATE(created_at)
         ORDER BY date ASC
    ");
        $carpoolsPerDay = $carpoolsQuery->fetchAll(PDO::FETCH_ASSOC);

        // 2) Credits earned per day (inchangé)
        $creditsQuery = $this->db->query("
        SELECT DATE(created_at)     AS date,
               COUNT(*) * 2         AS credits_earned
          FROM ride_requests
         WHERE status = 'completed'
         GROUP BY DATE(created_at)
         ORDER BY date ASC
    ");
        $creditsPerDay = $creditsQuery->fetchAll(PDO::FETCH_ASSOC);

        // 3) Total credits (inchangé)
        $totalQuery = $this->db->query("
        SELECT COUNT(*) * 2 AS total_credits
          FROM ride_requests
         WHERE status = 'completed'
    ");
        $total = $totalQuery->fetch(PDO::FETCH_ASSOC);

        // —————————————————————————————
        // NOUVEAUX AJOUTS :
        // 4) Driver net payouts per day
        //    (= (5×sièges) – commission) groupé par date de complétion
        $driverNetQuery = $this->db->query("
        SELECT DATE(created_at)                                AS date,
               SUM(passenger_count * 5) - SUM(commission)      AS driver_net
          FROM ride_requests
         WHERE status = 'completed'
         GROUP BY DATE(created_at)
         ORDER BY date ASC
    ");
        $driverNetPerDay = $driverNetQuery->fetchAll(PDO::FETCH_ASSOC);

        // 5) Commission per day
        $commissionQuery = $this->db->query("
        SELECT DATE(created_at)        AS date,
               SUM(commission)         AS commission_earned
          FROM ride_requests
         WHERE status = 'completed'
         GROUP BY DATE(created_at)
         ORDER BY date ASC
    ");
        $commissionPerDay = $commissionQuery->fetchAll(PDO::FETCH_ASSOC);

        // 6) Total commissions
        $totalCommQuery = $this->db->query("
        SELECT SUM(commission) AS total_commissions
          FROM ride_requests
         WHERE status = 'completed'
    ");
        $totalComm = $totalCommQuery->fetch(PDO::FETCH_ASSOC);

        return $this->jsonResponse($response, [
            'carpoolsPerDay'     => $carpoolsPerDay,
            'creditsPerDay'      => $creditsPerDay,
            'total_credits'      => (int)($total['total_credits'] ?? 0),
            // les deux nouvelles séries
            'driverNetPerDay'    => $driverNetPerDay,
            'commissionPerDay'   => $commissionPerDay,
            'total_commissions'  => (int)($totalComm['total_commissions'] ?? 0),
        ]);
    }

    /**
     * Utility method for JSON responses
     * Méthode utilitaire pour réponses JSON
     */
    private function jsonResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE);
        $response->getBody()->write($payload);
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($statusCode);
    }
}