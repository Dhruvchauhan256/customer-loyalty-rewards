<?php

declare(strict_types=1);

/**
 * Task 15 Customer Support & Contact Management Verification Suite
 *
 * Covers:
 *  - Migration 003 tables (support_tickets, support_ticket_messages)
 *  - Customer & Admin RBAC, CSRF, and navigation links
 *  - Ticket validation & unique ticket_number generation
 *  - Customer isolation (view, list, and reply)
 *  - Admin permissions, search, filters, pagination, conversation history, and status transitions
 *  - Customer & Admin notifications and audit_logs recording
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
require_once $root . '/includes/support_service.php';

$passed = 0;
$failed = 0;

function t15_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 15 Customer Support Verification ===\n";

$custSupSrc  = (string) file_get_contents($root . '/customer/support.php');
$admSupSrc   = (string) file_get_contents($root . '/admin/support.php');
$custDashSrc = (string) file_get_contents($root . '/customer/dashboard.php');
$admDashSrc  = (string) file_get_contents($root . '/admin/dashboard.php');

t15_assert(
    str_contains($custSupSrc, "auth_require_customer('../login.php');") && str_contains($custSupSrc, 'csrf_require_valid_post();'),
    'customer/support.php enforces customer RBAC & CSRF'
);
t15_assert(
    str_contains($admSupSrc, "auth_require_admin('../login.php');") && str_contains($admSupSrc, 'csrf_require_valid_post();'),
    'admin/support.php enforces admin RBAC & CSRF'
);
t15_assert(
    str_contains($custDashSrc, 'support.php') && str_contains($admDashSrc, 'support.php'),
    'Customer and Admin navigation link to support.php'
);
t15_assert(csrf_verify('bad-csrf') === false, 'Invalid CSRF token rejected');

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

    $testDb = 'verobox_t15_' . bin2hex(random_bytes(4));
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

    // 1. Validation checks
    $badCat = support_create_ticket($pdo, 2, [
        'category' => 'InvalidCat',
        'priority' => 'High',
        'subject'  => 'Valid Subject',
        'message'  => 'This is a valid detailed support message.',
    ]);
    t15_assert(!$badCat['success'] && isset($badCat['errors']['category']), 'Invalid support category rejected');

    $badMsg = support_create_ticket($pdo, 2, [
        'category' => 'Points',
        'priority' => 'Low',
        'subject'  => 'Hi',
        'message'  => 'Short',
    ]);
    t15_assert(!$badMsg['success'] && isset($badMsg['errors']['subject']) && isset($badMsg['errors']['message']), 'Short subject and message rejected');

    // 2. Ticket creation & Admin notification
    $t1 = support_create_ticket($pdo, 2, [
        'category' => 'Purchase Claim',
        'priority' => 'High',
        'subject'  => 'Claim #6 pending for 3 days',
        'message'  => 'Hello team, could you please check my uploaded receipt for Claim #6?',
    ]);
    t15_assert(
        $t1['success']
        && preg_match('/^SUP-\d{8}-[A-F0-9]{8}$/', (string) $t1['ticket_number']) === 1,
        'Customer creates ticket with unique SUP-YYYYMMDD-XXXXXXXX number'
    );
    $tid1 = (int) $t1['ticket_id'];

    $t2 = support_create_ticket($pdo, 3, [
        'category' => 'Rewards',
        'priority' => 'Medium',
        'subject'  => 'Shipping inquiry for gloves',
        'message'  => 'When will my contractor gloves reward be dispatched?',
    ]);
    t15_assert($t2['success'] && $t2['ticket_number'] !== $t1['ticket_number'], 'Second ticket gets distinct unique ticket number');

    $admNotifs = notification_list_for_user($pdo, 1, 1, 20, 'all');
    t15_assert($admNotifs['total'] === 2, 'Admin notified on new customer support tickets');

    // 3. Customer isolation
    t15_assert(support_get_ticket_for_customer($pdo, 3, $tid1) === null, 'Customer B cannot view Customer A ticket');
    $rohanReplyBlocked = support_add_customer_reply($pdo, 3, $tid1, 'Trying to reply to another user ticket');
    t15_assert(!$rohanReplyBlocked['success'], 'Customer B cannot reply to Customer A ticket');
    $rohanList = support_list_customer_tickets($pdo, 3, 'all', 1, 10);
    t15_assert($rohanList['total'] === 1 && (int) $rohanList['items'][0]['id'] === (int) $t2['ticket_id'], 'Customer ticket list strictly isolated');

    // 4. Admin permissions & reply/status updates
    $nonAdminBlocked = support_admin_reply_and_update($pdo, 2, $tid1, 'Fake admin reply', 'Resolved');
    t15_assert(!$nonAdminBlocked['success'], 'Customer cannot invoke admin ticket reply/status update');

    $admReply = support_admin_reply_and_update($pdo, 1, $tid1, 'We are reviewing your invoice now and will update today.', 'In Progress');
    t15_assert($admReply['success'], 'Admin responds and transitions ticket to In Progress');

    $backwardBlocked = support_admin_reply_and_update($pdo, 1, $tid1, '', 'Open');
    t15_assert(!$backwardBlocked['success'], 'Out-of-order transition In Progress -> Open rejected');

    $ananyaView = support_get_ticket_for_customer($pdo, 2, $tid1);
    t15_assert(
        $ananyaView !== null
        && (string) $ananyaView['ticket']['status'] === 'In Progress'
        && count($ananyaView['messages']) === 2
        && (string) $ananyaView['messages'][1]['sender_role'] === 'admin',
        'Conversation history records both customer message and admin reply'
    );

    // 5. Status-only update -> notification
    $admResolve = support_admin_reply_and_update($pdo, 1, $tid1, '', 'Resolved');
    t15_assert($admResolve['success'], 'Admin resolves ticket');

    $ananyaNotifs = notification_list_for_user($pdo, 2, 1, 20, 'all');
    $ananyaTypes  = array_column($ananyaNotifs['items'], 'notification_type');
    t15_assert(
        in_array('support_reply', $ananyaTypes, true) && in_array('support_status', $ananyaTypes, true),
        'Customer receives notifications for admin reply and status change'
    );

    // 6. Customer follow-up reply reopens Resolved -> Open; Closed blocks replies
    $custFollowup = support_add_customer_reply($pdo, 2, $tid1, 'Thank you, I also updated my phone number.');
    t15_assert($custFollowup['success'], 'Customer can reply to Resolved ticket');
    $reopened = support_get_ticket_for_customer($pdo, 2, $tid1);
    t15_assert($reopened !== null && (string) $reopened['ticket']['status'] === 'Open', 'Customer follow-up on Resolved ticket reopens to Open');

    $admClose = support_admin_reply_and_update($pdo, 1, $tid1, 'Closing ticket as completed.', 'Closed');
    t15_assert($admClose['success'], 'Admin closes ticket');

    $closedReplyBlocked = support_add_customer_reply($pdo, 2, $tid1, 'Another reply after close');
    t15_assert(!$closedReplyBlocked['success'], 'Closed ticket blocks further customer replies');

    $closedReopenBlocked = support_admin_reply_and_update($pdo, 1, $tid1, 'Reopening closed ticket', 'Open');
    t15_assert(!$closedReopenBlocked['success'], 'Closed ticket blocks admin reopening or further replies');

    // Concurrent/burst ticket number uniqueness (25 generated numbers)
    $generatedNums = [];
    for ($i = 0; $i < 25; $i++) {
        $generatedNums[] = support_generate_ticket_number();
    }
    t15_assert(count(array_unique($generatedNums)) === 25, '25 burst-generated ticket numbers are 100% unique');

    // 7. Admin search, filters, and pagination
    $admSearch = support_list_admin_tickets($pdo, (string) $t1['ticket_number'], 'Closed', 'High', 'Purchase Claim', 1, 1);
    t15_assert($admSearch['total'] === 1 && count($admSearch['items']) === 1, 'Admin search & filters locate exact ticket');

    $admAllPage1 = support_list_admin_tickets($pdo, '', 'all', 'all', 'all', 1, 1);
    t15_assert($admAllPage1['total'] === 2 && $admAllPage1['total_pages'] === 2, 'Admin ticket list paginates cleanly');

    // 8. Audit logs recorded
    $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE admin_id = 1 AND target_type = 'support_ticket'")->fetchColumn();
    t15_assert($auditCount === 3, 'Audit logs recorded all 3 admin support actions');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
