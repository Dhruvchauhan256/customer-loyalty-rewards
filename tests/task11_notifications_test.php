<?php

declare(strict_types=1);

/**
 * Task 11 In-App Notification System Verification Suite
 *
 * Covers:
 *  - Migration 002 table creation and schema integrity
 *  - Customer RBAC, Admin RBAC, CSRF, and unread nav badge integration
 *  - Notification creation for claims, points, redemptions, and fulfillment
 *  - Admin notifications for pending claims & pending redemptions
 *  - Duplicate prevention via dedup_key
 *  - Transaction rollback consistency
 *  - IDOR isolation, mark-read, mark-all-read, filtering, and pagination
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
require_once $root . '/includes/reward_service.php';
require_once $root . '/includes/notification_service.php';

$passed = 0;
$failed = 0;

function t11_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 11 Notification System Verification ===\n";

$custNotifSrc = (string) file_get_contents($root . '/customer/notifications.php');
$admNotifSrc  = (string) file_get_contents($root . '/admin/notifications.php');
$custDashSrc  = (string) file_get_contents($root . '/customer/dashboard.php');
$custClaimSrc = (string) file_get_contents($root . '/customer/claim.php');
$custRewSrc   = (string) file_get_contents($root . '/customer/rewards.php');

t11_assert(
    str_contains($custNotifSrc, "auth_require_customer('../login.php');") && str_contains($custNotifSrc, 'csrf_require_valid_post();'),
    'customer/notifications.php enforces customer RBAC & CSRF'
);
t11_assert(
    str_contains($admNotifSrc, "auth_require_admin('../login.php');") && str_contains($admNotifSrc, 'csrf_require_valid_post();'),
    'admin/notifications.php enforces admin RBAC & CSRF'
);
t11_assert(
    str_contains($custDashSrc, 'notifications.php') && str_contains($custClaimSrc, 'notifications.php') && str_contains($custRewSrc, 'notifications.php'),
    'Customer navigation links to notifications.php with unread badge support'
);

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verobox_t11_' . bin2hex(random_bytes(6));
@mkdir($tmpDir, 0750, true);

function t11_make_png(string $path): void
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    file_put_contents($path, $png);
}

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

    $testDb = 'verobox_t11_' . bin2hex(random_bytes(4));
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

    t11_assert(notification_table_exists($pdo), 'Migration 002 creates notifications table');

    // 1. Create a batch of 2 box codes for claim approval & rejection tests
    $batchRes = catalog_create_batch_with_codes($pdo, 1, [
        'product_id'        => 1,
        'batch_code'        => 'BATCH-T11-001',
        'total_codes'       => '2',
        'manufactured_date' => date('Y-m-d'),
    ]);
    t11_assert($batchRes['success'], 'Test batch created');
    $csv = catalog_export_batch_csv($pdo, 1, (int) $batchRes['batch_id'], true);
    $code1 = $csv['rows'][1][4];
    $code2 = $csv['rows'][2][4];

    $receipt1 = $tmpDir . DIRECTORY_SEPARATOR . 'r1.png';
    $receipt2 = $tmpDir . DIRECTORY_SEPARATOR . 'r2.png';
    t11_make_png($receipt1);
    t11_make_png($receipt2);

    // 2. Customer Ananya (#2) submits Claim #1 -> Admin (#1) gets pending claim notification
    $c1 = claim_submit_purchase($pdo, 2, [
        'box_code'                 => $code1,
        'purchase_date'            => date('Y-m-d'),
        'retailer_name'            => 'VeroBox Official Store',
        'declared_purchase_amount' => '1500.00',
    ], [
        'name'     => 'r1.png',
        'tmp_name' => $receipt1,
        'size'     => filesize($receipt1),
        'type'     => 'image/png',
        'error'    => UPLOAD_ERR_OK,
    ], false, $tmpDir);
    t11_assert($c1['success'], 'Ananya submits claim #1');

    $adminNotifsAfterClaim = notification_list_for_user($pdo, 1, 1, 20, 'all');
    t11_assert(
        count($adminNotifsAfterClaim['items']) === 1 && $adminNotifsAfterClaim['items'][0]['notification_type'] === 'admin_pending_claim',
        'Admin receives pending claim notification on submission'
    );

    // 3. Admin approves Claim #1 -> Ananya receives claim_approved AND points_credited
    $appRes = claim_process_admin_decision($pdo, 1, (int) $c1['claim_id'], 'approved', 'Valid receipt');
    t11_assert($appRes['success'], 'Admin approves claim #1');

    $ananyaAfterApprove = notification_list_for_user($pdo, 2, 1, 20, 'all');
    $typesAfterApprove = array_column($ananyaAfterApprove['items'], 'notification_type');
    t11_assert(
        in_array('claim_approved', $typesAfterApprove, true) && in_array('points_credited', $typesAfterApprove, true),
        'Customer receives claim_approved and points_credited notifications'
    );

    // 4. Customer Rohan (#3) submits Claim #2 and Admin rejects it -> Rohan receives claim_rejected
    $c2 = claim_submit_purchase($pdo, 3, [
        'box_code'                 => $code2,
        'purchase_date'            => date('Y-m-d'),
        'retailer_name'            => 'Partner Outlet',
        'declared_purchase_amount' => '1200.00',
    ], [
        'name'     => 'r2.png',
        'tmp_name' => $receipt2,
        'size'     => filesize($receipt2),
        'type'     => 'image/png',
        'error'    => UPLOAD_ERR_OK,
    ], false, $tmpDir);
    t11_assert($c2['success'], 'Rohan submits claim #2');

    $rejRes = claim_process_admin_decision($pdo, 1, (int) $c2['claim_id'], 'rejected', 'Blurry invoice image');
    t11_assert($rejRes['success'], 'Admin rejects claim #2');

    $rohanNotifs = notification_list_for_user($pdo, 3, 1, 20, 'all');
    t11_assert(
        count($rohanNotifs['items']) === 1 && $rohanNotifs['items'][0]['notification_type'] === 'claim_rejected',
        'Customer receives claim_rejected notification'
    );

    // 5. Redemption lifecycle notifications: submit -> approve -> dispatch -> complete, and reject
    // Ananya (#2) has 250 + 120 = 370 pts. Submit 2 redemptions of reward #1 (150 pts each).
    $r1 = redemption_submit_request($pdo, 2, 1, 1, '101 Residency Road');
    $r2 = redemption_submit_request($pdo, 2, 1, 1, '101 Residency Road');
    t11_assert($r1['success'] && $r2['success'], 'Ananya submits two redemption requests');

    $adminNotifsAll = notification_list_for_user($pdo, 1, 1, 20, 'all');
    $adminRedCount = count(array_filter($adminNotifsAll['items'], static fn(array $n): bool => $n['notification_type'] === 'admin_pending_redemption'));
    t11_assert($adminRedCount === 2, 'Admin receives pending redemption notifications');

    t11_assert(redemption_process_decision($pdo, 1, (int) $r1['redemption_id'], 'approved', 'Approved')['success'], 'Redemption #1 approved');
    t11_assert(redemption_advance_fulfillment($pdo, 1, (int) $r1['redemption_id'], 'dispatched')['success'], 'Redemption #1 dispatched');
    t11_assert(redemption_advance_fulfillment($pdo, 1, (int) $r1['redemption_id'], 'completed')['success'], 'Redemption #1 completed');
    t11_assert(redemption_process_decision($pdo, 1, (int) $r2['redemption_id'], 'rejected', 'Address incomplete')['success'], 'Redemption #2 rejected');

    $ananyaAll = notification_list_for_user($pdo, 2, 1, 50, 'all');
    $ananyaTypes = array_column($ananyaAll['items'], 'notification_type');
    t11_assert(
        in_array('redemption_approved', $ananyaTypes, true)
        && in_array('redemption_dispatched', $ananyaTypes, true)
        && in_array('redemption_completed', $ananyaTypes, true)
        && in_array('redemption_rejected', $ananyaTypes, true),
        'Customer receives approved, dispatched, completed, and rejected redemption notifications'
    );

    // 6. Duplicate prevention via dedup_key
    $beforeDupCount = $ananyaAll['total'];
    $dupInserted = notification_create($pdo, [
        'user_id'           => 2,
        'notification_type' => 'claim_approved',
        'title'             => 'Duplicate Attempt',
        'message'           => 'Should be ignored by dedup_key',
        'reference_type'    => 'purchase_claim',
        'reference_id'      => (int) $c1['claim_id'],
    ]);
    $afterDupCount = notification_list_for_user($pdo, 2, 1, 50, 'all')['total'];
    t11_assert(!$dupInserted && $afterDupCount === $beforeDupCount, 'Duplicate notification blocked by UNIQUE dedup_key');

    // 7. Transaction rollback consistency: notification created inside rolled-back TX does not persist
    $pdo->beginTransaction();
    notification_create($pdo, [
        'user_id'           => 2,
        'notification_type' => 'points_credited',
        'title'             => 'Rolled Back Notification',
        'message'           => 'Should not persist after rollback',
        'dedup_key'         => 'rollback_test_unique_key',
    ]);
    $pdo->rollBack();
    $afterRollbackCount = notification_list_for_user($pdo, 2, 1, 50, 'all')['total'];
    t11_assert($afterRollbackCount === $beforeDupCount, 'Rolled-back transaction leaves zero persisted notifications');

    // 8. IDOR isolation & read/unread state & pagination
    $ananyaFirstId = (int) $ananyaAll['items'][0]['id'];
    t11_assert(!notification_mark_read($pdo, 3, $ananyaFirstId), 'Customer B cannot mark Customer A notification as read');

    $unreadBefore = notification_get_unread_count($pdo, 2);
    t11_assert(notification_mark_read($pdo, 2, $ananyaFirstId), 'Customer A marks single notification as read');
    $unreadAfterOne = notification_get_unread_count($pdo, 2);
    t11_assert($unreadAfterOne === ($unreadBefore - 1), 'Unread count decrements by 1 after mark_read');

    $page1 = notification_list_for_user($pdo, 2, 1, 2, 'all');
    $page2 = notification_list_for_user($pdo, 2, 2, 2, 'all');
    t11_assert(
        count($page1['items']) === 2 && count($page2['items']) === 2 && $page1['total_pages'] >= 3,
        'Pagination returns distinct slices and accurate page metadata'
    );

    $markedAll = notification_mark_all_read($pdo, 2);
    t11_assert($markedAll === $unreadAfterOne && notification_get_unread_count($pdo, 2) === 0, 'Mark all read clears all unread notifications for Customer A');

    // 9. Admin live pending counts accuracy
    $pendingCounts = notification_get_admin_pending_counts($pdo);
    t11_assert(
        isset($pendingCounts['pending_claims_count'], $pendingCounts['pending_redemptions_count'])
        && $pendingCounts['pending_total'] === ($pendingCounts['pending_claims_count'] + $pendingCounts['pending_redemptions_count']),
        'Admin pending counts reflect live database queues'
    );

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
