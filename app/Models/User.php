<?php

namespace App\Models;

use PDO;

class User
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * Find a user by email
     * Trouver un utilisateur par e-mail
     */
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE email = :email");
        $stmt->execute(['email' => $email]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Un compte par son id, sans le hash du mot de passe : aucune page n'en a
     * besoin.
     * EN: one account by id, without the password hash.
     */
    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT id, name, email, role, credits, driver_rating FROM users WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Recalcule la note d'un conducteur : la moyenne de ses avis approuvés.
     * Sans avis, AVG donne NULL, et la page affiche « pas encore de note ».
     * EN: recomputes a driver's rating from approved reviews (NULL if none).
     */
    public function refreshRating(int $driverId): void
    {
        $this->db->prepare("
            UPDATE users
               SET driver_rating = (SELECT AVG(rating) FROM ride_reviews
                                     WHERE target_id = ? AND status = 'approved')
             WHERE id = ?
        ")->execute([$driverId, $driverId]);
    }

    /**
     * Lit le solde et verrouille le compte jusqu'à la fin de la transaction :
     * deux réservations du même passager sur deux trajets passent l'une après
     * l'autre et ne comptent pas deux fois les mêmes crédits.
     * EN: reads the balance and locks the account until the transaction ends.
     */
    public function lockBalance(int $id): int
    {
        $stmt = $this->db->prepare('SELECT credits FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Créer un compte, avec un solde de 0. Les crédits d'inscription arrivent
     * ensuite par un mouvement (AccountService::register) : écrits ici, ils
     * n'auraient aucune ligne d'historique.
     *
     * EN: creates an account with no credits and returns its id. Sign-up
     * credits come from a recorded movement, not from this insert.
     */
    public function createUser(array $data): int
    {
        $stmt = $this->db->prepare("INSERT INTO users (name, email, password, role, phone_number, credits)
                                     VALUES (:name, :email, :password, :role, :phone_number, 0)");
        $stmt->execute([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'],
            'phone_number' => $data['phone_number'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Update user profile (email, name, password...)
     * Mettre à jour le profil utilisateur (email, name, mot de passe...)
     */
    public function updateProfile(int $id, array $data): bool
    {
        $stmt = $this->db->prepare("UPDATE users SET email = :email, name = :name, password = :password WHERE id = :id");
        return $stmt->execute([
            'email' => $data['email'],
            'name' => $data['name'],
            'password' => $data['password'],
            'id' => $id
        ]);
    }

    /**
     * Get all users (for admin panel)
     * Récupérer tous les utilisateurs (pour le panneau admin)
     */
    public function getAllUsers(): array
    {
        $stmt = $this->db->query("SELECT * FROM users ORDER BY id DESC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Delete a user by ID
     * Supprimer un utilisateur par ID
     */
    public function deleteUser(int $id): bool
    {
        $stmt = $this->db->prepare("DELETE FROM users WHERE id = :id");
        return $stmt->execute(['id' => $id]);
    }
}
