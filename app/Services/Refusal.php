<?php

namespace App\Services;

/**
 * Une demande refusée par une règle métier (solde trop bas, trajet complet…).
 *
 * Son message est écrit pour l'utilisateur et peut s'afficher tel quel, au
 * contraire d'une PDOException qui décrit la base. Le contrôleur sait ainsi
 * quoi montrer et quoi garder dans le journal. Le code est un statut HTTP.
 *
 * EN: a request refused by a business rule. The message is safe to show to the
 * user, unlike a PDOException. The code is an HTTP status.
 */
class Refusal extends \RuntimeException
{
    public function __construct(string $message, int $httpStatus = 409)
    {
        parent::__construct($message, $httpStatus);
    }
}
