<?php

namespace App\Models;

use PDO;

class Vehicle
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Créer un véhicule pour un conducteur
     * Create a vehicle for a driver
     */
    public function create(array $data): bool
    {
        $stmt = $this->db->prepare("
            INSERT INTO vehicles (driver_id, make, model, year, plate, seats, energy_type) 
            VALUES (:driver_id, :make, :model, :year, :plate, :seats, :energy_type)
        ");
        return $stmt->execute([
            'driver_id'   => $data['driver_id'],
            'make'        => $data['make'],
            'model'       => $data['model'],
            'year'        => $data['year'],
            'plate'       => $data['plate'],
            'seats'       => $data['seats'],
            'energy_type' => $data['energy_type']
        ]);
    }

    /**
     * Tous les véhicules d'un conducteur : le sujet lui en permet plusieurs.
     * EN: every vehicle of a driver.
     */
    public function findAllByDriver(int $driverId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM vehicles WHERE driver_id = ? ORDER BY id');
        $stmt->execute([$driverId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Ce véhicule est-il à ce conducteur ?
     * EN: does this vehicle belong to this driver?
     */
    public function belongsTo(int $id, int $driverId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM vehicles WHERE id = ? AND driver_id = ?');
        $stmt->execute([$id, $driverId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Supprimer un véhicule par son ID
     * Delete a vehicle by ID
     */
    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare("DELETE FROM vehicles WHERE id = :id");
        return $stmt->execute(['id' => $id]);
    }

    /**
     * Mettre à jour les informations d'un véhicule
     * Update vehicle information
     */
    public function update(int $id, array $data): bool
    {
        $stmt = $this->db->prepare("
            UPDATE vehicles 
            SET make = :make, model = :model, year = :year, plate = :plate, seats = :seats, energy_type = :energy_type 
            WHERE id = :id
        ");
        return $stmt->execute([
            'make'        => $data['make'],
            'model'       => $data['model'],
            'year'        => $data['year'],
            'plate'       => $data['plate'],
            'seats'       => $data['seats'],
            'energy_type' => $data['energy_type'],
            'id'          => $id
        ]);
    }
}
