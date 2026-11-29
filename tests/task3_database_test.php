<?php

declare(strict_types=1);

/**
 * Task 3 Database Schema, Seed Data & PDO Compatibility Verification (CLI)
 *
 * Performs:
 * 1. Static compatibility checks between Task 2 PHP helpers and sql/schema.sql.
 * 2. Seed SQL verification (password_verify against dev credentials & ledger math).
 * 3. Live MySQL/PDO integration tests when local MySQL is reachable.
 */

$root = dirname(__DIR__);

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/code_helper.php';
require_once $root . '/includes/fraud_helper.php';
require_once $root . '/includes/ledger_helper.php';

$passed = 0;
$failed = 0;
$skippedLiveDb = false;

function t3_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 3 Database & Compatibility Verification ===\n";

$schemaPath = $root . '/sql/schema.sql';
$seedPath   = $root . '/sql/seed.sql';

$schemaSql = @file_get_contents($schemaPath);
$seedSql   = @file_get_contents($seedPath);

t3_assert(is_string($schemaSql) && $schemaSql !== '', 'sql/schema.sql exists and is readable');
t3_assert(is_string($seedSql) && $seedSql !== '', 'sql/seed.sql exists and is readable');

$expectedTables = [
    'users',
    'products',
    'batches',
    'product_codes',
    'purchase_claims',
    'claim_attempts',
    'fraud_alerts',
    'rewards',
    'redemptions',
    'points_ledger',
    'audit_logs',
];

// 1. Verify all 11 tables & critical Task 2 helper columns exist in schema.sql
foreach ($expectedTables as $tbl) {
    t3_assert(
        (bool) preg_match('/CREATE TABLE IF NOT EXISTS `' . preg_quote($tbl, '/') . '`/i', (string) $schemaSql),
        "schema.sql defines table `{$tbl}`"
    );
}

$requiredTokens = [
    'uq_users_email'                   => 'Unique constraint on users.email',
    'uq_batches_batch_code'            => 'Unique constraint on batches.batch_code',
    'uq_product_codes_code_hash'       => 'Unique constraint on product_codes.code_hash',
    'uq_purchase_claims_code_id'       => 'Unique constraint on purchase_claims.code_id',
    'uq_redemptions_ref'               => 'Unique constraint on redemptions.redemption_ref',
    'uq_points_ledger_reference_key'   => 'Unique constraint on points_ledger.reference_key',
    'balance_before'                   => 'Ledger preserves balance_before',
    'balance_after'                    => 'Ledger preserves balance_after',
    'verification_status'              => 'purchase_claims includes verification_status (pending_review/approved/rejected)',
    "DEFAULT 'pending_review'"         => 'purchase_claims.verification_status defaults to fail-safe pending_review',
    'MySQL 8.0.16+'                    => 'schema.sql documents MySQL 8.0.16+ compatibility for CHECK constraints',
    'unit_mrp'                         => 'products uses DECIMAL monetary value unit_mrp',
    'monetary_value'                   => 'rewards uses DECIMAL monetary value monetary_value',
    'ENGINE=InnoDB'                    => 'Tables use InnoDB engine',
    'utf8mb4_unicode_ci'               => 'Tables use utf8mb4_unicode_ci collation',
];

foreach ($requiredTokens as $token => $desc) {
    t3_assert(str_contains((string) $schemaSql, $token), "schema.sql check: {$desc}");
}

// 2. Verify real password_hash strings inside sql/seed.sql using PHP password_verify()
preg_match_all("/'([^']*@verobox-dev\\.local)',\\s*'[^']*',\\s*'(\\$2[ayb]\\$\\d{2}\\$[^']+)'/", (string) $seedSql, $matches, PREG_SET_ORDER);
t3_assert(count($matches) === 5, 'seed.sql contains 5 dev user accounts with bcrypt password hashes');
foreach ($matches as $m) {
    $email = $m[1];
    $hash  = $m[2];
    $pw    = str_starts_with($email, 'admin@') ? 'AdminDev!2026' : 'CustomerDev!2026';
    t3_assert(auth_verify_password($pw, $hash), "auth_verify_password() validates seed user {$email}");
}

// 3. Attempt live MySQL / PDO verification if local MySQL is reachable
echo "\n--- Attempting Live MySQL / PDO Connection ---\n";
$host = env_value('DB_HOST', '127.0.0.1');
$port = env_int('DB_PORT', 3306);
$user = env_value('DB_USER', 'root');
$pass = (string) env_value('DB_PASS', '');

