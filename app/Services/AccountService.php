<?php

namespace App\Services;

use App\Models\Carpool;
use App\Models\CreditMovement;
use App\Models\User;
use App\Models\Vehicle;
use PDO;

/**
 * Ce qui arrive à un compte : son ouverture, les crédits qu'il reçoit et le
 * changement de rôle par un admin. Un passager qui veut conduire passe par
 * DriverApplicationService.
 *
 * EN: account opening, credits received, and role changes by an admin.
 */
class AccountService
{
    /**
     * Rôles qui voyagent, donc qui ont des crédits et peuvent réserver.
     * « driver » veut dire : conducteur, qui peut aussi réserver chez un autre.
     * EN: roles that travel. A driver is also a passenger on other trips.
     */
    private const TRAVELLER_ROLES = ['user', 'driver'];

    /**
     * Rôles qu'un admin peut donner. Pas « driver » : un passager devient
     * conducteur quand un employé accepte sa demande.
     * EN: roles an admin may grant. "driver" needs an approved application.
     */
    private const ROLES_GIVEN_BY_ADMIN = ['user', 'employee', 'admin'];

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
     * Ouvre un compte : la ligne du compte, son permis et son véhicule s'il
     * conduit, et ses crédits d'inscription. Tous les chemins de création passent par ici
     * (/register, /register-driver, employé créé par l'admin).
     *
     * Une seule transaction : avant, un véhicule refusé (plaque déjà prise)
     * laissait un conducteur sans voiture, dont l'email était bloqué.
     *
     * EN: opens an account in one transaction: user row, licence, vehicle,
     * sign-up credits. Every account creation goes through here.
     *
     * @param array      $user    name, email, password (déjà haché), role,
     *                            phone_number, license_number pour un conducteur
     * @param array|null $vehicle make, model, year, plate, seats, energy_type
     * @throws Refusal permis ou véhicule incorrect, email ou plaque déjà pris
     */
    public function register(array $user, ?array $vehicle = null): int
    {
        $user['license_number'] = $user['role'] === 'driver'
            ? self::checkLicense($user['license_number'] ?? null)
            : null;
        if ($vehicle !== null) {
            $vehicle = VehicleService::check($vehicle);
        }

        return Transaction::run($this->db, function () use ($user, $vehicle): int {
            try {
                $userId = $this->users->createUser($user);
            } catch (\PDOException $e) {
                // 1062 : l'email est unique dans la base.
                if (($e->errorInfo[1] ?? null) === 1062) {
                    throw new Refusal('Inscription refusée : cet email est déjà utilisé.');
                }
                throw $e;
            }

            if ($vehicle !== null) {
                (new VehicleService($this->db))->save($userId, $vehicle);
            }

            // Un employé ou un admin ne voyage pas : ni crédits, ni mouvement.
            if (self::travels($user['role'])) {
                $this->movements->record($userId, 'signup', CreditRules::SIGNUP_CREDITS);
            }

            return $userId;
        });
    }

    /**
     * Contrôle un numéro de permis et le met en majuscules.
     *
     * Le format change selon l'année et le pays : on vérifie une forme
     * plausible, pas que le permis existe.
     * EN: checks the licence number looks plausible, not that it exists.
     *
     * @throws Refusal
     */
    public static function checkLicense(mixed $value): string
    {
        $license = is_string($value) ? strtoupper(trim($value)) : '';
        if (!preg_match('/^[A-Z0-9]{5,20}$/D', $license)) {
            throw new Refusal('Permis refusé : le numéro a de 5 à 20 lettres ou chiffres, sans espace.', 400);
        }

        return $license;
    }

    /**
     * Un admin change un rôle, ou corrige le permis d'un conducteur.
     *
     * Quitter le rôle conducteur efface le permis et les véhicules : ils seront
     * déclarés de nouveau dans une demande. Impossible dès qu'un trajet existe,
     * il resterait sans conducteur. Le compte est verrouillé avant la question :
     * publier un trajet l'attend, à cause de la clé étrangère. Si une
     * publication passait quand même entre les deux, son véhicule n'existerait
     * plus et la base la refuserait.
     *
     * EN: an admin changes a role, or corrects a driver's licence number.
     * Leaving the driver role is refused once the account has published a trip.
     *
     * @throws Refusal
     */
    public function changeRole(int $userId, mixed $role, mixed $license): void
    {
        if ($role !== 'driver' && !in_array($role, self::ROLES_GIVEN_BY_ADMIN, true)) {
            throw new Refusal('Rôle inconnu.', 400);
        }

        Transaction::run($this->db, function () use ($userId, $role, $license): void {
            $account = $this->users->lockStatus($userId);
            if ($account === null) {
                throw new Refusal('Compte introuvable.', 404);
            }

            if ($role === 'driver') {
                if ($account['role'] !== 'driver') {
                    throw new Refusal(
                        "Changement refusé : un passager devient conducteur quand un employé accepte sa demande, envoyée depuis son profil."
                    );
                }
                $this->users->setRole($userId, 'driver', self::checkLicense($license));
                return;
            }

            if ($account['role'] === 'driver') {
                if ((new Carpool($this->db))->existsForDriver($userId)) {
                    throw new Refusal('Changement refusé : ce conducteur a des trajets. Vous pouvez suspendre le compte.');
                }
                $this->vehicles->deleteAllByDriver($userId);
            }
            $this->users->setRole($userId, $role, null);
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
