<?php

declare(strict_types=1);

/**
 * MySQL PDO Connection Factory
 *
 * Uses strict PDO settings:
 * - PDO::ERRMODE_EXCEPTION (errors throw exceptions cleanly)
 * - PDO::ATTR_EMULATE_PREPARES = false (real MySQL native prepared statements)
 * - utf8mb4 charset and strict SQL mode
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'config.php';

/**
 * Read and validate database configuration values from environment variables.
 *
 * @return array{host:string,port:int,name:string,user:string,pass:string,charset:string}
 */
function db_get_config(): array
{
    $host = trim((string) env_value('DB_HOST', ''));
    $port = env_int('DB_PORT', 3306);
    $name = trim((string) env_value('DB_NAME', ''));
    $user = trim((string) env_value('DB_USER', ''));
    $pass = (string) env_value('DB_PASS', '');
    $charset = trim((string) env_value('DB_CHARSET', 'utf8mb4'));

    if ($host === '' || $name === '' || $user === '') {
        throw new RuntimeException(
            'Incomplete database configuration. Ensure DB_HOST, DB_NAME, and DB_USER are set in .env.'
        );
    }

    if ($charset !== 'utf8mb4') {
        $charset = 'utf8mb4';
    }

    return [
        'host'    => $host,
        'port'    => $port,
        'name'    => $name,
        'user'    => $user,
        'pass'    => $pass,
        'charset' => $charset,
    ];
}

/**
 * Build a safe MySQL PDO DSN string using utf8mb4.
 *
 * @param array{host:string,port:int,name:string,charset:string} $config
 */
function db_build_dsn(array $config): string
{
    return sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['host'],
        (int) $config['port'],
        $config['name'],
        $config['charset']
    );
}

/**
 * Return the hardened PDO driver options used across all database connections.
 *
 * @return array<int, mixed>
 */
function db_pdo_options(): array
{
    return [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
}

/**
 * Return a shared PDO instance for the current request lifecycle.
 */
function get_pdo(bool $forceReconnect = false): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO && !$forceReconnect) {
        return $pdo;
    }

    $config = db_get_config();
    $dsn = db_build_dsn($config);

    try {
        $pdo = new PDO($dsn, $config['user'], $config['pass'], db_pdo_options());
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        return $pdo;
    } catch (PDOException $e) {
        error_log('[VeroBox DB Connection Error] ' . $e->getMessage());

        if (env_bool('APP_DEBUG', false)) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }

        throw new RuntimeException('Unable to connect to the database. Check your local MySQL configuration.', 0, $e);
    }
}
