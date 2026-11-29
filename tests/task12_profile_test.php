<?php

declare(strict_types=1);

/**
 * Task 12 Customer Profile & Account Management Verification Suite
 *
 * Covers:
 *  - Customer RBAC, CSRF, and session-derived identity enforcement
 *  - Navigation links to customer/profile.php
 *  - Profile viewing (safe fields only, recent claims & redemptions)
 *  - Valid and invalid profile updates (email/role/points immutable)
 *  - Password change, incorrect current password, weak/mismatched password
 *  - Customer isolation and admin-role rejection on customer profile helpers
 */

ob_start();

$root = dirname(__DIR__);

$testHmacKey = bin2hex(random_bytes(32));
$testEncKey  = bin2hex(random_bytes(32));
$_ENV['APP_CODE_HMAC_KEY'] = $testHmacKey;
$_ENV['APP_CODE_ENC_KEY']  = $testEncKey;
putenv('APP_CODE_HMAC_KEY=' . $testHmacKey);
putenv('APP_CODE_ENC_KEY=' . $testEncKey);

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/csrf.php';
require_once $root . '/includes/customer_profile_service.php';

$passed = 0;
$failed = 0;

function t12_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

echo "=== VeroBox Rewards: Task 12 Customer Profile Verification ===\n";

$profileSrc   = (string) file_get_contents($root . '/customer/profile.php');
$custDashSrc  = (string) file_get_contents($root . '/customer/dashboard.php');
$custClaimSrc = (string) file_get_contents($root . '/customer/claim.php');
$custRewSrc   = (string) file_get_contents($root . '/customer/rewards.php');
$custNotifSrc = (string) file_get_contents($root . '/customer/notifications.php');

t12_assert(
    str_contains($profileSrc, "auth_require_customer('../login.php');") && str_contains($profileSrc, 'csrf_require_valid_post();'),
    'customer/profile.php enforces customer RBAC & CSRF'
);
t12_assert(
    str_contains($profileSrc, '$customerId       = (int) auth_current_user_id();')
    && !str_contains($profileSrc, '$_GET[\'user_id\']')
    && !str_contains($profileSrc, '$_POST[\'user_id\']'),
    'customer/profile.php derives customer ID strictly from session'
);
t12_assert(
    str_contains($custDashSrc, 'profile.php')
    && str_contains($custClaimSrc, 'profile.php')
    && str_contains($custRewSrc, 'profile.php')
    && str_contains($custNotifSrc, 'profile.php'),
    'Customer navigation links to profile.php across all customer pages'
);

// Unauthorized access check (unauthenticated & admin role)
$_SESSION = [];
t12_assert(auth_is_logged_in() === false, 'Unauthenticated session rejected by auth_is_logged_in()');
$_SESSION['auth'] = ['user_id' => 1, 'role' => 'admin', 'full_name' => 'Admin', 'email' => 'admin@verobox-dev.local'];
t12_assert(auth_is_customer() === false, 'Admin role rejected from customer-only authorization check');
$_SESSION = [];
t12_assert(csrf_verify('invalid-token') === false, 'Invalid CSRF token rejected');

