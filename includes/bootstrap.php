<?php
/**
 * Signature CRM bootstrap: config, database, session, helpers.
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '2.0.0');
define('APP_NAME', 'Signature CRM');

if (!is_file(APP_ROOT . '/config.php')) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Not installed. Open install.php in your browser first.\n");
        exit(1);
    }
    header('Location: install.php');
    exit;
}

$CONFIG = require APP_ROOT . '/config.php';
date_default_timezone_set($CONFIG['timezone'] ?? 'Australia/Melbourne');

if (!empty($CONFIG['debug'])) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once APP_ROOT . '/lib/Http.php';
require_once APP_ROOT . '/lib/GoogleApi.php';
require_once APP_ROOT . '/lib/WindsorApi.php';
require_once APP_ROOT . '/lib/DataForSeoApi.php';
require_once APP_ROOT . '/lib/Sync.php';
require_once APP_ROOT . '/lib/Crawler.php';
require_once APP_ROOT . '/lib/AiVisibility.php';
require_once APP_ROOT . '/lib/Health.php';

function cfg(string $key, $default = null)
{
    global $CONFIG;
    return $CONFIG[$key] ?? $default;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            cfg('db_host', 'localhost'), (int)cfg('db_port', 3306), cfg('db_name'));
        $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $tz = (new DateTime())->format('P');
        $pdo->exec("SET time_zone = '$tz'");
    }
    return $pdo;
}

if (PHP_SAPI !== 'cli') {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name('SIGCRM');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}