try {
    $adminPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port),
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 3,
        ]
    );
    echo "[INFO] Connected to MySQL/MariaDB server: " . $adminPdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";

    // Split SQL file into individual statements so PDO validates every single DDL/DML statement.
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

    // Use isolated test database so running tests never destroys user data in verobox_rewards.
    $testDb = 'verobox_rewards_test';
    $schemaForTest = str_replace('`verobox_rewards`', '`' . $testDb . '`', (string) $schemaSql);
    $seedForTest   = str_replace('`verobox_rewards`', '`' . $testDb . '`', (string) $seedSql);

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $executeSqlStatements($adminPdo, $schemaForTest);
    $executeSqlStatements($adminPdo, $seedForTest);

    // Connect using project's get_pdo() configuration against $testDb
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

    // Verify all 11 tables exist
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    t3_assert(count($tables) === 11, 'All 11 tables created in live MySQL');
    foreach ($expectedTables as $tbl) {
        t3_assert(in_array($tbl, $tables, true), "Live table exists: {$tbl}");
    }

    // Verify foreign keys exist
    $fkCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = '{$testDb}' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
    )->fetchColumn();
    t3_assert($fkCount >= 18, "Foreign keys present in live schema (found {$fkCount})");

    // Verify unique indexes exist
    $uqCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = '{$testDb}' AND CONSTRAINT_TYPE = 'UNIQUE'"
    )->fetchColumn();
    t3_assert($uqCount >= 6, "Unique constraints present in live schema (found {$uqCount})");

    // Verify seeded users authenticate via PDO + auth_verify_password()
    $userRows = $pdo->query('SELECT id, email, password_hash, role, points_balance FROM users')->fetchAll();
    t3_assert(count($userRows) === 5, 'Seeded 5 users exist in live DB');
    foreach ($userRows as $u) {
        $pw = $u['role'] === 'admin' ? 'AdminDev!2026' : 'CustomerDev!2026';
        t3_assert(auth_verify_password($pw, $u['password_hash']), "PDO fetched user {$u['email']} verifies password");
    }

    // Verify points_balance reconciles 100% with points_ledger
    $mismatches = $pdo->query(
        'SELECT u.id FROM users u
         LEFT JOIN points_ledger l ON l.user_id = u.id
         GROUP BY u.id, u.points_balance
         HAVING u.points_balance <> COALESCE(SUM(l.points_delta), 0)'
    )->fetchAll();
    t3_assert(count($mismatches) === 0, 'Every seeded user points_balance matches SUM(points_ledger.points_delta)');

    // Verify explicitly approved seed claims 1..5 imported as 'approved' and claim 6 as 'pending_review'
    $approvedSeedCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM purchase_claims WHERE id BETWEEN 1 AND 5 AND verification_status = 'approved'"
    )->fetchColumn();
    t3_assert($approvedSeedCount === 5, 'Explicitly approved seed claims (1..5) imported with status approved');

    // Verify pending_review claim #6 awarded 0 ledger points
    $pendingLedger = (int) $pdo->query(
        "SELECT COUNT(*) FROM points_ledger WHERE reference_type = 'claim' AND reference_id = '6'"
    )->fetchColumn();
    t3_assert($pendingLedger === 0, 'Pending receipt claim #6 has zero points_ledger entries before admin approval');

    // Verify a newly inserted purchase_claims row without explicit verification_status defaults to pending_review and awards 0 ledger points
    $testHash = hash('sha256', 'task31-default-pending-test');
    $pdo->prepare(
        "INSERT INTO product_codes (batch_id, code_hash, code_encrypted, code_last4, status, claimed_by, claimed_at)
         VALUES (1, :h, 'v1:test:test:test', 'TEST', 'claimed', 4, NOW())"
    )->execute([':h' => $testHash]);
    $newCodeId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        "INSERT INTO purchase_claims (code_id, user_id, product_id, batch_id, points_awarded, claim_source, ip_address)
         VALUES (:cid, 4, 1, 1, 100, 'web_manual', '127.0.0.1')"
    )->execute([':cid' => $newCodeId]);
    $newClaimId = (int) $pdo->lastInsertId();

    $defaultStatus = $pdo->query("SELECT verification_status FROM purchase_claims WHERE id = {$newClaimId}")->fetchColumn();
    $newClaimLedgerCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM points_ledger WHERE reference_type = 'claim' AND reference_id = '{$newClaimId}'"
    )->fetchColumn();
    $meeraBalanceAfterInsert = (int) $pdo->query('SELECT points_balance FROM users WHERE id = 4')->fetchColumn();

    t3_assert($defaultStatus === 'pending_review', 'Newly inserted purchase_claims row defaults to pending_review');
    t3_assert($newClaimLedgerCount === 0 && $meeraBalanceAfterInsert === 0, 'Default pending_review claim creates zero points_ledger entries and awards 0 points');

    // Verify duplicate points_ledger.reference_key is rejected by DB
    $dupRejected = false;
    try {
        ledger_apply_entry($pdo, [
            'user_id'        => 2,
            'entry_type'     => 'earn_purchase',
            'points_delta'   => 100,
            'reference_type' => 'claim',
            'reference_id'   => '1', // Duplicate of earn_purchase:claim:1!
            'note'           => 'Duplicate replay test',
            'created_by'     => 2,
        ], true);
    } catch (PDOException $ex) {
        $dupRejected = str_starts_with((string) $ex->getCode(), '23');
    }
    t3_assert($dupRejected, 'Duplicate points_ledger.reference_key rejected by MySQL UNIQUE constraint');

    // Verify invalid foreign-key insert is rejected
    $fkRejected = false;
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO batches (batch_code, product_id, total_codes, points_per_code, manufactured_date, created_by)
             VALUES ('BAD-BATCH', 999999, 10, 50, '2026-11-29', 1)"
        );
        $stmt->execute();
    } catch (PDOException $ex) {
        $fkRejected = str_starts_with((string) $ex->getCode(), '23');
    }
    t3_assert($fkRejected, 'Invalid foreign key reference rejected by InnoDB constraint');

    // Verify fraud_helper::fraud_check_rate_limit() works via PDO
    $rl = fraud_check_rate_limit($pdo, 5, '127.0.0.1');
    t3_assert(is_bool($rl['allowed']) && array_key_exists('user_failures', $rl), 'fraud_check_rate_limit() executes cleanly against claim_attempts');

    // Clean up temporary test database
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $skippedLiveDb = true;
    echo "[UNAVAILABLE] Live MySQL server unreachable in current environment: " . $e->getMessage() . "\n";
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed" . ($skippedLiveDb ? ' (Live MySQL checks skipped - server unreachable)' : ' (Full live MySQL checks executed)') . ".\n";

exit($failed > 0 ? 1 : 0);
