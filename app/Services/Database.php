<?php

namespace App\Services;

use PDO;

/**
 * Database
 *
 * Accès paresseux à MySQL (TiDB Cloud), construit sur le même modèle que
 * PrefsService pour MongoDB : une seule logique de résilience pour les deux
 * bases.
 *
 * Pourquoi paresseux : avant, la connexion PDO s'ouvrait au démarrage de
 * CHAQUE requête. Une panne MySQL faisait donc tomber toutes les pages, même
 * celles qui n'en ont pas besoin, et empêchait /health de répondre 503.
 * Maintenant la connexion ne s'ouvre qu'au premier appel de pdo().
 */
class Database
{
    /** Connexion ouverte au premier besoin, puis réutilisée pour la requête. */
    private ?PDO $pdo = null;

    // Pas de constructeur : l'environnement n'est lu qu'au premier pdo(),
    // pour que créer le service ne puisse jamais échouer au démarrage.

    /**
     * Renvoie la connexion, en l'ouvrant si besoin.
     *
     * Lève une exception si MySQL est injoignable : les contrôleurs actuels
     * ne savent pas travailler sans base, il vaut mieux une erreur nette
     * qu'une page à moitié remplie. Seule la route concernée échoue.
     */
    public function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $v) {
            if (!getenv($v)) {
                throw new \RuntimeException("$v environment variable is required");
            }
        }

        // Le port vient de l'environnement : TiDB Cloud écoute sur 4000,
        // un MySQL classique sur 3306 (valeur par défaut).
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            getenv('DB_HOST'),
            (int) (getenv('DB_PORT') ?: 3306),
            getenv('DB_NAME')
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Vraies requêtes préparées : la base reçoit d'abord le SQL avec ses « ? »,
            // puis les valeurs. Par défaut, PDO les insère lui-même dans le texte SQL,
            // après les avoir échappées.
            // EN: real prepared statements. The database gets the SQL first, then the
            // values; by default PDO escapes them and builds one SQL text itself.
            PDO::ATTR_EMULATE_PREPARES   => false,
            // Délai de connexion borné à 3 s, comme PrefsService : une base
            // injoignable doit échouer vite, pas bloquer Apache ~60 s.
            PDO::ATTR_TIMEOUT            => 3,
        ];

        // TLS exigé par TiDB Cloud Serverless (« insecure transport are
        // prohibited »). Chiffrer ne suffit pas : sans vérifier le certificat,
        // un serveur intercalé recevrait le mot de passe de la base. On vérifie
        // donc le certificat contre le bundle CA du système. Sans CA lisible,
        // la connexion échoue : fermé par défaut. DB_SSL=0 pour un MySQL local
        // non chiffré (Docker de développement).
        // EN: TLS is required by TiDB Cloud. Encryption alone is not enough:
        // without certificate verification, a man-in-the-middle would receive
        // the database password. The certificate is checked against the system
        // CA bundle; with no readable CA the connection fails (fail closed).
        if (getenv('DB_SSL') !== '0') {
            $caCandidates = array_filter([
                getenv('DB_SSL_CA') ?: null,
                '/etc/ssl/certs/ca-certificates.crt', // Debian (image Docker)
                '/etc/pki/tls/certs/ca-bundle.crt',   // RHEL/CentOS
            ]);
            foreach ($caCandidates as $ca) {
                if (is_readable($ca)) {
                    $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;
                    break;
                }
            }
            if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
        }

        $this->pdo = new PDO($dsn, getenv('DB_USER'), getenv('DB_PASS'), $options);

        return $this->pdo;
    }

    /**
     * Vrai si MySQL répond à une vraie requête. Utilisé par /health.
     *
     * Contrairement à pdo(), ne lève jamais d'exception : le détail de
     * l'erreur part dans le journal du serveur, jamais dans la réponse,
     * pour ne rien révéler (hôte, nom de base) sur un point public.
     */
    public function ping(): bool
    {
        try {
            $this->pdo()->query('SELECT 1');
            return true;
        } catch (\Throwable $e) {
            error_log('[Database] ping failed: ' . $e->getMessage());
            return false;
        }
    }
}
