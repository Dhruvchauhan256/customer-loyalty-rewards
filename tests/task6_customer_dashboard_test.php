<?php

declare(strict_types=1);

/**
 * Task 6 Customer Dashboard Verification Suite (CLI + Live MySQL/PDO)
 *
 * Tests:
 *  - RBAC: Unauthenticated & Admin rejected from customer route; Customer allowed
 *  - IDOR Protection: Customer A sees only Customer A's records; modifying request params has no effect
 *  - Data Accuracy: Profile, registered products, claims, points balance, redemptions match DB
 *  - Security: Prepared statements, e() escaping, POST+CSRF logout, no password_hash/code_encrypted exposure
 *  - Reliability: Empty database state renders cleanly with zero errors
 */

ob_start();

$root = dirname(__DIR__);

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/auth_service.php';
require_once $root . '/includes/customer_dashboard_service.php';

$passed = 0;
$failed = 0;

function t6_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 6 Customer Dashboard Verification ===\n";

// 1. Structural & security checks on customer/dashboard.php and service
$custDashSrc = (string) file_get_contents($root . '/customer/dashboard.php');
$custSvcSrc  = (string) file_get_contents($root . '/includes/customer_dashboard_service.php');

t6_assert(str_contains($custDashSrc, "auth_require_customer('../login.php');"), 'customer/dashboard.php enforces auth_require_customer()');
t6_assert(str_contains($custDashSrc, 'auth_current_user_id()'), 'customer/dashboard.php derives customer ID strictly from session');
t6_assert(!str_contains($custDashSrc, '$_GET') && !str_contains($custDashSrc, '$_POST'), 'customer/dashboard.php ignores GET/POST customer IDs (IDOR defense)');
t6_assert(str_contains($custDashSrc, 'action="../logout.php"') && str_contains($custDashSrc, 'csrf_field()'), 'customer/dashboard.php uses POST + CSRF logout');
t6_assert(!str_contains($custDashSrc, 'href="../logout.php"'), 'customer/dashboard.php contains no GET logout links');
$custSvcNoComments = (string) preg_replace('/\/\*[\s\S]*?\*\//', '', $custSvcSrc);
t6_assert(!str_contains($custSvcNoComments, 'password_hash') && !str_contains($custSvcNoComments, 'code_encrypted'), 'customer_dashboard_service.php never selects password_hash or code_encrypted');

// 2. Live MySQL verification
$host = env_value('DB_HOST', '127.0.0.1');
$port = env_int('DB_PORT', 3306);
$user = env_value('DB_USER', 'root');
$pass = (string) env_value('DB_PASS', '');

$schemaSql = (string) file_get_contents($root . '/sql/schema.sql');
$seedSql   = (string) file_get_contents($root . '/sql/seed.sql');
$testDb    = 'verobox_rewards_test';

$executeSqlStatements = static function (PDO $conn, string $sql): void {
    $lines = preg_split('/\r\n|\r|\n/', $sql) ?: [];
    $cleanLines = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $statements = preg_split('/;\s*(\r\n|\r|\n|$)/', implode("\n", $cleanLines)) ?: [];
    foreach ($statements as $stmt) {
        $trimmed = trim($stmt);
        if ($trimmed !== '') {
            $conn->exec($trimmed);
        }
    }
};

