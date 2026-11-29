<?php

declare(strict_types=1);

/**
 * Task 4 Authentication & RBAC Test Suite (CLI + Live MySQL/PDO + PHP Sessions)
 *
 * Covers all 12 mandatory authentication test cases:
 *  1. Valid customer registration (server forces role = 'customer')
 *  2. Duplicate email rejection
 *  3. Invalid email rejection
 *  4. Password mismatch & weak password rejection
 *  5. Successful customer login
 *  6. Successful seeded admin login
 *  7. Incorrect password rejection
 *  8. Logout and session destruction
 *  9. Customer blocked from admin-only pages
 * 10. Unauthenticated users blocked from protected pages
 * 11. CSRF rejection
 * 12. Session ID regeneration on login
 */

// Buffer output so PHP session_start() and session_regenerate_id(true) operate cleanly in CLI.
ob_start();

$root = dirname(__DIR__);

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/auth_service.php';
require_once $root . '/includes/csrf.php';

$passed = 0;
$failed = 0;

function t4_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 4 Authentication & RBAC Verification ===\n";

$host = env_value('DB_HOST', '127.0.0.1');
$port = env_int('DB_PORT', 3306);
$user = env_value('DB_USER', 'root');
$pass = (string) env_value('DB_PASS', '');

$schemaSql = (string) file_get_contents($root . '/sql/schema.sql');
$seedSql   = (string) file_get_contents($root . '/sql/seed.sql');

