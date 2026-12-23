<?php

namespace App\Services;

use App\Models\DriverApplication;
use App\Models\User;
use App\Models\Vehicle;
use PDO;

/**
 * Un compte passager veut devenir conducteur, un employé accepte ou refuse.
 *
 * L'employé regarde si la voiture, la plaque et le nombre de places vont
 * ensemble. Il ne contrôle ni le permis ni l'assurance : le demandeur s'y engage
 * en cochant une case, et la date de sa demande est celle de l'engagement.
 *
 * Les verrous sont pris dans le même ordre partout : les comptes, du plus petit
 * id au plus grand, puis la demande, puis le véhicule. L'employé fait partie de
 * ces comptes : écrire « décidé par » le verrouille par la clé étrangère.
 *
 * EN: a passenger account applies to drive, an employee approves or rejects.
 * Locks: accounts by ascending id, then the application, then the vehicle.
 */
class DriverApplicationService
{
    /** Longueur maximum d'un motif, celle de la colonne decision_reason. */
    public const MAX_REASON_LENGTH = 500;

    private DriverApplication $applications;
    private User $users;

    public function __construct(private PDO $db)
    {
        $this->applications = new DriverApplication($db);
        $this->users = new User($db);
    }

    /**
     * Le passager prend l'engagement et envoie son premier véhicule. Son compte ne
     * change pas : ni rôle, ni crédits, ni réservations.
     *
     * EN: a passenger applies with the commitment and a first vehicle. The
     * account itself does not change.
     *
     * @param array $form Champs du formulaire, tels que reçus.
     * @throws Refusal
     */
    public function apply(int $userId, array $form): void
    {
        AccountService::requireCommitment($form['driver_commitment'] ?? null);
        $vehicle = VehicleService::checkComplete($form);

        try {
            Transaction::run($this->db, function () use ($userId, $vehicle): void {
                // Verrou : un employé peut être en train d'accepter une demande
                // plus ancienne de ce compte.
                $account = $this->users->lockStatus($userId);
                if ($account === null || $account['role'] !== 'user') {
                    throw new Refusal('Demande refusée : seul un compte passager peut devenir conducteur.');
                }
                // Dit tout de suite, au lieu d'attendre l'employé. L'unicité de
                // la base est revérifiée à l'accord.
                if ((new Vehicle($this->db))->plateExists($vehicle['plate'])) {
                    throw new Refusal('Véhicule refusé : cette plaque est déjà enregistrée.');
                }
                $this->applications->create($userId, $vehicle);
            });
        } catch (\PDOException $e) {
            // 1062 : une demande de ce compte attend déjà. L'unicité (compte, en
            // attente) décide, même pour deux clics simultanés.
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new Refusal('Vous avez déjà une demande en attente. Un employé va y répondre.');
            }
            throw $e;
        }
    }

    /**
     * L'employé accepte : le rôle, la date de l'engagement et le véhicule sont
     * écrits ensemble, ou rien ne l'est et la demande reste en attente.
     *
     * EN: approval writes role, commitment date and vehicle in one transaction. If any
     * of them is refused, the application stays pending.
     *
     * @throws Refusal
     */
    public function approve(int $applicationId, int $employeeId): void
    {
        Transaction::run($this->db, function () use ($applicationId, $employeeId): void {
            [$application, $account] = $this->lockPending($applicationId, $employeeId);

            // Relus sous verrou : l'admin a pu agir depuis la demande.
            if ($account['suspended']) {
                throw new Refusal('Accord impossible : ce compte est suspendu.');
            }
            if (!$this->users->promoteToDriver((int) $application['user_id'], $application['created_at'])) {
                throw new Refusal("Accord impossible : ce compte n'est plus un compte passager.");
            }
            $this->applications->decide($applicationId, 'approved', $employeeId);

            // En dernier : si la plaque a été prise depuis la demande, ce refus
            // annule aussi les deux écritures ci-dessus.
            (new VehicleService($this->db))->save(
                (int) $application['user_id'],
                array_intersect_key($application, array_flip(['make', 'model', 'year', 'plate', 'seats', 'energy_type']))
            );
        });
    }

    /**
     * L'employé refuse, avec un motif que le demandeur lit dans son profil. Le
     * compte ne change pas, et une nouvelle demande est possible.
     *
     * EN: rejection needs a reason, shown to the applicant, who may apply again.
     *
     * @throws Refusal
     */
    public function reject(int $applicationId, int $employeeId, mixed $reason): void
    {
        // Un retour à la ligne arrive en deux caractères, le champ en compte un.
        $reason = is_string($reason) ? trim(str_replace("\r\n", "\n", $reason)) : '';
        if ($reason === '' || !mb_check_encoding($reason, 'UTF-8')) {
            throw new Refusal('Refus non enregistré : le motif est obligatoire, le demandeur le lira.', 400);
        }
        if (mb_strlen($reason, 'UTF-8') > self::MAX_REASON_LENGTH) {
            throw new Refusal('Motif trop long : ' . self::MAX_REASON_LENGTH . ' caractères au maximum.', 400);
        }

        Transaction::run($this->db, function () use ($applicationId, $employeeId, $reason): void {
            $this->lockPending($applicationId, $employeeId);
            $this->applications->decide($applicationId, 'rejected', $employeeId, $reason);
        });
    }

    /**
     * Verrouille les comptes puis la demande, et refuse une demande déjà
     * traitée. Un deuxième employé attend ici, puis lit la décision du premier.
     * EN: a second employee waits here, then sees the first decision.
     *
     * @return array{0: array, 1: array} La demande et le compte du demandeur.
     * @throws Refusal
     */
    private function lockPending(int $applicationId, int $employeeId): array
    {
        // Première lecture sans verrou, pour savoir quel compte verrouiller.
        // L'auteur d'une demande ne change jamais.
        $application = $this->applications->find($applicationId);
        if ($application === null) {
            throw new Refusal("Cette demande n'existe pas.", 404);
        }
        $userId = (int) $application['user_id'];
        // Un admin a pu faire de ce passager un employé entre-temps.
        if ($userId === $employeeId) {
            throw new Refusal('Action refusée : vous ne pouvez pas décider de votre propre demande.', 403);
        }

        $this->users->lockBalances([$userId, $employeeId]);
        $account = $this->users->lockStatus($userId);
        $application = $this->applications->lock($applicationId);
        if ($account === null || $application === null) {
            throw new Refusal("Cette demande n'existe plus.", 404);
        }
        if ($application['status'] !== 'pending') {
            throw new Refusal('Décision impossible : cette demande est déjà traitée.');
        }

        return [$application, $account];
    }
}
