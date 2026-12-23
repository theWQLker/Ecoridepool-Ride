<?php

namespace App\Services;

use App\Models\CreditMovement;
use App\Models\User;
use App\Models\Vehicle;
use PDO;

/**
 * Ce qui arrive à un compte : son ouverture, les crédits qu'il reçoit et le
 * passage de passager à conducteur.
 *
 * EN: account opening, credits received, and passenger to driver.
 */
class AccountService
{
    /**
     * Rôles qui voyagent, donc qui ont des crédits et peuvent réserver.
     * « driver » veut dire : conducteur, qui peut aussi réserver chez un autre.
     * EN: roles that travel. A driver is also a passenger on other trips.
     */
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
     * Un passager devient conducteur : son permis, son rôle et son premier
     * véhicule sont écrits ensemble ou pas du tout. Une plaque déjà prise ne
     * laisse pas un conducteur sans voiture.
     *
     * Le rôle est écrit ici, jamais lu dans le formulaire : ajouter un champ
     * « role=admin » à la requête ne change rien. Aucun crédit n'est offert,
     * ceux de l'inscription ont déjà été reçus.
     *
     * EN: a passenger becomes a driver: licence, role and first vehicle in one
     * transaction. The role is set here, never read from the form.
     *
     * @param array $form Champs du formulaire, tels que reçus.
     * @throws Refusal
     */
    public function becomeDriver(int $userId, array $form): void
    {
        $license = is_string($form['license_number'] ?? null) ? strtoupper(trim($form['license_number'])) : '';
        // Le format change selon l'année et le pays du permis : on vérifie une
        // forme plausible, pas que le permis existe.
        if (!preg_match('/^[A-Z0-9]{5,20}$/D', $license)) {
            throw new Refusal('Permis refusé : le numéro a de 5 à 20 lettres ou chiffres, sans espace.', 400);
        }

        Transaction::run($this->db, function () use ($userId, $license, $form): void {
            if (!$this->users->promoteToDriver($userId, $license)) {
                throw new Refusal('Demande refusée : seul un compte passager peut devenir conducteur.');
            }
            (new VehicleService($this->db))->add($userId, $form);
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
     * Ce rôle voyage-t-il ? EN: does this role travel?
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
