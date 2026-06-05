<?php
// app/db.php
//
// FR : Configuration de la BASE RELATIONNELLE uniquement (MySQL/PDO).
//      Mongo a été retiré de ce fichier : il est désormais résolu
//      paresseusement via App\Services\PrefsService (voir public/index.php).
//      Ainsi, le bootstrap n'ouvre jamais Mongo et une panne Atlas ne peut
//      pas faire tomber les routes auth / trajets / réservations.
// EN : RELATIONAL database config only (MySQL/PDO). Mongo was removed from
//      this file: it is now resolved lazily through App\Services\PrefsService
//      (see public/index.php). Bootstrap therefore never opens Mongo, and an
//      Atlas outage can't take down the auth / trips / bookings routes.

// ────────────────────────────────────────────────────────────
// MySQL (PDO) — always from Heroku/AlwaysData ENV
// ────────────────────────────────────────────────────────────
$mysqlHost   = getenv('DB_HOST');
$mysqlDbname = getenv('DB_NAME');
$mysqlUser   = getenv('DB_USER');
$mysqlPass   = getenv('DB_PASS');

// Validate
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $v) {
    if (! getenv($v)) {
        throw new RuntimeException("$v environment variable is required");
    }
}

$dsn = sprintf(
    'mysql:host=%s;dbname=%s;charset=utf8mb4',
    $mysqlHost,
    $mysqlDbname
);

$pdoOptions = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];

// ────────────────────────────────────────────────────────────
// TLS — required by TiDB Cloud Serverless ("Connections using
// insecure transport are prohibited"). TiDB's gateway presents a
// publicly-trusted cert, so we trust the OS CA bundle and do NOT
// pin the hostname (the serverless gateway shares certs across
// hosts). Set DB_SSL=0 to disable for a plain local MySQL.
// FR : TLS exigé par TiDB Cloud Serverless. On fait confiance au
//      bundle CA système sans épingler le nom d'hôte. DB_SSL=0
//      pour un MySQL local non chiffré.
// ────────────────────────────────────────────────────────────
$sslEnabled = getenv('DB_SSL') !== '0';
if ($sslEnabled) {
    // CA bundle : env explicite, sinon emplacements Debian/Heroku usuels.
    $caCandidates = array_filter([
        getenv('DB_SSL_CA') ?: null,
        '/etc/ssl/certs/ca-certificates.crt', // Debian/Ubuntu (Heroku)
        '/etc/pki/tls/certs/ca-bundle.crt',   // RHEL/CentOS
    ]);
    foreach ($caCandidates as $ca) {
        if (is_readable($ca)) {
            $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = $ca;
            break;
        }
    }
    // Ne pas vérifier le CN du serveur • don't pin server cert CN
    if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
        $pdoOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
    }
}

$pdo = new PDO($dsn, $mysqlUser, $mysqlPass, $pdoOptions);

return [
    'pdo' => $pdo,
];
