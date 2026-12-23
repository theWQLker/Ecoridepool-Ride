<?php
// public/index.php

// Les détails d'erreur (traces, messages PDO bruts) ne s'affichent qu'en
// développement déclaré. Si APP_ENV est absent ou mal écrit, on se comporte
// comme en production : un oubli de variable ne doit pas exposer de trace.
$isDev = getenv('APP_ENV') === 'development';

ini_set('display_errors', $isDev ? '1' : '0');
ini_set('display_startup_errors', $isDev ? '1' : '0');
// Toutes les erreurs restent journalisées, même quand on ne les affiche pas.
error_reporting(E_ALL);
// Une trace d'erreur cite les arguments des fonctions : un email, ou un mot de
// passe au moment de le hacher. Ils ne doivent pas arriver dans le journal.
// EN: stack traces must not carry arguments such as emails or passwords.
ini_set('zend.exception_ignore_args', '1');

// Cookie de session durci, réglé AVANT session_start (après, c'est trop tard).
// HttpOnly : un script de la page ne peut pas lire le cookie, donc une faille
//   XSS ne suffit plus à voler la session.
// SameSite=Lax : le navigateur n'envoie pas le cookie sur un POST venu d'un
//   autre site (deuxième barrière avec le jeton CSRF).
// Secure : cookie envoyé seulement en HTTPS. Render termine le TLS devant
//   Apache et le signale par X-Forwarded-Proto ; en local, http reste possible.
$enHttps = ($_SERVER['HTTPS'] ?? '') === 'on'
    || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
// Mode strict : PHP refuse un identifiant de session qu'il n'a pas créé lui-même.
// EN: hardened session cookie, set before session_start: HttpOnly (no script
//   access), SameSite=Lax (not sent on cross-site POST), Secure behind HTTPS,
//   and strict mode (PHP rejects session ids it did not create).
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $enHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

// Start session once
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

use DI\Container;
use Slim\Factory\AppFactory;
use Slim\Middleware\MethodOverrideMiddleware;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Slim\Csrf\Guard;
use Psr\Http\Message\ResponseFactoryInterface;

require __DIR__ . '/../vendor/autoload.php';

// ────────────────────────────────────────────────────────────
// Create DI container & attach to Slim
// ────────────────────────────────────────────────────────────
$container = new Container();
AppFactory::setContainer($container);

// ────────────────────────────────────────────────────────────
// Register Twig view in container
// ────────────────────────────────────────────────────────────
$container->set('view', function () {
    $twig = Twig::create(__DIR__ . '/../app/templates', [
        'cache' => false,
    ]);
    $currentUser = $_SESSION['user'] ?? null;
    $twig->getEnvironment()->addGlobal('user', $currentUser);
    return $twig;
});

// ────────────────────────────────────────────────────────────
// Register PDO (MySQL) (LAZY)
// ────────────────────────────────────────────────────────────
// Le service Database n'ouvre rien tant qu'on ne lui demande pas la
// connexion : une panne MySQL ne fait plus tomber les pages qui n'en
// ont pas besoin, ni /health.
$container->set('database', function () {
    return new \App\Services\Database();
});
// 'db' reste un PDO pour ne pas toucher aux contrôleurs : il n'est
// résolu (donc connecté) que lorsqu'un contrôleur le demande.
$container->set('db', function (\Psr\Container\ContainerInterface $c) {
    return $c->get('database')->pdo();
});

// ────────────────────────────────────────────────────────────
// Register MongoDB preferences service (LAZY)
// ────────────────────────────────────────────────────────────
// FR : Service paresseux — n'ouvre AUCUNE connexion Mongo tant qu'un
//      contrôleur n'appelle pas réellement getPreferences/savePreferences.
//      Les routes auth/trajets/réservations ne déclenchent jamais Mongo.
// EN : Lazy service — opens NO Mongo connection until a controller actually
//      calls getPreferences/savePreferences. Auth/trip/booking routes never
//      trigger a Mongo connect.
$container->set('prefs', function () {
    return new \App\Services\PrefsService((string) getenv('MONGO_URI'));
});

