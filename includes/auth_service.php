<?php

declare(strict_types=1);

/**
 * Authentication Service Layer (Registration, Login, Validation & RBAC Routing)
 *
 * Reuses core session and password helpers from includes/auth.php and
 * prepared PDO statements from config/database.php.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fraud_helper.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'email_service.php';

/**
 * Validate customer registration inputs strictly on the server.
 *
 * @param array<string, mixed> $input
 * @return array{
 *   valid:bool,
 *   errors:array<string, string>,
 *   clean:array{full_name:string,email:string,phone:string,password:string}
 * }
 */
function auth_validate_registration(array $input): array
{
    $fullName        = trim((string) ($input['full_name'] ?? ''));
    $email           = strtolower(trim((string) ($input['email'] ?? '')));
    $phone           = trim((string) ($input['phone'] ?? ''));
    $password        = (string) ($input['password'] ?? '');
    $confirmPassword = (string) ($input['confirm_password'] ?? '');

    $errors = [];

    if ($fullName === '' || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 120) {
        $errors['full_name'] = 'Full name must be between 2 and 120 characters.';
    }

    if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $errors['email'] = 'Please enter a valid email address.';
    }

    $digitsOnly = (string) preg_replace('/\D+/', '', $phone);
    if ($phone === '' || !preg_match('/^\+?[0-9\s\-]{8,20}$/', $phone) || strlen($digitsOnly) < 10 || strlen($digitsOnly) > 15) {
        $errors['phone'] = 'Please enter a valid mobile number (10 to 15 digits).';
    }

    if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        $errors['password'] = 'Password must be at least 8 characters and include both letters and numbers.';
    }

    if ($confirmPassword === '' || $password !== $confirmPassword) {
        $errors['confirm_password'] = 'Password and confirm password do not match.';
    }

    return [
        'valid'  => $errors === [],
        'errors' => $errors,
        'clean'  => [
            'full_name' => $fullName,
            'email'     => $email,
            'phone'     => $phone,
            'password'  => $password,
        ],
    ];
}

/**
 * Register a new customer account using prepared PDO statements.
 * Role is always forced to "customer" server-side.
 *
 * @param array<string, mixed> $input
 * @return array{success:bool,user_id:?int,errors:array<string, string>}
 */
function auth_register_customer(PDO $pdo, array $input): array
{
    $validation = auth_validate_registration($input);
    if (!$validation['valid']) {
        return [
            'success' => false,
            'user_id' => null,
            'errors'  => $validation['errors'],
        ];
    }

    $clean = $validation['clean'];

    try {
        $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $checkStmt->execute([':email' => $clean['email']]);
        if ($checkStmt->fetch() !== false) {
            return [
                'success' => false,
                'user_id' => null,
                'errors'  => ['email' => 'An account with this email address already exists.'],
            ];
        }

        $passwordHash = auth_hash_password($clean['password']);

        $insertStmt = $pdo->prepare(
            "INSERT INTO users (full_name, email, phone, password_hash, role, points_balance, lifetime_points, status)
             VALUES (:full_name, :email, :phone, :password_hash, 'customer', 0, 0, 'active')"
        );
        $insertStmt->execute([
            ':full_name'     => $clean['full_name'],
            ':email'         => $clean['email'],
            ':phone'         => $clean['phone'],
            ':password_hash' => $passwordHash,
        ]);

        $newUserId = (int) $pdo->lastInsertId();

        $welcomeEmailId = email_queue_event($pdo, [
            'user_id'         => $newUserId,
            'recipient_email' => $clean['email'],
            'recipient_name'  => $clean['full_name'],
            'event_type'      => 'welcome_registration',
            'dedup_key'       => 'welcome_registration:user:' . $newUserId,
            'template_data'   => [
                'customer_name' => $clean['full_name'],
                'reference'     => $clean['email'],
            ],
        ]);
        if ($welcomeEmailId !== null) {
            email_dispatch_queued($pdo, $welcomeEmailId);
        }

        return [
            'success' => true,
            'user_id' => $newUserId,
            'errors'  => [],
        ];
    } catch (PDOException $e) {
        // Handle race-condition duplicate email cleanly without leaking SQL details.
        if (str_starts_with((string) $e->getCode(), '23')) {
            return [
                'success' => false,
                'user_id' => null,
                'errors'  => ['email' => 'An account with this email address already exists.'],
            ];
        }

        error_log('[VeroBox Register Error] ' . $e->getMessage());
        return [
            'success' => false,
            'user_id' => null,
            'errors'  => ['general' => 'Registration could not be completed right now. Please try again.'],
        ];
    }
}

/**
 * Resolve role-based landing path after authentication.
 */
function auth_role_redirect_path(string $role, string $prefix = ''): string
{
    return $role === 'admin'
        ? $prefix . 'admin/dashboard.php'
        : $prefix . 'customer/dashboard.php';
}

