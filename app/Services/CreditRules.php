<?php

namespace App\Services;

/**
 * Les règles de crédits, et rien d'autre : ni base, ni session, ni page.
 *
 * Avant, le prix de 5 crédits et la commission de 2 étaient recopiés dans les
 * contrôleurs, les vues et le JavaScript. Changer une règle demandait de
 * retrouver chaque copie. Ici, une règle = une constante ou un calcul, et comme
 * rien ne dépend de la base, chaque calcul se vérifie seul.
 *
 * EN: the credit rules only, with no database access. Single source for every
 * price, commission and bonus used by the application.
 */
final class CreditRules
{
    /** Crédits reçus à l'inscription (imposés par le sujet). */
    public const SIGNUP_CREDITS = 20;

    /** Offre à activer une seule fois : 80 crédits, soit 1 600 km. */
    public const FREE_KM_CREDITS = 80;

    /** Un crédit vaut 20 km partagés. */
    public const KM_PER_CREDIT = 20;

    /** Prix minimum d'une place : la commission de 2 doit laisser un gain. */
    public const MIN_PRICE = 5;

    /** Part de la plateforme, par place et non par réservation (sujet). */
    public const COMMISSION_PER_SEAT = 2;

    /** Un crédit rendu par tranche entière de 20 payés, soit 5 %. */
    public const ECO_BONUS_STEP = 20;

    /** Montants de la recharge simulée. Aucun montant libre. */
    public const TOP_UP_AMOUNTS = [10, 20, 50];

    /**
     * Prix conseillé d'une place, qui est aussi le maximum autorisé.
     * EN: suggested price per seat, also the highest price allowed.
     */
    public static function suggestedPrice(int $distanceKm): int
    {
        // Arrondi au-dessus : 465 km donnent 24 et non 23,25, un crédit ne se
        // coupe pas.
        return max(self::MIN_PRICE, (int) ceil($distanceKm / self::KM_PER_CREDIT));
    }

    /**
     * Le conducteur peut demander moins que le prix conseillé, jamais plus : le
     * covoiturage partage des frais, il ne fait pas de bénéfice.
     * EN: drivers may ask for less than the suggested price, never more.
     */
    public static function isPriceAllowed(int $price, int $distanceKm): bool
    {
        return $price >= self::MIN_PRICE && $price <= self::suggestedPrice($distanceKm);
    }

    /**
     * Commission de la plateforme pour une réservation.
     * EN: platform commission for a booking.
     */
    public static function commission(int $seats): int
    {
        return $seats * self::COMMISSION_PER_SEAT;
    }

    /**
     * Bonus rendu au passager pour UNE réservation terminée. Les restes ne
     * s'additionnent pas d'une réservation à l'autre : le passager peut
     * refaire le calcul avec le seul montant qu'il a payé.
     *
     * Jamais plus que la commission de cette réservation : c'est la plateforme
     * qui rend le bonus. Sans cette limite, une place à 60 crédits rendait 3
     * pour 2 de commission.
     *
     * EN: bonus for one completed booking; remainders are not carried over. The
     * platform pays it, so it never exceeds the commission of that booking.
     */
    public static function ecoBonus(int $creditsPaid, ?string $energyType, int $commission): int
    {
        // Électrique seulement : l'hybride brûle encore du carburant.
        if ($energyType !== 'electric') {
            return 0;
        }

        return min(intdiv($creditsPaid, self::ECO_BONUS_STEP), $commission);
    }

    /**
     * EN: is this one of the simulated top-up amounts?
     */
    public static function isTopUpAllowed(int $amount): bool
    {
        return in_array($amount, self::TOP_UP_AMOUNTS, true);
    }
}
