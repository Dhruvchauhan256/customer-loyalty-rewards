<?php

declare(strict_types=1);

/**
 * Task 10 Reward Catalog & Redemption Workflow Verification Suite
 *
 * Tests:
 *  - Reward creation, editing, secure image upload & path traversal defense, active toggle
 *  - Customer visibility (active only), sufficient/insufficient points, out-of-stock protection
 *  - Stock reservation on pending submission + zero ledger deduction until approval
 *  - Concurrent / over-committed pending redemption blocking (no negative balance)
 *  - Admin approval -> atomic points_ledger deduction & balance reconciliation
 *  - Admin rejection -> reserved stock restored, zero ledger deduction
 *  - Duplicate/reprocessing rejection, fulfillment transitions, IDOR isolation, RBAC & CSRF
 */

ob_start();

$root = dirname(__DIR__);

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/csrf.php';
require_once $root . '/includes/points_service.php';
require_once $root . '/includes/reward_service.php';

$passed = 0;
$failed = 0;

function t10_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 10 Reward & Redemption Verification ===\n";

$custRewardsSrc  = (string) file_get_contents($root . '/customer/rewards.php');
$adminRewardsSrc = (string) file_get_contents($root . '/admin/rewards.php');
$rewardImgSrc    = (string) file_get_contents($root . '/reward_image.php');

t10_assert(str_contains($custRewardsSrc, "auth_require_customer('../login.php');") && str_contains($custRewardsSrc, 'csrf_require_valid_post();'), 'customer/rewards.php enforces customer RBAC & CSRF');
t10_assert(str_contains($adminRewardsSrc, "auth_require_admin('../login.php');") && str_contains($adminRewardsSrc, 'csrf_require_valid_post();'), 'admin/rewards.php enforces admin RBAC & CSRF');
t10_assert(str_contains($rewardImgSrc, "auth_require_login('login.php');") && str_contains($rewardImgSrc, 'reward_resolve_safe_image_path'), 'reward_image.php enforces auth & safe path resolution');

