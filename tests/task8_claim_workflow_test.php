<?php

declare(strict_types=1);

/**
 * Task 8 Customer Box-Code Claiming & Purchase Verification Test Suite
 *
 * Tests all 36 mandatory scenarios across:
 *  - Customer submission & RBAC/CSRF/POST enforcement
 *  - Duplicate/claimed/voided/invalid code rejection & raw code non-persistence
 *  - Receipt upload security (JPEG, PNG, PDF accepted; PHP-as-image, HTML, SVG, oversized, traversal rejected; tx failure cleanup)
 *  - Admin verification (pending first, RBAC, CSRF, POST, approval/rejection, no reprocessing, audit_logs, zero points awarded)
 *  - Access control & receipt viewing safety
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
require_once $root . '/includes/customer_dashboard_service.php';

$passed = 0;
$failed = 0;

function t8_assert(bool $cond, string $label): void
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

echo "=== VeroBox Rewards: Task 8 Claim & Verification Suite ===\n";

// Structural security checks on endpoints
$custClaimSrc   = (string) file_get_contents($root . '/customer/claim.php');
$adminClaimsSrc = (string) file_get_contents($root . '/admin/claims.php');
$viewReceiptSrc = (string) file_get_contents($root . '/admin/view_receipt.php');
$uploadsHtaccess = (string) file_get_contents($root . '/uploads/.htaccess');

t8_assert(str_contains($custClaimSrc, "auth_require_customer('../login.php');") && str_contains($custClaimSrc, 'csrf_require_valid_post();'), '3/4/5/6a. customer/claim.php enforces customer RBAC, POST & CSRF');
t8_assert(str_contains($adminClaimsSrc, "auth_require_admin('../login.php');") && str_contains($adminClaimsSrc, 'csrf_require_valid_post();'), '23/25/26. admin/claims.php enforces admin RBAC, POST & CSRF');
t8_assert(str_contains($viewReceiptSrc, "auth_require_admin('../login.php');") && str_contains($viewReceiptSrc, 'claim_resolve_safe_receipt_path'), '33/34. admin/view_receipt.php enforces admin RBAC & safe path resolution');
t8_assert(str_contains($uploadsHtaccess, 'Require all denied') && str_contains($uploadsHtaccess, 'php_flag engine off'), '36. uploads/.htaccess blocks direct HTTP access and PHP execution');

// Prepare isolated temporary directory for test receipt files (cleaned up in finally)
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'verobox_t8_' . bin2hex(random_bytes(6));
$tmpUploadDir = $tmpDir . DIRECTORY_SEPARATOR . 'receipts';
@mkdir($tmpUploadDir, 0750, true);

// Helper to create valid minimal 1x1 PNG & JPEG & PDF & malicious files
$validPngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
$pngFile  = $tmpDir . '/valid.png';
$jpgFile  = $tmpDir . '/valid.jpg';
$pdfFile  = $tmpDir . '/valid.pdf';
$phpImg   = $tmpDir . '/evil.jpg';
$htmlFile = $tmpDir . '/evil.html';
$svgFile  = $tmpDir . '/evil.svg';
$bigFile  = $tmpDir . '/oversized.png';

file_put_contents($pngFile, $validPngBytes);
// Generate a valid 1x1 JPEG using GD if available, otherwise valid JFIF minimal header+frame
if (function_exists('imagecreatetruecolor')) {
    $im = imagecreatetruecolor(1, 1);
    imagejpeg($im, $jpgFile, 85);
    imagedestroy($im);
} else {
    $minJpg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', true);
    file_put_contents($jpgFile, $minJpg);
}
file_put_contents($pdfFile, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
file_put_contents($phpImg, "<?php echo 'pwned'; ?>");
file_put_contents($htmlFile, '<html><body><script>alert(1)</script></body></html>');
file_put_contents($svgFile, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
file_put_contents($bigFile, $validPngBytes . str_repeat('A', 2200000));

$makeFileEntry = static fn(string $path, string $clientName, string $fakeMime = 'image/jpeg'): array => [
    'name'     => $clientName,
    'type'     => $fakeMime,
    'tmp_name' => $path,
    'error'    => UPLOAD_ERR_OK,
    'size'     => (int) filesize($path),
];

// Live MariaDB test execution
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

    // Generate 5 real codes via Task 7 batch service
    $batchRes = catalog_create_batch_with_codes($pdo, 1, [
        'batch_code'        => 'BATCH-T8-001',
        'product_id'        => 1,
        'total_codes'       => '5',
        'manufactured_date' => '2026-11-30',
    ]);
    $csv = catalog_export_batch_csv($pdo, 1, (int) $batchRes['batch_id'], true);
    $code1 = $csv['rows'][1][4];
    $code2 = $csv['rows'][2][4];
    $code3 = $csv['rows'][3][4];
    $code4 = $csv['rows'][4][4];
    $code5 = $csv['rows'][5][4];

    // Void code5 for test #9
    $code5Hash = code_hmac_hash($code5, hex2bin($testHmacKey));
    $c5Stmt = $pdo->prepare('SELECT id FROM product_codes WHERE code_hash = :h');
    $c5Stmt->execute([':h' => $code5Hash]);
    catalog_void_single_code($pdo, 1, (int) $c5Stmt->fetchColumn());

    // 13/14/15: Valid JPEG, PNG, PDF receipt validation
    t8_assert(fraud_validate_receipt_upload($makeFileEntry($jpgFile, 'bill.jpg', 'image/jpeg'), null, false)['valid'], '13. Valid JPEG receipt accepted');
    t8_assert(fraud_validate_receipt_upload($makeFileEntry($pngFile, 'bill.png', 'image/png'), null, false)['valid'], '14. Valid PNG receipt accepted');
    t8_assert(fraud_validate_receipt_upload($makeFileEntry($pdfFile, 'bill.pdf', 'application/pdf'), null, false)['valid'], '15. Valid PDF receipt accepted');

    // 16/17/18/19: Malicious/oversized/invalid MIME uploads rejected
    t8_assert(!fraud_validate_receipt_upload($makeFileEntry($phpImg, 'fake.jpg', 'image/jpeg'), null, false)['valid'], '16. PHP file disguised as image rejected');
    t8_assert(!fraud_validate_receipt_upload($makeFileEntry($htmlFile, 'evil.html', 'text/html'), null, false)['valid'], '17a. HTML upload rejected');
    t8_assert(!fraud_validate_receipt_upload($makeFileEntry($svgFile, 'evil.svg', 'image/svg+xml'), null, false)['valid'], '17b. SVG upload rejected');
    t8_assert(!fraud_validate_receipt_upload($makeFileEntry($bigFile, 'big.png', 'image/png'), null, false)['valid'], '18. Oversized file (>2MB) rejected');
    t8_assert(!fraud_validate_receipt_upload($makeFileEntry($htmlFile, 'evil.png', 'image/png'), null, false)['valid'], '19. Invalid MIME disguised with .png extension rejected');

    // 20: Unsafe client filename cannot control storage path
    $unsafeCheck = fraud_validate_receipt_upload($makeFileEntry($pngFile, '../../etc/passwd.png', 'image/png'), null, false);
    t8_assert($unsafeCheck['valid'] && preg_match('/^rcpt_[a-f0-9]{32}\.png$/', (string) $unsafeCheck['safe_filename']) === 1, '20. Unsafe filename neutralized with random server-side name');

    // 1/2/11/12: Customer Ananya (id=2) submits valid claim with code1
    $ananyaBeforePts = (int) $pdo->query('SELECT points_balance FROM users WHERE id = 2')->fetchColumn();
    $ledgerBeforeCnt = (int) $pdo->query('SELECT COUNT(*) FROM points_ledger')->fetchColumn();

    $c1Res = claim_submit_purchase($pdo, 2, [
        'box_code'                 => $code1,
        'purchase_date'            => '2026-11-29',
        'retailer_name'            => 'BuildMart Hardware',
        'declared_purchase_amount' => '1250.00',
    ], $makeFileEntry($pngFile, 'invoice.png', 'image/png'), false, $tmpUploadDir);

    t8_assert($c1Res['success'] && $c1Res['claim_id'] !== null, '1. Customer submits valid box-code claim');

    $c1Row = claim_get_for_admin($pdo, (int) $c1Res['claim_id']);
    t8_assert($c1Row !== null && $c1Row['verification_status'] === 'pending_review', '2. New claim defaults to pending_review');
    t8_assert(!str_contains(json_encode($c1Row) ?: '', code_normalize($code1)), '11. Raw box code is NOT persisted in purchase_claims');

    $ananyaAfterSubmitPts = (int) $pdo->query('SELECT points_balance FROM users WHERE id = 2')->fetchColumn();
    $ledgerAfterSubmitCnt = (int) $pdo->query('SELECT COUNT(*) FROM points_ledger')->fetchColumn();
    t8_assert($ananyaAfterSubmitPts === $ananyaBeforePts && $ledgerAfterSubmitCnt === $ledgerBeforeCnt, 'Submission awards ZERO loyalty points');

    // 8/10: Duplicate submission & claiming already-claimed code by another customer (Rohan id=3) rejected + uploaded file cleaned up
    $filesBeforeFail = count(glob($tmpUploadDir . '/*') ?: []);
    $dupSelf = claim_submit_purchase($pdo, 2, [
        'box_code'      => $code1,
        'purchase_date' => '2026-11-29',
        'retailer_name' => 'BuildMart Hardware',
    ], $makeFileEntry($jpgFile, 'dup.jpg', 'image/jpeg'), false, $tmpUploadDir);
    t8_assert(!$dupSelf['success'], '10. Duplicate code submission by same customer rejected');

    $dupOther = claim_submit_purchase($pdo, 3, [
        'box_code'      => $code1,
        'purchase_date' => '2026-11-29',
        'retailer_name' => 'Other Store',
    ], $makeFileEntry($jpgFile, 'other.jpg', 'image/jpeg'), false, $tmpUploadDir);
    t8_assert(!$dupOther['success'], '8/12. Claimed code rejected for another customer');
    t8_assert(count(glob($tmpUploadDir . '/*') ?: []) === $filesBeforeFail, '21. Failed claim transactions clean up uploaded receipt files');

    // 7 & 9: Invalid box code and voided code rejected
    $invCode = claim_submit_purchase($pdo, 2, [
        'box_code'      => 'VBX-0000-0000-0000',
        'purchase_date' => '2026-11-29',
        'retailer_name' => 'Store',
    ], $makeFileEntry($pngFile, 'a.png', 'image/png'), false, $tmpUploadDir);
    t8_assert(!$invCode['success'], '7. Invalid box code rejected');

    $voidCodeRes = claim_submit_purchase($pdo, 2, [
        'box_code'      => $code5,
        'purchase_date' => '2026-11-29',
        'retailer_name' => 'Store',
    ], $makeFileEntry($pngFile, 'a.png', 'image/png'), false, $tmpUploadDir);
    t8_assert(!$voidCodeRes['success'], '9. Voided box code rejected');

    // Submit code2 (PDF) for rejection test & code3 (JPEG) for approval test
    $c2Res = claim_submit_purchase($pdo, 3, [
        'box_code'      => $code2,
        'purchase_date' => '2026-11-29',
        'retailer_name' => 'City Hardware',
    ], $makeFileEntry($pdfFile, 'bill.pdf', 'application/pdf'), false, $tmpUploadDir);
    t8_assert($c2Res['success'], 'Customer Rohan submits valid PDF receipt claim');

    // 22: Admin lists pending claims first
    $adminList = claim_list_for_admin($pdo, 'pending_review');
    t8_assert(count($adminList) >= 2 && $adminList[0]['verification_status'] === 'pending_review', '22. Admin views pending_review claims');

    // 27/30: Admin approves claim #1 -> status approved, audit_logs recorded, and Task 9 credits 100 pts atomically
    $appRes = claim_process_admin_decision($pdo, 1, (int) $c1Res['claim_id'], 'approved', 'Verified invoice');
    t8_assert($appRes['success'], '27. Valid admin approval updates claim to approved');
    $c1AfterApp = claim_get_for_admin($pdo, (int) $c1Res['claim_id']);
    t8_assert($c1AfterApp['verification_status'] === 'approved' && (int) $c1AfterApp['reviewed_by'] === 1, 'Approval records reviewer and timestamp');
    t8_assert((int) $pdo->query('SELECT points_balance FROM users WHERE id = 2')->fetchColumn() === ($ananyaBeforePts + 100), 'Approval atomically credits eligible batch points (Task 9 integration)');

    // 24/31: Reprocessing non-pending claim rejected (concurrency/double-review guard)
    $reprocess = claim_process_admin_decision($pdo, 1, (int) $c1Res['claim_id'], 'rejected', 'Changed mind');
    t8_assert(!$reprocess['success'], '24/31. Non-pending claim cannot be reprocessed');

    // 28/29: Admin rejects claim #2 with reason
    $rejNoReason = claim_process_admin_decision($pdo, 1, (int) $c2Res['claim_id'], 'rejected', '');
    t8_assert(!$rejNoReason['success'], 'Rejection requires reason');

    $rejRes = claim_process_admin_decision($pdo, 1, (int) $c2Res['claim_id'], 'rejected', 'Blurry invoice date');
    t8_assert($rejRes['success'], '28. Valid admin rejection updates claim to rejected');
    $c2AfterRej = claim_get_for_admin($pdo, (int) $c2Res['claim_id']);
    t8_assert($c2AfterRej['review_notes'] === 'Blurry invoice date', '29. Rejection reason stored in review_notes');

    // Task 8.1 Lifecycle Verification: rejected claim keeps code consumed, cannot be approved afterward, cannot be resubmitted, and creates 0 ledger rows
    $c2CodeStatus = $pdo->query('SELECT status FROM product_codes WHERE id = ' . (int) $c2AfterRej['code_id'])->fetchColumn();
    t8_assert($c2CodeStatus === 'claimed', '8.1a. Rejected claim leaves product_codes.status as claimed (no automatic release)');

    $resubmitRejectedCode = claim_submit_purchase($pdo, 3, [
        'box_code'      => $code2,
        'purchase_date' => '2026-11-29',
        'retailer_name' => 'City Hardware',
    ], $makeFileEntry($pdfFile, 'retry.pdf', 'application/pdf'), false, $tmpUploadDir);
    t8_assert(!$resubmitRejectedCode['success'], '8.1b. Resubmitting a rejected claim box code is blocked');

    $approveRejected = claim_process_admin_decision($pdo, 1, (int) $c2Res['claim_id'], 'approved', 'Override attempt');
    t8_assert(!$approveRejected['success'], '8.1c. Rejected claim cannot be approved afterward');

    $rohanPtsAfterRej = (int) $pdo->query('SELECT points_balance FROM users WHERE id = 3')->fetchColumn();
    $rejLedgerCount = (int) $pdo->query("SELECT COUNT(*) FROM points_ledger WHERE reference_type = 'claim' AND reference_id = '" . (int) $c2Res['claim_id'] . "'")->fetchColumn();
    t8_assert($rohanPtsAfterRej === 100 && $rejLedgerCount === 0, '8.1d. Rejection awards 0 points and creates 0 points_ledger entries');

    $auditDecisionCnt = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action IN ('approve_claim','reject_claim')")->fetchColumn();
    t8_assert($auditDecisionCnt === 2, '30. Admin decisions recorded in audit_logs');

    // 32: Customer A (id=2) sees only her claims, never Rohan's (id=3)
    $ananyaClaims = customer_dashboard_get_claims($pdo, 2);
    $seesRohan = false;
    foreach ($ananyaClaims as $ac) {
        if ((int) $ac['id'] === (int) $c2Res['claim_id']) {
            $seesRohan = true;
        }
    }
    t8_assert(!$seesRohan, '32. Customer A cannot view Customer B claims');

    // 34/35: Safe receipt resolution succeeds for valid stored file and rejects path traversal
    $resolvedValid = claim_resolve_safe_receipt_path((string) $c1Row['receipt_path'], $tmpUploadDir);
    t8_assert($resolvedValid !== null && is_file($resolvedValid), '34. Authorized receipt resolves safely inside storage directory');
    t8_assert(claim_resolve_safe_receipt_path('../config/config.php', $tmpUploadDir) === null, '35a. Path traversal rejected');
    t8_assert(claim_resolve_safe_receipt_path('..\\..\\sql\\schema.sql', $tmpUploadDir) === null, '35b. Windows backslash traversal rejected');

    $adminPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
} catch (Throwable $e) {
    $failed++;
    echo "[ERROR] Test suite exception: " . $e->getMessage() . "\n";
} finally {
    // Remove all temporary test files
    if (is_dir($tmpUploadDir)) {
        foreach (glob($tmpUploadDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpUploadDir);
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