$testDb = 'verobox_rewards_test';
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

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $schemaSql));
    $executeSqlStatements($adminPdo, str_replace('`verobox_rewards`', '`' . $testDb . '`', $seedSql));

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

    $pdo = get_pdo(true);

    // 10. Unauthenticated user blocked from protected customer & admin routes
    auth_logout_user();
    $unauthCust  = auth_evaluate_route_access('customer');
    $unauthAdmin = auth_evaluate_route_access('admin');
    t4_assert(!$unauthCust['allowed'] && $unauthCust['http_code'] === 302 && $unauthCust['redirect'] === 'login.php', '10a. Unauthenticated user blocked from customer route');
    t4_assert(!$unauthAdmin['allowed'] && $unauthAdmin['http_code'] === 302 && $unauthAdmin['redirect'] === 'login.php', '10b. Unauthenticated user blocked from admin route');

    // 11. CSRF rejection & POST-only logout enforcement
    $validCsrf = csrf_token();
    t4_assert(csrf_verify($validCsrf) === true, '11a. Valid CSRF token passes verification');
    t4_assert(csrf_verify('forged_csrf_token') === false && csrf_verify(null) === false, '11b. Missing or invalid CSRF token rejected');
    $logoutSource = (string) file_get_contents($root . '/logout.php');
    t4_assert(
        str_contains($logoutSource, 'csrf_require_valid_post();') && !str_contains($logoutSource, "=== 'POST'"),
        '11c. logout.php enforces POST + CSRF unconditionally without GET bypass'
    );

    // 3. Invalid email rejection
    $invalidEmailRes = auth_register_customer($pdo, [
        'full_name'        => 'Test Buyer',
        'email'            => 'not-an-email',
        'phone'            => '+91 9876543210',
        'password'         => 'SecurePass1',
        'confirm_password' => 'SecurePass1',
    ]);
    t4_assert(!$invalidEmailRes['success'] && isset($invalidEmailRes['errors']['email']), '3. Invalid email rejected on registration');

    // 4. Password mismatch & weak password rejection
    $mismatchRes = auth_register_customer($pdo, [
        'full_name'        => 'Test Buyer',
        'email'            => 'buyer.new@verobox-dev.local',
        'phone'            => '+91 9876543210',
        'password'         => 'SecurePass1',
        'confirm_password' => 'DifferentPass1',
    ]);
    t4_assert(!$mismatchRes['success'] && isset($mismatchRes['errors']['confirm_password']), '4a. Password mismatch rejected on registration');

    $weakRes = auth_register_customer($pdo, [
        'full_name'        => 'Test Buyer',
        'email'            => 'buyer.new@verobox-dev.local',
        'phone'            => '+91 9876543210',
        'password'         => 'short',
        'confirm_password' => 'short',
    ]);
    t4_assert(!$weakRes['success'] && isset($weakRes['errors']['password']), '4b. Weak password rejected on registration');

    // 1. Valid customer registration (even if attacker injects role=admin in payload)
    $regRes = auth_register_customer($pdo, [
        'full_name'        => 'Karan Malhotra',
        'email'            => 'karan.buyer@verobox-dev.local',
        'phone'            => '+91 9876543210',
        'password'         => 'BuyerPass2026',
        'confirm_password' => 'BuyerPass2026',
        'role'             => 'admin', // Attempted privilege escalation must be ignored
    ]);
    t4_assert($regRes['success'] && $regRes['user_id'] !== null, '1a. Valid customer registration succeeds');

    $regStmt = $pdo->prepare('SELECT role, password_hash, status FROM users WHERE id = :id');
    $regStmt->execute([':id' => $regRes['user_id']]);
    $createdUser = $regStmt->fetch();
    t4_assert(
        $createdUser !== false && $createdUser['role'] === 'customer' && $createdUser['status'] === 'active' && password_verify('BuyerPass2026', (string) $createdUser['password_hash']),
        '1b. Registered user forced to customer role with password_hash() digest'
    );

    // 2. Duplicate email rejection
    $dupRes = auth_register_customer($pdo, [
        'full_name'        => 'Duplicate Buyer',
        'email'            => 'KARAN.BUYER@verobox-dev.local',
        'phone'            => '+91 9876543211',
        'password'         => 'BuyerPass2026',
        'confirm_password' => 'BuyerPass2026',
    ]);
    t4_assert(!$dupRes['success'] && isset($dupRes['errors']['email']), '2. Duplicate email (case-insensitive) rejected');

    // 7. Incorrect password rejection (generic error)
    $badLogin = auth_attempt_login($pdo, 'karan.buyer@verobox-dev.local', 'WrongPassword99');
    t4_assert(!$badLogin['success'] && $badLogin['error'] === 'Invalid email or password.', '7. Incorrect password rejected with generic error');

    // Suspended user rejection
    $suspLogin = auth_attempt_login($pdo, 'vikram.flagged@verobox-dev.local', 'CustomerDev!2026');
    t4_assert(!$suspLogin['success'] && str_contains((string) $suspLogin['error'], 'suspended'), 'Suspended account login blocked');

    // 12 & 5. Session ID regeneration + Successful customer login
    auth_start_session();
    $sidBeforeCustomer = session_id();
    $custLogin = auth_attempt_login($pdo, 'karan.buyer@verobox-dev.local', 'BuyerPass2026');
    $sidAfterCustomer = session_id();
    t4_assert(
        $custLogin['success'] && $custLogin['role'] === 'customer' && $custLogin['redirect'] === 'customer/dashboard.php',
        '5. Customer login succeeds and routes to customer/dashboard.php'
    );
    t4_assert($sidBeforeCustomer !== '' && $sidAfterCustomer !== '' && $sidBeforeCustomer !== $sidAfterCustomer, '12. Session ID regenerated on customer login');

    // 9. Customer blocked from admin-only pages
    $custToAdmin = auth_evaluate_route_access('admin');
    $custToCust  = auth_evaluate_route_access('customer');
    t4_assert(!$custToAdmin['allowed'] && $custToAdmin['http_code'] === 403 && $custToAdmin['redirect'] === 'customer/dashboard.php', '9. Customer blocked from admin route (403 -> customer/dashboard.php)');
    t4_assert($custToCust['allowed'] && $custToCust['http_code'] === 200, 'Customer allowed on customer route');

    // 8. Logout and session destruction
    auth_logout_user();
    t4_assert(!auth_is_logged_in() && auth_current_user() === null, '8. Logout destroys session and clears auth state');

    // 6. Successful seeded admin login
    auth_start_session();
    $sidBeforeAdmin = session_id();
    $adminLogin = auth_attempt_login($pdo, 'admin@verobox-dev.local', 'AdminDev!2026');
    $sidAfterAdmin = session_id();
    t4_assert(
        $adminLogin['success'] && $adminLogin['role'] === 'admin' && $adminLogin['redirect'] === 'admin/dashboard.php',
        '6. Seeded admin login succeeds and routes to admin/dashboard.php'
    );
    t4_assert($sidBeforeAdmin !== $sidAfterAdmin, '12b. Session ID regenerated on admin login');
    t4_assert(auth_evaluate_route_access('admin')['allowed'] === true, 'Admin allowed on admin route');
    t4_assert(auth_evaluate_route_access('customer')['http_code'] === 403, 'Admin blocked from customer-only route');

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
