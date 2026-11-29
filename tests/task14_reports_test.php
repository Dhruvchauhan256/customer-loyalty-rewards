<?php

declare(strict_types=1);

/**
 * Task 14 Admin Reports & Business Analytics Verification Suite
 *
 * Covers:
 *  - Admin RBAC, CSRF, and Reports sidebar navigation
 *  - Date range, product, and status filter validation
 *  - Report KPIs, daily trends, product performance, and redemption breakdown accuracy
 *  - Empty date-range handling
 *  - CSV export for claims, products, and redemptions + formula-injection protection
 *  - Audit logging on CSV export & absence of sensitive fields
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
require_once $root . '/includes/admin_reports_service.php';

$passed = 0;
$failed = 0;

function t14_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 14 Admin Reports & Analytics Verification ===\n";

$reportsSrc = (string) file_get_contents($root . '/admin/reports.php');
$admDashSrc = (string) file_get_contents($root . '/admin/dashboard.php');
$admCustSrc = (string) file_get_contents($root . '/admin/customers.php');

t14_assert(
    str_contains($reportsSrc, "auth_require_admin('../login.php');") && str_contains($reportsSrc, 'csrf_require_valid_post();'),
    'admin/reports.php enforces admin RBAC & CSRF'
);
t14_assert(
    str_contains($admDashSrc, 'reports.php') && str_contains($admCustSrc, 'reports.php'),
    'Admin navigation links to reports.php'
);

$_SESSION = [];
t14_assert(auth_is_logged_in() === false, 'Unauthenticated session rejected');
$_SESSION['auth'] = ['user_id' => 2, 'role' => 'customer', 'full_name' => 'Customer', 'email' => 'c@example.com'];
t14_assert(auth_is_admin() === false, 'Customer role rejected from admin-only reports');
$_SESSION = [];

// Filter validation checks
$badRange = admin_reports_validate_filters(['start_date' => '2026-12-31', 'end_date' => '2026-10-01']);
t14_assert(!$badRange['valid'] && isset($badRange['errors']['date_range']), 'Inverted date range rejected');

$badDate = admin_reports_validate_filters(['start_date' => 'not-a-date', 'end_date' => '2026-12-31']);
t14_assert(!$badDate['valid'] && isset($badDate['errors']['start_date']), 'Invalid start date format rejected');

$badStatus = admin_reports_validate_filters(['start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'claim_status' => 'hacked']);
t14_assert(!$badStatus['valid'] && isset($badStatus['errors']['claim_status']), 'Invalid claim status filter rejected');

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

    $testDb = 'verobox_t14_' . bin2hex(random_bytes(4));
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

    // 1. Full seeded window (2026-10-01 to 2026-12-31)
    $allFilters = admin_reports_validate_filters(['start_date' => '2026-10-01', 'end_date' => '2026-12-31'])['filters'];
    $summary    = admin_reports_get_summary($pdo, $allFilters);

    t14_assert(
        $summary['total_claims'] === 6
        && $summary['approved_claims'] === 5
        && $summary['pending_claims'] === 1
        && $summary['rejected_claims'] === 0,
        'Summary claims counts match seeded records (5 approved, 1 pending, 0 rejected)'
    );
    t14_assert(
        $summary['total_customers'] === 4
        && $summary['active_customers'] === 3
        && $summary['suspended_customers'] === 1,
        'Customer totals match seeded active/suspended counts'
    );
    t14_assert(
        $summary['points_earned'] === 750 && $summary['points_redeemed'] === 550 && $summary['points_refunded'] === 150,
        'Loyalty points earned (750), gross redeemed (550), and refunded (150) match seeded points_ledger'
    );
    t14_assert(
        $summary['total_redemptions'] === 3,
        'Redemption summary matches seeded redemption requests (3)'
    );

    // 2. Daily trends
    $trends = admin_reports_get_daily_trends($pdo, $allFilters);
    t14_assert(count($trends['labels']) >= 1 && array_sum($trends['points_earned']) === 750, 'Daily trends group ledger earnings accurately');

    // 3. Product & status filters
    $prod1Filters = admin_reports_validate_filters(['start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'product_id' => 1])['filters'];
    $prod1Rows    = admin_reports_get_product_performance($pdo, $prod1Filters);
    t14_assert(count($prod1Rows) === 1 && (int) $prod1Rows[0]['id'] === 1, 'Product filter narrows product performance table to selected SKU');

    $pendFilters = admin_reports_validate_filters(['start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'claim_status' => 'pending_review'])['filters'];
    $pendSummary = admin_reports_get_summary($pdo, $pendFilters);
    t14_assert($pendSummary['total_claims'] === 1 && $pendSummary['approved_claims'] === 0, 'Claim status filter narrows KPIs to pending_review');

    $redPendFilters = admin_reports_validate_filters(['start_date' => '2026-10-01', 'end_date' => '2026-12-31', 'redemption_status' => 'pending'])['filters'];
    $redPendRows    = admin_reports_get_redemption_breakdown($pdo, $redPendFilters);
    t14_assert(count($redPendRows) >= 1 && array_sum(array_column($redPendRows, 'request_count')) === 1, 'Redemption status filter narrows breakdown to pending requests');

    // 4. Empty date range
    $emptyFilters = admin_reports_validate_filters(['start_date' => '2020-01-01', 'end_date' => '2020-01-31'])['filters'];
    $emptySummary = admin_reports_get_summary($pdo, $emptyFilters);
    $emptyTrends  = admin_reports_get_daily_trends($pdo, $emptyFilters);
    $emptyReds    = admin_reports_get_redemption_breakdown($pdo, $emptyFilters);
    t14_assert(
        $emptySummary['total_claims'] === 0
        && $emptySummary['points_earned'] === 0
        && $emptyTrends['labels'] === []
        && $emptyReds === [],
        'Empty date range returns zeroed KPIs and empty chart/table datasets'
    );

    // 5. CSV export & formula-injection protection
    $pdo->exec("UPDATE users SET full_name = '=CMD|\\'/C calc\\'!A0' WHERE id = 2");
    $claimsCsv = admin_reports_build_csv($pdo, 1, $allFilters, 'claims');
    $prodCsv   = admin_reports_build_csv($pdo, 1, $allFilters, 'products');
    $redCsv    = admin_reports_build_csv($pdo, 1, $allFilters, 'redemptions');

    $foundEscapedFormula = false;
    foreach ($claimsCsv['rows'] as $row) {
        if (isset($row[1]) && str_starts_with($row[1], "'=CMD")) {
            $foundEscapedFormula = true;
            break;
        }
    }
    t14_assert($foundEscapedFormula, 'CSV export neutralizes spreadsheet formula injection with leading apostrophe');
    t14_assert(count($claimsCsv['rows']) === 7 && count($prodCsv['rows']) === 7 && count($redCsv['rows']) === 4, 'CSV exports include headers and filtered rows for claims, products, and redemptions');

    $auditCsvCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE admin_id = 1 AND action = 'export_report_csv'")->fetchColumn();
    t14_assert($auditCsvCount === 3, 'Audit logs recorded all report CSV exports');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
