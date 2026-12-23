<?php

namespace Tests;

use App\Services\Database;
use PDO;

/**
 * La base des tests, et la sécurité qui l'accompagne.
 * EN: the test database and its safety guard.
 */
final class TestDatabase
{
    /** Le seul nom accepté. Ni la base locale ni celle en ligne ne s'appellent ainsi. */
    public const NAME = 'ecoridepool_test';

    private static ?PDO $pdo = null;

    /**
     * Les tests créent des comptes et des trajets : lancés sur une autre base, ils
     * la saliraient. Le nom doit être exactement celui de la base de test.
     * EN: tests write data, so any other database name stops the run.
     */
    public static function refuseAnyOtherDatabase(string $name): void
    {
        if ($name !== self::NAME) {
            throw new \RuntimeException(
                'Tests arrêtés : DB_NAME doit valoir « ' . self::NAME . ' ». Commande à utiliser : '
                . 'docker compose -f compose.test.yaml run --rm --build tests'
            );
        }
    }

    /** Une seule connexion pour tous les tests. EN: one shared connection. */
    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $pdo = (new Database())->pdo();
            // On demande aussi son nom à la base elle-même.
            self::refuseAnyOtherDatabase((string) $pdo->query('SELECT DATABASE()')->fetchColumn());
            self::$pdo = $pdo;
        }

        return self::$pdo;
    }
}
