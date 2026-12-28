<?php

namespace App\Services;

use App\Models\Carpool;
use App\Models\CreditMovement;
use PDO;

/**
 * Les chiffres de la page « Statistiques », rangés par jour.
 *
 * Les calculs restent dans les modèles. Ici, on réunit leurs séries dans un seul
 * tableau, pour que le graphique et le tableau des jours montrent les mêmes nombres.
 *
 * EN: daily figures for the admin. The models compute them; this class only lines
 * the series up, so chart and table always show the same numbers.
 */
final class PlatformStats
{
    /** Plages proposées pour les graphiques, en jours. EN: chart ranges, in days. */
    public const RANGES = [7, 15, 30];
    private const DEFAULT_RANGE = 30;

    private const EMPTY_DAY = ['trips' => 0, 'commission' => 0, 'bonus' => 0, 'earning' => 0];

    public function __construct(private PDO $db)
    {
    }

    /**
     * Chaque jour où il s'est passé quelque chose, le plus récent en premier.
     * EN: every day with activity, latest first.
     *
     * @return array<string, array{trips: int, commission: int, bonus: int, earning: int}>
     */
    public function perDay(): array
    {
        $movements = new CreditMovement($this->db);
        $days = [];

        foreach ((new Carpool($this->db))->countPerDay() as $row) {
            $days[$row['date']]['trips'] = (int) $row['count'];
        }
        $series = [
            'commission' => $movements->totalPerDay('commission'),
            'bonus'      => $movements->bonusPerDay(),
            'earning'    => $movements->totalPerDay('earning'),
        ];
        foreach ($series as $name => $rows) {
            foreach ($rows as $row) {
                $days[$row['date']][$name] = (int) $row['total'];
            }
        }
        krsort($days);

        return array_map(fn (array $day): array => $day + self::EMPTY_DAY, $days);
    }

    /**
     * La plage demandée dans l'URL, ou 30 jours si elle n'est pas proposée. Pas de refus
     * ici : ce choix ne change que l'affichage, et la page dit toujours sa plage.
     * EN: the range asked in the URL, 30 days when it is not one of the choices.
     */
    public static function range(mixed $asked): int
    {
        return in_array($asked, array_map('strval', self::RANGES), true) ? (int) $asked : self::DEFAULT_RANGE;
    }

    /**
     * Les derniers jours jusqu'à $today, sans trou : un jour vide vaut 0.
     * EN: the last days up to $today; a day without activity counts as 0.
     *
     * @param array $perDay Résultat de perDay().
     */
    public static function lastDays(array $perDay, int $count, string $today): array
    {
        $end = new \DateTimeImmutable($today);
        $days = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $date = $end->modify("-{$i} days")->format('Y-m-d');
            $days[$date] = $perDay[$date] ?? self::EMPTY_DAY;
        }

        return $days;
    }
}
