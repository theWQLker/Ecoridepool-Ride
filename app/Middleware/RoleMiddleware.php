<?php

namespace App\Middleware;

use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

/**
 * RoleMiddleware
 *
 * Posé sur un groupe de routes (/driver, /employee, /admin), il décide une
 * seule fois, avant tout contrôleur, si la requête a le droit d'entrer.
 * Pourquoi un middleware plutôt qu'un if dans chaque méthode : une route
 * ajoutée plus tard dans le groupe est protégée sans qu'on ait à y penser.
 *
 * Trajet : pas de session → 302 /login ; compte absent ou suspendu en base
 * → session détruite, 302 /login ; rôle hors liste → 403 ; sinon on passe.
 */
class RoleMiddleware implements MiddlewareInterface
{
    /**
     * @param string[] $rolesAutorises Rôles admis dans le groupe. Une liste,
     *        même avec un seul rôle : un groupe pourra en accepter plusieurs.
     */
    public function __construct(
        private ContainerInterface $container,
        private array $rolesAutorises
    ) {
    }

    public function process(Request $request, Handler $handler): Response
    {
        $idEnSession = $_SESSION['user']['id'] ?? null;

        // Pas connecté : on renvoie vers la connexion plutôt qu'une page vide.
        if ($idEnSession === null) {
            return $this->rediriger('/login');
        }

        // Le rôle copié en session à la connexion peut être périmé (compte
        // suspendu ou rétrogradé depuis) : on le relit en base à chaque requête.
        $compte = $this->relireCompte((int) $idEnSession);

        if ($compte === null || !empty($compte['suspended'])) {
            // Compte supprimé ou suspendu : la session ouverte ne vaut plus rien.
            $_SESSION = [];
            session_destroy();
            return $this->rediriger('/login');
        }

        // La session suit la base : menus et contrôleurs voient le vrai rôle.
        $_SESSION['user']['role'] = $compte['role'];

        if (!$this->roleAutorise($compte['role'])) {
            return (new SlimResponse())->withStatus(403);
        }

        return $handler->handle($request);
    }

    /**
     * Relit le rôle et l'état de suspension du compte en base.
     */
    private function relireCompte(int $userId): ?array
    {
        /** @var PDO $db */
        $db = $this->container->get('db');

        // TODO(human): relire le compte connecté dans la table users
        // Entrées  : $db (PDO), $userId (int, vient de la session)
        // Sortie   : ['role' => string, 'suspended' => int|bool], ou null si
        //            aucun compte ne porte cet id
        // Règle    : requête préparée (l'id ne doit jamais être collé dans le
        //            texte SQL) ; ne lire que les deux colonnes utiles.
        // Indice   : regarde comment ProfileController::show lit son
        //            utilisateur ; fetch() renvoie false quand rien n'est trouvé.
        //
        // En attendant : null, donc toute session est refusée (fermé par défaut).
        return null;
    }

    /**
     * Le rôle relu en base a-t-il le droit d'entrer dans ce groupe ?
     */
    private function roleAutorise(string $role): bool
    {
        // TODO(human): décider si ce rôle entre dans le groupe
        // Entrées  : $role (string, relu en base), $this->rolesAutorises
        //            (string[], donnée dans routes.php pour ce groupe)
        // Sortie   : bool
        // Règle    : chaque rôle a exactement les droits que la spécification
        //            lui donne ; comparaison stricte, aucun rôle « passe-partout ».
        //
        // En attendant : false, donc 403 pour tout le monde (fermé par défaut).
        return false;
    }

    private function rediriger(string $url): Response
    {
        return (new SlimResponse())->withHeader('Location', $url)->withStatus(302);
    }
}
