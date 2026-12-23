<?php

namespace App\Services;

/**
 * La page à retrouver après une connexion, une inscription ou une recharge.
 *
 * Cette adresse arrive dans l'URL (« ?redirect=… ») : quelqu'un peut envoyer un
 * lien vers notre connexion qui finit sur un faux site. On n'accepte donc qu'un
 * chemin de notre site.
 *
 * EN: where to go after login, sign-up or top-up. Only a path on this site is
 * accepted, to avoid an open redirect.
 */
final class ReturnPath
{
    /**
     * Une seule barre au début : « //site » mène à un autre site, et les
     * navigateurs lisent « /\site » de la même façon. Ni espace ni caractère de
     * contrôle : le navigateur les retire avant de lire l'adresse, donc
     * « /<tabulation>/site » redeviendrait « //site ».
     */
    private const PATTERN = '~^/(?!/)[^\\\\\x00-\x20\x7f]*$~D';

    /** Le chemin s'il est sûr, sinon null. EN: the path when safe, else null. */
    public static function clean(mixed $path): ?string
    {
        $path = Input::text($path);

        return strlen($path) <= 500 && preg_match(self::PATTERN, $path) === 1 ? $path : null;
    }
}
