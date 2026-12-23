<?php

namespace Tests\Unit;

use App\Services\AccountRules;
use App\Services\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Les règles d'un nouveau compte, sans base ni page.
 * EN: rules for a new account, with no database and no page.
 */
final class AccountRulesTest extends TestCase
{
    private static function form(array $changes = []): array
    {
        return $changes + [
            'name' => 'Léa Martin',
            'email' => 'lea@exemple.fr',
            'password' => 'Covoiturage#2026',
            'phone_number' => '+33 6 39 98 00 07',
        ];
    }

    #[TestDox('Un formulaire correct est accepté, l’email est nettoyé et le mot de passe haché')]
    public function testAcceptsAValidForm(): void
    {
        $account = AccountRules::check(self::form(['name' => ' Léa Martin ', 'email' => ' Lea@Exemple.FR ']));

        $this->assertSame('Léa Martin', $account['name']);
        $this->assertSame('lea@exemple.fr', $account['email']);
        $this->assertTrue(password_verify('Covoiturage#2026', $account['password']));
    }

    #[TestDox('Mot de passe refusé : $_dataName')]
    #[DataProvider('badPasswords')]
    public function testRefusesABadPassword(mixed $password): void
    {
        $this->expectException(Refusal::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('Mot de passe');

        AccountRules::check(self::form(['password' => $password]));
    }

    public static function badPasswords(): array
    {
        return [
            '11 caractères' => ['Covoitur#26'],
            'sans minuscule' => ['COVOITURAGE#2026'],
            'sans majuscule' => ['covoiturage#2026'],
            'sans chiffre' => ['Covoiturage#Lyon'],
            'sans symbole' => ['Covoiturage2026'],
            'un espace ne compte pas comme symbole' => ['Covoiturage 2026'],
            // 71 caractères, mais 73 octets à cause des accents.
            '73 octets' => ['Aa1#éé' . str_repeat('x', 65)],
            'octet nul' => ["Covoiturage#2026\0"],
            'un tableau au lieu d’un texte' => [['Covoiturage#2026']],
            'absent' => [null],
        ];
    }

    #[TestDox('Mot de passe accepté : $_dataName')]
    #[DataProvider('goodPasswords')]
    public function testAcceptsAnySymbol(string $password): void
    {
        $account = AccountRules::check(self::form(['password' => $password]));

        $this->assertTrue(password_verify($password, $account['password']));
    }

    public static function goodPasswords(): array
    {
        return [
            'avec #' => ['Covoiturage#26'],
            'avec -' => ['Covoiturage-26'],
            'avec €' => ['Covoiturage€26'],
            '12 caractères' => ['Covoitur#126'],
            '72 octets' => ['Aa1#' . str_repeat('x', 68)],
        ];
    }

    #[TestDox('La confirmation doit être présente et identique')]
    public function testRequiresAMatchingConfirmation(): void
    {
        foreach ([[], ['password_confirm' => 'Covoiturage#2027'], ['password_confirm' => ['Covoiturage#2026']]] as $confirm) {
            try {
                AccountRules::check(self::form($confirm), confirmRequired: true);
                $this->fail('La confirmation aurait dû être refusée.');
            } catch (Refusal $refusal) {
                $this->assertSame(400, $refusal->getCode());
                $this->assertStringContainsString('différents', $refusal->getMessage());
            }
        }
    }

    #[TestDox('Champ refusé : $_dataName')]
    #[DataProvider('badFields')]
    public function testRefusesABadField(string $field, mixed $value, string $message): void
    {
        $this->expectException(Refusal::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage($message);

        AccountRules::check(self::form([$field => $value]));
    }

    public static function badFields(): array
    {
        return [
            'nom vide' => ['name', '   ', 'Nom refusé'],
            'nom de 101 caractères' => ['name', str_repeat('é', 101), 'Nom refusé'],
            'nom en tableau' => ['name', ['Léa'], 'Nom refusé'],
            'email sans domaine' => ['email', 'lea', 'Email refusé'],
            'email trop long' => ['email', str_repeat('a', 60) . '@' . str_repeat('b.', 100) . 'fr', 'Email refusé'],
            'téléphone avec des lettres' => ['phone_number', '06 ABC', 'Téléphone refusé'],
            'téléphone négatif' => ['phone_number', '-33639980007', 'Téléphone refusé'],
            'téléphone vide' => ['phone_number', '', 'Téléphone refusé'],
        ];
    }

    #[TestDox('Le faux hash a le même coût qu’un vrai, donc le même temps de calcul')]
    public function testFakeHashCostsTheSameAsARealOne(): void
    {
        $real = AccountRules::check(self::form())['password'];

        $this->assertSame(password_get_info($real), password_get_info(AccountRules::FAKE_HASH));
    }
}
