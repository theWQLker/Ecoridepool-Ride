<?php

/**
 * Lancé une fois, avant tous les tests.
 * EN: runs once, before every test.
 */

require __DIR__ . '/../vendor/autoload.php';

// Première chose faite : sans la base de test, rien ne démarre.
Tests\TestDatabase::refuseAnyOtherDatabase((string) getenv('DB_NAME'));

// Le même réglage qu'en ligne (public/index.php).
ini_set('zend.exception_ignore_args', '1');

// La connexion ouvre une session. En ligne de commande il n'y a pas de cookie :
// on ouvre la session ici, avant que PHPUnit n'écrive à l'écran.
// EN: opened before any output, since there is no browser cookie here.
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_start();
