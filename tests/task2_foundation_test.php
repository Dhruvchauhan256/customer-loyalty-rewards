<?php

declare(strict_types=1);

/**
 * Task 2 Foundation Verification Script (CLI)
 *
 * Tests environment parsing, placeholder rejection, PDO DSN/options construction,
 * CSRF protection, XSS escaping, CSPRNG code generation, checksum validation,
 * HMAC-SHA256 indexing, AES-256-GCM encryption/tamper rejection, ledger math,
 * and receipt review policy enforcement.
 */

$root = dirname(__DIR__);

// Isolate test environment variables before loading config so no real .env is required.
$testHmacKey = bin2hex(random_bytes(32));
$testEncKey  = bin2hex(random_bytes(32));

require_once $root . '/config/config.php';
require_once $root . '/config/database.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/csrf.php';
require_once $root . '/includes/flash.php';
require_once $root . '/includes/code_helper.php';
require_once $root . '/includes/fraud_helper.php';
require_once $root . '/includes/ledger_helper.php';

$passed = 0;
$failed = 0;

function assert_true(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function assert_throws(callable $fn, string $expectedClass, string $label): void
{
    global $passed, $failed;
    try {
        $fn();
        $failed++;
        echo "[FAIL] {$label} (expected {$expectedClass}, nothing thrown)\n";
    } catch (Throwable $e) {
        if ($e instanceof $expectedClass) {
            $passed++;
            echo "[PASS] {$label}\n";
        } else {
            $failed++;
            echo "[FAIL] {$label} (threw " . get_class($e) . ': ' . $e->getMessage() . ")\n";
        }
    }
}

echo "=== VeroBox Rewards: Task 2 Foundation Verification ===\n";

// 1. Environment parsing & placeholder secret rejection
app_load_env($root . '/.env.example', true);
assert_true(env_value('APP_NAME') === 'VeroBox Rewards', 'Env parser reads quoted APP_NAME from .env.example');
assert_true(env_value('DB_CHARSET') === 'utf8mb4', 'Env parser reads DB_CHARSET=utf8mb4');
assert_throws(
    static fn() => app_require_crypto_key('APP_CODE_HMAC_KEY'),
    RuntimeException::class,
    'Rejects placeholder APP_CODE_HMAC_KEY in .env.example'
);
assert_throws(
    static fn() => app_require_crypto_key('APP_CODE_ENC_KEY'),
    RuntimeException::class,
    'Rejects placeholder APP_CODE_ENC_KEY in .env.example'
);

// Inject valid 64-hex runtime keys in memory only (never written to repo).
$_ENV['APP_CODE_HMAC_KEY'] = $testHmacKey;
$_ENV['APP_CODE_ENC_KEY']  = $testEncKey;
putenv('APP_CODE_HMAC_KEY=' . $testHmacKey);
putenv('APP_CODE_ENC_KEY=' . $testEncKey);

assert_true(strlen(app_require_crypto_key('APP_CODE_HMAC_KEY')) === 32, 'Valid 64-hex HMAC key decodes to 32 bytes');
assert_true(strlen(app_require_crypto_key('APP_CODE_ENC_KEY')) === 32, 'Valid 64-hex ENC key decodes to 32 bytes');

// 2. Database config & PDO options verification (no DB tables created)
$dbCfg = db_get_config();
$dsn = db_build_dsn($dbCfg);
$opts = db_pdo_options();
assert_true(str_contains($dsn, 'charset=utf8mb4'), 'PDO DSN enforces utf8mb4 charset (' . $dsn . ')');
assert_true($opts[PDO::ATTR_ERRMODE] === PDO::ERRMODE_EXCEPTION, 'PDO sets ERRMODE_EXCEPTION');
assert_true($opts[PDO::ATTR_EMULATE_PREPARES] === false, 'PDO disables ATTR_EMULATE_PREPARES');

// Verify missing DB_NAME fails closed
$savedDbName = $_ENV['DB_NAME'];
$_ENV['DB_NAME'] = '';
putenv('DB_NAME=');
assert_throws(static fn() => db_get_config(), RuntimeException::class, 'Empty DB_NAME fails closed');
$_ENV['DB_NAME'] = $savedDbName;
putenv('DB_NAME=' . $savedDbName);

// 3. CSRF & HTML Escaping verification
if (session_status() === PHP_SESSION_NONE) {
    $_SESSION = [];
}
$token1 = csrf_token();
assert_true(strlen($token1) === 64 && ctype_xdigit($token1), 'CSRF token generates 64 hex chars');
assert_true(csrf_verify($token1) === true, 'CSRF verify succeeds on matching token');
assert_true(csrf_verify('invalid_token') === false, 'CSRF verify fails on mismatched token');
assert_true(str_contains(csrf_field(), $token1), 'CSRF hidden field embeds active token');
$token2 = csrf_rotate_token();
assert_true($token1 !== $token2 && csrf_verify($token1) === false, 'CSRF rotation invalidates old token');

$xssPayload = '<script>alert("xss")</script>';
$escaped = e($xssPayload);
assert_true(!str_contains($escaped, '<script>') && str_contains($escaped, '&lt;script&gt;'), 'e() escapes XSS script tags');

// 4. Flash & Password Hash Helpers
flash_set('success', 'Test flash alert');
$flashes = flash_get_all();
assert_true(count($flashes) === 1 && $flashes[0]['type'] === 'success' && !flash_has(), 'Flash queues and clears atomically');

$pwHash = auth_hash_password('FactorySecure#2026');
assert_true(auth_verify_password('FactorySecure#2026', $pwHash) === true, 'Password hash & verify succeed');
assert_true(auth_verify_password('WrongPassword', $pwHash) === false, 'Password verify rejects wrong password');

// 5. CSPRNG Code Generation, Normalization, Checksum & Masking
$generated = [];
$allValid = true;
for ($i = 0; $i < 200; $i++) {
    $c = code_generate_one();
    if (!preg_match('/^VBX-[2-9A-HJ-KM-NP-Z]{4}-[2-9A-HJ-KM-NP-Z]{4}-[2-9A-HJ-KM-NP-Z]{4}$/', $c) || !code_is_valid_format($c)) {
        $allValid = false;
        break;
    }
    $generated[$c] = true;
}
assert_true($allValid, '200 generated codes match VBX-XXXX-XXXX-XXXX format and pass checksum');
assert_true(count($generated) === 200, '200 generated codes are 100% unique');

$sampleCode = (string) array_key_first($generated);
$noisyInput = '  ' . strtolower(str_replace('-', ' ', $sampleCode)) . '  ';
assert_true(code_is_valid_format($noisyInput), 'Normalization accepts lowercase/spaced valid code');

// Mutate 1 character -> checksum MUST fail
$norm = code_normalize($sampleCode);
$mutatedChar = $norm[5] === '2' ? '3' : '2';
$mutated = substr_replace($norm, $mutatedChar, 5, 1);
assert_true(code_is_valid_format($mutated) === false, 'Checksum rejects single-character mutation');

// Transpose 2 adjacent characters (find two distinct adjacent chars in random body)
$transposed = $norm;
for ($p = 3; $p < 12; $p++) {
    if ($norm[$p] !== $norm[$p + 1]) {
        $transposed = $norm;
        $tmp = $transposed[$p];
        $transposed[$p] = $transposed[$p + 1];
        $transposed[$p + 1] = $tmp;
        break;
    }
}
assert_true(code_is_valid_format($transposed) === false, 'Checksum rejects adjacent character transposition');
assert_true(str_starts_with(code_mask($sampleCode), 'VBX-****-****-'), 'code_mask hides payload leaving prefix + last 4 chars');

// 6. HMAC Indexing & AES-256-GCM Authenticated Encryption
$hash1 = code_hmac_hash($sampleCode);
$hash2 = code_hmac_hash($noisyInput);
assert_true(strlen($hash1) === 64 && hash_equals($hash1, $hash2), 'HMAC-SHA256 hash is deterministic across formatting');

$aad = $hash1;
$encrypted = code_encrypt($sampleCode, $aad);
assert_true(str_starts_with($encrypted, 'v1:'), 'AES-256-GCM outputs versioned v1 envelope');
assert_true(code_decrypt($encrypted, $aad) === $norm, 'AES-256-GCM decrypts back to normalized code');

// Tamper ciphertext -> MUST fail authentication tag
$parts = explode(':', $encrypted);
$tamperedCipher = base64_decode($parts[3], true);
$tamperedCipher[0] = chr(ord($tamperedCipher[0]) ^ 0xFF);
$tamperedPayload = $parts[0] . ':' . $parts[1] . ':' . $parts[2] . ':' . base64_encode($tamperedCipher);
assert_throws(
    static fn() => code_decrypt($tamperedPayload, $aad),
    RuntimeException::class,
    'AES-256-GCM rejects tampered ciphertext'
);

// Wrong AAD -> MUST fail authentication
assert_throws(
    static fn() => code_decrypt($encrypted, 'wrong_aad_context'),
    RuntimeException::class,
    'AES-256-GCM rejects mismatched AAD'
);

// 7. Ledger & Receipt Review Policy Logic
$refKey = ledger_build_reference_key('earn_purchase', 'claim', 101);
assert_true($refKey === 'earn_purchase:claim:101', 'Ledger builds deterministic unique reference_key');
assert_true(ledger_calculate_balance_transition(150, -50) === 100, 'Ledger transition computes accurate balance');
assert_throws(
    static fn() => ledger_calculate_balance_transition(40, -50),
    RuntimeException::class,
    'Ledger blocks negative balance transitions'
);
assert_throws(
    static fn() => ledger_validate_entry_payload([
        'user_id'        => 1,
        'entry_type'     => 'earn_purchase',
        'points_delta'   => -10,
        'reference_type' => 'claim',
        'reference_id'   => 1,
        'note'           => 'Invalid sign test',
        'created_by'     => 1,
    ]),
    InvalidArgumentException::class,
    'Ledger rejects negative delta on credit entry_type'
);

$tierGold = ledger_compute_tier(1800);
assert_true($tierGold['tier'] === 'Gold' && $tierGold['next_tier'] === 'Platinum', 'Tier computation resolves Gold -> Platinum');

$stdPolicy = fraud_evaluate_receipt_requirement(false, false);
$rcptPolicy = fraud_evaluate_receipt_requirement(true, false);
assert_true($stdPolicy['initial_verification_status'] === 'approved' && $stdPolicy['credit_immediately'] === true, 'Standard SKU auto-approves on valid code');
assert_true($rcptPolicy['initial_verification_status'] === 'pending_review' && $rcptPolicy['credit_immediately'] === false, 'Receipt-required SKU enforces pending_review and blocks immediate credit');

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

exit($failed > 0 ? 1 : 0);
