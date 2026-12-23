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
     * Le conducteur a-t-il déjà reçu le gain de cette réservation ?
     * EN: has the driver already been paid for this booking?
     */
    public function isPaid(int $rideRequestId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM credit_movements WHERE ride_request_id = ? AND type = 'earning' LIMIT 1");
        $stmt->execute([$rideRequestId]);

        return $stmt->fetchColumn() !== false;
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

    /**
     * Totaux de la plateforme, lus dans les mouvements : ce qui a été payé, pas
     * un calcul refait à partir du nombre de trajets.
     *
     * Les crédits offerts et rechargés sont à part : ils sont chez les
     * utilisateurs, la plateforme ne les a pas gagnés.
     *
     * EN: platform totals. Gifts and top-ups are not platform income.
     *
     * @return array{commissions: int, bonus: int, net: int, offered: int, topped_up: int}
     */
    public function platformTotals(): array
    {
        $row = $this->db->query("
            SELECT SUM(CASE WHEN type = 'commission' THEN amount ELSE 0 END)                     AS commissions,
                   SUM(CASE WHEN type = 'eco_bonus' AND user_id IS NULL THEN -amount ELSE 0 END) AS bonus,
                   SUM(CASE WHEN user_id IS NULL THEN amount ELSE 0 END)                         AS net,
                   SUM(CASE WHEN type IN ('signup', 'free_km') THEN amount ELSE 0 END)           AS offered,
                   SUM(CASE WHEN type = 'topup' THEN amount ELSE 0 END)                          AS topped_up
              FROM credit_movements
        ")->fetch(PDO::FETCH_ASSOC);

        // Sur une base vide, SUM donne NULL : intval le ramène à 0.
        return array_map('intval', $row);
    }

    /**
     * Total par jour d'un type de mouvement. Le jour est celui du paiement,
     * quand le passager valide ou qu'un employé décide, et non celui du trajet.
     * EN: daily total of one movement type, by payment day.
     *
     * @return array<array{date: string, total: int}>
     */
    public function totalPerDay(string $type): array
    {
        $stmt = $this->db->prepare('
            SELECT DATE(created_at) AS date, SUM(amount) AS total
              FROM credit_movements
             WHERE type = ?
             GROUP BY DATE(created_at)
             ORDER BY date
        ');
        $stmt->execute([$type]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Bonus éco rendus par la plateforme, par jour. Le bonus est écrit deux fois, reçu
     * par le passager et rendu par la plateforme : on ne lit que la deuxième ligne.
     * EN: eco bonuses given back by the platform, per day.
     *
     * @return array<array{date: string, total: int}>
     */
    public function bonusPerDay(): array
    {
        return $this->db->query("
            SELECT DATE(created_at) AS date, -SUM(amount) AS total
              FROM credit_movements
             WHERE type = 'eco_bonus' AND user_id IS NULL
             GROUP BY DATE(created_at)
             ORDER BY date
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Efface le crédit d'inscription d'un compte, seulement avant de supprimer ce
     * compte. L'appelant tient la transaction.
     * EN: removes the sign-up credit, only right before deleting the account.
     */
    public function deleteSignup(int $userId): void
    {
        $this->db->prepare("DELETE FROM credit_movements WHERE user_id = ? AND type = 'signup'")
            ->execute([$userId]);
    }

    private function insert(?int $userId, string $type, int $amount, ?int $rideRequestId): void
    {
        $this->db->prepare('
            INSERT INTO credit_movements (user_id, ride_request_id, type, amount)
            VALUES (?, ?, ?, ?)
        ')->execute([$userId, $rideRequestId, $type, $amount]);
    }
}
