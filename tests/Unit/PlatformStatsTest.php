<?php

namespace Tests\Unit;

use App\Services\PlatformStats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les jours du graphique. EN: the days shown by the chart.
 */
final class PlatformStatsTest extends TestCase
{
    #[TestDox('Un jour sans activité vaut 0, et un jour trop ancien ne compte pas')]
    public function testFillsEmptyDays(): void
    {
        $day = ['trips' => 2, 'commission' => 4, 'bonus' => 1, 'earning' => 20];

        // Le passage d'une année à l'autre fait partie du cas.
        $days = PlatformStats::lastDays(['2027-01-01' => $day, '2026-12-20' => $day], 3, '2027-01-02');

        $this->assertSame(['2026-12-31', '2027-01-01', '2027-01-02'], array_keys($days));
        $this->assertSame([0, 2, 0], array_column($days, 'trips'));
    }

    #[TestDox('La plage est 7, 15 ou 30 jours ; $_dataName')]
    #[DataProvider('ranges')]
    public function testRange(mixed $asked, int $days): void
    {
        $this->assertSame($days, PlatformStats::range($asked));
    }

    public static function ranges(): array
    {
        return [
            '7 jours' => ['7', 7],
            '15 jours' => ['15', 15],
            '30 jours' => ['30', 30],
            'sans choix, 30' => [null, 30],
            'une autre durée, 30' => ['8', 30],
            'un nombre négatif, 30' => ['-7', 30],
            'du texte, 30' => ['7 jours', 30],
            'un tableau, 30' => [['7'], 30],
        ];
    }
}
