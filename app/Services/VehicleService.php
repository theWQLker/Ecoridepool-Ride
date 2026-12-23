<?php

namespace App\Services;

use App\Models\Carpool;
use App\Models\Vehicle;
use PDO;

/**
 * Les véhicules d'un conducteur : en ajouter un, en retirer un.
 *
 * Pas de modification : le bonus dépend de l'énergie, et changer « essence » en
 * « électrique » après une réservation donnerait des crédits à tort. Une
 * erreur se corrige en supprimant le véhicule, tant qu'il n'a pas roulé.
 *
 * EN: a driver's vehicles, add and remove. No edit: the eco bonus depends on
 * the energy type.
 */
class VehicleService
{
    private const ENERGIES = ['electric', 'hybrid', 'gasoline', 'diesel'];

    /**
     * Limites reprises par le formulaire (partials/vehicle-fields.twig) : la page
     * aide, le serveur décide, et la règle n'est écrite qu'ici.
     * EN: limits reused by the HTML form, written only once.
     */
    public const MIN_YEAR = 1980;
    /** Longueurs des colonnes de la table vehicles. EN: column lengths. */
    public const MAX_NAME_LENGTH = 255;
    public const MAX_PLATE_LENGTH = 20;

    private Vehicle $vehicles;

    public function __construct(private PDO $db)
    {
        $this->vehicles = new Vehicle($db);
    }

    /**
     * EN: adds a vehicle to a driver.
     *
     * @throws Refusal
     */
    public function add(int $driverId, array $form): void
    {
        $this->save($driverId, self::checkComplete($form));
    }

    /**
     * Enregistre un véhicule déjà contrôlé.
     * EN: stores an already validated vehicle.
     *
     * @throws Refusal si la plaque est déjà prise.
     */
    public function save(int $driverId, array $vehicle): void
    {
        try {
            $this->vehicles->create(['driver_id' => $driverId] + $vehicle);
        } catch (\PDOException $e) {
            // 1062 : la plaque est unique dans la base.
            if (($e->errorInfo[1] ?? null) === 1062) {
                throw new Refusal('Véhicule refusé : cette plaque est déjà enregistrée.');
            }
            throw $e;
        }
    }

    /**
     * EN: removes a driver's own vehicle, unless a trip uses it.
     *
     * @throws Refusal
     */
    public function remove(int $id, int $driverId): void
    {
        try {
            if (!$this->vehicles->delete($id, $driverId)) {
                throw new Refusal('Véhicule introuvable.', 404);
            }
        } catch (\PDOException $e) {
            // 1451 : un trajet utilise ce véhicule. La clé étrangère décide,
            // donc un trajet publié au même moment compte aussi.
            if (($e->errorInfo[1] ?? null) === 1451) {
                throw new Refusal('Ce véhicule a servi à un trajet : il ne peut pas être supprimé.');
            }
            throw $e;
        }
    }

    /**
     * Comme check(), avec l'énergie obligatoire : le bonus en dépend.
     * EN: same as check(), energy type required.
     *
     * @throws Refusal
     */
    public static function checkComplete(array $form): array
    {
        $vehicle = self::check($form);
        if ($vehicle['energy_type'] === null) {
            throw new Refusal('Véhicule refusé : choisissez une énergie.', 400);
        }

        return $vehicle;
    }

    /**
     * Contrôle un véhicule reçu d'un formulaire, à l'inscription comme au
     * profil. Le code vérifie aussi ce que les CHECK de la base refusent, car
     * TiDB peut les ignorer.
     * EN: validates submitted vehicle data (sign-up and profile).
     *
     * @throws Refusal
     */
    public static function check(array $form): array
    {
        // Un texte mal encodé compte comme vide : la base le refuserait par une
        // erreur 500.
        $text = fn (string $field): string => is_scalar($form[$field] ?? null) && mb_check_encoding((string) $form[$field], 'UTF-8')
            ? trim((string) $form[$field])
            : '';
        $integer = fn (string $field, int $min, int $max) => filter_var(
            $form[$field] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => $min, 'max_range' => $max]]
        );

        $vehicle = [
            'make' => $text('make'),
            'model' => $text('model'),
            // L'année prochaine est admise : les modèles sortent en avance.
            'year' => $integer('year', self::MIN_YEAR, (int) date('Y') + 1),
            'plate' => strtoupper($text('plate')),
            'seats' => $integer('seats', 1, Carpool::MAX_SEATS),
            'energy_type' => $text('energy_type') ?: null,
        ];

        if ($vehicle['make'] === '' || $vehicle['model'] === '' || $vehicle['plate'] === '') {
            throw new Refusal('Véhicule refusé : marque, modèle et plaque sont obligatoires.', 400);
        }
        // Longueurs des colonnes : au-delà, la base répondrait par une erreur.
        if (mb_strlen($vehicle['make']) > self::MAX_NAME_LENGTH || mb_strlen($vehicle['model']) > self::MAX_NAME_LENGTH
            || mb_strlen($vehicle['plate']) > self::MAX_PLATE_LENGTH) {
            throw new Refusal('Véhicule refusé : texte trop long.', 400);
        }
        if ($vehicle['year'] === false) {
            throw new Refusal('Véhicule refusé : année incorrecte.', 400);
        }
        if ($vehicle['seats'] === false) {
            throw new Refusal('Véhicule refusé : de 1 à ' . Carpool::MAX_SEATS . ' places.', 400);
        }
        if ($vehicle['energy_type'] !== null && !in_array($vehicle['energy_type'], self::ENERGIES, true)) {
            throw new Refusal('Véhicule refusé : énergie inconnue.', 400);
        }

        return $vehicle;
    }
}
