<?php

namespace App\Models;

use App\Services\Refusal;
use PDO;

/**
 * Table `credit_movements` : une ligne par crédit reçu ou dépensé.
 *
 * C'est le seul endroit de l'application qui modifie users.credits. Le solde
 * et son historique bougent ensemble, donc le solde est toujours la somme des
 * mouvements.
 *
 * EN: the only place that changes users.credits. Balance and history always
 * move together.
 */
class CreditMovement
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * Change le solde d'un compte et écrit la ligne qui l'explique.
     * À appeler dans une transaction : ce sont deux écritures.
     *
     * EN: changes a balance and records why. Must run inside a transaction.
     *
     * @param int $amount Positif pour un crédit reçu, négatif pour un débit.
     */
    public function record(int $userId, string $type, int $amount, ?int $rideRequestId = null): void
    {
        // La condition est dans l'UPDATE : le solde ne peut pas passer sous
        // zéro, même si l'appelant a oublié de le vérifier.
        // CAST : credits est UNSIGNED, un résultat négatif serait une erreur SQL
        // au lieu d'une simple condition fausse.
        $stmt = $this->db->prepare('
            UPDATE users
               SET credits = CAST(credits AS SIGNED) + :amount
             WHERE id = :id
               AND CAST(credits AS SIGNED) + :amount_check >= 0
        ');
        $stmt->execute(['amount' => $amount, 'amount_check' => $amount, 'id' => $userId]);

        if ($stmt->rowCount() === 0) {
            throw new Refusal('Votre solde est insuffisant.');
        }

        $this->insert($userId, $type, $amount, $rideRequestId);
    }

    /**
     * Mouvement de la plateforme : commission reçue ou bonus rendu. Elle n'a
     * pas de compte, donc pas de solde à changer (user_id NULL).
     * EN: platform movement. No account, so no balance to update.
     */
    public function recordForPlatform(string $type, int $amount, int $rideRequestId): void
    {
        $this->insert(null, $type, $amount, $rideRequestId);
    }

    /**
     * Historique d'un compte, le plus récent en premier, avec le trajet
     * concerné quand il y en a un.
     * EN: account history, latest first, with the related trip if any.
     */
    public function historyOf(int $userId): array
    {
        $stmt = $this->db->prepare('
            SELECT m.type, m.amount, m.created_at, r.pickup_location, r.dropoff_location
              FROM credit_movements m
              LEFT JOIN ride_requests r ON r.id = m.ride_request_id
             WHERE m.user_id = ?
             ORDER BY m.created_at DESC, m.id DESC
        ');
        $stmt->execute([$userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function insert(?int $userId, string $type, int $amount, ?int $rideRequestId): void
    {
        $this->db->prepare('
            INSERT INTO credit_movements (user_id, ride_request_id, type, amount)
            VALUES (?, ?, ?, ?)
        ')->execute([$userId, $rideRequestId, $type, $amount]);
    }
}
