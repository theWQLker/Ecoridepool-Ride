<?php

namespace App\Controllers;

use App\Models\User;
use App\Services\AccountRules;
use App\Services\AccountService;
use App\Services\Input;
use App\Services\Refusal;
use App\Services\VehicleService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDO;
use PDOException;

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

    private PDO $db;
    private User $userModel;
    private AccountService $accounts;

    public function __construct(ContainerInterface $container)
    {
        $this->db = $container->get('db');
        $this->userModel = new User($this->db);
        $this->accounts = new AccountService($this->db);
    }

    /**
     * Register a new user (passenger or driver)
     * Inscription d'un utilisateur (passager ou conducteur)
     */
    public function register(Request $request, Response $response): Response
    {
        $data = json_decode((string) $request->getBody(), true);
        $data = is_array($data) ? $data : [];

        $role = strtolower(Input::text($data['role'] ?? null));
        if ($role === "passenger") {
            $role = "user";
        } elseif (!in_array($role, ["user", "driver"], true)) {
            return $this->jsonResponse($response, ['error' => 'Rôle non valide / Invalid role'], 400);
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

            return $this->jsonResponse($response, ['message' => 'Utilisateur enregistré avec succès / User registered successfully'], 201);
        } catch (Refusal $refusal) {
            return $this->jsonResponse($response, ['error' => $refusal->getMessage()], $refusal->getCode());
        } catch (PDOException $e) {
            // La saisie est déjà contrôlée : ici, c'est la base qui a un problème,
            // d'où 500. Le détail SQL reste dans le journal, il décrit la base.
            error_log("Erreur DB : " . $e->getMessage());
            return $this->jsonResponse($response, ['error' => 'Inscription impossible pour le moment. Réessayez plus tard.'], 500);
        }
    }

    /**
     * User login
     * Connexion utilisateur
     */

    /**
     * Handle user login
     * Gère la connexion des utilisateurs
     */
    public function login(Request $request, Response $response): Response
    {
        // Pas de ini_set('display_errors') ici : seul public/index.php décide
        // de l'affichage des erreurs, selon APP_ENV. Le remettre à 1 ici
        // affichait les traces en production sur le chemin de connexion.

        try {
            // Parse the request body
            // Analyse le corps de la requête
            $data = $request->getParsedBody();

            // Le corps de la requête n'est jamais journalisé : il contient le
            // mot de passe en clair, et les journaux Render sont lisibles.

            // Check if body is empty or invalid
            // Vérifie si le corps est vide ou invalide
            if ($data === null) {
                error_log("Empty or invalid request body");
                return $this->jsonResponse($response, [
                    'error' => 'Invalid request data',
                    'debug' => 'No data received'
                ], 400);
            }

            //  Ensure both email and password are present
            //  Vérifie que l'email et le mot de passe sont présents
            if (empty($data['email']) || empty($data['password'])) {
                error_log("Missing Login Credentials");
                // On ne renvoie pas les données reçues : le mot de passe
                // finirait dans la console et les outils réseau du navigateur.
                return $this->jsonResponse($response, [
                    'error' => 'Missing email or password'
                ], 400);
            }

            //  Retrieve user by email
            //  Récupère l'utilisateur à partir de son email
            $user = $this->userModel->findByEmail($data['email']);

            if (!$user) {
                // No user found
                // Aucun utilisateur trouvé
                error_log("User not found: " . $data['email']);
                return $this->jsonResponse($response, [
                    'error' => 'User not found',
                    'email' => $data['email']
                ], 404);
            }

            //Validate password
            //Vérifie le mot de passe
            if (!password_verify($data['password'], $user['password'])) {
                error_log("Invalid password for email: " . $data['email']);
                return $this->jsonResponse($response, [
                    'error' => 'Invalid credentials',
                    'fr' => 'Identifiants invalides'
                ], 401);
            }

            // La suspension est annoncée APRÈS le mot de passe : seul le
            // titulaire du compte apprend qu'il est suspendu, et il a droit à
            // la raison et à la marche à suivre. Avant, la réponse disait à
            // n'importe qui, sans mot de passe, qu'un compte existait.
            // EN: suspension is disclosed only after a correct password, with
            // the reason and the steps to follow.
            if (!empty($user['suspended'])) {
                error_log("Login attempt by suspended user id " . $user['id']);
                return $this->jsonResponse($response, [
                    'error' => self::MESSAGE_SUSPENSION,
                    'suspended' => true
                ], 403);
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

            // Successful login response
            // Réponse de connexion réussie
            return $this->jsonResponse($response, [
                'message' => 'Login successful',
                'fr' => 'Connexion réussie',
                'user' => $_SESSION['user']
            ]);
        } catch (PDOException $e) {
            // Le détail reste dans le journal du serveur : il révèle tables et
            // requêtes. Pas de trace : elle contiendrait l'email.
            error_log("Login Database Error: " . $e->getMessage());

            return $this->jsonResponse($response, ['error' => 'Connexion impossible pour le moment. Réessayez plus tard.'], 500);
        }
    }

    // Existing jsonResponse method...

    /**
     * User logout
     * Déconnexion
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
        return $this->jsonResponse($response, ['message' => 'Déconnexion réussie / Logout successful']);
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
