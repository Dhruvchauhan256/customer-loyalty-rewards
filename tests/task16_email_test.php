<?php

declare(strict_types=1);

/**
 * Task 16 Email Notifications & Templates Verification Suite
 *
 * Covers:
 *  - SMTP & log-mode configuration validation
 *  - Responsive HTML & plain-text template rendering + XSS escaping
 *  - Recipient validation & header-injection protection
 *  - Migration 004 (`email_deliveries`) & event deduplication
 *  - Mock SMTP transport delivery success, failure redaction, and retry behavior
 *  - Business transaction resilience when SMTP fails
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
require_once $root . '/includes/auth_service.php';
require_once $root . '/includes/admin_catalog_service.php';
require_once $root . '/includes/claim_service.php';
require_once $root . '/includes/reward_service.php';
require_once $root . '/includes/support_service.php';
require_once $root . '/includes/email_service.php';

$passed = 0;
$failed = 0;

function t16_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 16 Email Notifications & Templates Verification ===\n";

// 1. Config validation
t16_assert(email_validate_config(['mode' => 'log', 'from_address' => 'noreply@verobox-dev.local', 'from_name' => 'VeroBox'])['valid'], 'Log mode config validates cleanly');
t16_assert(!email_validate_config(['mode' => 'smtp', 'host' => '', 'port' => 587, 'from_address' => 'noreply@verobox-dev.local', 'from_name' => 'VeroBox'])['valid'], 'SMTP mode rejects empty host');
t16_assert(!email_validate_config(['mode' => 'smtp', 'host' => 'smtp.example.local', 'port' => 99999, 'from_address' => 'noreply@verobox-dev.local', 'from_name' => 'VeroBox'])['valid'], 'SMTP mode rejects invalid port');
t16_assert(!email_validate_config(['mode' => 'log', 'from_address' => 'bad-email', 'from_name' => 'VeroBox'])['valid'], 'Invalid sender email rejected');

// 2. Recipient & header injection checks
t16_assert(!email_validate_recipient("user@example.com\r\nBcc:evil@evil.com", 'User')['valid'], 'CRLF header injection in email rejected');
t16_assert(!email_validate_recipient('user@example.com%0abcc:evil@evil.com', 'User')['valid'], 'Encoded newline header injection rejected');
t16_assert(!email_validate_recipient('user@example.com', "Bad\nName")['valid'], 'Newline header injection in name rejected');
t16_assert(email_validate_recipient('ananya@example.com', 'Ananya Sharma')['valid'], 'Valid recipient accepted');

// 3. Template rendering & XSS escaping
$events = [
    'welcome_registration'    => ['customer_name' => '<script>alert(1)</script>', 'reference' => 'ananya@example.com'],
    'claim_approved'          => ['customer_name' => 'Ananya', 'reference' => 'Claim #10'],
    'claim_rejected'          => ['customer_name' => 'Ananya', 'reference' => 'Claim #11', 'note' => 'Blurry receipt'],
    'points_credited'         => ['customer_name' => 'Ananya', 'reference' => 'Claim #10', 'points' => 100, 'balance_after' => 350],
    'redemption_approved'     => ['customer_name' => 'Ananya', 'reference' => 'RDM-001', 'note' => 'Voucher'],
    'redemption_rejected'     => ['customer_name' => 'Ananya', 'reference' => 'RDM-002', 'note' => 'Out of stock'],
    'redemption_dispatched'   => ['customer_name' => 'Ananya', 'reference' => 'RDM-001', 'note' => 'Voucher'],
    'redemption_completed'    => ['customer_name' => 'Ananya', 'reference' => 'RDM-001', 'note' => 'Voucher'],
    'support_ticket_received' => ['customer_name' => 'Ananya', 'reference' => 'SUP-20261130-ABCD1234', 'note' => 'Help'],
    'support_ticket_updated'  => ['customer_name' => 'Ananya', 'reference' => 'SUP-20261130-ABCD1234', 'ticket_status' => 'In Progress', 'note' => 'Checking'],
];
$allTemplatesValid = true;
foreach ($events as $ev => $data) {
    $tpl = email_render_template($ev, $data);
    if ($tpl['subject'] === '' || !str_contains($tpl['html'], '<html') || !str_contains($tpl['text'], (string) $data['reference'])) {
        $allTemplatesValid = false;
    }
    if ($ev === 'welcome_registration' && str_contains($tpl['html'], '<script>alert(1)</script>')) {
        $allTemplatesValid = false;
    }
}
t16_assert($allTemplatesValid, 'All 10 HTML & plain-text email templates render safely and escape XSS');

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verobox_t16_' . bin2hex(random_bytes(6));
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

    $testDb = 'verobox_t16_' . bin2hex(random_bytes(4));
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

    t16_assert(email_table_exists($pdo), 'Migration 004 creates email_deliveries table');

    // 4. Deduplication & Mock SMTP Transport success/failure/retry
    $q1 = email_queue_for_user($pdo, 2, 'claim_approved', 'dedup_test_key_1', ['reference' => 'Claim #99']);
    $q2 = email_queue_for_user($pdo, 2, 'claim_approved', 'dedup_test_key_1', ['reference' => 'Claim #99']);
    t16_assert($q1 !== null && $q2 === null, 'Duplicate email event blocked by UNIQUE dedup_key');

    $mockSentCount = 0;
    $mockSuccess = static function (array $cfg, array $payload) use (&$mockSentCount): void {
        $mockSentCount++;
    };
    $dispOk = email_dispatch_queued($pdo, (int) $q1, $mockSuccess);
    t16_assert($dispOk['success'] && $dispOk['status'] === 'sent' && $mockSentCount === 1, 'Mock SMTP transport delivers email and marks status=sent');

    // Re-dispatching already-sent delivery is a no-op
    email_dispatch_queued($pdo, (int) $q1, $mockSuccess);
    t16_assert($mockSentCount === 1, 'Already-sent email is never sent twice');

    // Mock SMTP failure redacts SMTP password and records failed status, then retry succeeds
    $_ENV['SMTP_PASSWORD'] = 'SuperSecretSmtpPass!';
    putenv('SMTP_PASSWORD=SuperSecretSmtpPass!');
    $qFail = email_queue_for_user($pdo, 2, 'points_credited', 'dedup_fail_retry_1', ['reference' => 'Claim #100', 'points' => 50, 'balance_after' => 300]);
    $mockFail = static function (array $cfg, array $payload): void {
        throw new RuntimeException('Auth failed using SuperSecretSmtpPass!');
    };
    $dispFail = email_dispatch_queued($pdo, (int) $qFail, $mockFail);
    $failRow  = $pdo->query('SELECT status, attempts, last_error FROM email_deliveries WHERE id = ' . (int) $qFail)->fetch();
    t16_assert(
        !$dispFail['success']
        && $failRow['status'] === 'failed'
        && (int) $failRow['attempts'] === 1
        && !str_contains((string) $failRow['last_error'], 'SuperSecretSmtpPass!'),
        'SMTP failure marks status=failed and redacts SMTP password from last_error'
    );

    $retryRes = email_retry_failed($pdo, 10, $mockSuccess);
    t16_assert($retryRes['attempted'] === 1 && $retryRes['succeeded'] === 1 && $mockSentCount === 2, 'email_retry_failed() retries failed email and succeeds');

    // 5. Business transactions remain unaffected by failing SMTP (MAIL_MODE=smtp pointing to closed port 1)
    $_ENV['MAIL_MODE'] = 'smtp';
    $_ENV['SMTP_HOST'] = '127.0.0.1';
    $_ENV['SMTP_PORT'] = '1';
    putenv('MAIL_MODE=smtp');
    putenv('SMTP_HOST=127.0.0.1');
    putenv('SMTP_PORT=1');

    // 5a. Registration succeeds despite failing SMTP
    $regRes = auth_register_customer($pdo, [
        'full_name'        => 'Priya Nair',
        'email'            => 'priya.nair@example.com',
        'phone'            => '+91 9876500112',
        'password'         => 'PriyaPass123',
        'confirm_password' => 'PriyaPass123',
    ]);
    t16_assert($regRes['success'], 'Customer registration succeeds even when SMTP server is unreachable');

    // 5b. Support ticket creation & admin update succeed despite failing SMTP
    $supRes = support_create_ticket($pdo, (int) $regRes['user_id'], [
        'category' => 'Account',
        'priority' => 'Medium',
        'subject'  => 'Account welcome check',
        'message'  => 'Checking that my new account works smoothly.',
    ]);
    t16_assert($supRes['success'], 'Support ticket creation succeeds even when SMTP fails');

    $supUpd = support_admin_reply_and_update($pdo, 1, (int) $supRes['ticket_id'], 'Your account is active!', 'Resolved');
    t16_assert($supUpd['success'], 'Admin support reply succeeds even when SMTP fails');

    // 5c. Redemption submission + approval succeeds despite failing SMTP
    $redSub = redemption_submit_request($pdo, 2, 1, 1, '42 VeroBox Lane');
    $redApp = redemption_process_decision($pdo, 1, (int) $redSub['redemption_id'], 'approved', 'Dispatching');
    t16_assert($redSub['success'] && $redApp['success'], 'Redemption approval succeeds even when SMTP fails');

    // 6. Rolled-back transaction leaves zero orphaned email_deliveries rows
    $countBeforeRb = (int) $pdo->query('SELECT COUNT(*) FROM email_deliveries')->fetchColumn();
    $pdo->beginTransaction();
    email_queue_for_user($pdo, 2, 'claim_approved', 'rollback_email_key', ['reference' => 'Claim #999']);
    $pdo->rollBack();
    $countAfterRb = (int) $pdo->query('SELECT COUNT(*) FROM email_deliveries')->fetchColumn();
    t16_assert($countAfterRb === $countBeforeRb, 'Rolled-back transaction leaves zero orphaned outbox rows');

    // Restore log mode env
    $_ENV['MAIL_MODE'] = 'log';
    putenv('MAIL_MODE=log');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
} finally {
    if (is_dir($tmpDir)) {
        @rmdir($tmpDir);
    }
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