// ────────────────────────────────────────────────────────────
// Instantiate the Slim app
// ────────────────────────────────────────────────────────────
$app = AppFactory::create();

// ────────────────────────────────────────────────────────────
// CSRF protection
// ────────────────────────────────────────────────────────────
// Toute requête POST, PUT, DELETE ou PATCH doit porter le jeton de la
// session (champ caché d'un formulaire, ou en-têtes csrf_name / csrf_value
// pour un fetch). Sinon la Guard répond 400, avant tout contrôleur.
// Mode persistant : un seul jeton par session, pour que plusieurs fetch
// dans une même page ne s'invalident pas les uns les autres.
// Stockage null : la Guard range ses jetons dans $_SESSION['csrf'], à part.
$stockageCsrf = null; // passé par référence, d'où une variable
$csrf = new Guard($app->getResponseFactory(), 'csrf', $stockageCsrf, null, 200, 16, true);
$container->set('csrf', $csrf);
// Les vues lisent le jeton par l'extension, au moment du rendu.
$container->get('view')->addExtension(new \App\Twig\CsrfExtension($csrf));
$container->get('view')->addExtension(new \App\Twig\FrenchExtension());
// Un refus en français : le plus souvent, la page est restée ouverte trop longtemps.
// EN: a readable page when the token is missing or expired.
$csrf->setFailureHandler(fn () => $container->get('view')->render(
    $app->getResponseFactory()->createResponse(400),
    'message.twig',
    [
        'titre' => 'Page expirée',
        'texte' => "Votre demande n'a pas été prise en compte. Revenez en arrière, rechargez la page et recommencez.",
    ]
));

// ────────────────────────────────────────────────────────────
// Add middleware
// ────────────────────────────────────────────────────────────
// Slim exécute en premier le dernier middleware ajouté. La Guard est
// ajoutée AVANT le parseur de corps pour s'exécuter APRÈS lui : elle doit
// trouver le jeton dans un corps déjà décodé (formulaire ou JSON).
// EN: every POST, PUT, DELETE or PATCH must carry the session's CSRF token
//   (hidden form field, or csrf_name / csrf_value headers for fetch), or the
//   Guard answers 400. Slim runs the last added middleware first, so the
//   Guard is added before the body parser in order to run after it.
$app->add($csrf);
// Parse JSON, form data, etc.
$app->addBodyParsingMiddleware();
// Routing
$app->addRoutingMiddleware();
// Support PUT/DELETE via POST + _METHOD
$app->add(MethodOverrideMiddleware::class);
// Twig view rendering
$app->add(TwigMiddleware::create($app, $container->get('view')));

// ────────────────────────────────────────────────────────────
// Error handling
// ────────────────────────────────────────────────────────────
// En production, Slim renvoie sa page d'erreur générique ; le détail
// part seulement dans le journal du serveur.
$errorMiddleware = $app->addErrorMiddleware(
    $isDev, // displayErrorDetails
    true,   // logErrors
    true    // logErrorDetails
);

// Les pages d'erreur dans la mise en page du site. En développement, une panne
// garde la page de Slim et sa trace.
// EN: error pages in the site layout; development keeps Slim's trace for crashes.
$errorMiddleware->getDefaultErrorHandler()->registerErrorRenderer(
    'text/html',
    function (\Throwable $error, bool $details) use ($container): string {
        $status = $error instanceof \Slim\Exception\HttpException ? $error->getCode() : 500;
        if ($details && $status === 500) {
            return (new \Slim\Error\Renderers\HtmlErrorRenderer())($error, true);
        }

        return $container->get('view')->fetch('message.twig', $status < 500 ? [
            'titre' => 'Page introuvable',
            'texte' => "Cette adresse n'existe pas, ou ne s'ouvre pas de cette façon.",
        ] : [
            'titre' => 'Une erreur est survenue',
            'texte' => 'Le problème vient de notre côté. Réessayez dans quelques minutes.',
        ]);
    }
);

// ────────────────────────────────────────────────────────────
// Load application routes
// ────────────────────────────────────────────────────────────
(require __DIR__ . '/../app/routes.php')($app);

// ────────────────────────────────────────────────────────────
// Run the application
// ────────────────────────────────────────────────────────────
$app->run();
