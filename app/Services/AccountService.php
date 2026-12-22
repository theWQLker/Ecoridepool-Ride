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
     * @throws Refusal véhicule incorrect
     */
    public function register(array $user, ?array $vehicle = null): int
    {
        if ($vehicle !== null) {
            $vehicle = VehicleService::check($vehicle);
        }

        return Transaction::run($this->db, function () use ($user, $vehicle): int {
            $userId = $this->users->createUser($user);

            if ($vehicle !== null) {
                $this->vehicles->create(['driver_id' => $userId] + $vehicle);
            }

            // Un employé ou un admin ne voyage pas : ni crédits, ni mouvement.
            if (self::travels($user['role'])) {
                $this->movements->record($userId, 'signup', CreditRules::SIGNUP_CREDITS);
            }

            return $userId;
        });
    }

    /**
     * Active les kilomètres offerts, une seule fois par compte.
     *
     * Pas de « déjà activé ? » avant d'écrire : deux clics simultanés liraient
     * « non » tous les deux. L'unicité (compte, cadeau) de la base décide, et
     * la transaction reprend les 80 crédits au deuxième.
     *
     * EN: grants the free kilometres once. The database unique key decides, so
     * two simultaneous clicks cannot both succeed.
     *
     * @throws Refusal
     */
    public function activateFreeKm(int $userId, string $role): void
    {
        $this->requireTraveller($role);

        try {
            Transaction::run($this->db, function () use ($userId): void {
                $this->movements->record($userId, 'free_km', CreditRules::FREE_KM_CREDITS);
            });
        } catch (\PDOException $e) {
            // 1062 : la ligne « free_km » de ce compte existe déjà.
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new Refusal('Vos kilomètres offerts sont déjà activés.');
            }
            throw $e;
        }
    }

    /**
     * Recharge simulée : aucun paiement, aucune donnée bancaire. En vrai, le
     * compte serait crédité après la confirmation du prestataire de paiement.
     * EN: simulated top-up, no payment involved.
     *
     * @throws Refusal
     */
    public function topUp(int $userId, string $role, int $amount): void
    {
        $this->requireTraveller($role);

        if (!CreditRules::isTopUpAllowed($amount)) {
            throw new Refusal(
                'Montant refusé. Choisissez ' . implode(', ', CreditRules::TOP_UP_AMOUNTS) . ' crédits.',
                400
            );
        }

        Transaction::run($this->db, function () use ($userId, $amount): void {
            $this->movements->record($userId, 'topup', $amount);
        });
    }

    /**
     * Ce rôle a-t-il des crédits ? EN: does this role hold credits?
     */
    public static function travels(string $role): bool
    {
        return in_array($role, self::TRAVELLER_ROLES, true);
    }

    private function requireTraveller(string $role): void
    {
        if (!self::travels($role)) {
            throw new Refusal('Un compte employé ou administrateur ne reçoit pas de crédits.', 403);
        }
    }
}
