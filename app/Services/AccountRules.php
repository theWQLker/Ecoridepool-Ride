<?php

namespace App\Services;

/**
 * Ce qu'un compte doit contenir : nom, email, téléphone, mot de passe.
 *
 * Une seule source pour /register, /register-driver et la création d'un employé.
 * Le formulaire reprend ces constantes pour aider la personne ; ici, le serveur
 * décide, car une requête directe ne passe pas par la page.
 *
 * Ces règles valent pour les NOUVEAUX comptes. La connexion ne contrôle pas la
 * forme du mot de passe, sinon les anciens comptes ne pourraient plus entrer.
 *
 * EN: the single source of rules for new accounts. The HTML form reuses these
 * constants as a help; the server decides. Never applied at login.
 */
final class AccountRules
{
    public const MIN_NAME_LENGTH = 2;

    /** Longueurs des colonnes de la table users. EN: column lengths. */
    public const MAX_NAME_LENGTH = 100;
    public const MAX_EMAIL_LENGTH = 255;
    public const MAX_PHONE_LENGTH = 20;

    /** 6 à 15 chiffres, un « + » au début si besoin, et des séparateurs. */
    public const PHONE_PATTERN = '\+?[0-9]([ .\-]?[0-9]){5,14}';

    /**
     * 12 caractères avec minuscule, majuscule, chiffre et symbole : le premier
     * exemple de la recommandation de la CNIL (délibération 2022-100). Un symbole
     * est tout ce qui n'est ni une lettre, ni un chiffre, ni un espace.
     *
     * La même expression sert en PHP et dans l'attribut « pattern » du formulaire.
     * EN: CNIL's first example. Used both by PHP and by the HTML pattern.
     */
    public const PASSWORD_PATTERN = '(?=.*\p{Ll})(?=.*\p{Lu})(?=.*[0-9])(?=.*[^\p{L}\p{N}\s]).{12,}';
    public const PASSWORD_HELP = '12 caractères minimum, avec une minuscule, une majuscule, un chiffre et un symbole.';

    /** bcrypt ignore la suite : au-delà, on refuse au lieu de couper en silence. */
    public const MAX_PASSWORD_BYTES = 72;

    /**
     * Le coût de bcrypt, écrit ici et pas laissé à PHP : le faux hash doit garder
     * le même, sinon il ne prendrait plus le même temps.
     */
    private const HASH_COST = 10;

    /**
     * Hash d'un texte tiré au hasard et jeté : aucun mot de passe connu ne lui
     * correspond. La connexion le compare quand l'email n'existe pas, pour que la
     * réponse prenne le même temps que pour un vrai compte.
     * EN: hash of a discarded random value, checked at login for unknown emails so
     * that both answers take the same time.
     */
    public const FAKE_HASH = '$2y$10$aUUSRL27.VQB2E3Gi6zi7ONM1nUwgmqthpFYMKsFI7f0D5d./wgfy';

    /**
     * Contrôle un nouveau compte et rend des valeurs prêtes à écrire. Le mot de
     * passe sort haché : le texte en clair ne va pas plus loin.
     *
     * EN: validates a new account. The password comes out hashed.
     *
     * @param array $form            Champs du formulaire, tels que reçus.
     * @param bool  $phoneRequired   Faux pour un employé créé par l'admin.
     * @param bool  $confirmRequired Vrai pour /register, dont le formulaire demande
     *                               le mot de passe deux fois.
     * @return array{name: string, email: string, phone_number: ?string, password: string}
     * @throws Refusal
     */
    public static function check(array $form, bool $phoneRequired = true, bool $confirmRequired = false): array
    {
        return [
            'name' => self::checkName($form['name'] ?? null),
            'email' => self::checkEmail($form['email'] ?? null),
            'phone_number' => self::checkPhone($form['phone_number'] ?? null, $phoneRequired),
            'password' => self::checkPassword($form, $confirmRequired),
        ];
    }

    /**
     * La même écriture à l'inscription et à la connexion : sans espaces autour, en
     * minuscules. La base ignore déjà la casse (utf8mb4_unicode_ci).
     * EN: same normalisation at sign-up and at login.
     */
    public static function normalizeEmail(mixed $email): string
    {
        return mb_strtolower(Input::text($email));
    }

    private static function checkName(mixed $value): string
    {
        $name = Input::text($value);
        $length = mb_strlen($name);
        // \p{Cc} : caractères de contrôle, invisibles (retour à la ligne, tabulation).
        if ($length < self::MIN_NAME_LENGTH || $length > self::MAX_NAME_LENGTH || preg_match('/\p{Cc}/u', $name)) {
            throw new Refusal(
                'Nom refusé : de ' . self::MIN_NAME_LENGTH . ' à ' . self::MAX_NAME_LENGTH . ' caractères.',
                400
            );
        }

        return $name;
    }

    private static function checkEmail(mixed $value): string
    {
        $email = self::normalizeEmail($value);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > self::MAX_EMAIL_LENGTH) {
            throw new Refusal('Email refusé : écrivez une adresse complète, par exemple jean@exemple.fr.', 400);
        }

        return $email;
    }

    private static function checkPhone(mixed $value, bool $required): ?string
    {
        // Absent ou laissé vide. Un tableau n'est pas « vide » : il est refusé.
        if (!$required && ($value === null || $value === '')) {
            return null;
        }

        $phone = Input::text($value);
        if (strlen($phone) > self::MAX_PHONE_LENGTH || !preg_match('/^' . self::PHONE_PATTERN . '$/D', $phone)) {
            throw new Refusal('Téléphone refusé : de 6 à 15 chiffres, par exemple +33 6 12 34 56 78.', 400);
        }

        return $phone;
    }

    private static function checkPassword(array $form, bool $confirmRequired): string
    {
        $password = $form['password'] ?? null;

        // Pas de trim() : un espace peut faire partie du mot de passe. L'octet nul
        // est refusé, bcrypt s'arrête dessus. Un texte mal encodé fait échouer
        // preg_match, il est donc refusé aussi.
        if (!is_string($password) || str_contains($password, "\0")
            || !preg_match('/^' . self::PASSWORD_PATTERN . '$/Dsu', $password)) {
            throw new Refusal('Mot de passe refusé : ' . self::PASSWORD_HELP, 400);
        }
        // strlen compte les octets, comme bcrypt : « é » en vaut 2.
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            throw new Refusal(
                'Mot de passe trop long : ' . self::MAX_PASSWORD_BYTES
                    . ' caractères au maximum, une lettre accentuée compte pour deux.',
                400
            );
        }
        if (($confirmRequired || array_key_exists('password_confirm', $form))
            && ($form['password_confirm'] ?? null) !== $password) {
            throw new Refusal('Inscription refusée : les deux mots de passe sont différents.', 400);
        }

        return password_hash($password, PASSWORD_BCRYPT, ['cost' => self::HASH_COST]);
    }
}