function auth_login_rate_limit_file(string $ip, string $normalizedEmail, ?string $dir = null): string
{
    $baseDir = $dir ?? (defined('LOGS_PATH') ? LOGS_PATH : (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs'));
    if (!is_dir($baseDir)) {
        @mkdir($baseDir, 0750, true);
    }
    $hash = hash('sha256', $ip . '|' . $normalizedEmail);
    return $baseDir . DIRECTORY_SEPARATOR . 'login_ratelimit_' . $hash . '.json';
}

function auth_login_rate_limit_allowed(string $ip, string $normalizedEmail, ?string $dir = null): bool
{
    $cfg  = fraud_get_rate_limit_config();
    $file = auth_login_rate_limit_file($ip, $normalizedEmail, $dir);
    if (!is_file($file)) {
        return true;
    }

    $raw = @file_get_contents($file);
    $timestamps = is_string($raw) ? json_decode($raw, true) : [];
    if (!is_array($timestamps)) {
        return true;
    }

    $cutoff = time() - ($cfg['window_minutes'] * 60);
    $recent = array_values(array_filter($timestamps, static fn($ts): bool => is_int($ts) && $ts >= $cutoff));
    return count($recent) < $cfg['ip_max_fails'];
}

function auth_login_rate_limit_record_failure(string $ip, string $normalizedEmail, ?string $dir = null): void
{
    $cfg  = fraud_get_rate_limit_config();
    $file = auth_login_rate_limit_file($ip, $normalizedEmail, $dir);
    $now  = time();
    $cutoff = $now - ($cfg['window_minutes'] * 60);

    $recent = [];
    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : [];
        if (is_array($decoded)) {
            $recent = array_values(array_filter($decoded, static fn($ts): bool => is_int($ts) && $ts >= $cutoff));
        }
    }

    $recent[] = $now;
    @file_put_contents($file, json_encode($recent), LOCK_EX);
}

function auth_login_rate_limit_clear(string $ip, string $normalizedEmail, ?string $dir = null): void
{
    $file = auth_login_rate_limit_file($ip, $normalizedEmail, $dir);
    if (is_file($file)) {
        @unlink($file);
    }
}

/**
 * Attempt user login for either customer or administrator via PDO.
 * Regenerates session ID on success and returns generic errors on failure.
 *
 * @return array{success:bool,role:?string,redirect:?string,error:?string}
 */
function auth_attempt_login(PDO $pdo, string $email, string $password, ?string $rateLimitDir = null): array
{
    $normalizedEmail = strtolower(trim($email));
    $clientIp        = fraud_get_client_ip();

    if ($normalizedEmail === '' || $password === '' || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
        return [
            'success'  => false,
            'role'     => null,
            'redirect' => null,
            'error'    => 'Invalid email or password.',
        ];
    }

    if (!auth_login_rate_limit_allowed($clientIp, $normalizedEmail, $rateLimitDir)) {
        return [
            'success'  => false,
            'role'     => null,
            'redirect' => null,
            'error'    => 'Too many failed sign-in attempts. Please wait before trying again.',
        ];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, password_hash, role, status
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $stmt->execute([':email' => $normalizedEmail]);
        $user = $stmt->fetch();

        if ($user === false || !auth_verify_password($password, (string) $user['password_hash'])) {
            auth_login_rate_limit_record_failure($clientIp, $normalizedEmail, $rateLimitDir);
            return [
                'success'  => false,
                'role'     => null,
                'redirect' => null,
                'error'    => 'Invalid email or password.',
            ];
        }

        if ((string) $user['status'] !== 'active') {
            return [
                'success'  => false,
                'role'     => null,
                'redirect' => null,
                'error'    => 'Your account is currently suspended. Please contact factory support.',
            ];
        }

        if (auth_needs_rehash((string) $user['password_hash'])) {
            $newHash = auth_hash_password($password);
            $rehashStmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
            $rehashStmt->execute([':hash' => $newHash, ':id' => (int) $user['id']]);
        }

        $loginTsStmt = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
        $loginTsStmt->execute([':id' => (int) $user['id']]);

        auth_login_rate_limit_clear($clientIp, $normalizedEmail, $rateLimitDir);
        auth_login_user($user);

        $role = (string) $user['role'];

        return [
            'success'  => true,
            'role'     => $role,
            'redirect' => auth_role_redirect_path($role),
            'error'    => null,
        ];
    } catch (PDOException $e) {
        error_log('[VeroBox Login Error] ' . $e->getMessage());
        return [
            'success'  => false,
            'role'     => null,
            'redirect' => null,
            'error'    => 'Unable to sign in right now. Please try again shortly.',
        ];
    }
}

/**
 * Evaluate route authorization deterministically without exiting (used for testing & guards).
 *
 * @return array{allowed:bool,http_code:int,redirect:?string}
 */
function auth_evaluate_route_access(?string $requiredRole = null): array
{
    if (!auth_is_logged_in()) {
        return [
            'allowed'   => false,
            'http_code' => 302,
            'redirect'  => 'login.php',
        ];
    }

    $currentRole = auth_current_role();
    if ($requiredRole !== null && $currentRole !== $requiredRole) {
        return [
            'allowed'   => false,
            'http_code' => 403,
            'redirect'  => auth_role_redirect_path((string) $currentRole),
        ];
    }

    return [
        'allowed'   => true,
        'http_code' => 200,
        'redirect'  => null,
    ];
}
