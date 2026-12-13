<?php
declare(strict_types=1);

/**
 * Database & Security Configuration Template
 * Copy this file to `config/database.php` (gitignored) and set credentials via
 * environment variables or a local `config/db.local.php` file.
 */

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Vary: Origin');

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'database.php') {
    http_response_code(403);
    exit('403 Forbidden');
}

// Optional local override (gitignored)
$localCfg = __DIR__ . '/db.local.php';
if (is_file($localCfg) && is_readable($localCfg)) {
    require_once $localCfg;
}

if (!defined('DB_HOST')) define('DB_HOST', getenv('NOISE_DB_HOST') ?: '127.0.0.1');
if (!defined('DB_PORT')) define('DB_PORT', getenv('NOISE_DB_PORT') ?: '3306');
if (!defined('DB_NAME')) define('DB_NAME', getenv('NOISE_DB_NAME') ?: 'smart_classroom_noise_db');
if (!defined('DB_USER')) define('DB_USER', getenv('NOISE_DB_USER') ?: 'noise_app_user');
if (!defined('DB_PASS')) define('DB_PASS', getenv('NOISE_DB_PASS') ?: 'CHANGE_ME_STRONG_PASSWORD');

function getIgtsDbConnection(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 3,
    ]);
    return $pdo;
}

function hasIgtsUntrustedOriginOrReferer(): bool {
    $origin  = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $referer = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
    if ($origin === '' && $referer === '') {
        return false;
    }

    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($host === '') {
        return true;
    }

    foreach ([$origin, $referer] as $hdr) {
        if ($hdr === '') {
            continue;
        }
        $parsedHost = strtolower((string)(parse_url($hdr, PHP_URL_HOST) ?? ''));
        $parsedPort = parse_url($hdr, PHP_URL_PORT);
        $fullHost   = $parsedPort ? ($parsedHost . ':' . $parsedPort) : $parsedHost;
        if ($parsedHost === $host || $fullHost === $host) {
            return false;
        }
    }
    return true;
}
