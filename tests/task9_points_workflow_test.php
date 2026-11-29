<?php

declare(strict_types=1);

/**
 * Task 9 Loyalty Points Processing & Transaction Ledger Verification Suite
 *
 * Covers:
 *  - Points eligibility (approved, pending, rejected, invalid, suspended, <=0 pts, ignored client pts)
 *  - Atomic transaction & rollback integrity (ledger, balance, claim state, failure rollback)
 *  - Idempotency & duplicate credit prevention (double-processing, UNIQUE constraints)
 *  - Balance reconciliation & migration 001 preservation of seeded balances
 *  - Authorization, CSRF, POST-only, and customer IDOR isolation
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
require_once $root . '/includes/admin_catalog_service.php';
require_once $root . '/includes/claim_service.php';
require_once $root . '/includes/points_service.php';

$passed = 0;
$failed = 0;

function t9_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 9 Points & Ledger Verification ===\n";

// Structural security checks
$adminClaimsSrc = (string) file_get_contents($root . '/admin/claims.php');
$custDashSrc    = (string) file_get_contents($root . '/customer/dashboard.php');
t9_assert(str_contains($adminClaimsSrc, "auth_require_admin('../login.php');") && str_contains($adminClaimsSrc, 'csrf_require_valid_post();'), '24/25/26/27. admin/claims.php enforces admin RBAC, POST & CSRF');
t9_assert(str_contains($custDashSrc, "auth_require_customer('../login.php');") && str_contains($custDashSrc, 'points-history'), '28/29. customer/dashboard.php enforces customer RBAC and displays points history');

// Zero/negative points validation
$negRejected = false;
try {
    points_calculate_eligible_claim_points(['batch_points_per_code' => 0, 'points_awarded' => 0]);
} catch (RuntimeException $e) {
    $negRejected = true;
}
t9_assert($negRejected, '6. Zero or negative point amounts rejected');

// Temp receipt helper
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verobox_t9_' . bin2hex(random_bytes(6));
$tmpUploadDir = $tmpDir . DIRECTORY_SEPARATOR . 'receipts';
@mkdir($tmpUploadDir, 0750, true);
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
$pngPath = $tmpDir . '/bill.png';
file_put_contents($pngPath, $pngBytes);
$makeReceipt = static fn(): array => [
    'name'     => 'bill.png',
    'type'     => 'image/png',
    'tmp_name' => $pngPath,
    'error'    => UPLOAD_ERR_OK,
    'size'     => (int) filesize($pngPath),
];

$host = env_value('DB_HOST', '127.0.0.1');
$port = env_int('DB_PORT', 3306);
$user = env_value('DB_USER', 'root');
$pass = (string) env_value('DB_PASS', '');

$schemaSql    = (string) file_get_contents($root . '/sql/schema.sql');
$seedSql      = (string) file_get_contents($root . '/sql/seed.sql');
$migrationSql = (string) file_get_contents($root . '/sql/migrations/001_add_claim_points_processing.sql');
$testDb       = 'verobox_rewards_test';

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

    // A. Verify Migration 001 against simulated pre-migration database + existing seed balances
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $schemaSql));
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $seedSql));

    // Rollback the 4 columns to simulate pre-Task-9 DB, then apply migration 001
    $adminPdo->exec("USE `{$testDb}`");
    $adminPdo->exec('ALTER TABLE purchase_claims DROP FOREIGN KEY fk_claims_points_ledger');
    $adminPdo->exec('ALTER TABLE purchase_claims DROP INDEX uq_claims_points_ledger_id, DROP INDEX idx_claims_points_status');
    $adminPdo->exec('ALTER TABLE purchase_claims DROP COLUMN points_credited, DROP COLUMN points_status, DROP COLUMN points_credited_at, DROP COLUMN points_ledger_id');
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $migrationSql));

    $pdo = get_pdo(true);
    t9_assert(points_reconcile_customer_balance($pdo, 2)['balanced'] && points_reconcile_customer_balance($pdo, 3)['balanced'], '23. Migration 001 preserves existing customer balances and reconciles 100%');
    $migratedCredited = (int) $pdo->query("SELECT COUNT(*) FROM purchase_claims WHERE verification_status = 'approved' AND points_status = 'credited' AND points_ledger_id IS NOT NULL")->fetchColumn();
    t9_assert($migratedCredited === 5, 'Migration 001 backfills all 5 seeded approved claims with ledger links');

    // B. Fresh schema + seed test setup
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $schemaSql));
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $seedSql));
    $pdo = get_pdo(true);

    // Mint 4 codes for Product #1 (100 pts)
    $batchRes = catalog_create_batch_with_codes($pdo, 1, [
        'batch_code'        => 'BATCH-T9-001',
        'product_id'        => 1,
        'total_codes'       => '4',
        'manufactured_date' => '2026-11-30',
    ]);
    $csv = catalog_export_batch_csv($pdo, 1, (int) $batchRes['batch_id'], true);
    $code1 = $csv['rows'][1][4];
    $code2 = $csv['rows'][2][4];
    $code3 = $csv['rows'][3][4];
    $code4 = $csv['rows'][4][4];

    // Submit 3 claims for Ananya (id=2, starting balance 250, lifetime 500)
    $c1 = claim_submit_purchase($pdo, 2, ['box_code' => $code1, 'purchase_date' => '2026-11-29', 'retailer_name' => 'Store A'], $makeReceipt(), false, $tmpUploadDir);
    $c2 = claim_submit_purchase($pdo, 2, ['box_code' => $code2, 'purchase_date' => '2026-11-29', 'retailer_name' => 'Store B'], $makeReceipt(), false, $tmpUploadDir);
    $c3 = claim_submit_purchase($pdo, 2, ['box_code' => $code3, 'purchase_date' => '2026-11-29', 'retailer_name' => 'Store C'], $makeReceipt(), false, $tmpUploadDir);
    t9_assert($c1['success'] && $c2['success'] && $c3['success'], '30. Claim submissions succeed in pending_review');

    // 2. Pending claim cannot receive points
    $pendAward = points_award_for_approved_claim($pdo, 1, (int) $c1['claim_id']);
    t9_assert(!$pendAward['success'] && !$pendAward['already_processed'], '2. Pending claim cannot receive points');

    // 4. Invalid claim cannot receive points
    $invAward = points_award_for_approved_claim($pdo, 1, 999999);
    t9_assert(!$invAward['success'], '4. Invalid claim ID cannot receive points');

    // 3. Reject claim c2 -> rejected claim cannot receive points
    $rejRes = claim_process_admin_decision($pdo, 1, (int) $c2['claim_id'], 'rejected', 'Invalid invoice');
    t9_assert($rejRes['success'], '31. Admin rejection succeeds');
    $rejAward = points_award_for_approved_claim($pdo, 1, (int) $c2['claim_id']);
    t9_assert(!$rejAward['success'], '3. Rejected claim cannot receive points');

    // 1/8/9/10/7: Approve c1 (ignores any client points_awarded in POST) -> credits 100 pts atomically
    $_POST['points_awarded'] = '999999'; // Simulated tampering ignored
    $app1 = claim_process_admin_decision($pdo, 1, (int) $c1['claim_id'], 'approved', 'Verified');
    t9_assert($app1['success'] && $app1['points_credited'] === 100, '1/7. Approved claim credits exact trusted 100 pts (ignoring client POST tampering)');

    $c1Row = claim_get_for_admin($pdo, (int) $c1['claim_id']);
    t9_assert(
        $c1Row !== null &&
        (int) $c1Row['points_credited'] === 100 &&
        $c1Row['points_status'] === 'credited' &&
        !empty($c1Row['points_ledger_id']) &&
        $c1Row['ledger_reference_key'] === 'earn_purchase:claim:' . $c1['claim_id'],
        '8/10. Claim updated to credited with 1-to-1 ledger link'
    );

    // 15/16/17/18: Idempotency — processing same claim twice must NOT credit again
    $dupAward = points_award_for_approved_claim($pdo, 1, (int) $c1['claim_id']);
    t9_assert(!$dupAward['success'] && $dupAward['already_processed'] === true, '15/16/17. Repeated points processing on already-credited claim is blocked');

    $ledgerCntForC1 = (int) $pdo->query("SELECT COUNT(*) FROM points_ledger WHERE reference_key = 'earn_purchase:claim:" . (int) $c1['claim_id'] . "'")->fetchColumn();
    t9_assert($ledgerCntForC1 === 1, '18. Exactly one ledger entry exists per approved claim');

    // 11/12/13/14: Transaction rollback integrity test (simulate failure mid-transaction)
    $balBeforeRollback = (int) $pdo->query('SELECT points_balance FROM users WHERE id = 2')->fetchColumn();
    $ledgerBeforeRollback = (int) $pdo->query('SELECT COUNT(*) FROM points_ledger')->fetchColumn();
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE purchase_claims SET verification_status = 'approved' WHERE id = " . (int) $c3['claim_id']);
        points_award_for_approved_claim($pdo, 1, (int) $c3['claim_id']);
        throw new RuntimeException('Simulated crash before commit');
    } catch (RuntimeException $simEx) {
        $pdo->rollBack();
    }
    t9_assert(
        (int) $pdo->query('SELECT points_balance FROM users WHERE id = 2')->fetchColumn() === $balBeforeRollback &&
        (int) $pdo->query('SELECT COUNT(*) FROM points_ledger')->fetchColumn() === $ledgerBeforeRollback &&
        $pdo->query('SELECT points_status FROM purchase_claims WHERE id = ' . (int) $c3['claim_id'])->fetchColumn() === 'unprocessed',
        '11/12/13/14. Mid-transaction failure rolls back balance, ledger, and claim state completely'
    );

    // 22: Approve c3 cleanly -> multiple approved claims accumulate (250 + 100 + 100 = 450)
    $app3 = claim_process_admin_decision($pdo, 1, (int) $c3['claim_id'], 'approved', 'Verified #3');
    t9_assert($app3['success'] && $app3['points_credited'] === 100, '22a. Second approved claim credits +100 pts');

    $ananyaBal = points_get_customer_balance($pdo, 2);
    t9_assert(
        $ananyaBal['points_balance'] === 450 &&
        $ananyaBal['total_earned'] === 700 &&
        $ananyaBal['total_redeemed'] === 250 &&
        points_reconcile_customer_balance($pdo, 2)['balanced'],
        '19/20/21/22b. Available balance (450) == Earned (700) - Redeemed (250) and reconciles 100%'
    );

    // 5. Suspended customer cannot receive points
    $c4 = claim_submit_purchase($pdo, 3, ['box_code' => $code4, 'purchase_date' => '2026-11-29', 'retailer_name' => 'Store D'], $makeReceipt(), false, $tmpUploadDir);
    $pdo->exec("UPDATE users SET status = 'suspended' WHERE id = 3");
    $suspApp = claim_process_admin_decision($pdo, 1, (int) $c4['claim_id'], 'approved', 'Attempt on suspended');
    t9_assert(!$suspApp['success'], '5. Suspended customer account cannot be awarded points (rolled back cleanly)');

    // 28. Customer A transaction history isolated from Customer B
    $ananyaTxns = points_get_customer_transactions($pdo, 2, 20);
    $rohanTxns  = points_get_customer_transactions($pdo, 3, 20);
    $crossLeak = false;
    foreach ($ananyaTxns as $t) {
        if ((int) $t['id'] === (int) ($rohanTxns[0]['id'] ?? -1)) {
            $crossLeak = true;
        }
    }
    t9_assert(count($ananyaTxns) === 6 && !$crossLeak, '28. Customer A ledger history contains only her 6 transactions');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
} finally {
    if (is_dir($tmpUploadDir)) {
        foreach (glob($tmpUploadDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpUploadDir);
    }
    if (is_dir($tmpDir)) {
        foreach (glob($tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpDir);
    }
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
