<?php

declare(strict_types=1);

/**
 * Task 20 Production Readiness & Documentation Verification Suite
 *
 * Verifies:
 *  - Required production configuration templates & documentation exist
 *  - No real seed passwords or private secrets appear in docs or env templates
 *  - .env.production.example sets APP_ENV=production, APP_DEBUG=false, SESSION_FORCE_SECURE=true, MAIL_MODE=smtp
 *  - .gitignore excludes .env, logs, backups, and dump files while preserving .env.production.example
 *  - auth_is_https() honors SESSION_FORCE_SECURE
 *  - .htaccess protections exist across root and sensitive directories
 *  - Fresh database installation + ordered migrations 002-004 create all 15 tables cleanly in MariaDB
 */

$root   = dirname(__DIR__);
$passed = 0;
$failed = 0;

function t20_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 20 Production Readiness Verification ===\n";

// 1. Required files
$requiredFiles = [
    '.env.example',
    '.env.production.example',
    'README.md',
    'docs/INSTALLATION.md',
    'docs/DEPLOYMENT.md',
    'docs/DATABASE_BACKUP.md',
    'docs/USER_GUIDE.md',
    'docs/PRODUCTION_CHECKLIST.md',
];
foreach ($requiredFiles as $rel) {
    t20_assert(is_file($root . '/' . $rel), "Required file exists: {$rel}");
}

// 2. No real seed passwords or secrets leaked in docs or env templates
$leakedPatterns = ['AdminDev!2026', 'CustomerDev!2026'];
$publicDocs = [
    '.env.example',
    '.env.production.example',
    'README.md',
    'docs/INSTALLATION.md',
    'docs/DEPLOYMENT.md',
    'docs/DATABASE_BACKUP.md',
    'docs/USER_GUIDE.md',
    'docs/PRODUCTION_CHECKLIST.md',
];
foreach ($publicDocs as $rel) {
    $content = (string) file_get_contents($root . '/' . $rel);
    $clean = true;
    foreach ($leakedPatterns as $secret) {
        if (str_contains($content, $secret)) {
            $clean = false;
            break;
        }
    }
    t20_assert($clean, "No seed/dev passwords exposed in {$rel}");
}

// 3. .env.production.example hardening checks
$prodEnv = (string) file_get_contents($root . '/.env.production.example');
t20_assert(str_contains($prodEnv, 'APP_ENV=production'), '.env.production.example sets APP_ENV=production');
t20_assert(str_contains($prodEnv, 'APP_DEBUG=false'), '.env.production.example sets APP_DEBUG=false');
t20_assert(str_contains($prodEnv, 'SESSION_FORCE_SECURE=true'), '.env.production.example sets SESSION_FORCE_SECURE=true');
t20_assert(str_contains($prodEnv, 'MAIL_MODE=smtp'), '.env.production.example sets MAIL_MODE=smtp');
t20_assert(str_contains($prodEnv, 'REPLACE_WITH_'), '.env.production.example uses explicit placeholders');

// 4. .gitignore protections
$gitignore = (string) file_get_contents($root . '/.gitignore');
t20_assert(str_contains($gitignore, '.env'), '.gitignore excludes .env');
t20_assert(str_contains($gitignore, '!.env.production.example'), '.gitignore preserves .env.production.example');
t20_assert(str_contains($gitignore, 'backups/'), '.gitignore excludes backups/');
t20_assert(str_contains($gitignore, '*.sql.gz') && str_contains($gitignore, '*.dump'), '.gitignore excludes database dumps');

// 5. .htaccess protection across root and sensitive directories
$htaccessDirs = ['', 'config', 'docs', 'includes', 'logs', 'sql', 'tests', 'uploads', 'uploads/receipts'];
foreach ($htaccessDirs as $dir) {
    $path = $root . ($dir !== '' ? '/' . $dir : '') . '/.htaccess';
    t20_assert(is_file($path), '.htaccess exists in ' . ($dir !== '' ? $dir : 'root'));
}

// 6. Runtime config & SESSION_FORCE_SECURE behavior
$testHmacKey = bin2hex(random_bytes(32));
$testEncKey  = bin2hex(random_bytes(32));
$_ENV['APP_CODE_HMAC_KEY'] = $testHmacKey;
$_ENV['APP_CODE_ENC_KEY']  = $testEncKey;
putenv('APP_CODE_HMAC_KEY=' . $testHmacKey);
putenv('APP_CODE_ENC_KEY=' . $testEncKey);

require_once $root . '/config/config.php';
require_once $root . '/includes/auth.php';

unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT']);
$_ENV['SESSION_FORCE_SECURE'] = 'false';
putenv('SESSION_FORCE_SECURE=false');
t20_assert(auth_is_https() === false, 'auth_is_https() returns false when HTTPS is off and SESSION_FORCE_SECURE=false');

$_ENV['SESSION_FORCE_SECURE'] = 'true';
putenv('SESSION_FORCE_SECURE=true');
t20_assert(auth_is_https() === true, 'auth_is_https() returns true when SESSION_FORCE_SECURE=true');

// 7. Fresh MariaDB schema + ordered migrations 002-004 verification
$dbName = 'verobox_t20_' . bin2hex(random_bytes(4));
$adminPdo = null;

try {
    $host = env_value('DB_HOST', '127.0.0.1');
    $port = env_value('DB_PORT', '3306');
    $user = env_value('DB_USER', 'root');
    $pass = env_value('DB_PASS', '');

    $adminPdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $adminPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $dbPdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $sqlFiles = [
        'sql/schema.sql',
        'sql/migrations/002_add_notifications_table.sql',
        'sql/migrations/003_add_support_tickets_tables.sql',
        'sql/migrations/004_add_email_deliveries_table.sql',
    ];
    foreach ($sqlFiles as $sqlRel) {
        $sql = (string) file_get_contents($root . '/' . $sqlRel);
        $dbPdo->exec($sql);
        t20_assert(true, "Executed {$sqlRel} cleanly on fresh database");
    }

    $tables = $dbPdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $expectedTables = [
        'audit_logs',
        'batches',
        'claim_attempts',
        'email_deliveries',
        'fraud_alerts',
        'notifications',
        'points_ledger',
        'product_codes',
        'products',
        'purchase_claims',
        'redemptions',
        'rewards',
        'support_ticket_messages',
        'support_tickets',
        'users',
    ];
    sort($tables);
    sort($expectedTables);
    t20_assert($tables === $expectedTables, 'Fresh install + migrations 002-004 creates all 15 expected tables');
} catch (Throwable $e) {
    t20_assert(false, 'MariaDB production schema verification failed: ' . $e->getMessage());
} finally {
    if ($adminPdo instanceof PDO) {
        try {
            $adminPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        } catch (Throwable $ignored) {
        }
    }
}

echo "\nTask 20 Results: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
