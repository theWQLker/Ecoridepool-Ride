<?php

namespace App\Controllers;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /health : dit si l'application et ses deux bases répondent.
 *
 * Render appelle cette route pour savoir si le service est vivant.
 * 200 = tout répond ; 503 = au moins une base est injoignable, ce qui
 * permet à l'hébergeur (et à nous) de voir la panne sans lire les logs.
 */
class HealthController
{
    private ContainerInterface $container;

    public function __construct(ContainerInterface $container)
    {
        // On garde le conteneur, pas 'db' : demander 'db' ici ouvrirait
        // MySQL et lèverait une exception avant même de pouvoir répondre 503.
        $this->container = $container;
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $mysqlOk = $this->container->get('database')->ping();
        $mongoOk = $this->container->get('prefs')->ping();

        // Seulement « ok » ou « error » : la route est publique et sans
        // authentification, elle ne doit révéler ni message d'exception,
        // ni hôte, ni nom de base.
        $body = [
            'status'  => ($mysqlOk && $mongoOk) ? 'ok' : 'degraded',
            'mysql'   => $mysqlOk ? 'ok' : 'error',
            'mongodb' => $mongoOk ? 'ok' : 'error',
        ];

        $response->getBody()->write(json_encode($body));

        return $response
            ->withHeader('Content-Type', 'application/json')
            // Un état de santé n'a de sens qu'en direct : pas de cache.
            ->withHeader('Cache-Control', 'no-store')
            ->withStatus(($mysqlOk && $mongoOk) ? 200 : 503);
    }
}
