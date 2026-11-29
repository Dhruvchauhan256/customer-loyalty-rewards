<?php

declare(strict_types=1);

/**
 * Core Application Configuration & Environment Loader
 *
 * Reads configuration from environment variables and an optional local .env file.
 * Never stores real database credentials or cryptographic keys in source code.
 */

if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
    define('CONFIG_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'config');
    define('INCLUDES_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'includes');
    define('UPLOADS_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'uploads');
    define('RECEIPTS_UPLOAD_PATH', UPLOADS_PATH . DIRECTORY_SEPARATOR . 'receipts');
    define('LOGS_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'logs');
}

/**
 * Parse a .env file and populate $_ENV / $_SERVER without overwriting existing
 * process environment variables unless $override is true.
 */
function app_load_env(string $envFilePath, bool $override = false): void
{
    // Note: Do not gate on is_readable() because PHP on Windows ACL paths can
    // report false negatives even when the file is readable via file().
    if (!is_file($envFilePath)) {
        return;
    }

    $lines = @file($envFilePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $rawLine) {
        $line = trim($rawLine);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $separatorPos = strpos($line, '=');
        if ($separatorPos === false) {
            continue;
        }

        $name = trim(substr($line, 0, $separatorPos));
        $value = trim(substr($line, $separatorPos + 1));

        if ($name === '' || !preg_match('/^[A-Z0-9_]+$/i', $name)) {
            continue;
        }

        // Handle quoted strings cleanly; strip inline # comments only on unquoted values.
        $length = strlen($value);
        if ($length >= 2 && (
            ($value[0] === '"' && $value[$length - 1] === '"') ||
            ($value[0] === "'" && $value[$length - 1] === "'")
        )) {
            $value = substr($value, 1, -1);
        } else {
            $commentPos = strpos($value, ' #');
            if ($commentPos !== false) {
                $value = trim(substr($value, 0, $commentPos));
            }
        }

        if (!$override && (array_key_exists($name, $_ENV) || getenv($name) !== false)) {
            continue;
        }

        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name . '=' . $value);
    }
}

/**
 * Retrieve an environment variable safely with a fallback default.
 */
function env_value(string $key, ?string $default = null): ?string
{
    if (array_key_exists($key, $_ENV)) {
        return (string) $_ENV[$key];
    }

    if (array_key_exists($key, $_SERVER)) {
        return (string) $_SERVER[$key];
    }

    $val = getenv($key);
    if ($val !== false) {
        return (string) $val;
    }

    return $default;
}

/**
 * Retrieve an integer environment variable safely.
 */
function env_int(string $key, int $default): int
{
    $val = env_value($key);
    if ($val === null || $val === '' || filter_var($val, FILTER_VALIDATE_INT) === false) {
        return $default;
    }

    return (int) $val;
}

/**
 * Retrieve a boolean environment variable safely.
 */
function env_bool(string $key, bool $default = false): bool
{
    $val = env_value($key);
    if ($val === null || $val === '') {
        return $default;
    }

    $parsed = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $parsed ?? $default;
}

/**
 * Detect unreplaced template/placeholder secrets so the app fails closed.
 */
function app_is_placeholder_secret(string $value): bool
{
    $trimmed = trim($value);
    if ($trimmed === '') {
        return true;
    }

    $upper = strtoupper($trimmed);
    foreach (['REPLACE_WITH', 'CHANGE_ME', 'YOUR_KEY', 'EXAMPLE', 'PLACEHOLDER'] as $marker) {
        if (str_contains($upper, $marker)) {
            return true;
        }
    }

    return false;
}

/**
 * Load and validate a 32-byte (256-bit) cryptographic key from environment config.
 * Supports 64-character hex strings (recommended) or "base64:<encoded-32-bytes>".
 *
 * Fails closed with RuntimeException if missing, placeholder, or invalid length.
 */
function app_require_crypto_key(string $envName): string
{
    $raw = trim((string) env_value($envName, ''));

    if (app_is_placeholder_secret($raw)) {
        throw new RuntimeException(
            sprintf('Missing or placeholder cryptographic key for "%s". Configure it in .env.', $envName)
        );
    }

    if (str_starts_with($raw, 'base64:')) {
        $decoded = base64_decode(substr($raw, 7), true);
        if ($decoded === false || strlen($decoded) !== 32) {
            throw new RuntimeException(
                sprintf('Cryptographic key "%s" must decode to exactly 32 bytes.', $envName)
            );
        }
        return $decoded;
    }

    if (strlen($raw) === 64 && ctype_xdigit($raw)) {
        $binary = hex2bin($raw);
        if ($binary !== false && strlen($binary) === 32) {
            return $binary;
        }
    }

    throw new RuntimeException(
        sprintf(
            'Cryptographic key "%s" must be 64 hexadecimal characters (32 bytes) or "base64:<32-bytes>".',
            $envName
        )
    );
}

/**
 * Send baseline HTTP security headers when running under a web server.
 */
function app_send_security_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header(
        "Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; "
        . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://fonts.googleapis.com; "
        . "font-src 'self' https://cdnjs.cloudflare.com https://fonts.gstatic.com; "
        . "img-src 'self' data:; "
        . "object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'"
    );
}

// Auto-load local .env if present (never required in source control; ignored by Git).
app_load_env(ROOT_PATH . DIRECTORY_SEPARATOR . '.env');

// Suppress PHP error display in web responses unless APP_DEBUG=true.
if (!env_bool('APP_DEBUG', false)) {
    @ini_set('display_errors', '0');
    @ini_set('log_errors', '1');
}

// Apply configured timezone safely.
$appTimezone = (string) env_value('APP_TIMEZONE', 'Asia/Kolkata');
if (!@date_default_timezone_set($appTimezone)) {
    date_default_timezone_set('UTC');
}
