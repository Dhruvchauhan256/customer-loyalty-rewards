<?php

declare(strict_types=1);

/**
 * Task 7 Product & Box-Code Management Verification Suite (CLI + Live MariaDB)
 *
 * Tests:
 *  - Admin RBAC enforcement on products, batches, batch_codes, export_batch_csv
 *  - Product CRUD, duplicate SKU rejection, activation/deactivation toggle & audit_logs
 *  - Batch creation with 25 CSPRNG codes (HMAC unique + AES-256-GCM encrypted)
 *  - Duplicate batch code rejection
 *  - CSV export decryption & formula-injection neutralization + audit_logs
 *  - Single code revocation (unclaimed -> voided; claimed rejected)
 *  - Batch recall (batch -> recalled; unclaimed -> voided; claimed preserved)
 */

ob_start();

$root = dirname(__DIR__);

// Inject ephemeral test crypto keys in memory for AES-256-GCM & HMAC-SHA256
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
require_once $root . '/includes/admin_catalog_service.php';

$passed = 0;
$failed = 0;

function t7_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 7 Product & Box-Code Verification ===\n";

// 1. Structural & security checks across Task 7 admin pages
foreach (['products.php', 'batches.php', 'batch_codes.php', 'export_batch_csv.php'] as $file) {
    $src = (string) file_get_contents($root . '/admin/' . $file);
    t7_assert(str_contains($src, "auth_require_admin('../login.php');"), "admin/{$file} enforces auth_require_admin()");
    t7_assert(str_contains($src, 'csrf_require_valid_post()'), "admin/{$file} validates CSRF on POST");
}

// Formula injection guard check
t7_assert(catalog_csv_safe_cell('=CMD()') === "'=CMD()", 'CSV helper neutralizes formula injection');

// 2. Live MySQL verification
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
    $adminId = 1;

    // Product create, duplicate SKU rejection, update & toggle
    $createProd = catalog_create_product($pdo, $adminId, [
        'sku'          => 'VBX-SKU-777',
        'name'         => 'VeroFlex Acrylic Sealant',
        'category'     => 'Coatings & Sealants',
        'unit_mrp'     => '899.50',
        'points_value' => '120',
        'box_spec'     => '1L Cartridge Box',
        'is_active'    => '1',
    ]);
    t7_assert($createProd['success'] && $createProd['product_id'] !== null, 'Admin creates new product SKU');

    $dupProd = catalog_create_product($pdo, $adminId, [
        'sku'          => 'vbx-sku-777',
        'name'         => 'Duplicate',
        'category'     => 'Coatings & Sealants',
        'unit_mrp'     => '100',
        'points_value' => '10',
    ]);
    t7_assert(!$dupProd['success'] && isset($dupProd['errors']['sku']), 'Duplicate SKU rejected cleanly');

    $updProd = catalog_update_product($pdo, $adminId, (int) $createProd['product_id'], [
        'sku'          => 'VBX-SKU-777',
        'name'         => 'VeroFlex Acrylic Sealant Pro',
        'category'     => 'Coatings & Sealants',
        'unit_mrp'     => '949.00',
        'points_value' => '140',
        'is_active'    => '1',
    ]);
    t7_assert($updProd['success'], 'Admin updates existing product SKU');

    $togOff = catalog_toggle_product_status($pdo, $adminId, (int) $createProd['product_id']);
    t7_assert($togOff['success'] && $togOff['new_status'] === 0, 'Product deactivated cleanly');
    $togOn = catalog_toggle_product_status($pdo, $adminId, (int) $createProd['product_id']);
    t7_assert($togOn['success'] && $togOn['new_status'] === 1, 'Product reactivated cleanly');

    // Batch & 25 unique box codes generation
    $batchRes = catalog_create_batch_with_codes($pdo, $adminId, [
        'batch_code'        => 'BATCH-TEST-007',
        'product_id'        => $createProd['product_id'],
        'total_codes'       => '25',
        'manufactured_date' => '2026-11-30',
        'expires_at'        => '2027-11-30',
        'notes'             => 'Task 7 automated batch test',
    ]);
    t7_assert($batchRes['success'] && $batchRes['generated_count'] === 25, 'Batch created with 25 generated box codes');

    $dupBatch = catalog_create_batch_with_codes($pdo, $adminId, [
        'batch_code'        => 'BATCH-TEST-007',
        'product_id'        => $createProd['product_id'],
        'total_codes'       => '5',
        'manufactured_date' => '2026-11-30',
    ]);
    t7_assert(!$dupBatch['success'] && isset($dupBatch['errors']['batch_code']), 'Duplicate batch code rejected cleanly');

    // Verify stored codes use HMAC hash + AES-256-GCM v1 envelope
    $storedStmt = $pdo->prepare('SELECT id, code_hash, code_encrypted, status FROM product_codes WHERE batch_id = :bid');
    $storedStmt->execute([':bid' => $batchRes['batch_id']]);
    $storedRows = $storedStmt->fetchAll();
    t7_assert(count($storedRows) === 25, '25 rows persisted in product_codes');
    t7_assert(
        strlen((string) $storedRows[0]['code_hash']) === 64 &&
        str_starts_with((string) $storedRows[0]['code_encrypted'], 'v1:') &&
        $storedRows[0]['status'] === 'unclaimed',
        'Stored codes use 64-char HMAC hash, AES-256-GCM v1 envelope, and unclaimed status'
    );

    // CSV export decryption & validation
    $csv = catalog_export_batch_csv($pdo, $adminId, (int) $batchRes['batch_id'], true);
    t7_assert(count($csv['rows']) === 26, 'CSV export includes header + 25 unclaimed codes');
    $allCsvValid = true;
    for ($i = 1; $i < count($csv['rows']); $i++) {
        if (!code_is_valid_format($csv['rows'][$i][4])) {
            $allCsvValid = false;
            break;
        }
    }
    t7_assert($allCsvValid, 'All 25 decrypted CSV codes pass format & mod-31 checksum validation');

    // Single code revocation + claimed code protection
    $voidRes = catalog_void_single_code($pdo, $adminId, (int) $storedRows[0]['id']);
    t7_assert($voidRes['success'], 'Single unclaimed box code revoked cleanly');

    $claimedCodeFail = catalog_void_single_code($pdo, $adminId, 1); // Seeded code #1 is claimed
    t7_assert(!$claimedCodeFail['success'], 'Claimed box code cannot be revoked');

    // Batch recall voids remaining unclaimed codes (24 left)
    $recallRes = catalog_update_batch_status($pdo, $adminId, (int) $batchRes['batch_id'], 'recalled');
    t7_assert($recallRes['success'] && $recallRes['voided_codes'] === 24, 'Batch recall voids remaining 24 unclaimed codes');

    // Audit log check
    $auditCount = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE admin_id = 1 AND action IN ('create_product','update_product','create_batch','export_batch_csv','void_code','recall_batch')")->fetchColumn();
    t7_assert($auditCount >= 6, "Audit logs recorded all admin catalog actions (found {$auditCount})");

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
}

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
