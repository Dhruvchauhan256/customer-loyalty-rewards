<?php

declare(strict_types=1);

/**
 * Authentication, Secure Session & Role-Based Access Control (RBAC) Helpers
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';

/**
 * Determine if the current request uses HTTPS.
 */
function auth_is_https(): bool
{
    if (env_bool('SESSION_FORCE_SECURE', false)) {
        return true;
    }

    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    return isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443;
}

/**
 * Start a hardened PHP session and enforce idle timeout & User-Agent binding.
 */
function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (headers_sent()) {
        return;
    }

    $sessionName = trim((string) env_value('SESSION_NAME', 'VEROBOX_SESSID'));
    if ($sessionName === '' || !preg_match('/^[A-Za-z0-9_]+$/', $sessionName)) {
        $sessionName = 'VEROBOX_SESSID';
    }

    $lifetime = max(300, env_int('SESSION_LIFETIME', 3600));

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');

    session_name($sessionName);
    session_set_cookie_params([
        'lifetime' => 0, // Session cookie expires when browser closes; idle expiry handled server-side.
        'path'     => '/',
        'domain'   => '',
        'secure'   => auth_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();

    $now = time();
    $currentUaHash = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'cli-or-unknown'));

    // Enforce idle session expiration when user is authenticated.
    if (isset($_SESSION['auth']['user_id'])) {
        $lastActivity = (int) ($_SESSION['auth']['last_activity'] ?? 0);
        $storedUaHash = (string) ($_SESSION['auth']['ua_hash'] ?? '');

        if (($lastActivity > 0 && ($now - $lastActivity) > $lifetime) ||
            ($storedUaHash !== '' && !hash_equals($storedUaHash, $currentUaHash))) {
            auth_logout_user();
            // Restart clean anonymous session for flash message delivery.
            if (!headers_sent() && session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            return;
        }

        $_SESSION['auth']['last_activity'] = $now;
    }
}

/**
 * Establish an authenticated session for a verified user and regenerate session ID
 * to prevent session fixation attacks.
 *
 * @param array{id:int|string,role:string,full_name:string,email:string} $user
 */
function auth_login_user(array $user): void
{
    auth_start_session();

    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }

    $uaHash = hash('sha256', (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'cli-or-unknown'));
    $now = time();

    $_SESSION['auth'] = [
        'user_id'       => (int) $user['id'],
        'role'          => (string) $user['role'],
        'full_name'     => (string) $user['full_name'],
        'email'         => (string) $user['email'],
        'ua_hash'       => $uaHash,
        'logged_in_at'  => $now,
        'last_activity' => $now,
    ];

    // Rotate CSRF token on login boundary.
    $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Destroy the active session and clear its cookie safely.
 */
function auth_logout_user(): void
{
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        session_start();
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies') && !headers_sent()) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool) $params['secure'],
            (bool) $params['httponly']
        );
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function auth_is_logged_in(): bool
{
    auth_start_session();
    return isset($_SESSION['auth']['user_id']) && (int) $_SESSION['auth']['user_id'] > 0;
}

/**
 * @return array<string, mixed>|null
 */
function auth_current_user(): ?array
{
    if (!auth_is_logged_in()) {
        return null;
    }

    return $_SESSION['auth'];
}

function auth_current_user_id(): ?int
{
    $user = auth_current_user();
    return $user !== null ? (int) $user['user_id'] : null;
}

function auth_current_role(): ?string
{
    $user = auth_current_user();
    return $user !== null ? (string) $user['role'] : null;
}

function auth_is_admin(): bool
{
    return auth_current_role() === 'admin';
}

function auth_is_customer(): bool
{
    return auth_current_role() === 'customer';
}

/**
 * Require an authenticated session on HTML pages.
 */
function auth_require_login(string $loginUrl = '../login.php'): void
{
    if (!auth_is_logged_in()) {
        $_SESSION['_flash'][] = ['type' => 'warning', 'message' => 'Please sign in to continue.'];
        header('Location: ' . $loginUrl);
        exit;
    }
}

/**
 * Require a specific role ('customer' or 'admin') on HTML pages.
 */
function auth_require_role(string $requiredRole, string $loginUrl = '../login.php'): void
{
    auth_require_login($loginUrl);

    if (auth_current_role() !== $requiredRole) {
        http_response_code(403);
        $_SESSION['_flash'][] = ['type' => 'error', 'message' => 'Access denied for your account role.'];
        $fallback = auth_is_admin() ? '../admin/dashboard.php' : '../customer/dashboard.php';
        header('Location: ' . $fallback);
        exit;
    }

    if (function_exists('get_pdo')) {
        try {
            $pdo = get_pdo();
            $stStmt = $pdo->prepare('SELECT status FROM users WHERE id = :id LIMIT 1');
            $stStmt->execute([':id' => (int) auth_current_user_id()]);
            $status = $stStmt->fetchColumn();
            if ($status !== false && (string) $status !== 'active') {
                auth_logout_user();
                if (!headers_sent() && session_status() === PHP_SESSION_NONE) {
                    session_start();
                }
                $_SESSION['_flash'][] = ['type' => 'error', 'message' => 'Your account is currently suspended. Please contact factory support.'];
                header('Location: ' . $loginUrl);
                exit;
            }
        } catch (Throwable $e) {
            // Fall back to session check if DB is unavailable in isolated unit tests.
        }
    }
}

function auth_require_admin(string $loginUrl = '../login.php'): void
{
    auth_require_role('admin', $loginUrl);
}

function auth_require_customer(string $loginUrl = '../login.php'): void
{
    auth_require_role('customer', $loginUrl);
}

/**
 * Require authenticated role for JSON API endpoints (returns 401/403 JSON instead of redirect).
 */
function auth_require_api_role(?string $requiredRole = null): void
{
    if (!auth_is_logged_in()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['error' => 'Authentication required.']);
        exit;
    }

    if ($requiredRole !== null && auth_current_role() !== $requiredRole) {
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['error' => 'Insufficient permissions.']);
        exit;
    }
}

/**
 * Hash a user password securely using PHP's default strong algorithm (bcrypt/Argon2).
 */
function auth_hash_password(string $plainPassword): string
{
    if ($plainPassword === '') {
        throw new InvalidArgumentException('Password cannot be empty.');
    }

    return password_hash($plainPassword, PASSWORD_DEFAULT);
}

function auth_verify_password(string $plainPassword, string $passwordHash): bool
{
    if ($plainPassword === '' || $passwordHash === '') {
        return false;
    }

    return password_verify($plainPassword, $passwordHash);
}

function auth_needs_rehash(string $passwordHash): bool
{
    return password_needs_rehash($passwordHash, PASSWORD_DEFAULT);
}
