<?php

namespace App\Services;

/**
 * Les critères de la page « Utilisateurs », lus dans l'URL et contrôlés.
 *
 * Même règle que CarpoolSearch : une valeur inconnue est refusée avec une phrase.
 * Ignorée en silence, elle montrerait tous les comptes à un admin qui croit n'en
 * voir qu'une partie.
 *
 * EN: criteria of the admin's user list. An unknown value is reported, never
 * silently ignored.
 */
final class UserSearch
{
    /** Rôles de la base et leur nom dans les filtres. EN: roles and filter labels. */
    public const ROLES = [
        'user'     => 'Passagers',
        'driver'   => 'Conducteurs',
        'employee' => 'Employés',
        'admin'    => 'Administrateurs',
    ];

    /** Comptes affichés au plus : la recherche mène aux autres. */
    public const MAX_RESULTS = 50;

    private const MAX_TEXT_LENGTH = 255;

    /** @var array<string, string> Critères corrects, vides exclus, prêts pour l'URL. */
    public readonly array $criteria;
    public readonly ?string $error;

    public function __construct(array $query)
    {
        $criteria = [];
        $error = null;

        $text = Input::text($query['q'] ?? '');
        if (!is_string($query['q'] ?? '') || mb_strlen($text) > self::MAX_TEXT_LENGTH) {
            $error = 'Recherche refusée : écrivez un nom ou un e-mail, ' . self::MAX_TEXT_LENGTH . ' caractères au maximum.';
        } elseif ($text !== '') {
            $criteria['q'] = $text;
        }

        $role = $query['role'] ?? '';
        if (is_string($role) && isset(self::ROLES[$role])) {
            $criteria['role'] = $role;
        } elseif ($role !== '') {
            $error = 'Filtre refusé : ce rôle n\'existe pas.';
        }

        $suspended = $query['suspended'] ?? '';
        if ($suspended === '1') {
            $criteria['suspended'] = '1';
        } elseif ($suspended !== '') {
            $error = 'Filtre refusé : cet état de compte n\'existe pas.';
        }

        $this->criteria = $criteria;
        $this->error = $error;
    }
}
