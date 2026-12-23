<?php

namespace App\Controllers;

use App\Models\User;
use App\Services\AccountRules;
use App\Services\AccountService;
use App\Services\Input;
use App\Services\Refusal;
use App\Services\ReturnPath;
use App\Services\VehicleService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;
use PDOException;
use Slim\Views\Twig;

class UserController
{
    /**
     * Texte montré à un compte suspendu, à la connexion et après une
     * déconnexion forcée : la raison, puis ce qu'il peut faire.
     */
    public const MESSAGE_SUSPENSION = "Votre compte a été suspendu par un administrateur d'EcoRide. "
        . "Vous ne pouvez plus réserver, noter ni modifier votre profil. "
        . "Pour connaître le motif ou demander la réactivation, écrivez à contact@ecoride.com "
        . "depuis l'adresse de votre compte.";

    /**
     * La même phrase pour un email inconnu et pour un mauvais mot de passe : elle
     * ne dit pas si le compte existe.
     * EN: same text for an unknown email and a wrong password.
     */
    public const MESSAGE_CONNEXION_REFUSEE = 'Email ou mot de passe incorrect.';

    private PDO $db;
    private User $userModel;
    private AccountService $accounts;
    private Twig $view;

    public function __construct(ContainerInterface $container)
    {
        $this->db = $container->get('db');
        $this->userModel = new User($this->db);
        $this->accounts = new AccountService($this->db);
        $this->view = $container->get('view');
    }

    /**
     * Inscription d'un passager ou d'un conducteur, par le formulaire ou en JSON.
     * EN: sign-up, from the HTML form or as JSON.
     */
    public function register(Request $request, Response $response): Response
    {
        // Déjà lu par Slim, formulaire ou JSON. EN: already parsed by Slim.
        $data = (array) $request->getParsedBody();

        $role = strtolower(Input::text($data['role'] ?? null));
        if ($role === "passenger") {
            $role = "user";
        } elseif (!in_array($role, ["user", "driver"], true)) {
            return $this->refuse($request, $response, 'register.twig', 'Choisissez passager ou conducteur.', 400);
        }

        try {
            // Tout est contrôlé avant la première écriture : un refus ne laisse
            // pas un compte à moitié créé.
            // EN: everything is checked before the first write.
            $account = AccountRules::check($data, confirmRequired: true);
            $vehicle = $role === "driver" ? VehicleService::checkComplete($data) : null;

            $this->accounts->register($account + [
                'role' => $role,
                // Contrôlé par AccountService::register, pour un conducteur seulement.
                'driver_commitment' => $data['driver_commitment'] ?? null
            ], $vehicle);

            if (self::isJson($request)) {
                return $this->jsonResponse($response, ['message' => 'Compte créé. Vous pouvez vous connecter.'], 201);
            }

            // La page d'origine suit, pour revenir au trajet après la connexion.
            $_SESSION['flash'] = 'Compte créé. Vous pouvez vous connecter.';
            $redirect = ReturnPath::clean($data['redirect'] ?? null);

            return $response
                ->withHeader('Location', '/login' . ($redirect === null ? '' : '?redirect=' . rawurlencode($redirect)))
                ->withStatus(302);
        } catch (Refusal $refusal) {
            return $this->refuse($request, $response, 'register.twig', $refusal->getMessage(), $refusal->getCode());
        } catch (PDOException $e) {
            // La saisie est déjà contrôlée : ici, c'est la base qui a un problème,
            // d'où 500. Le détail SQL reste dans le journal, il décrit la base.
            error_log("Erreur DB : " . $e->getMessage());
            return $this->refuse($request, $response, 'register.twig', 'Inscription impossible pour le moment. Réessayez plus tard.', 500);
        }
    }