try {
    $host = env_value('DB_HOST', '127.0.0.1');
    $port = env_value('DB_PORT', '3306');
    $user = env_value('DB_USER', 'root');
    $pass = env_value('DB_PASS', '');

    $adminPdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );

    $testDb = 'verobox_t12_' . bin2hex(random_bytes(4));
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $schemaSql = str_replace('`verobox_rewards`', '`' . $testDb . '`', (string) file_get_contents($root . '/sql/schema.sql'));
    $seedSql   = str_replace('`verobox_rewards`', '`' . $testDb . '`', (string) file_get_contents($root . '/sql/seed.sql'));
    $adminPdo->exec($schemaSql);
    $adminPdo->exec($seedSql);

    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$testDb};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );

    // 1. Profile viewing & recent activity
    $ananya = customer_dashboard_get_profile($pdo, 2);
    t12_assert(
        $ananya !== null
        && $ananya['email'] === 'ananya.sharma@verobox-dev.local'
        && !array_key_exists('password_hash', $ananya)
        && !empty($ananya['created_at']),
        'Customer profile view returns safe fields including created_at without password_hash'
    );

    $claims = customer_dashboard_get_claims($pdo, 2);
    $reds   = customer_dashboard_get_redemptions($pdo, 2);
    t12_assert(count($claims) === 3 && count($reds) === 1, 'Recent claims and redemptions reflect customer records');

    // 2. Invalid profile updates rejected
    $badName = customer_profile_update_info($pdo, 2, ['full_name' => 'A', 'phone' => '+91 9876543210']);
    t12_assert(!$badName['success'] && isset($badName['errors']['full_name']), 'Too-short full name rejected');

    $badPhone = customer_profile_update_info($pdo, 2, ['full_name' => 'Ananya Sharma', 'phone' => '12345']);
    t12_assert(!$badPhone['success'] && isset($badPhone['errors']['phone']), 'Invalid phone number rejected');

    // 3. Valid profile update succeeds and ignores immutable fields (email, role, points_balance)
    $updOk = customer_profile_update_info($pdo, 2, [
        'full_name'      => 'Ananya K. Sharma',
        'phone'          => '+91 9811223344',
        'email'          => 'attacker@evil.local',
        'role'           => 'admin',
        'points_balance' => 999999,
    ]);
    t12_assert($updOk['success'], 'Valid profile update succeeds');

    $ananyaAfter = customer_dashboard_get_profile($pdo, 2);
    $rohanAfter  = customer_dashboard_get_profile($pdo, 3);
    t12_assert(
        $ananyaAfter !== null
        && $ananyaAfter['full_name'] === 'Ananya K. Sharma'
        && $ananyaAfter['phone'] === '+91 9811223344'
        && $ananyaAfter['email'] === 'ananya.sharma@verobox-dev.local'
        && (int) $ananyaAfter['points_balance'] === 250,
        'Profile update saves permitted fields and keeps email, role, and points immutable'
    );
    t12_assert($rohanAfter !== null && $rohanAfter['full_name'] === 'Rohan Verma', 'Customer B profile remains untouched (isolation)');

    // 4. Incorrect current password rejected
    $wrongPass = customer_profile_change_password($pdo, 2, [
        'current_password' => 'WrongPassword123',
        'new_password'     => 'NewSecurePass99',
        'confirm_password' => 'NewSecurePass99',
    ]);
    t12_assert(!$wrongPass['success'] && isset($wrongPass['errors']['current_password']), 'Incorrect current password rejected');

    // 5. Weak & mismatched password rejected
    $weakPass = customer_profile_change_password($pdo, 2, [
        'current_password' => 'CustomerDev!2026',
        'new_password'     => 'short',
        'confirm_password' => 'short',
    ]);
    t12_assert(!$weakPass['success'] && isset($weakPass['errors']['new_password']), 'Weak new password rejected');

    $mismatchPass = customer_profile_change_password($pdo, 2, [
        'current_password' => 'CustomerDev!2026',
        'new_password'     => 'NewSecurePass99',
        'confirm_password' => 'DifferentPass99',
    ]);
    t12_assert(!$mismatchPass['success'] && isset($mismatchPass['errors']['confirm_password']), 'Mismatched password confirmation rejected');

    // 6. Valid password change succeeds and verifies with auth_verify_password()
    $passOk = customer_profile_change_password($pdo, 2, [
        'current_password' => 'CustomerDev!2026',
        'new_password'     => 'NewSecurePass99',
        'confirm_password' => 'NewSecurePass99',
    ]);
    t12_assert($passOk['success'], 'Valid password change succeeds');

    $newHash = (string) $pdo->query('SELECT password_hash FROM users WHERE id = 2')->fetchColumn();
    t12_assert(
        auth_verify_password('NewSecurePass99', $newHash) && !auth_verify_password('CustomerDev!2026', $newHash),
        'New password hash verified and old password invalidated'
    );

    // 7. Admin user cannot be updated via customer profile helpers
    $adminBlockedInfo = customer_profile_update_info($pdo, 1, ['full_name' => 'Hacked Admin', 'phone' => '+91 9999999999']);
    $adminBlockedPass = customer_profile_change_password($pdo, 1, [
        'current_password' => 'AdminDev!2026',
        'new_password'     => 'NewAdminPass99',
        'confirm_password' => 'NewAdminPass99',
    ]);
    t12_assert(!$adminBlockedInfo['success'] && !$adminBlockedPass['success'], 'Admin account protected from customer profile helpers');

    // 8. Audit logs recorded
    $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE admin_id = 2 AND action IN ('update_customer_profile', 'change_customer_password')")->fetchColumn();
    t12_assert($auditCount === 2, 'Audit logs recorded profile update and password change');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
