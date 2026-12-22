<?php

namespace App\Services;

use App\Models\CreditMovement;
use App\Models\User;
use App\Models\Vehicle;
use PDO;

/**
 * Ce qui arrive à un compte : son ouverture et les crédits qu'il reçoit.
 *
 * EN: account opening and the credits an account receives.
 */
class AccountService
{
    /** Rôles qui voyagent, donc qui ont des crédits. */
    private const TRAVELLER_ROLES = ['user', 'driver'];

    private User $users;
    private Vehicle $vehicles;
    private CreditMovement $movements;

    public function __construct(private PDO $db)
    {
        $this->users = new User($db);
        $this->vehicles = new Vehicle($db);
        $this->movements = new CreditMovement($db);
    }

    /**
     * Ouvre un compte : la ligne du compte, son véhicule s'il conduit, et ses
     * crédits d'inscription. Tous les chemins de création passent par ici
     * (/register, /register-driver, employé créé par l'admin).
     *
     * Une seule transaction : avant, un véhicule refusé (plaque déjà prise)
     * laissait un conducteur sans voiture, dont l'email était bloqué.
     *
     * EN: opens an account in one transaction: user row, vehicle, sign-up
     * credits. Every account creation goes through here.
     *
     * @param array      $user    name, email, password (déjà haché), role, phone_number
     * @param array|null $vehicle make, model, year, plate, seats, energy_type
     */
    public function register(array $user, ?array $vehicle = null): int
    {
        return Transaction::run($this->db, function () use ($user, $vehicle): int {
            $userId = $this->users->createUser($user);

            if ($vehicle !== null) {
                $this->vehicles->create(['driver_id' => $userId] + $vehicle);
            }

            // Un employé ou un admin ne voyage pas : ni crédits, ni mouvement.
            if (in_array($user['role'], self::TRAVELLER_ROLES, true)) {
                $this->movements->record($userId, 'signup', CreditRules::SIGNUP_CREDITS);
            }

            return $userId;
        });
    }
}