    /**
     * Connexion, par le formulaire ou en JSON.
     * EN: login, from the HTML form or as JSON.
     */
    public function login(Request $request, Response $response): Response
    {
        // Pas de ini_set('display_errors') ici : seul public/index.php décide
        // de l'affichage des erreurs, selon APP_ENV. Le remettre à 1 ici
        // affichait les traces en production sur le chemin de connexion.

        try {
            // Le corps de la requête n'est jamais journalisé : il contient le
            // mot de passe en clair, et les journaux Render sont lisibles.
            $data = $request->getParsedBody();
            $email = is_array($data) ? AccountRules::normalizeEmail($data['email'] ?? null) : '';
            $password = is_array($data) ? ($data['password'] ?? null) : null;

            // Aucune règle de forme ici : elle bloquerait les anciens comptes.
            if ($email === '' || !is_string($password) || $password === '') {
                return $this->refuse($request, $response, 'login.twig', 'Indiquez votre email et votre mot de passe.', 400);
            }

            $user = $this->userModel->findByEmail($email);

            // Le mot de passe est toujours comparé, même sans compte : bcrypt prend
            // environ 35 ms, et une réponse plus rapide dirait que l'email n'existe
            // pas. Le faux hash ne correspond à rien, donc le refus est garanti.
            // EN: always run bcrypt, even for an unknown email, so that the response
            // time does not reveal whether the account exists.
            $passwordIsCorrect = password_verify($password, $user['password'] ?? AccountRules::FAKE_HASH);

            // Une seule réponse pour les deux cas : même code, même texte, et rien
            // dans le journal. EN: one identical answer for both cases.
            if ($user === null || !$passwordIsCorrect) {
                return $this->refuse($request, $response, 'login.twig', self::MESSAGE_CONNEXION_REFUSEE, 401);
            }

            // La suspension est annoncée APRÈS le mot de passe : seul le
            // titulaire du compte apprend qu'il est suspendu, et il a droit à
            // la raison et à la marche à suivre. Avant, la réponse disait à
            // n'importe qui, sans mot de passe, qu'un compte existait.
            // EN: suspension is disclosed only after a correct password, with
            // the reason and the steps to follow.
            if (!empty($user['suspended'])) {
                error_log("Login attempt by suspended user id " . $user['id']);
                return $this->refuse($request, $response, 'login.twig', self::MESSAGE_SUSPENSION, 403);
            }

            // Start session if not already started
            // Démarre une session si elle n'est pas déjà active
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }

            // Nouvel identifiant de session au moment où les droits changent :
            // un identifiant connu d'un attaquant avant la connexion (fixation
            // de session) ne vaut plus rien après. true supprime l'ancien.
            // EN: new session id at login, against session fixation.
            session_regenerate_id(true);

            // Save user data to session
            // Enregistre les données utilisateur dans la session
            $_SESSION['user'] = [
                "id" => $user['id'],
                "name" => $user['name'],
                "email" => $user['email'],
                "role" => $user['role']
            ];

            if (self::isJson($request)) {
                return $this->jsonResponse($response, ['message' => 'Connexion réussie', 'user' => $_SESSION['user']]);
            }

            // Retour à la page d'origine s'il y en a une, sinon selon le rôle.
            $next = ReturnPath::clean($data['redirect'] ?? null) ?? match ($user['role']) {
                'driver'   => '/driver/dashboard',
                'employee' => '/employee',
                'admin'    => '/admin',
                default    => '/',
            };

            return $response->withHeader('Location', $next)->withStatus(302);
        } catch (PDOException $e) {
            // Le détail reste dans le journal du serveur : il révèle tables et
            // requêtes. Pas de trace : elle contiendrait l'email.
            error_log("Login Database Error: " . $e->getMessage());

            return $this->refuse($request, $response, 'login.twig', 'Connexion impossible pour le moment. Réessayez plus tard.', 500);
        }
    }

    /** Une requête en JSON reçoit du JSON. EN: JSON in, JSON out. */
    private static function isJson(Request $request): bool
    {
        return str_contains($request->getHeaderLine('Content-Type'), 'application/json');
    }

    /**
     * Un refus : la même page avec la raison et la saisie, ou la raison en JSON. Les
     * mots de passe ne reviennent jamais dans la page.
     * EN: a refusal, as the form again (never with passwords) or as JSON.
     */
    private function refuse(Request $request, Response $response, string $template, string $error, int $status): Response
    {
        if (self::isJson($request)) {
            return $this->jsonResponse($response, ['error' => $error], $status);
        }

        // Un champ envoyé en tableau ne peut pas être réaffiché.
        $form = array_filter((array) $request->getParsedBody(), 'is_string');
        unset($form['password'], $form['password_confirm']);

        return $this->view->render($response, $template, [
            'error'    => $error,
            'form'     => $form,
            'email'    => $form['email'] ?? '',
            'redirect' => ReturnPath::clean($form['redirect'] ?? null),
        ])->withStatus($status);
    }

    /**
     * Déconnexion. EN: logout.
     */
    public function logout(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $_SESSION = [];
        session_destroy();
        // Le cookie est effacé avec les mêmes attributs que ceux de sa création,
        // sinon le navigateur le considère comme un autre cookie et le garde.
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ]);

        // Déconnexion en POST seulement (la route GET est retirée) : une image
        // ou un lien sur un autre site ne peut plus déconnecter l'utilisateur.
        // La session n'existe plus : le message passe par l'adresse.
        return $response->withHeader('Location', '/?deconnecte=1')->withStatus(302);
    }


    /**
     * Update profile (stub – to be implemented)
     * Mise à jour du profil (à compléter)
     */
    public function updateProfile($request, $response)
    {
        $data = $request->getParsedBody();
        return $response->withJson(['message' => 'Profile updated (stub)']);
    }

    /**
     * JSON response wrapper
     * Envoi d'une réponse JSON
     */
    private function jsonResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode($data));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Access-Control-Allow-Credentials', 'true')
            ->withStatus($statusCode);
    }
}
