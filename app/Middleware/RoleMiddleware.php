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
 * Trajet : pas de session → 302 /login?redirect=… ; compte supprimé →
 * session fermée, 302 /login ; compte suspendu → session fermée,
 * 302 /login?compte=suspendu ; rôle hors liste → 403 ; sinon on passe.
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
        private ?array $rolesAutorises = null,
        private bool $sessionObligatoire = true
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

    /**
     * Middleware de toute l'application : un visiteur passe, mais une session
     * dont le compte est suspendu ou supprimé est fermée sur n'importe quelle
     * page, même publique. Sans lui, un compte suspendu restait affiché
     * « connecté » sur l'accueil et la recherche jusqu'à sa prochaine action.
     * EN: app-wide; visitors pass, but a suspended or deleted account's
     * session is closed on any page, public ones included.
     */
    public static function sessionValide(ContainerInterface $container): self
    {
        return new self($container, null, false);
    }

    public function process(Request $request, Handler $handler): Response
    {
        $idEnSession = $_SESSION['user']['id'] ?? null;

        if ($idEnSession === null) {
            // Visiteur sur une page publique : rien à vérifier.
            if (!$this->sessionObligatoire) {
                return $handler->handle($request);
            }
            // Pas connecté : vers la connexion, en gardant la page d'origine
            // pour y revenir ensuite (par exemple le trajet à réserver).
            return $this->rediriger('/login' . $this->parametreRetour($request));
        }

        // Le rôle copié en session à la connexion peut être périmé (compte
        // suspendu ou rétrogradé depuis) : on le relit en base à chaque requête.
        $compte = $this->relireCompte((int) $idEnSession);

        if ($compte === null) {
            // Compte supprimé : la session ouverte ne vaut plus rien.
            $this->fermerSession();
            return $this->rediriger('/login');
        }

        if (!empty($compte['suspended'])) {
            // Compte suspendu : déconnexion réelle (session et cookie), puis la
            // page de connexion explique pourquoi et quoi faire. Un simple
            // renvoi sans explication laisserait croire à une panne.
            // EN: real logout, then the login page explains why and what to do.
            $this->fermerSession();
            return $this->rediriger('/login?compte=suspendu');
        }

        // La session suit la base : menus et contrôleurs voient le vrai rôle.
        $_SESSION['user']['role'] = $compte['role'];
        // Les vues ont reçu l'utilisateur au démarrage, avant cette lecture. Sans
        // cette ligne, un passager accepté verrait encore l'ancien menu sur la
        // première page. EN: views got the user before this read, refresh it.
        $this->container->get('view')->getEnvironment()->addGlobal('user', $_SESSION['user']);

        if (!$this->roleAutorise($compte['role'])) {
            return $this->container->get('view')->render(new SlimResponse(403), 'message.twig', [
                'titre' => 'Accès refusé',
                'texte' => 'Cette page est réservée à un autre type de compte.',
            ]);
        }

        return $handler->handle($request);
    }

    /**
     * Page à retrouver après la connexion : l'adresse demandée pour un GET,
     * la page d'où vient le formulaire pour un POST (le POST lui-même ne
     * peut pas être rejoué par un lien). Seulement un chemin de notre site.
     */
    private function parametreRetour(Request $request): string
    {
        if ($request->getMethod() === 'GET') {
            $chemin = $request->getUri()->getPath();
            $requete = $request->getUri()->getQuery();
            $cible = $requete === '' ? $chemin : $chemin . '?' . $requete;
        } else {
            $referer = parse_url($request->getHeaderLine('Referer'));
            // Un Referer d'un autre site n'est pas une page à proposer.
            if (($referer['host'] ?? null) !== $request->getUri()->getHost()) {
                return '';
            }
            $cible = ($referer['path'] ?? '/') . (isset($referer['query']) ? '?' . $referer['query'] : '');
        }

        return '?redirect=' . rawurlencode($cible);
    }

    /**
     * Ferme la session comme le fait la déconnexion : données, session côté
     * serveur, et cookie effacé avec ses attributs d'origine.
     */
    private function fermerSession(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ]);
    }

    /**
     * Relit le rôle et l'état de suspension du compte en base.
     */
    private function relireCompte(int $userId): ?array
    {
        // Le middleware global et celui du groupe tournent sur la même
        // requête : une seule lecture suffit. Statique = durée d'une requête
        // PHP, rien n'est gardé d'une requête à l'autre.
        static $dejaLus = [];
        if (array_key_exists($userId, $dejaLus)) {
            return $dejaLus[$userId];
        }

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
        return $dejaLus[$userId] = ($compte === false ? null : $compte);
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
