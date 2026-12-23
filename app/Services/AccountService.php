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

    /**
     * L'engagement demandé à toute personne qui veut conduire, mot pour mot dans
     * les deux formulaires.
     * EN: "I certify that I hold a valid driving licence and an insured car."
     */
    public const DRIVER_COMMITMENT = 'Je certifie avoir un permis de conduire valide et une voiture assurée.';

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
     * Ouvre un compte : la ligne du compte, son engagement et son véhicule
     * s'il conduit, et ses crédits d'inscription. Tous les chemins de création passent par ici
     * (/register, /register-driver, employé créé par l'admin).
     *
     * Une seule transaction : avant, un véhicule refusé (plaque déjà prise)
     * laissait un conducteur sans voiture, dont l'email était bloqué.
     *
     * EN: opens an account in one transaction: user row, commitment date, vehicle,
     * sign-up credits. Every account creation goes through here.
     *
     * @param array      $user    name, email, password (déjà haché), role,
     *                            phone_number, driver_commitment pour un conducteur
     * @param array|null $vehicle make, model, year, plate, seats, energy_type
     * @throws Refusal engagement absent, véhicule incorrect, email ou plaque déjà pris
     */
    public function register(array $user, ?array $vehicle = null): int
    {
        $user['committed'] = $user['role'] === 'driver';
        if ($user['committed']) {
            self::requireCommitment($user['driver_commitment'] ?? null);
        }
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
     * La case d'engagement est obligatoire pour conduire. Le navigateur envoie
     * exactement « 1 » quand elle est cochée, et rien sinon : toute autre valeur
     * est refusée, un tableau aussi.
     *
     * Un numéro de permis ne prouverait rien de plus, et serait une donnée
     * personnelle à protéger pour rien.
     *
     * EN: the driver's commitment box is required. Anything but "1" is refused.
     *
     * @throws Refusal
     */
    public static function requireCommitment(mixed $value): void
    {
        if ($value !== '1') {
            throw new Refusal('Demande refusée : cochez la case « ' . self::DRIVER_COMMITMENT . ' »', 400);
        }
    }

    /**
     * Un admin change un rôle.
     *
     * Quitter le rôle conducteur efface les véhicules : ils seront déclarés de
     * nouveau dans une demande. La date de l'engagement reste, il a bien été pris
     * ce jour-là ; une nouvelle demande la remplacera.
     *
     * Impossible dès qu'un trajet existe, il resterait sans conducteur. Le compte
     * est verrouillé avant la question : publier un trajet l'attend, à cause de
     * la clé étrangère. Si une publication passait quand même entre les deux, son
     * véhicule n'existerait plus et la base la refuserait.
     *
     * EN: an admin changes a role.
     * Leaving the driver role is refused once the account has published a trip.
     *
     * @throws Refusal
     */
    public function changeRole(int $userId, mixed $role): void
    {
        if ($role !== 'driver' && !in_array($role, self::ROLES_GIVEN_BY_ADMIN, true)) {
            throw new Refusal('Rôle inconnu.', 400);
        }

        Transaction::run($this->db, function () use ($userId, $role): void {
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
                // Déjà conducteur : rien à changer.
                return;
            }

            if ($account['role'] === 'driver') {
                if ((new Carpool($this->db))->existsForDriver($userId)) {
                    throw new Refusal('Changement refusé : ce conducteur a des trajets. Vous pouvez suspendre le compte.');
                }
                $this->vehicles->deleteAllByDriver($userId);
            }
            $this->users->setRole($userId, $role);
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
