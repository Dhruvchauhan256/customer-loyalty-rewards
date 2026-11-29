<?php

declare(strict_types=1);

/**
 * CSRF Protection & Safe HTML Output Escaping Helpers
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';

/**
 * Return the active session CSRF token, generating one via CSPRNG if absent.
 */
function csrf_token(): string
{
    auth_start_session();

    if (empty($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['_csrf_token'];
}

/**
 * Rotate the CSRF token (recommended after authentication or sensitive operations).
 */
function csrf_rotate_token(): string
{
    auth_start_session();
    $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['_csrf_token'];
}

/**
 * Render an escaped HTML hidden form field containing the CSRF token.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Verify a submitted CSRF token in constant time using hash_equals().
 */
function csrf_verify(?string $submittedToken): bool
{
    auth_start_session();

    $sessionToken = $_SESSION['_csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '' || !is_string($submittedToken) || $submittedToken === '') {
        return false;
    }

    return hash_equals($sessionToken, $submittedToken);
}

/**
 * Fail closed with HTTP 403 if a POST request lacks a valid CSRF token.
 */
function csrf_require_valid_post(): void
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        http_response_code(405);
        exit('Method Not Allowed.');
    }

    $submitted = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    $submittedStr = is_string($submitted) ? $submitted : null;

    if (!csrf_verify($submittedStr)) {
        http_response_code(403);
        exit('Invalid or expired CSRF security token. Please refresh the page and try again.');
    }
}

/**
 * Escape untrusted values safely for HTML rendering (XSS prevention).
 */
if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
