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
 *
 * Sans liste de rôles (null), il ne vérifie que « connecté et compte actif » :
 * c'est le contrôle des routes ouvertes à tout compte (profil, réservation,
 * avis). Une seule classe relit la suspension, pas deux copies qui
 * divergeraient.
 *
 * EN: put on a route group, it decides once, before any controller, whether
 * the request may enter. The role and suspension are re-read from the
 * database on every request, so a demoted or suspended account loses access
 * at once. No session → 302 /login; missing or suspended account → session
 * destroyed, 302 /login; role not in the list → 403. With a null role list
 * it only checks "logged in and active", for routes open to every account.
 */
class RoleMiddleware implements MiddlewareInterface
{
    /**
     * @param string[]|null $rolesAutorises Rôles admis dans le groupe. Une
     *        liste, même avec un seul rôle : un groupe pourra en accepter
     *        plusieurs. null : tout rôle, pourvu que le compte soit actif.
     */
    public function __construct(
        private ContainerInterface $container,
        private ?array $rolesAutorises = null
    ) {
    }

    /**
     * Middleware des routes ouvertes à tout compte connecté et non suspendu.
     * Un nom explicite dans routes.php plutôt qu'un null qu'il faudrait deviner.
     * EN: middleware for routes open to any logged-in, non-suspended account.
     */
    public static function compteActif(ContainerInterface $container): self
    {
        return new self($container, null);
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

        // La session est un badge ; relire, c'est vérifier le registre au lieu
        // du badge. Une lecture par requête, sur la clé primaire : coût
        // négligeable ici, et la justesse prime sur la latence.
        // Seulement les deux colonnes utiles (jamais le hash du mot de passe),
        // et l'id passe à part du texte SQL (requête préparée).
        $stmt = $db->prepare('SELECT role, suspended FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $compte = $stmt->fetch(PDO::FETCH_ASSOC);

        // fetch() renvoie false quand aucune ligne ne correspond : on le
        // traduit en null, que process() comprend comme « compte disparu ».
        return $compte === false ? null : $compte;
    }

    /**
     * Le rôle relu en base a-t-il le droit d'entrer dans ce groupe ?
     */
    private function roleAutorise(string $role): bool
    {
        // Pas de liste : la route accepte tout rôle, seul l'état du compte compte.
        if ($this->rolesAutorises === null) {
            return true;
        }

        // Chaque rôle a exactement les droits que la spécification lui donne :
        // aucun rôle « passe-partout ». true = comparaison stricte (type ET
        // valeur, comme ===) : sans lui, PHP convertirait avant de comparer.
        // EN: strict comparison, no type juggling; no role is a master key.
        return in_array($role, $this->rolesAutorises, true);
    }

    private function rediriger(string $url): Response
    {
        return (new SlimResponse())->withHeader('Location', $url)->withStatus(302);
    }
}
