<?php

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use Slim\Views\Twig;
use App\Models\CreditMovement;
use App\Models\DriverApplication;
use App\Models\Review;
use App\Models\RideRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AccountService;
use App\Services\DriverApplicationService;
use App\Services\PrefsService;
use App\Services\Refusal;
use PDO;

class ProfileController
{
    /** Longueur maximum d'une préférence écrite • Longest free-text preference */
    public const MAX_PREFERENCE_LENGTH = 100;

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

        return $this->renderProfile($response);
    }

    /**
     * Construit la page profil du compte connecté. $error : une demande refusée,
     * affichée en rouge.
     * EN: renders the profile page, with an optional refusal message.
     */
    private function renderProfile(Response $response, ?string $error = null): Response
    {
        $userId = $_SESSION['user']['id'];

        /* 1) Infos utilisateur (MySQL) -------------------------------- */
        $user = (new User($this->db))->find((int) $userId);

        /* 2) Nb de trajets terminés en tant que passager -------------- */
        $ridesCompleted = (new RideRequest($this->db))->countCompleted((int) $userId);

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
        $reviews        = new Review($this->db);
        $reviewsWritten = $reviews->findWrittenBy((int) $userId);

        /* 5) Si conducteur : avis reçus + véhicules ------------------- */
        $reviewsReceived = [];
        $vehicles        = [];
        if ($user['role'] === 'driver') {
            $reviewsReceived = $reviews->findApprovedFor((int) $userId);

            $vehicles = (new Vehicle($this->db))->findAllByDriver((int) $userId);
        }

        /* Si passager : sa demande pour devenir conducteur, s'il en a envoyé une. */
        $application = $user['role'] === 'user'
            ? (new DriverApplication($this->db))->latestFor((int) $userId)
            : null;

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
            'error'             => $error,
            'user'              => $user,
            'preferences'       => $preferences,
            'prefs_unavailable' => $prefsUnavailable,
            'rides_completed'   => $ridesCompleted,
            'reviews_written'   => $reviewsWritten,
            'reviews_received'  => $reviewsReceived,
            'vehicles'          => $vehicles,
            'application'       => $application,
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
        $data   = (array) $request->getParsedBody();

        // MongoDB accepte n'importe quoi, un tableau ou 70 000 caractères compris :
        // le contrôle se fait donc ici, avant d'écrire.
        // EN: MongoDB stores anything, so the check happens before writing.
        foreach (['music_preference', 'chat_preference'] as $field) {
            $value = $data[$field] ?? '';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > self::MAX_PREFERENCE_LENGTH) {
                return $this->renderProfile(
                    $response,
                    'Préférences non enregistrées : ' . self::MAX_PREFERENCE_LENGTH . ' caractères au maximum par champ.'
                )->withStatus(400);
            }
        }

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
        return $this->accountAction($response, function (AccountService $accounts, int $userId, string $role): string {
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

        return $this->accountAction($response, function (AccountService $accounts, int $userId, string $role) use ($amount): string {
            $accounts->topUp($userId, $role, $amount);
            return "Recharge simulée : {$amount} crédits ajoutés.";
        });
    }

    /**
     * Un passager demande à devenir conducteur : il prend l'engagement et déclare
     * son premier véhicule. Rien ne change dans sa session : il reste passager
     * jusqu'à l'accord. Un refus réaffiche la page avec la raison et son code.
     * EN: a passenger applies to drive, and stays a passenger until approval. A
     * refusal renders the page again with the reason and its status code.
     */
    public function applyToDrive(Request $request, Response $response): Response
    {
        $form = (array) $request->getParsedBody();

        try {
            // Le compte vient de la session, jamais du formulaire.
            (new DriverApplicationService($this->db))->apply((int) $_SESSION['user']['id'], $form);
        } catch (Refusal $refusal) {
            return $this->renderProfile($response, $refusal->getMessage())
                ->withStatus($refusal->getCode());
        }

        $_SESSION['flash'] = 'Demande envoyée. Un employé va la vérifier. En attendant, vous restez passager et vous pouvez réserver.';

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }

    /**
     * Fait l'action pour le compte connecté, puis revient au profil avec le
     * résultat. Une redirection : recharger la page ne renvoie pas la demande.
     *
     * @param callable(AccountService, int, string): string $action
     */
    private function accountAction(Response $response, callable $action): Response
    {
        // Le compte vient de la session, jamais du formulaire : personne ne
        // peut agir sur le compte d'un autre.
        $account = $_SESSION['user'];

        try {
            $_SESSION['flash'] = $action(new AccountService($this->db), (int) $account['id'], $account['role']);
        } catch (Refusal $refusal) {
            $_SESSION['flash'] = $refusal->getMessage();
        }

        return $response->withHeader('Location', '/profile')->withStatus(302);
    }
}
