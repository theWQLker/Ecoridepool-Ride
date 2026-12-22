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
