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
     * Find a user by email, for login only: this is the one read that returns
     * the password hash.
     * Trouver un utilisateur par e-mail, pour la connexion.
     */
    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare('SELECT id, name, email, password, role, suspended FROM users WHERE email = :email');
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
     * Lit le rôle et la suspension, et verrouille le compte : ni l'un ni l'autre
     * ne change avant la fin de la transaction.
     * EN: reads role and suspension, and locks the account.
     */
    public function lockStatus(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT role, suspended FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Verrouille plusieurs comptes, toujours du plus petit id au plus grand.
     *
     * Un même compte peut voyager avec un conducteur pendant qu'un autre le
     * paie. Si une action verrouillait « passager puis conducteur » et l'autre
     * l'inverse, chacune attendrait l'autre sans fin (interblocage). L'ordre des
     * id ne dépend pas du rôle : il est le même pour tout le monde.
     * Un par un : l'ordre des verrous est alors sûr, quel que soit le plan choisi
     * par la base.
     *
     * EN: locks several accounts, always by ascending id, so that two actions
     * sharing accounts never wait for each other in a cycle.
     *
     * @param int[] $ids
     * @return array<int, int> Le solde de chaque compte, par id.
     */
    public function lockBalances(array $ids): array
    {
        $ids = array_unique($ids);
        sort($ids);

        $balances = [];
        foreach ($ids as $id) {
            $balances[$id] = $this->lockBalance($id);
        }

        return $balances;
    }

    /**
     * Créer un compte, avec un solde de 0. Les crédits d'inscription arrivent
     * ensuite par un mouvement (AccountService::register) : écrits ici, ils
     * n'auraient aucune ligne d'historique.
     *
     * « committed » : la personne vient de cocher l'engagement du conducteur, la
     * base écrit la date.
     *
     * EN: creates an account with no credits and returns its id. Sign-up
     * credits come from a recorded movement, not from this insert.
     */
    public function createUser(array $data): int
    {
        $stmt = $this->db->prepare("INSERT INTO users (name, email, password, role, phone_number, driver_commitment_at, credits)
                                     VALUES (:name, :email, :password, :role, :phone_number, IF(:committed = 1, NOW(), NULL), 0)");
        $stmt->execute([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => $data['role'],
            'phone_number' => $data['phone_number'] ?? null,
            'committed' => empty($data['committed']) ? 0 : 1,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Un passager devient conducteur, quand un employé accepte sa demande
     * (DriverApplicationService::approve). La condition est dans l'UPDATE : un
     * compte qui n'est plus passager n'est jamais changé.
     *
     * $committedAt est la date de la demande : c'est là que la case a été cochée,
     * pas au moment de l'accord.
     * EN: passenger to driver, when an employee approves. The condition lives in
     * the UPDATE, so no other role is ever changed.
     */
    public function promoteToDriver(int $id, string $committedAt): bool
    {
        $stmt = $this->db->prepare("UPDATE users SET role = 'driver', driver_commitment_at = ? WHERE id = ? AND role = 'user'");
        $stmt->execute([$committedAt, $id]);

        return $stmt->rowCount() === 1;
    }

    /**
     * Écrit le rôle d'un compte. Les règles sont dans
     * AccountService::changeRole, qui tient le verrou.
     * EN: writes the role; the rules live in AccountService.
     */
    public function setRole(int $id, string $role): void
    {
        $this->db->prepare('UPDATE users SET role = ? WHERE id = ?')
            ->execute([$role, $id]);
    }

    /** EN: suspends or reactivates an account; the rules live in AccountService. */
    public function setSuspended(int $id, bool $suspended): void
    {
        $this->db->prepare('UPDATE users SET suspended = ? WHERE id = ?')
            ->execute([$suspended ? 1 : 0, $id]);
    }

    /**
     * Les comptes de la page « Utilisateurs », rangés par rôle puis par nom.
     * EN: accounts for the admin list, by role then name.
     *
     * @param array $criteria Voir UserSearch::$criteria : déjà contrôlés.
     */
    public function search(array $criteria, int $limit): array
    {
        [$where, $values] = self::searchConditions($criteria);
        $stmt = $this->db->prepare("
            SELECT id, name, email, role, suspended
              FROM users
             WHERE $where
             ORDER BY FIELD(role, 'admin', 'employee', 'driver', 'user'), name, id
             LIMIT $limit
        ");
        $stmt->execute($values);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** EN: how many accounts match the criteria. */
    public function countMatching(array $criteria = []): int
    {
        [$where, $values] = self::searchConditions($criteria);
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM users WHERE $where");
        $stmt->execute($values);

        return (int) $stmt->fetchColumn();
    }

    /** EN: one account for the admin page, without the password hash. */
    public function findForAdmin(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT id, name, email, role, suspended, created_at FROM users WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Le texte cherché passe à part du SQL. « % » et « _ » veulent dire « n'importe
     * quoi » pour LIKE : protégés, ils sont cherchés tels quels.
     * EN: LIKE wildcards typed by the admin are searched literally.
     *
     * @return array{0: string, 1: array}
     */
    private static function searchConditions(array $criteria): array
    {
        $where = '1 = 1';
        $values = [];
        if (isset($criteria['q'])) {
            $where .= ' AND (name LIKE ? OR email LIKE ?)';
            $text = '%' . addcslashes($criteria['q'], '\\%_') . '%';
            array_push($values, $text, $text);
        }
        if (isset($criteria['role'])) {
            $where .= ' AND role = ?';
            $values[] = $criteria['role'];
        }
        if (isset($criteria['suspended'])) {
            $where .= ' AND suspended = 1';
        }

        return [$where, $values];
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
     * Delete a user by ID
     * Supprimer un utilisateur par ID
     */
    public function deleteUser(int $id): bool
    {
        $stmt = $this->db->prepare("DELETE FROM users WHERE id = :id");
        return $stmt->execute(['id' => $id]);
    }
}
