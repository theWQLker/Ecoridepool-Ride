<?php

namespace Tests\Unit;

use App\Services\UserSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les critères de la page « Utilisateurs », sans base ni page.
 * EN: criteria of the admin's user list, with no database and no page.
 */
final class UserSearchTest extends TestCase
{
    #[TestDox('Les critères corrects sont gardés, les vides sont retirés')]
    public function testKeepsValidCriteria(): void
    {
        $search = new UserSearch(['q' => ' léa ', 'role' => 'user', 'suspended' => '', 'compte' => '7']);

        $this->assertNull($search->error);
        $this->assertSame(['q' => 'léa', 'role' => 'user'], $search->criteria);
    }

    #[TestDox('Critère refusé avec une phrase : $_dataName')]
    #[DataProvider('badQueries')]
    public function testReportsAnUnknownValue(array $query): void
    {
        $this->assertNotNull((new UserSearch($query))->error);
    }

    public static function badQueries(): array
    {
        return [
            'rôle inconnu' => [['role' => 'chef']],
            'rôle en tableau' => [['role' => ['admin']]],
            'état inconnu' => [['suspended' => 'oui']],
            'recherche en tableau' => [['q' => ['léa']]],
            'recherche trop longue' => [['q' => str_repeat('a', 256)]],
        ];
    }
}
