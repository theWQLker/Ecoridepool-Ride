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
     * Un véhicule de ce conducteur, ou null s'il n'est pas à lui.
     * EN: this driver's own vehicle, or null.
     */
    public function findOwn(int $id, int $driverId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM vehicles WHERE id = ? AND driver_id = ?');
        $stmt->execute([$id, $driverId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Cette plaque est-elle déjà enregistrée ?
     * EN: is this plate already registered?
     */
    public function plateExists(string $plate): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM vehicles WHERE plate = ?');
        $stmt->execute([$plate]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Supprime les véhicules d'un compte qui ne conduit plus. Refusé par la clé
     * étrangère si l'un d'eux a servi à un trajet.
     * EN: deletes every vehicle of an account that no longer drives.
     */
    public function deleteAllByDriver(int $driverId): void
    {
        $this->db->prepare('DELETE FROM vehicles WHERE driver_id = ?')->execute([$driverId]);
    }

    /**
     * Supprime un véhicule de ce conducteur. Le propriétaire est dans la
     * requête : changer l'id dans l'URL ne supprime pas la voiture d'un autre.
     * EN: deletes a driver's own vehicle; false if it is not theirs.
     */
    public function delete(int $id, int $driverId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM vehicles WHERE id = ? AND driver_id = ?');
        $stmt->execute([$id, $driverId]);

        return $stmt->rowCount() === 1;
    }
}
