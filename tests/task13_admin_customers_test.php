<?php

declare(strict_types=1);

/**
 * Task 13 Admin Customer Management Verification Suite
 *
 * Covers:
 *  - Admin RBAC, CSRF, and active Customers navigation links
 *  - Search, status filters, and pagination (excluding admin accounts & password_hash)
 *  - Read-only customer profile, points balance, ledger, claims, and redemptions detail view
 *  - Admin-account protection & self-suspension prevention
 *  - Required audit reason & audit_logs recording for status transitions
 *  - Suspended customer enforcement on login, profile, and loyalty workflows
 *  - Financial immutability across status changes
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
require_once $root . '/includes/auth_service.php';
require_once $root . '/includes/csrf.php';
require_once $root . '/includes/admin_customer_service.php';
require_once $root . '/includes/customer_profile_service.php';
require_once $root . '/includes/reward_service.php';

$passed = 0;
$failed = 0;

function t13_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 13 Admin Customer Management Verification ===\n";

$custPageSrc = (string) file_get_contents($root . '/admin/customers.php');
$admDashSrc  = (string) file_get_contents($root . '/admin/dashboard.php');
$authSrc     = (string) file_get_contents($root . '/includes/auth.php');

t13_assert(
    str_contains($custPageSrc, "auth_require_admin('../login.php');") && str_contains($custPageSrc, 'csrf_require_valid_post();'),
    'admin/customers.php enforces admin RBAC & CSRF'
);
t13_assert(
    str_contains($admDashSrc, 'customers.php'),
    'Admin navigation links to customers.php'
);
t13_assert(
    str_contains($authSrc, 'SELECT status FROM users WHERE id = :id LIMIT 1'),
    'auth_require_role() enforces live DB active account status'
);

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

    $testDb = 'verobox_t13_' . bin2hex(random_bytes(4));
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

    // 1. Directory listing, search, status filter, pagination
    $allList = admin_customer_list($pdo, '', 'all', 1, 2);
    $page2   = admin_customer_list($pdo, '', 'all', 2, 2);
    t13_assert(
        $allList['total'] === 4 && $allList['total_pages'] === 2 && count($allList['items']) === 2 && count($page2['items']) === 2,
        'Directory paginates 4 seeded customers (excluding admin) cleanly'
    );
    t13_assert(!array_key_exists('password_hash', $allList['items'][0]), 'Directory excludes password_hash');

    $searchEmail = admin_customer_list($pdo, 'rohan.verma', 'all', 1, 15);
    t13_assert(count($searchEmail['items']) === 1 && (int) $searchEmail['items'][0]['id'] === 3, 'Search by email locates exact customer');

    $searchPhone = admin_customer_list($pdo, '9000000004', 'all', 1, 15);
    t13_assert(count($searchPhone['items']) === 1 && (int) $searchPhone['items'][0]['id'] === 4, 'Search by phone locates exact customer');

    $suspendedList = admin_customer_list($pdo, '', 'suspended', 1, 15);
    t13_assert(count($suspendedList['items']) === 1 && (int) $suspendedList['items'][0]['id'] === 5, 'Status filter returns only suspended customers');

    // 2. Customer detail view (Ananya #2)
    $detail = admin_customer_get_detail($pdo, 2);
    t13_assert(
        $detail !== null
        && (int) $detail['balance']['points_balance'] === 250
        && count($detail['transactions']) >= 1
        && count($detail['claims']) === 3
        && count($detail['redemptions']) === 1,
        'Customer detail returns read-only profile, balance, ledger, claims, and redemptions'
    );

    // 3. Admin-account protection & self-suspension prevention
    t13_assert(admin_customer_get_detail($pdo, 1) === null, 'Admin account hidden from customer detail view');
    $selfSuspend = admin_customer_update_status($pdo, 1, 1, 'suspended', 'Self test');
    t13_assert(!$selfSuspend['success'], 'Self-suspension prevented');

    // Simulate another admin ID attempting to modify admin #1
    $adminTarget = admin_customer_update_status($pdo, 999, 1, 'suspended', 'Modify admin');
    t13_assert(!$adminTarget['success'], 'Admin account protected from status modification');

    // 4. Reason & status validation
    $noReason = admin_customer_update_status($pdo, 1, 2, 'suspended', 'ab');
    t13_assert(!$noReason['success'], 'Short/empty reason rejected');

    $sameStatus = admin_customer_update_status($pdo, 1, 2, 'active', 'Already active');
    t13_assert(!$sameStatus['success'], 'Redundant status transition rejected');

    // 5. Financial snapshot before status transitions
    $ledgerBefore = (int) $pdo->query('SELECT COUNT(*) FROM points_ledger WHERE user_id = 2')->fetchColumn();
    $claimsBefore = (int) $pdo->query('SELECT COUNT(*) FROM purchase_claims WHERE user_id = 2')->fetchColumn();
    $redBefore    = (int) $pdo->query('SELECT COUNT(*) FROM redemptions WHERE user_id = 2')->fetchColumn();

    // 6. Suspend Ananya (#2) and verify blocked functionality
    $suspOk = admin_customer_update_status($pdo, 1, 2, 'suspended', 'Routine compliance review');
    t13_assert($suspOk['success'] && $suspOk['new_status'] === 'suspended', 'Admin suspends active customer with reason');

    $loginBlocked = auth_attempt_login($pdo, 'ananya.sharma@verobox-dev.local', 'CustomerDev!2026');
    t13_assert(!$loginBlocked['success'], 'Suspended customer blocked from logging in');

    $redeemBlocked = redemption_submit_request($pdo, 2, 1, 1, '123 Test Street');
    t13_assert(!$redeemBlocked['success'], 'Suspended customer blocked from redeeming rewards');

    $profBlocked = customer_profile_update_info($pdo, 2, ['full_name' => 'Ananya Blocked', 'phone' => '+91 9876543210']);
    t13_assert(!$profBlocked['success'], 'Suspended customer blocked from updating profile');

    // 7. Reactivate Ananya (#2)
    $actOk = admin_customer_update_status($pdo, 1, 2, 'active', 'Compliance review cleared');
    t13_assert($actOk['success'] && $actOk['new_status'] === 'active', 'Admin reactivates suspended customer with reason');

    // 8. Financial immutability & audit logs
    $ananyaAfter  = customer_dashboard_get_profile($pdo, 2);
    $ledgerAfter  = (int) $pdo->query('SELECT COUNT(*) FROM points_ledger WHERE user_id = 2')->fetchColumn();
    $claimsAfter  = (int) $pdo->query('SELECT COUNT(*) FROM purchase_claims WHERE user_id = 2')->fetchColumn();
    $redAfter     = (int) $pdo->query('SELECT COUNT(*) FROM redemptions WHERE user_id = 2')->fetchColumn();
    t13_assert(
        $ananyaAfter !== null
        && (int) $ananyaAfter['points_balance'] === 250
        && (int) $ananyaAfter['lifetime_points'] === 500
        && $ledgerAfter === $ledgerBefore
        && $claimsAfter === $claimsBefore
        && $redAfter === $redBefore,
        'Financial balances, ledger, claims, and redemptions remain strictly unchanged'
    );

    $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE admin_id = 1 AND target_type = 'user' AND target_id = '2' AND action IN ('suspend_customer', 'activate_customer')")->fetchColumn();
    t13_assert($auditCount === 2, 'Audit logs recorded both suspend_customer and activate_customer actions');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
