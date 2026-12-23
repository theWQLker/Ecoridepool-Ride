<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\TestDatabase;

final class TestDatabaseTest extends TestCase
{
    #[TestDox('Les tests refusent toute autre base que la leur')]
    public function testRefusesAnyOtherDatabase(): void
    {
        foreach (['ecoridepool', 'ecoridepool_prod', 'ecoridepool_test2', ''] as $name) {
            try {
                TestDatabase::refuseAnyOtherDatabase($name);
                $this->fail("La base « $name » aurait dû être refusée.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Tests arrêtés', $e->getMessage());
            }
        }
    }
}
