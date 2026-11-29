<?php

declare(strict_types=1);

/**
 * Task 17 Advanced Security & Audit Verification Suite
 *
 * Covers:
 *  - Security headers (CSP, X-Content-Type-Options, X-Frame-Options) & display_errors suppression
 *  - RBAC enforcement across all admin & customer entrypoints
 *  - Login brute-force rate limiting & bucket clearing on success
 *  - Leading-whitespace CSV formula-injection protection
 *  - Path traversal rejection for receipts & reward images
 *  - CSRF token rejection on invalid/rotated tokens
 *  - docs/SECURITY_AUDIT.md presence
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
require_once $root . '/includes/admin_catalog_service.php';
require_once $root . '/includes/claim_service.php';
require_once $root . '/includes/reward_service.php';

$passed = 0;
$failed = 0;

function t17_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 17 Security Audit Verification ===\n";

// 1. Config & CSP & audit doc
$cfgSrc = (string) file_get_contents($root . '/config/config.php');
t17_assert(
    str_contains($cfgSrc, 'Content-Security-Policy:') && str_contains($cfgSrc, "ini_set('display_errors', '0')"),
    'config/config.php enforces Content-Security-Policy and suppresses display_errors'
);
t17_assert(is_file($root . '/docs/SECURITY_AUDIT.md'), 'docs/SECURITY_AUDIT.md exists');

// 2. Every admin & customer page enforces headers + RBAC
$adminPages = glob($root . '/admin/*.php') ?: [];
$custPages  = glob($root . '/customer/*.php') ?: [];
$allGuarded = true;
foreach ($adminPages as $p) {
    $src = (string) file_get_contents($p);
    if (!str_contains($src, 'app_send_security_headers()') || !str_contains($src, 'auth_require_admin(')) {
        $allGuarded = false;
    }
}
foreach ($custPages as $p) {
    $src = (string) file_get_contents($p);
    if (!str_contains($src, 'app_send_security_headers()') || !str_contains($src, 'auth_require_customer(')) {
        $allGuarded = false;
    }
}
t17_assert($allGuarded && count($adminPages) >= 10 && count($custPages) >= 6, 'All admin and customer entrypoints enforce security headers and RBAC');

// 3. CSV formula injection including leading whitespace
$csvPayloads = ['=SUM(A1)', '+1+1', '-2+3', '@SUM(A1)', "\t=1", " =SUM(1,2)", "  +cmd"];
$csvSafeAll  = true;
foreach ($csvPayloads as $payload) {
    if (catalog_csv_safe_cell($payload) !== "'" . $payload) {
        $csvSafeAll = false;
    }
}
t17_assert($csvSafeAll, 'CSV sanitizer neutralizes direct and leading-whitespace formula payloads');

// 4. Path traversal defenses
t17_assert(claim_resolve_safe_receipt_path('../../.env') === null, 'Receipt path traversal rejected');
t17_assert(reward_resolve_safe_image_path("..\\..\\config\\database.php") === null, 'Reward image backslash traversal rejected');

// 5. CSRF token rotation & invalidation
$tok1 = csrf_token();
$tok2 = csrf_rotate_token();
t17_assert(!csrf_verify($tok1) && csrf_verify($tok2) && !csrf_verify(''), 'CSRF rotation invalidates old token and rejects empty token');

$tmpRateDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verobox_t17_rl_' . bin2hex(random_bytes(6));
@mkdir($tmpRateDir, 0750, true);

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

    $testDb = 'verobox_t17_' . bin2hex(random_bytes(4));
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

    // 6. Login brute-force rate limiting
    $_ENV['RATE_LIMIT_IP_MAX_FAILS'] = '3';
    putenv('RATE_LIMIT_IP_MAX_FAILS=3');

    for ($i = 0; $i < 3; $i++) {
        $fail = auth_attempt_login($pdo, 'ananya.sharma@verobox-dev.local', 'WrongPass' . $i, $tmpRateDir);
        t17_assert(!$fail['success'], 'Failed login attempt #' . ($i + 1) . ' rejected');
    }

    $blockedEvenValid = auth_attempt_login($pdo, 'ananya.sharma@verobox-dev.local', 'CustomerDev!2026', $tmpRateDir);
    t17_assert(
        !$blockedEvenValid['success'] && str_contains((string) $blockedEvenValid['error'], 'Too many failed sign-in attempts'),
        'Login rate limiter blocks subsequent attempt after threshold even with valid password'
    );

    // Different user bucket still succeeds and clears its own bucket
    $otherOk = auth_attempt_login($pdo, 'rohan.verma@verobox-dev.local', 'CustomerDev!2026', $tmpRateDir);
    t17_assert($otherOk['success'], 'Separate account login bucket remains unaffected');

    // Restore default threshold
    $_ENV['RATE_LIMIT_IP_MAX_FAILS'] = '10';
    putenv('RATE_LIMIT_IP_MAX_FAILS=10');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
} finally {
    if (is_dir($tmpRateDir)) {
        foreach (glob($tmpRateDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpRateDir);
    }
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
