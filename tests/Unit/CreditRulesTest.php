<?php

namespace Tests\Unit;

use App\Services\CreditRules;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les calculs de crédits, vérifiés avec des nombres refaits à la main.
 * EN: credit computations, checked against hand-computed numbers.
 */
final class CreditRulesTest extends TestCase
{
    #[TestDox('Prix conseillé : distance / 20, arrondi au-dessus, 5 au minimum')]
    public function testSuggestedPrice(): void
    {
        $this->assertSame(24, CreditRules::suggestedPrice(465)); // 23,25
        $this->assertSame(10, CreditRules::suggestedPrice(200));
        $this->assertSame(5, CreditRules::suggestedPrice(30));
    }

    #[TestDox('Le conducteur peut baisser le prix, jamais dépasser le prix conseillé')]
    public function testPriceLimits(): void
    {
        $this->assertFalse(CreditRules::isPriceAllowed(4, 200));
        $this->assertTrue(CreditRules::isPriceAllowed(5, 200));
        $this->assertTrue(CreditRules::isPriceAllowed(10, 200));
        $this->assertFalse(CreditRules::isPriceAllowed(11, 200));
    }

    #[TestDox('Bonus électrique : 1 crédit pour 20 payés, jamais plus que la commission')]
    public function testEcoBonus(): void
    {
        $this->assertSame(1, CreditRules::ecoBonus(24, 'electric', 2));
        $this->assertSame(0, CreditRules::ecoBonus(24, 'hybrid', 2));
        // 60 crédits donneraient 3, mais la plateforme n'a gagné que 2.
        $this->assertSame(2, CreditRules::ecoBonus(60, 'electric', 2));
    }
}
