<?php

namespace Tests\Unit;

use App\Services\PlatformStats;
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
}
