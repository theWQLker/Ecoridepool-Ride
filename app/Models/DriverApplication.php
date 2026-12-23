<?php

namespace App\Models;

use PDO;

/**
 * Les demandes d'un compte passager pour conduire (table driver_applications).
 * EN: applications sent by passenger accounts to become drivers.
 */
class DriverApplication
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Enregistre une demande en attente. La base refuse la deuxième (erreur 1062).
     * EN: stores a pending application; a second one violates a unique key.
     *
     * @param array $vehicle Véhicule déjà contrôlé par VehicleService.
     */
    public function create(int $userId, string $licenseNumber, array $vehicle): void
    {
        $this->db->prepare('
            INSERT INTO driver_applications
                   (user_id, license_number, make, model, year, plate, energy_type, seats)
            VALUES (:user_id, :license_number, :make, :model, :year, :plate, :energy_type, :seats)
        ')->execute(['user_id' => $userId, 'license_number' => $licenseNumber] + $vehicle);
    }

    /** EN: one application, read without a lock. */
    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM driver_applications WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** EN: reads the application and locks it until the transaction ends. */
    public function lock(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM driver_applications WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Écrit la décision et efface le numéro de permis : accepté, il est dans le
     * compte ; refusé, il ne sert plus à rien.
     * EN: records the decision and erases the licence number.
     *
     * @param string|null $reason Motif d'un refus, null pour un accord.
     */
    public function decide(int $id, string $status, int $employeeId, ?string $reason = null): void
    {
        $this->db->prepare('
            UPDATE driver_applications
               SET status = ?, license_number = NULL, decided_by = ?, decided_at = NOW(), decision_reason = ?
             WHERE id = ?
        ')->execute([$status, $employeeId, $reason, $id]);
    }

    /**
     * La demande à montrer à son auteur : celle en attente, sinon la dernière.
     * Sans le numéro de permis, que la page n'affiche pas.
     * EN: the applicant's pending application, or the latest one.
     */
    public function latestFor(int $userId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT make, model, year, plate, status, created_at, decided_at, decision_reason
              FROM driver_applications
             WHERE user_id = ?
             ORDER BY (status = 'pending') DESC, created_at DESC, id DESC
             LIMIT 1
        ");
        $stmt->execute([$userId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Les demandes qui attendent un employé, la plus ancienne d'abord. Seule
     * lecture qui donne le numéro de permis : c'est ce que l'employé vérifie.
     * EN: pending applications; the only listing that returns licence numbers.
     */
    public function findPending(): array
    {
        return $this->db->query("
            SELECT a.id, a.license_number, a.make, a.model, a.year, a.plate, a.energy_type, a.seats, a.created_at,
                   u.name, u.email, u.role, u.suspended,
                   EXISTS (SELECT 1 FROM vehicles v WHERE v.plate = a.plate) AS plate_taken
              FROM driver_applications a
              JOIN users u ON u.id = a.user_id
             WHERE a.status = 'pending'
             ORDER BY a.created_at, a.id
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** EN: past decisions, without licence numbers, latest first. */
    public function findDecided(): array
    {
        return $this->db->query("
            SELECT a.id, a.make, a.model, a.year, a.plate, a.status, a.decided_at, a.decision_reason,
                   u.name, e.name AS decided_by_name
              FROM driver_applications a
              JOIN users u ON u.id = a.user_id
              JOIN users e ON e.id = a.decided_by
             WHERE a.status <> 'pending'
             ORDER BY a.decided_at DESC, a.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
}
