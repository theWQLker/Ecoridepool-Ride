<?php

namespace App\Services;

use PDO;

/**
 * Tout ou rien : les écritures faites dans $work sont toutes gardées, ou aucune.
 *
 * Une seule écriture de begin / commit / rollBack, pour qu'aucun service ne
 * puisse oublier le rollBack sur un de ses chemins d'erreur.
 *
 * EN: runs $work in a transaction. Any exception rolls everything back, then
 * goes up to the caller.
 */
final class Transaction
{
    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    public static function run(PDO $db, callable $work): mixed
    {
        // READ COMMITTED, pour cette transaction seulement : chaque lecture voit
        // le dernier état validé, et seules les lignes lues sont verrouillées.
        // Le réglage par défaut de MySQL verrouille aussi l'espace entre les
        // lignes : clôturer un trajet bloquait les réservations d'un autre, et
        // MySQL en annulait une (erreur 1213, interblocage).
        // EN: READ COMMITTED avoids gap locks, which caused deadlocks between
        // closing one carpool and booking another.
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();

        try {
            $result = $work();
            $db->commit();

            return $result;
        } catch (\Throwable $e) {
            // Si la connexion est tombée, la base a déjà tout annulé : rappeler
            // rollBack() lèverait une autre erreur et cacherait la première.
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }
    }
}
