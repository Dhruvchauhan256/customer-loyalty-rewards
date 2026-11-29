<?php

declare(strict_types=1);

/**
 * Customer Profile & Account Management Service (Task 12)
 *
 * Security & Isolation Guarantees:
 * - Strictly scoped to the authenticated customer's $customerId and role = 'customer'.
 * - Only permits updating full_name and phone (never email, role, status, or points).
 * - Password changes verify current password via auth_verify_password() and hash with auth_hash_password().
 * - Records audit_logs entries for profile updates and password changes.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'auth.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'customer_dashboard_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_catalog_service.php';

/**
 * Validate permitted customer profile update fields (full_name and phone).
 *
 * @param array<string, mixed> $input
 * @return array{
 *   valid:bool,
 *   errors:array<string, string>,
 *   clean:array{full_name:string,phone:string}
 * }
 */
function customer_profile_validate_update(array $input): array
{
    $fullName = trim((string) ($input['full_name'] ?? ''));
    $phone    = trim((string) ($input['phone'] ?? ''));
    $errors   = [];

    if ($fullName === '' || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 120) {
        $errors['full_name'] = 'Full name must be between 2 and 120 characters.';
    }

    $digitsOnly = (string) preg_replace('/\D+/', '', $phone);
    if ($phone === '' || !preg_match('/^\+?[0-9\s\-]{8,20}$/', $phone) || strlen($digitsOnly) < 10 || strlen($digitsOnly) > 15) {
        $errors['phone'] = 'Please enter a valid mobile number (10 to 15 digits).';
    }

    return [
        'valid'  => $errors === [],
        'errors' => $errors,
        'clean'  => [
            'full_name' => $fullName,
            'phone'     => $phone,
        ],
    ];
}

/**
 * Update permitted personal information (full_name, phone) for $customerId.
 *
 * @param array<string, mixed> $input
 * @return array{success:bool,errors:array<string, string>}
 */
function customer_profile_update_info(PDO $pdo, int $customerId, array $input): array
{
    if ($customerId <= 0) {
        return ['success' => false, 'errors' => ['general' => 'Invalid customer session.']];
    }

    $validation = customer_profile_validate_update($input);
    if (!$validation['valid']) {
        return ['success' => false, 'errors' => $validation['errors']];
    }

    $clean = $validation['clean'];

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare(
            "SELECT id, full_name, phone, status
             FROM users
             WHERE id = :id AND role = 'customer'
             FOR UPDATE"
        );
        $lockStmt->execute([':id' => $customerId]);
        $userRow = $lockStmt->fetch();

        if ($userRow === false || (string) $userRow['status'] !== 'active') {
            $pdo->rollBack();
            return ['success' => false, 'errors' => ['general' => 'Customer account is unavailable.']];
        }

        $updStmt = $pdo->prepare(
            "UPDATE users
             SET full_name = :full_name,
                 phone = :phone
             WHERE id = :id AND role = 'customer'"
        );
        $updStmt->execute([
            ':full_name' => $clean['full_name'],
            ':phone'     => $clean['phone'],
            ':id'        => $customerId,
        ]);

        catalog_log_audit(
            $pdo,
            $customerId,
            'update_customer_profile',
            'user',
            $customerId,
            'Updated customer personal profile information (name/phone).'
        );

        $pdo->commit();

        if (isset($_SESSION['auth']['user_id']) && (int) $_SESSION['auth']['user_id'] === $customerId) {
            $_SESSION['auth']['full_name'] = $clean['full_name'];
        }

        return ['success' => true, 'errors' => []];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Customer Profile Update Error] ' . $e->getMessage());
        return ['success' => false, 'errors' => ['general' => 'Unable to update your profile right now.']];
    }
}

/**
 * Validate password change inputs on the server.
 *
 * @param array<string, mixed> $input
 * @return array{valid:bool,errors:array<string, string>}
 */
function customer_profile_validate_password_change(array $input): array
{
    $currentPassword = (string) ($input['current_password'] ?? '');
    $newPassword     = (string) ($input['new_password'] ?? '');
    $confirmPassword = (string) ($input['confirm_password'] ?? '');

    $errors = [];

    if ($currentPassword === '') {
        $errors['current_password'] = 'Please enter your current password.';
    }

    if (strlen($newPassword) < 8 || !preg_match('/[A-Za-z]/', $newPassword) || !preg_match('/\d/', $newPassword)) {
        $errors['new_password'] = 'New password must be at least 8 characters and include both letters and numbers.';
    }

    if ($confirmPassword === '' || $newPassword !== $confirmPassword) {
        $errors['confirm_password'] = 'New password and confirmation do not match.';
    }

    if ($currentPassword !== '' && $newPassword !== '' && hash_equals($currentPassword, $newPassword)) {
        $errors['new_password'] = 'New password must be different from your current password.';
    }

    return [
        'valid'  => $errors === [],
        'errors' => $errors,
    ];
}

/**
 * Change a customer's password after verifying their current password.
 * Regenerates the active session ID and rotates the CSRF token on success.
 * (Note: File-based $_SESSION architecture does not maintain a DB session index
 * for cross-device invalidation without schema additions.)
 *
 * @param array<string, mixed> $input
 * @return array{success:bool,errors:array<string, string>}
 */
function customer_profile_change_password(PDO $pdo, int $customerId, array $input): array
{
    if ($customerId <= 0) {
        return ['success' => false, 'errors' => ['general' => 'Invalid customer session.']];
    }

    $validation = customer_profile_validate_password_change($input);
    if (!$validation['valid']) {
        return ['success' => false, 'errors' => $validation['errors']];
    }

    $currentPassword = (string) ($input['current_password'] ?? '');
    $newPassword     = (string) ($input['new_password'] ?? '');

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare(
            "SELECT id, password_hash, status
             FROM users
             WHERE id = :id AND role = 'customer'
             FOR UPDATE"
        );
        $lockStmt->execute([':id' => $customerId]);
        $userRow = $lockStmt->fetch();

        if ($userRow === false || (string) $userRow['status'] !== 'active') {
            $pdo->rollBack();
            return ['success' => false, 'errors' => ['general' => 'Customer account is unavailable.']];
        }

        if (!auth_verify_password($currentPassword, (string) $userRow['password_hash'])) {
            $pdo->rollBack();
            return ['success' => false, 'errors' => ['current_password' => 'Current password is incorrect.']];
        }

        $newHash = auth_hash_password($newPassword);

        $updStmt = $pdo->prepare(
            "UPDATE users
             SET password_hash = :hash
             WHERE id = :id AND role = 'customer'"
        );
        $updStmt->execute([
            ':hash' => $newHash,
            ':id'   => $customerId,
        ]);

        catalog_log_audit(
            $pdo,
            $customerId,
            'change_customer_password',
            'user',
            $customerId,
            'Customer changed account password.'
        );

        $pdo->commit();

        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }

        return ['success' => true, 'errors' => []];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Customer Password Change Error] ' . $e->getMessage());
        return ['success' => false, 'errors' => ['general' => 'Unable to change your password right now.']];
    }
}
