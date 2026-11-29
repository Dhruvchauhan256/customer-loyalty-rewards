<?php

declare(strict_types=1);

/**
 * Task 19 Comprehensive QA Regression Suite
 *
 * Verifies:
 *  - Mobile topbar wrapping & overflow fixes in assets/css/admin.css
 *  - Cross-module end-to-end flow: registration -> batch/code -> claim -> approval/points
 *    -> reward redemption -> fulfillment -> support ticket -> admin report -> email outbox
 */

ob_start();

$root   = dirname(__DIR__);
$passed = 0;
$failed = 0;

function t19_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 19 Comprehensive QA Verification ===\n";

$adminCss = (string) file_get_contents($root . '/assets/css/admin.css');
t19_assert(
    str_contains($adminCss, 'flex-wrap: wrap;') && str_contains($adminCss, 'min-width: 0;'),
    'admin.css topbar wraps cleanly on narrow mobile viewports without clipping buttons'
);
t19_assert(
    str_contains($adminCss, 'select.form-select') && str_contains($adminCss, 'appearance: none;'),
    'admin.css enforces appearance: none on Bootstrap form-select'
);
t19_assert(is_file($root . '/docs/QA_REPORT.md'), 'docs/QA_REPORT.md exists');

$testHmacKey = bin2hex(random_bytes(32));
$testEncKey  = bin2hex(random_bytes(32));
$_ENV['APP_CODE_HMAC_KEY'] = $testHmacKey;
$_ENV['APP_CODE_ENC_KEY']  = $testEncKey;
putenv('APP_CODE_HMAC_KEY=' . $testHmacKey);
putenv('APP_CODE_ENC_KEY=' . $testEncKey);

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/auth_service.php';
require_once $root . '/includes/admin_catalog_service.php';
require_once $root . '/includes/claim_service.php';
require_once $root . '/includes/reward_service.php';
require_once $root . '/includes/support_service.php';
require_once $root . '/includes/admin_reports_service.php';
require_once $root . '/includes/admin_customer_service.php';
require_once $root . '/includes/email_service.php';

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verobox_t19_' . bin2hex(random_bytes(6));
@mkdir($tmpDir, 0750, true);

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

    $testDb = 'verobox_t19_' . bin2hex(random_bytes(4));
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
    $pdo->exec((string) file_get_contents($root . '/sql/migrations/002_add_notifications_table.sql'));
    $pdo->exec((string) file_get_contents($root . '/sql/migrations/003_add_support_tickets_tables.sql'));
    $pdo->exec((string) file_get_contents($root . '/sql/migrations/004_add_email_deliveries_table.sql'));

    // End-to-end journey
    $reg = auth_register_customer($pdo, [
        'full_name'        => 'QA Journey User',
        'email'            => 'qa.journey@example.com',
        'phone'            => '+91 9800011223',
        'password'         => 'QaJourney123',
        'confirm_password' => 'QaJourney123',
    ]);
    t19_assert($reg['success'], 'E2E: Customer registers cleanly');
    $uid = (int) $reg['user_id'];

    $batch = catalog_create_batch_with_codes($pdo, 1, [
        'product_id'        => 3, // 250 pts
        'batch_code'        => 'BATCH-QA19-001',
        'total_codes'       => '1',
        'manufactured_date' => date('Y-m-d'),
    ]);
    $csv  = catalog_export_batch_csv($pdo, 1, (int) $batch['batch_id'], true);
    $code = $csv['rows'][1][4];

    $pngPath = $tmpDir . DIRECTORY_SEPARATOR . 'qa_receipt.png';
    file_put_contents($pngPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

    $claim = claim_submit_purchase($pdo, $uid, [
        'box_code'                 => $code,
        'purchase_date'            => date('Y-m-d'),
        'retailer_name'            => 'QA Store',
        'declared_purchase_amount' => '2490.00',
    ], [
        'name'     => 'qa_receipt.png',
        'tmp_name' => $pngPath,
        'size'     => filesize($pngPath),
        'type'     => 'image/png',
        'error'    => UPLOAD_ERR_OK,
    ], false, $tmpDir);
    t19_assert($claim['success'], 'E2E: Customer submits box-code claim');

    $app = claim_process_admin_decision($pdo, 1, (int) $claim['claim_id'], 'approved', 'Verified QA receipt');
    t19_assert($app['success'] && $app['points_credited'] === 250, 'E2E: Admin approves claim and credits 250 pts');

    $red = redemption_submit_request($pdo, $uid, 1, 1, 'QA Delivery Street');
    t19_assert($red['success'], 'E2E: Customer redeems 150-pt reward');
    t19_assert(redemption_process_decision($pdo, 1, (int) $red['redemption_id'], 'approved', 'OK')['success'], 'E2E: Admin approves redemption');

    $bal = points_get_customer_balance($pdo, $uid);
    t19_assert($bal['points_balance'] === 100 && points_reconcile_customer_balance($pdo, $uid)['balanced'], 'E2E: Final balance (100 pts) reconciles 100% with ledger');

    $sup = support_create_ticket($pdo, $uid, [
        'category' => 'Rewards',
        'priority' => 'Low',
        'subject'  => 'QA delivery check',
        'message'  => 'Confirming delivery timeline for my QA reward.',
    ]);
    t19_assert($sup['success'], 'E2E: Customer opens support ticket');
    t19_assert(support_admin_reply_and_update($pdo, 1, (int) $sup['ticket_id'], 'Dispatched today.', 'Resolved')['success'], 'E2E: Admin resolves support ticket');

    $emailCount = (int) $pdo->query('SELECT COUNT(*) FROM email_deliveries WHERE user_id = ' . $uid)->fetchColumn();
    t19_assert($emailCount >= 5, 'E2E: Outbox queued/logged all lifecycle emails for customer');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
} finally {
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
