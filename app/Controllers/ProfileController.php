<?php

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use Slim\Views\Twig;
use App\Models\CreditMovement;
use App\Services\AccountService;
use App\Services\PrefsService;
use App\Services\Refusal;
use PDO;

class ProfileController
{
    /** @var Twig  Vue Twig • Twig view engine */
    protected Twig $view;
    /** @var PDO   Connexion MySQL • MySQL connection */
    protected PDO $db;
    /** @var PrefsService  Préférences Mongo (lazy) • Mongo prefs (lazy) */
    protected PrefsService $prefs;

    /*--------------------------------------------------------------------
      __construct()
      FR : Injecte la vue, la BDD MySQL et le service de préférences (lazy).
           Aucune connexion Mongo n'est ouverte ici.
      EN : Inject Twig view, MySQL DB and the (lazy) preferences service.
           No Mongo connection is opened here.
    --------------------------------------------------------------------*/
    public function __construct(ContainerInterface $container)
    {
        $this->view  = $container->get('view');
        $this->db    = $container->get('db');
        $this->prefs = $container->get('prefs');
    }

    /*--------------------------------------------------------------------
      show()
      FR : Affiche la page de profil utilisateur
      EN : Render user profile page
    --------------------------------------------------------------------*/
    public function show(Request $request, Response $response): Response
    {
        // Redirige vers /login si non connecté • Redirect if not logged-in
        if (!isset($_SESSION['user'])) {
            return $response->withHeader('Location', '/login')
                ->withStatus(302);
        }

        $userId = $_SESSION['user']['id'];

        /* 1) Infos utilisateur (MySQL) -------------------------------- */
        $stmt = $this->db->prepare("
            SELECT id, name, email, role, credits, driver_rating
            FROM users
            WHERE id = ?
        ");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        /* 2) Nb de trajets terminés en tant que passager -------------- */
        $rideCountStmt = $this->db->prepare("
            SELECT COUNT(*)
            FROM ride_requests
            WHERE passenger_id = :id
              AND status = 'completed'
        ");
        $rideCountStmt->execute(['id' => $userId]);
        $ridesCompleted = (int)$rideCountStmt->fetchColumn();

        /* 3) Préférences stockées dans Mongo (lazy, dégradation douce) -
           FR : Si Atlas est injoignable, getPreferences() renvoie null et
                isUnavailable() passe à true ; la page profil (MySQL) se
                rend quand même.
           EN : If Atlas is unreachable, getPreferences() returns null and
                isUnavailable() flips true; the (MySQL) profile page still
                renders. ------------------------------------------------ */
        $preferences         = $this->prefs->getPreferences($userId) ?? [];
        $prefsUnavailable    = $this->prefs->isUnavailable();

        /* 4) Avis écrits par l’utilisateur ---------------------------- */
        $stmt = $this->db->prepare("
            SELECT rr.rating, rr.comment, u.name AS driver_name
            FROM ride_reviews rr
            JOIN users u ON rr.target_id = u.id
            WHERE rr.reviewer_id = :id
            ORDER BY rr.created_at DESC
        ");
        $stmt->execute(['id' => $userId]);
        $reviewsWritten = $stmt->fetchAll(PDO::FETCH_ASSOC);

        /* 5) Si conducteur : avis reçus + véhicule -------------------- */
        $reviewsReceived = [];
        $vehicle         = null;
        if ($user['role'] === 'driver') {
            // Avis reçus
            $stmt = $this->db->prepare("
                SELECT rr.rating, rr.comment, u.name AS reviewer_name
                FROM ride_reviews rr
                JOIN users u ON rr.reviewer_id = u.id
                WHERE rr.target_id = :id
                ORDER BY rr.created_at DESC
            ");
            $stmt->execute(['id' => $userId]);
            $reviewsReceived = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Infos véhicule
            $stmt = $this->db->prepare("
                SELECT make, model, year, plate, energy_type, seats
                FROM vehicles
                WHERE driver_id = ?
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $vehicle = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        /* 6) Message laissé par update() -----------------------------
           FR : update() redirige vers cette page ; le message n'était
                jamais transmis à la vue. On le lit puis on le retire, pour
                qu'il ne s'affiche qu'une fois.
           EN : read once then removed, so it shows a single time. ----- */
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);

        /* Crédits : seulement pour un compte qui voyage. */
        $history = AccountService::travels($user['role'])
            ? (new CreditMovement($this->db))->historyOf((int) $userId)
            : [];

        /* 7) Rendu de la vue profil ----------------------------------- */
        return $this->view->render($response, 'profile.twig', [
            'flash'             => $flash,
            'user'              => $user,
            'preferences'       => $preferences,
            'prefs_unavailable' => $prefsUnavailable,
            'rides_completed'   => $ridesCompleted,
            'reviews_written'   => $reviewsWritten,
            'reviews_received'  => $reviewsReceived,
            'vehicle'           => $vehicle,
            'has_credits'       => AccountService::travels($user['role']),
            'history'           => $history,
            'free_km_used'      => in_array('free_km', array_column($history, 'type'), true),
        ]);
    }

    /*--------------------------------------------------------------------
      update()
      FR : Sauvegarde des préférences utilisateur (MongoDB)
      EN : Save user preferences to MongoDB
    --------------------------------------------------------------------*/
    public function update(Request $request, Response $response): Response
    {
        // Sécurité : doit être connecté • Must be logged-in
        if (!isset($_SESSION['user'])) {
            return $response->withHeader('Location', '/login')
                ->withStatus(302);
        }

        $userId = $_SESSION['user']['id'];
        $data   = $request->getParsedBody();

        /* Construction du tableau preferences • Build preferences array */
        $preferences = [
            'smoking_allowed'  => !empty($data['smoking_allowed']),
            'allow_pets'       => !empty($data['allow_pets']),
            'music_preference' => $data['music_preference'] ?? 'None',
            'chat_preference'  => $data['chat_preference']  ?? 'Casual',
        ];

        /* Upsert dans Mongo (atlas) — dégradation douce si injoignable -
           FR : savePreferences() renvoie false sans jamais lever
                d'exception ; on informe l'utilisateur au lieu de planter.
           EN : savePreferences() returns false and never throws; we inform
                the user instead of crashing. ------------------------- */
        $saved = $this->prefs->savePreferences($userId, $preferences);

        $_SESSION['flash'] = $saved
            ? 'Preferences saved successfully.'
            : 'Preferences are temporarily unavailable — please try again later.';

        return $response->withHeader('Location', '/profile')
            ->withStatus(302);
    }

    /**
     * Bouton « Activer mes 1 600 km offerts ».
     * EN: activates the free kilometres.
     */
    public function activateFreeKm(Request $request, Response $response): Response
    {
        return $this->creditAction($response, function (AccountService $accounts, int $userId, string $role): string {
            $accounts->activateFreeKm($userId, $role);
            return 'Vos kilomètres offerts sont activés.';
        });
    }

    /**
     * Recharge simulée.
     * EN: simulated top-up.
     */
    public function topUp(Request $request, Response $response): Response
    {
        $data = (array) $request->getParsedBody();
        // Une valeur qui n'est pas un entier donne 0, que la règle refuse.
        $amount = (int) filter_var($data['amount'] ?? 0, FILTER_VALIDATE_INT);

        return $this->creditAction($response, function (AccountService $accounts, int $userId, string $role) use ($amount): string {
            $accounts->topUp($userId, $role, $amount);
            return "Recharge simulée : {$amount} crédits ajoutés.";
        });
    }

    /**
     * Fait l'action pour le compte connecté, puis revient au profil avec le
     * résultat. Une redirection : recharger la page ne renvoie pas la demande.
     *
     * @param callable(AccountService, int, string): string $action
     */
    private function creditAction(Response $response, callable $action): Response
    {
        // Le compte vient de la session, jamais du formulaire : personne ne
        // peut agir sur le solde d'un autre.
        $account = $_SESSION['user'];

        try {
            $_SESSION['flash'] = $action(new AccountService($this->db), (int) $account['id'], $account['role']);
        } catch (Refusal $refusal) {
            $_SESSION['flash'] = $refusal->getMessage();
        }

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }
}