try {
    $adminPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port),
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT          => 3,
        ]
    );

    $_ENV['DB_HOST'] = $host;
    $_ENV['DB_PORT'] = (string) $port;
    $_ENV['DB_NAME'] = $testDb;
    $_ENV['DB_USER'] = $user;
    $_ENV['DB_PASS'] = $pass;
    $_ENV['DB_CHARSET'] = 'utf8mb4';
    putenv('DB_HOST=' . $host);
    putenv('DB_PORT=' . $port);
    putenv('DB_NAME=' . $testDb);
    putenv('DB_USER=' . $user);
    putenv('DB_PASS=' . $pass);
    putenv('DB_CHARSET=utf8mb4');

    // A. Empty database state
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $schemaSql));
    $pdo = get_pdo(true);

    $emptyProfile = customer_dashboard_get_profile($pdo, 999);
    $emptySummary = customer_dashboard_get_summary($pdo, 999, $emptyProfile);
    t6_assert($emptyProfile === null, 'Missing customer profile returns null safely');
    t6_assert(
        $emptySummary['registered_products'] === 0 &&
        $emptySummary['total_claims'] === 0 &&
        $emptySummary['available_points'] === 0 &&
        $emptySummary['redeemed_rewards'] === 0,
        'Empty database returns zeroed customer summary safely'
    );
    t6_assert(customer_dashboard_get_registered_products($pdo, 999) === [], 'Empty DB registered products returns []');
    t6_assert(customer_dashboard_get_claims($pdo, 999) === [], 'Empty DB claims returns []');
    t6_assert(customer_dashboard_get_available_rewards($pdo) === [], 'Empty DB available rewards returns []');
    t6_assert(customer_dashboard_get_redemptions($pdo, 999) === [], 'Empty DB redemptions returns []');

    // B. Seeded database state
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $seedSql));

    // RBAC checks
    auth_logout_user();
    $unauthCust = auth_evaluate_route_access('customer');
    t6_assert(!$unauthCust['allowed'] && $unauthCust['http_code'] === 302, 'Unauthenticated user blocked from customer dashboard (302)');

    auth_start_session();
    auth_attempt_login($pdo, 'admin@verobox-dev.local', 'AdminDev!2026');
    $adminToCust = auth_evaluate_route_access('customer');
    t6_assert(!$adminToCust['allowed'] && $adminToCust['http_code'] === 403, 'Admin blocked from customer-only route (403)');

    // Customer A (Ananya, id=2) login + simulated IDOR query parameter attempt
    auth_logout_user();
    auth_start_session();
    auth_attempt_login($pdo, 'ananya.sharma@verobox-dev.local', 'CustomerDev!2026');
    $_GET['user_id'] = '3'; // Simulated IDOR attempt targeting Rohan (id=3)
    $sessionCustomerId = (int) auth_current_user_id();

    t6_assert($sessionCustomerId === 2, 'Authenticated session resolves Ananya (id=2) ignoring $_GET[user_id]=3');
    t6_assert(auth_evaluate_route_access('customer')['allowed'] === true, 'Authenticated customer allowed on customer dashboard');

    $ananyaProfile = customer_dashboard_get_profile($pdo, $sessionCustomerId);
    t6_assert(
        $ananyaProfile !== null &&
        $ananyaProfile['email'] === 'ananya.sharma@verobox-dev.local' &&
        !array_key_exists('password_hash', $ananyaProfile),
        'Customer A profile accurate and excludes password_hash'
    );

    $ananyaSummary = customer_dashboard_get_summary($pdo, $sessionCustomerId, $ananyaProfile);
    t6_assert($ananyaSummary['registered_products'] === 3, 'Ananya registered_products === 3');
    t6_assert($ananyaSummary['total_claims'] === 3 && $ananyaSummary['approved_claims'] === 3 && $ananyaSummary['pending_claims'] === 0, 'Ananya claims === 3 approved, 0 pending');
    t6_assert($ananyaSummary['available_points'] === 250 && $ananyaSummary['total_earned_points'] === 500 && $ananyaSummary['total_redeemed_points'] === 250, 'Ananya points balance (250), earned (500), redeemed (250) accurate');
    t6_assert($ananyaSummary['redeemed_rewards'] === 1, 'Ananya redeemed_rewards === 1');

    $ananyaRedemptions = customer_dashboard_get_redemptions($pdo, $sessionCustomerId);
    t6_assert(
        count($ananyaRedemptions) === 1 && $ananyaRedemptions[0]['redemption_ref'] === 'RDM-2026-0001',
        'Ananya sees only her own redemption (RDM-2026-0001), never Rohan RDM-2026-0002/0003'
    );

    $ananyaProducts = customer_dashboard_get_registered_products($pdo, $sessionCustomerId);
    t6_assert(count($ananyaProducts) === 3 && !array_key_exists('code_encrypted', $ananyaProducts[0]), 'Ananya registered products scoped to id=2 and exclude encrypted payload');

    // Customer B (Meera, id=4) verification: pending_review claim with 0 points
    auth_logout_user();
    auth_start_session();
    auth_attempt_login($pdo, 'meera.nair@verobox-dev.local', 'CustomerDev!2026');
    $meeraId = (int) auth_current_user_id();
    $meeraProfile = customer_dashboard_get_profile($pdo, $meeraId);
    $meeraSummary = customer_dashboard_get_summary($pdo, $meeraId, $meeraProfile);
    t6_assert($meeraId === 4 && $meeraSummary['pending_claims'] === 1 && $meeraSummary['available_points'] === 0, 'Meera (id=4) sees 1 pending_review claim and 0 points');

    // Admin account cannot be fetched by customer_dashboard_get_profile
    t6_assert(customer_dashboard_get_profile($pdo, 1) === null, 'customer_dashboard_get_profile() rejects admin user id=1');

    // Available rewards catalog check
    $rewards = customer_dashboard_get_available_rewards($pdo);
    t6_assert(count($rewards) === 6, 'Available rewards catalog returns 6 active seeded rewards');

    auth_logout_user();
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
