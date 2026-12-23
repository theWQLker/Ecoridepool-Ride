<?php

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Dates, durées et noms écrits en français dans les vues.
 *
 * Le filtre date de Twig écrit « Mon » et « Jan ». L'extension intl de PHP
 * saurait traduire, mais elle n'est pas dans l'image Docker : douze mois et sept
 * jours ne justifient pas de l'installer.
 *
 * EN: French dates, durations and names for the views, without the intl
 * extension, which the Docker image does not have.
 */
final class FrenchExtension extends AbstractExtension
{
    private const DAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet',
        'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    private const SHORT_MONTHS = ['janv.', 'févr.', 'mars', 'avril', 'mai', 'juin', 'juil.',
        'août', 'sept.', 'oct.', 'nov.', 'déc.'];

    /** Énergies de la base, dans la langue de la page. EN: labels of the energy types. */
    public const ENERGIES = [
        'electric' => 'électrique',
        'hybrid'   => 'hybride',
        'gasoline' => 'essence',
        'diesel'   => 'diesel',
    ];

    public function getFilters(): array
    {
        return [
            new TwigFilter('jour', self::day(...)),
            new TwigFilter('duree', self::duration(...)),
            new TwigFilter('arrivee', self::arrival(...)),
            new TwigFilter('nom_court', self::shortName(...)),
            new TwigFilter('initiales', self::initials(...)),
            // « 4,8 » et « 5 », pas « 4.80 » ni « 5,0 ».
            new TwigFilter('note', fn (string|float $rating): string => str_replace('.', ',', (string) round((float) $rating, 1))),
            // Le filtre capitalize de Twig met le reste en minuscules : « lyon → paris ».
            new TwigFilter('capitalize_premiere', fn (string $text): string => mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1)),
            new TwigFilter('energie', fn (?string $energy): string => self::ENERGIES[$energy] ?? 'énergie non indiquée'),
        ];
    }

    /**
     * « mardi 12 janvier 2027 », « mardi 12 janvier », « mar. 12 janv. » ou
     * « 12 janvier ».
     *
     * Le départ d'un trajet est déjà en heure de Paris : pas de fuseau à donner.
     * Une date écrite par la base est en UTC : on la convertit avec $toParis.
     * EN: trip times are stored in Paris time; database timestamps are UTC and
     * need $toParis.
     */
    public static function day(string $date, string $style = 'complet', bool $toParis = false): string
    {
        $day = self::read($date);
        if ($toParis) {
            $day = $day->setTimezone(new \DateTimeZone('Europe/Paris'));
        }

        $number = $day->format('j') === '1' ? '1er' : $day->format('j');
        $name = self::DAYS[(int) $day->format('w')];
        $month = self::MONTHS[(int) $day->format('n') - 1];

        return match ($style) {
            'complet'    => "{$name} {$number} {$month} {$day->format('Y')}",
            'sans annee' => "{$name} {$number} {$month}",
            'court'      => mb_substr($name, 0, 3) . ". {$number} " . self::SHORT_MONTHS[(int) $day->format('n') - 1],
            'mois'       => "{$number} {$month}",
        };
    }

    /** 315 minutes : « 5 h 15 ». */
    public static function duration(int $minutes): string
    {
        return $minutes < 60
            ? "{$minutes} min"
            : sprintf('%d h %02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * L'heure d'arrivée prévue, avec le jour si ce n'est plus le même.
     * EN: expected arrival time, with the day when the trip crosses midnight.
     */
    public static function arrival(string $departure, int $minutes): string
    {
        $start = self::read($departure);
        $end = $start->modify("+{$minutes} minutes");
        $time = $end->format('H:i');

        return $end->format('Y-m-d') === $start->format('Y-m-d')
            ? $time
            : $time . ' (' . self::day($end->format('Y-m-d H:i:s'), 'court') . ')';
    }

    /**
     * « Karim Benali » devient « Karim B. ». Les pages publiques n'ont pas besoin
     * du nom de famille complet.
     * EN: public pages do not need full surnames.
     */
    public static function shortName(string $name): string
    {
        $words = self::words($name);
        $last = count($words) > 1 ? ' ' . mb_strtoupper(mb_substr(end($words), 0, 1)) . '.' : '';

        return $words[0] . $last;
    }

    /** « Karim Benali » : « KB ». */
    public static function initials(string $name): string
    {
        $words = self::words($name);
        $letters = mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr(end($words), 0, 1) : '');

        return mb_strtoupper($letters);
    }

    /** @return non-empty-list<string> */
    private static function words(string $name): array
    {
        return preg_split('/\s+/u', trim($name)) ?: [$name];
    }

    private static function read(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date);
    }
}
