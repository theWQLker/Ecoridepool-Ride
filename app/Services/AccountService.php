<?php

namespace App\Services;

use App\Models\Carpool;
use App\Models\CreditMovement;
use App\Models\User;
use App\Models\Vehicle;
use PDO;

/**
 * Ce qui arrive à un compte : son ouverture, les crédits qu'il reçoit, et ce qu'un
 * admin en fait (rôle, suspension, suppression). Un passager qui veut conduire passe par
 * DriverApplicationService.
 *
 * EN: account opening, credits received, and what an admin may do to an account.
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
     * Un admin ne change pas son propre rôle : le dernier admin pourrait sinon fermer
     * l'administration à tout le monde. EN: admins cannot change their own role.
     *
     * @throws Refusal
     */
    public function changeRole(int $userId, mixed $role, int $adminId): void
    {
        if ($userId === $adminId) {
            throw new Refusal('Changement refusé : un administrateur ne change pas son propre rôle.', 403);
        }
        if ($role !== 'driver' && !in_array($role, self::ROLES_GIVEN_BY_ADMIN, true)) {
            throw new Refusal('Rôle inconnu.', 400);
        }

        Transaction::run($this->db, function () use ($userId, $role): void {
            $account = $this->requireAccount($userId);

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
     * Suspend ou réactive un compte. L'effet est immédiat : RoleMiddleware relit la
     * suspension en base à chaque requête, la session ouverte ne sert plus à rien.
     *
     * Un admin ne se suspend pas et ne suspend pas un autre admin : sinon un seul compte
     * admin volé pourrait verrouiller tous les autres.
     *
     * EN: suspends or reactivates an account, at once. Admins cannot be suspended.
     *
     * @throws Refusal
     */
    public function setSuspended(int $userId, bool $suspended): void
    {
        Transaction::run($this->db, function () use ($userId, $suspended): void {
            if ($this->requireAccount($userId)['role'] === 'admin') {
                throw new Refusal('Un compte administrateur ne peut pas être suspendu.', 403);
            }
            $this->users->setSuspended($userId, $suspended);
        });
    }

    /**
     * Supprime un compte sans historique. Un compte qui a voyagé, publié, noté, décidé
     * ou bougé des crédits est refusé : l'effacer ferait disparaître les trajets et les
     * paiements des autres. L'admin le suspend à la place.
     *
     * Pas de vérification avant : les clés étrangères décident. Un trajet ou un avis
     * suffit à refuser, même s'il arrive au dernier moment.
     *
     * EN: deletes an account with no history. Foreign keys decide, so nothing can slip
     * in between a check and the delete.
     *
     * @throws Refusal
     */
    public function delete(int $userId): void
    {
        try {
            Transaction::run($this->db, function () use ($userId): void {
                // Même raison que pour la suspension.
                if ($this->requireAccount($userId)['role'] === 'admin') {
                    throw new Refusal('Un compte administrateur ne peut pas être supprimé.', 403);
                }
                // Chaque compte a un crédit d'inscription : ce n'est pas un historique.
                // Si la suppression est refusée, il revient avec le rollBack.
                $this->movements->deleteSignup($userId);
                $this->users->deleteUser($userId);
            });
        } catch (\PDOException $e) {
            // 1451 : une autre table cite encore ce compte.
            if (($e->errorInfo[1] ?? null) === 1451) {
                throw new Refusal(
                    'Suppression refusée : ce compte a un historique (trajets, réservations, avis, crédits ou décisions). '
                    . 'Vous pouvez le suspendre.'
                );
            }
            throw $e;
        }
    }

    /**
     * Lit et verrouille un compte, ou refuse. EN: locks an account, or 404.
     *
     * @throws Refusal
     */
    private function requireAccount(int $userId): array
    {
        return $this->users->lockStatus($userId) ?? throw new Refusal('Compte introuvable.', 404);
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
