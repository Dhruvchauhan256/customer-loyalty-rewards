<?php

declare(strict_types=1);

/**
 * Task 5 Admin Dashboard Verification Suite (CLI + Live MySQL/PDO)
 *
 * Verifies:
 *  - RBAC enforcement (unauthenticated & customer rejected, admin allowed)
 *  - Admin dashboard security structure (auth_require_admin, POST+CSRF logout, e() escaping)
 *  - Accurate metrics, recent activity & chart data from seeded MySQL database
 *  - Safe zero/empty handling on empty database tables
 */

ob_start();

$root = dirname(__DIR__);

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/auth_service.php';
require_once $root . '/includes/admin_dashboard_service.php';

$passed = 0;
$failed = 0;

function t5_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 5 Admin Dashboard Verification ===\n";

// 1. Structural & security checks on admin/dashboard.php
$dashSrc = (string) file_get_contents($root . '/admin/dashboard.php');
t5_assert(str_contains($dashSrc, "auth_require_admin('../login.php');"), 'admin/dashboard.php enforces auth_require_admin()');
t5_assert(str_contains($dashSrc, 'action="../logout.php"') && str_contains($dashSrc, 'csrf_field()'), 'admin/dashboard.php uses POST + CSRF logout forms');
t5_assert(!str_contains($dashSrc, 'href="../logout.php"'), 'admin/dashboard.php contains no GET logout links');
t5_assert(str_contains($dashSrc, 'JSON_HEX_TAG'), 'admin/dashboard.php safely encodes Chart.js JSON payload');

// 2. Live MySQL verification (seeded + empty DB states + RBAC)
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

    // A. Empty schema state first
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $schemaSql));
    $pdo = get_pdo(true);

    $emptyMetrics  = admin_dashboard_get_metrics($pdo);
    $emptyActivity = admin_dashboard_get_recent_activity($pdo);
    $emptyCharts   = admin_dashboard_get_chart_data($pdo);

    t5_assert(
        $emptyMetrics['total_customers'] === 0 &&
        $emptyMetrics['total_products'] === 0 &&
        $emptyMetrics['total_codes'] === 0 &&
        $emptyMetrics['pending_claims'] === 0 &&
        $emptyMetrics['approved_claims'] === 0 &&
        $emptyMetrics['total_redeemed_rewards'] === 0,
        'Empty database returns zeroed dashboard metrics safely'
    );
    t5_assert(
        $emptyActivity['recent_customers'] === [] && $emptyActivity['recent_claims'] === [],
        'Empty database returns empty recent activity arrays safely'
    );
    t5_assert(
        $emptyCharts['claims_by_status'] === ['approved' => 0, 'pending_review' => 0, 'rejected' => 0] &&
        $emptyCharts['monthly_timeline']['labels'] === [],
        'Empty database returns empty chart datasets safely'
    );

    // B. Seeded database state
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $seedSql));

    // RBAC checks
    auth_logout_user();
    t5_assert(!auth_evaluate_route_access('admin')['allowed'], 'Unauthenticated user rejected from admin dashboard');

    auth_start_session();
    auth_attempt_login($pdo, 'ananya.sharma@verobox-dev.local', 'CustomerDev!2026');
    $custAccess = auth_evaluate_route_access('admin');
    t5_assert(!$custAccess['allowed'] && $custAccess['http_code'] === 403, 'Customer role rejected from admin dashboard (403)');

    auth_logout_user();
    auth_start_session();
    auth_attempt_login($pdo, 'admin@verobox-dev.local', 'AdminDev!2026');
    $adminAccess = auth_evaluate_route_access('admin');
    t5_assert($adminAccess['allowed'] && $adminAccess['http_code'] === 200, 'Administrator role allowed on admin dashboard (200)');

    // Seeded data accuracy checks
    $metrics  = admin_dashboard_get_metrics($pdo);
    $activity = admin_dashboard_get_recent_activity($pdo);
    $charts   = admin_dashboard_get_chart_data($pdo);

    t5_assert($metrics['total_customers'] === 4, 'Seeded metric total_customers === 4');
    t5_assert($metrics['total_products'] === 6, 'Seeded metric total_products === 6');
    t5_assert($metrics['total_codes'] === 8, 'Seeded metric total_codes === 8');
    t5_assert($metrics['pending_claims'] === 1, 'Seeded metric pending_claims === 1');
    t5_assert($metrics['approved_claims'] === 5, 'Seeded metric approved_claims === 5');
    t5_assert($metrics['total_redeemed_rewards'] === 1, 'Seeded metric total_redeemed_rewards === 1');

    t5_assert(count($activity['recent_customers']) === 4, 'Recent customers returns 4 seeded customers');
    t5_assert(count($activity['recent_claims']) === 6, 'Recent claims returns 6 seeded claims');
    t5_assert(
        $charts['claims_by_status']['approved'] === 5 &&
        $charts['claims_by_status']['pending_review'] === 1 &&
        $charts['claims_by_status']['rejected'] === 0,
        'Chart claims_by_status matches seeded counts (5 approved, 1 pending, 0 rejected)'
    );
    t5_assert(count($charts['monthly_timeline']['labels']) >= 2, 'Chart monthly_timeline aggregates real historical months');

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
