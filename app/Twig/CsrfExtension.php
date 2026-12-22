<?php

namespace App\Twig;

use Slim\Csrf\Guard;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;

/**
 * Donne aux vues le jeton CSRF de la requête en cours, sous la variable
 * globale `csrf` (utilisée par partials/csrf.twig et la balise meta du layout).
 *
 * Pourquoi une extension plutôt qu'un addGlobal dans index.php : Twig ne lit
 * les globales d'une extension qu'au premier rendu, donc après que la Guard
 * a créé le jeton pour cette requête.
 *
 * EN: exposes the current CSRF token to the views as the `csrf` global.
 * An extension is used because Twig reads its globals at first render,
 * after the Guard has created the token for this request.
 */
class CsrfExtension extends AbstractExtension implements GlobalsInterface
{
    public function __construct(private Guard $guard)
    {
    }

    public function getGlobals(): array
    {
        return [
            'csrf' => [
                'keys' => [
                    'name'  => $this->guard->getTokenNameKey(),
                    'value' => $this->guard->getTokenValueKey(),
                ],
                'name'  => $this->guard->getTokenName(),
                'value' => $this->guard->getTokenValue(),
            ],
        ];
    }
}
