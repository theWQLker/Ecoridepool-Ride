<?php

namespace App\Services;

use App\Models\Carpool;

/**
 * Les critères d'une recherche de trajet, lus dans l'URL et contrôlés.
 *
 * Tout ce qui est écrit dans une URL peut être changé à la main : « max_price=abc »,
 * un 31 février, un tableau. Une valeur illisible est refusée avec une phrase, elle
 * n'est jamais ignorée en silence : la personne croirait à tort que son filtre
 * s'applique.
 *
 * EN: search criteria read from the URL and validated. An unreadable value is
 * reported, never silently ignored.
 */
final class CarpoolSearch
{
    /** Durées proposées, en heures. EN: choices for the longest trip, in hours. */
    public const DURATIONS = [1, 2, 3, 4, 5, 6, 8, 12];
    public const RATINGS = [3, 4, 5];

    private const MAX_PLACE_LENGTH = 255;
    /** Plus grand prix que la colonne peut contenir (SMALLINT UNSIGNED). */
    private const MAX_PRICE = 65535;

    /** @var array<string, string|int> Critères corrects, vides exclus, prêts pour l'URL. */
    public readonly array $criteria;
    /** @var array<string, string> Phrase de refus par champ. */
    public readonly array $errors;
    /** @var array<string, string> Ce qui a été tapé, à remettre dans le formulaire. */
    public readonly array $typed;

    public function __construct(array $query)
    {
        $criteria = $errors = $typed = [];

        $read = function (string $field, string $error, callable $check) use ($query, &$criteria, &$errors, &$typed): void {
            $value = $query[$field] ?? '';
            // Un champ laissé vide n'est pas un critère.
            if ($value === '') {
                return;
            }
            $text = Input::text($value);
            $typed[$field] = $text;
            $checked = $check($text);
            if ($checked === null) {
                $errors[$field] = $error;
            } elseif ($checked !== '') {
                $criteria[$field] = $checked;
            }
        };
        // is_string : un tableau ou un texte illisible devient '', qui doit rester un refus.
        $place = fn (string $field) => function (string $text) use ($query, $field): ?string {
            $isText = is_string($query[$field]) && ($text !== '' || trim($query[$field]) === '');
            return $isText && mb_strlen($text) <= self::MAX_PLACE_LENGTH ? $text : null;
        };
        $integer = fn (int $min, int $max) => function (string $text) use ($min, $max): ?int {
            $int = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            return $int === false ? null : $int;
        };

        $read('pickup', 'Départ : écrivez une ville, ' . self::MAX_PLACE_LENGTH . ' caractères au maximum.', $place('pickup'));
        $read('dropoff', 'Arrivée : écrivez une ville, ' . self::MAX_PLACE_LENGTH . ' caractères au maximum.', $place('dropoff'));
        $read('date', 'Date : choisissez un jour qui existe.', self::realDay(...));
        $read('min_seats', 'Places : un nombre de 1 à ' . Carpool::MAX_SEATS . '.', $integer(1, Carpool::MAX_SEATS));
        $box = fn (string $text): ?string => $text === '1' ? '1' : null;
        $read('eco', 'Écologique : cochez ou décochez la case.', $box);
        // Une précision de la case « Écologique » : sans elle, il n'y a rien à préciser et
        // la valeur n'est pas lue. EN: only refines "eco", so it is not read without it.
        if (isset($criteria['eco'])) {
            $read('no_hybrid', 'Sans les hybrides : cochez ou décochez la case.', $box);
        }
        $read('max_price', 'Prix maximum : un nombre entier de crédits, à partir de 1.', $integer(1, self::MAX_PRICE));
        $read('max_duration', 'Durée maximale : un nombre d\'heures de 1 à 24.', $integer(1, 24));
        $read('min_rating', 'Note minimale : un nombre de 1 à 5.', $integer(1, 5));

        $this->criteria = $criteria;
        $this->errors = $errors;
        $this->typed = $typed;
    }

    /** Un jour écrit « 2027-01-12 » et qui existe, sinon null. */
    private static function realDay(string $text): ?string
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        // PHP lit un 31 février comme un 3 mars : relire la date montre l'écart.
        return $day !== false && $day->format('Y-m-d') === $text ? $text : null;
    }

    /** Combien de filtres sont actifs, sans compter le trajet, la date et les places. */
    public function filterCount(): int
    {
        return count(array_intersect_key($this->criteria, array_flip(['eco', 'no_hybrid', 'max_price', 'max_duration', 'min_rating'])));
    }

    /** Les mêmes critères sans les filtres. EN: same trip, filters removed. */
    public function withoutFilters(): array
    {
        return array_intersect_key($this->criteria, array_flip(['pickup', 'dropoff', 'date', 'min_seats']));
    }
}
