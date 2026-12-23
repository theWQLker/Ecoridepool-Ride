<?php

namespace Tests\Unit;

use App\Services\ReturnPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Après la connexion, on ne revient que sur notre site.
 * EN: the return address never leaves this site.
 */
final class ReturnPathTest extends TestCase
{
    #[TestDox('Un chemin du site est gardé, avec ses critères')]
    public function testOwnPathIsKept(): void
    {
        $this->assertSame('/carpools/5?pickup=Lyon&date=2027-01-12', ReturnPath::clean('/carpools/5?pickup=Lyon&date=2027-01-12'));
    }

    #[TestDox('Adresse refusée : $_dataName')]
    #[DataProvider('refusedPaths')]
    public function testOtherAddressIsRefused(mixed $path): void
    {
        $this->assertNull(ReturnPath::clean($path));
    }

    public static function refusedPaths(): array
    {
        return [
            'absente' => [null],
            'autre site' => ['https://exemple.org/connexion'],
            'autre site sans protocole' => ['//exemple.org'],
            'barre inversée, lue comme une barre' => ['/\\exemple.org'],
            'tabulation, retirée par le navigateur' => ["/\t/exemple.org"],
            'retour à la ligne à la fin' => ["/rides\r\nLocation: x"],
            'script' => ['javascript:alert(1)'],
            'tableau' => [['/rides']],
        ];
    }
}