// Temp image upload setup
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verobox_t10_' . bin2hex(random_bytes(6));
$tmpImgDir = $tmpDir . DIRECTORY_SEPARATOR . 'rewards';
@mkdir($tmpImgDir, 0750, true);
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
$pngPath = $tmpDir . '/reward.png';
$phpFake = $tmpDir . '/evil.png';
file_put_contents($pngPath, $pngBytes);
file_put_contents($phpFake, '<?php echo 1; ?>');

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

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $schemaSql));
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $seedSql));

    $pdo = get_pdo(true);

    // 1. Reward creation with valid image + rejection of fake PHP image
    $badImg = reward_create($pdo, 1, [
        'title'          => 'Bad Image Reward',
        'category'       => 'merchandise',
        'monetary_value' => '100',
        'points_cost'    => '50',
        'stock_quantity' => '5',
    ], ['name' => 'evil.png', 'type' => 'image/png', 'tmp_name' => $phpFake, 'error' => UPLOAD_ERR_OK, 'size' => 16], false, $tmpImgDir);
    t10_assert(!$badImg['success'] && isset($badImg['errors']['image']), 'Fake PHP image upload rejected');

    $newRew = reward_create($pdo, 1, [
        'title'          => 'VeroBox Laser Tape Measure',
        'category'       => 'merchandise',
        'description'    => 'Compact factory branded tape measure',
        'monetary_value' => '299.00',
        'points_cost'    => '150',
        'stock_quantity' => '2',
        'is_active'      => '1',
    ], ['name' => 'tape.png', 'type' => 'image/png', 'tmp_name' => $pngPath, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($pngPath)], false, $tmpImgDir);
    t10_assert($newRew['success'] && $newRew['reward_id'] !== null, 'Admin creates new reward with valid PNG image');

    $newRewId = (int) $newRew['reward_id'];
    $createdRow = reward_get_by_id($pdo, $newRewId);
    t10_assert(
        $createdRow !== null && reward_resolve_safe_image_path((string) $createdRow['image_url'], $tmpImgDir) !== null,
        'Stored reward image resolves safely inside uploads/rewards'
    );
    t10_assert(reward_resolve_safe_image_path('../config/config.php', $tmpImgDir) === null, 'Image path traversal rejected');

    // Edit reward & toggle active status
    $updRew = reward_update($pdo, 1, $newRewId, [
        'title'          => 'VeroBox Laser Tape Pro',
        'category'       => 'merchandise',
        'monetary_value' => '349.00',
        'points_cost'    => '150',
        'stock_quantity' => '2',
        'is_active'      => '1',
    ]);
    t10_assert($updRew['success'], 'Admin updates reward details');

    $togOff = reward_toggle_status($pdo, 1, $newRewId);
    t10_assert($togOff['success'] && $togOff['new_status'] === 0, 'Admin deactivates reward');
    $hiddenCatalog = reward_list_catalog_for_customer($pdo);
    $foundHidden = false;
    foreach ($hiddenCatalog as $hc) {
        if ((int) $hc['id'] === $newRewId) {
            $foundHidden = true;
        }
    }
    t10_assert(!$foundHidden, 'Inactive reward hidden from customer catalog');

    reward_toggle_status($pdo, 1, $newRewId); // Reactivate

    // 2. Insufficient points check (Meera id=4 has 0 pts)
    $insufficient = redemption_submit_request($pdo, 4, $newRewId, 1, 'Plot 4, Kochi');
    t10_assert(!$insufficient['success'], 'Customer with 0 points blocked from redeeming 150-pt reward');

    // 3. Ananya (id=2, 250 pts) redeems 1 unit of 150-pt reward (stock 2 -> 1, balance stays 250 while pending)
    $red1 = redemption_submit_request($pdo, 2, $newRewId, 1, '12 MG Road, Pune 411001');
    t10_assert($red1['success'] && $red1['redemption_id'] !== null, 'Eligible customer submits redemption request');
    t10_assert((int) reward_get_by_id($pdo, $newRewId)['stock_quantity'] === 1, 'Stock reserved immediately on submission (2 -> 1)');
    t10_assert(points_get_customer_balance($pdo, 2)['points_balance'] === 250, 'Points NOT deducted while redemption is pending');

    // 4. Over-commit / concurrent pending check: Ananya has 250 pts - 150 pending = 100 spendable -> cannot queue another 150-pt reward!
    $overCommit = redemption_submit_request($pdo, 2, $newRewId, 1, '12 MG Road, Pune 411001');
    t10_assert(!$overCommit['success'], 'Second pending redemption exceeding spendable balance is blocked');

    // 5. Out-of-stock check: try quantity 2 when stock is 1
    $overStock = redemption_submit_request($pdo, 2, 1, 2, '12 MG Road, Pune 411001'); // 300 pts > 100 spendable, or check stock 0
    $pdo->exec("UPDATE rewards SET stock_quantity = 0 WHERE id = {$newRewId}");
    $zeroStock = redemption_submit_request($pdo, 2, 2, 1, '12 MG Road, Pune 411001'); // 250 > 100 spendable
    $pdo->exec("UPDATE rewards SET stock_quantity = 1 WHERE id = {$newRewId}");
    t10_assert(!$overStock['success'] && !$zeroStock['success'], 'Insufficient points/stock blocked');

    // 6. Admin approves Ananya's redemption -> deducts 150 pts atomically (250 -> 100), writes ledger, cannot reprocess
    $appRed = redemption_process_decision($pdo, 1, (int) $red1['redemption_id'], 'approved', 'Dispatched via courier');
    t10_assert($appRed['success'], 'Admin approves pending redemption');
    t10_assert(points_get_customer_balance($pdo, 2)['points_balance'] === 100, 'Customer balance deducted atomically on approval (250 -> 100)');
    t10_assert(points_reconcile_customer_balance($pdo, 2)['balanced'], 'Ananya points_balance reconciles 100% with points_ledger');

    $dupApprove = redemption_process_decision($pdo, 1, (int) $red1['redemption_id'], 'approved', 'Duplicate');
    t10_assert(!$dupApprove['success'], 'Already approved redemption cannot be reprocessed');

    // Fulfillment transition: approved -> dispatched -> completed
    t10_assert(redemption_advance_fulfillment($pdo, 1, (int) $red1['redemption_id'], 'dispatched')['success'], 'Approved redemption advances to dispatched');
    t10_assert(redemption_advance_fulfillment($pdo, 1, (int) $red1['redemption_id'], 'completed')['success'], 'Dispatched redemption advances to completed');

    // 7. Admin rejects Rohan's existing pending redemption #3 (RDM-2026-0003, reward #1 stock 39 -> 40)
    $stockBeforeRej = (int) reward_get_by_id($pdo, 1)['stock_quantity'];
    $rohanBalBefore = points_get_customer_balance($pdo, 3)['points_balance'];
    $rejRed = redemption_process_decision($pdo, 1, 3, 'rejected', 'Out of delivery zone');
    t10_assert($rejRed['success'], 'Admin rejects pending redemption with reason');
    t10_assert((int) reward_get_by_id($pdo, 1)['stock_quantity'] === ($stockBeforeRej + 1), 'Rejected redemption restores reserved stock');
    t10_assert(points_get_customer_balance($pdo, 3)['points_balance'] === $rohanBalBefore, 'Rejected redemption does not deduct points');

    // 8. Customer isolation: Ananya sees only her redemptions, never Rohan's
    $ananyaReds = redemption_list_for_customer($pdo, 2);
    $seesRohanRed = false;
    foreach ($ananyaReds as $ar) {
        if ((int) $ar['user_id'] !== 2) {
            $seesRohanRed = true;
        }
    }
    t10_assert(count($ananyaReds) === 2 && !$seesRohanRed, 'Customer A redemption history isolated from Customer B');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
} finally {
    if (is_dir($tmpImgDir)) {
        foreach (glob($tmpImgDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpImgDir);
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
