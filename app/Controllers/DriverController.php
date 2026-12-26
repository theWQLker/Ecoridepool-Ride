<?php

namespace App\Controllers;

use App\Services\AccountRules;
use App\Services\AccountService;
use App\Services\Refusal;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use PDOException;

class DriverController
{
    private $db;
    protected $view;

    public function __construct(ContainerInterface $container)
    {
        // Stocke les objets partagés comme la base de données et le moteur de vue
        // Store shared objects like DB and view engine
        $this->db = $container->get('db');
        $this->view = $container->get('view');
    }

    /**
     * Inscription directe comme conducteur, avec engagement et véhicule. Le compte
     * conduit tout de suite : seul un compte passager existant passe par la
     * demande à un employé.
     * EN: direct driver sign-up, effective at once, with commitment and vehicle.
     */
    public function registerDriver(Request $request, Response $response): Response
    {
        $data = json_decode((string) $request->getBody(), true);
        $data = is_array($data) ? $data : [];

        try {
            (new AccountService($this->db))->register(AccountRules::check($data) + [
                'role' => 'driver',
                // Contrôlé par AccountService::register, comme le véhicule. Cette
                // route ne demande pas l'énergie : inconnue, donc sans bonus.
                'driver_commitment' => $data['driver_commitment'] ?? null
            ], $data);

            return $this->jsonResponse($response, ['message' => 'Conducteur enregistré avec succès / Driver registered successfully'], 201);
        } catch (Refusal $refusal) {
            return $this->jsonResponse($response, ['error' => $refusal->getMessage()], $refusal->getCode());
        } catch (PDOException $e) {
            // La saisie est déjà contrôlée : c'est la base qui a un problème. Le
            // détail SQL reste dans le journal.
            error_log('registerDriver : ' . $e->getMessage());
            return $this->jsonResponse($response, ['error' => 'Inscription impossible pour le moment. Réessayez plus tard.'], 500);
        }
    }

    /**
     * Réponse JSON générique
     * Generic JSON response helper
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
