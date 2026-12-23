<?php

namespace App\Services;

/**
 * Lit un texte reçu d'un formulaire.
 *
 * Un champ peut arriver absent, en tableau (« name[]=x »), mal encodé ou avec un
 * octet nul, que plusieurs fonctions de PHP refusent. Sans ce contrôle, PHP écrivait
 * le mot « Array » en base, ou s'arrêtait en erreur 500.
 *
 * EN: reads one text field from a submitted form, whatever was really sent.
 */
final class Input
{
    /**
     * Le texte sans les espaces du début et de la fin, ou '' si ce n'est pas un
     * texte lisible.
     * EN: the trimmed text, or '' when the value is not valid text.
     */
    public static function text(mixed $value): string
    {
        if (!is_string($value) || str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            return '';
        }

        return trim($value);
    }
}
