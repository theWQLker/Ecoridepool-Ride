<?php

namespace Tests\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\DatabaseTestCase;

/**
 * Les trois chemins qui créent un compte suivent les mêmes règles.
 * EN: the three ways of creating an account follow the same rules.
 */
final class SignUpTest extends DatabaseTestCase
{
    #[TestDox('Une inscription correcte crée le compte avec 20 crédits')]
    public function testValidSignUp(): void
    {
        $form = self::signUpForm();

        $this->assertSame(201, $this->send('POST', '/register', $form)->getStatusCode());
        $this->assertSame(20, (int) $this->value('SELECT credits FROM users WHERE email = ?', [$form['email']]));
    }

    #[TestDox('Inscription refusée sans rien écrire : $_dataName')]
    #[DataProvider('refusedSignUps')]
    public function testRefusedSignUpWritesNothing(string $path, array $changes): void
    {
        $before = $this->rowCounts();

        $response = $this->send('POST', $path, $changes + self::vehicleForm() + self::signUpForm());

        $this->assertSame(400, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($before, $this->rowCounts());
    }

    public static function refusedSignUps(): array
    {
        return [
            'mot de passe faible' => ['/register', ['password' => 'abc', 'password_confirm' => 'abc']],
            'confirmation différente' => ['/register', ['password_confirm' => 'Autre#Passe2026']],
            'email invalide' => ['/register', ['email' => 'lea']],
            'tableau au lieu d’un texte' => ['/register', ['name' => ['Léa']]],
            'rôle admin' => ['/register', ['role' => 'admin']],
            'conducteur sans engagement' => ['/register', ['role' => 'driver', 'driver_commitment' => null]],
            'conducteur direct, mot de passe faible' => ['/register-driver', ['password' => 'abc', 'password_confirm' => 'abc']],
        ];
    }

    #[TestDox('Un email déjà pris est refusé, même écrit en majuscules')]
    public function testEmailIsUnique(): void
    {
        $email = self::newEmail();
        $this->createAccount(email: $email);
        $before = $this->rowCounts();

        $this->assertSame(409, $this->send('POST', '/register', self::signUpForm(['email' => strtoupper($email)]))->getStatusCode());
        $this->assertSame($before, $this->rowCounts());
    }

    #[TestDox('L’admin crée un employé avec les mêmes règles, sans crédits')]
    public function testAdminCreatesAnEmployee(): void
    {
        $this->actAs($this->createAccount('admin'));
        $form = self::signUpForm(['phone_number' => '']);

        $weak = $this->send('POST', '/admin/employees', ['password' => 'Court#1', 'password_confirm' => 'Court#1'] + $form);
        $this->assertSame(400, $weak->getStatusCode());
        $this->assertStringContainsString('Mot de passe refusé', (string) $weak->getBody());
        $this->assertFalse($this->value('SELECT id FROM users WHERE email = ?', [$form['email']]));

        $this->assertSame(302, $this->send('POST', '/admin/employees', $form)->getStatusCode());
        $this->assertSame('employee', $this->value('SELECT role FROM users WHERE email = ?', [$form['email']]));
        $this->assertSame(0, (int) $this->value('SELECT credits FROM users WHERE email = ?', [$form['email']]));
    }

    /** Combien de lignes dans les trois tables que touche une inscription. */
    private function rowCounts(): array
    {
        return [
            'users' => (int) $this->value('SELECT COUNT(*) FROM users'),
            'vehicles' => (int) $this->value('SELECT COUNT(*) FROM vehicles'),
            'credit_movements' => (int) $this->value('SELECT COUNT(*) FROM credit_movements'),
        ];
    }
}
