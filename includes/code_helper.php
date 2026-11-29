<?php

declare(strict_types=1);

/**
 * Box Verification Code Generation, Validation, Indexing & AES-256-GCM Encryption
 *
 * Code Format: VBX-XXXX-XXXX-XXXX (15 characters normalized: VBX + 10 random + 2 checksum)
 * Alphabet: 31 unambiguous uppercase characters (excludes 0, O, 1, I, L).
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';

const CODE_PREFIX = 'VBX';
const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ'; // Length = 31 (prime)
const CODE_RANDOM_LENGTH = 10;
const CODE_CHECKSUM_LENGTH = 2;
const CODE_NORMALIZED_LENGTH = 15; // 3 (VBX) + 10 + 2
const CODE_CIPHER = 'aes-256-gcm';
const CODE_GCM_IV_BYTES = 12;
const CODE_GCM_TAG_BYTES = 16;

/**
 * Normalize user-entered verification code (uppercase, remove spaces and hyphens).
 */
function code_normalize(string $rawCode): string
{
    $upper = strtoupper(trim($rawCode));
    return (string) preg_replace('/[\s-]+/', '', $upper);
}

/**
 * Format a normalized 15-character code as VBX-XXXX-XXXX-XXXX.
 */
function code_format(string $rawCode): string
{
    $normalized = code_normalize($rawCode);
    if (strlen($normalized) !== CODE_NORMALIZED_LENGTH || !str_starts_with($normalized, CODE_PREFIX)) {
        throw new InvalidArgumentException('Cannot format an invalid VeroBox code length or prefix.');
    }

    return substr($normalized, 0, 3) . '-'
        . substr($normalized, 3, 4) . '-'
        . substr($normalized, 7, 4) . '-'
        . substr($normalized, 11, 4);
}

/**
 * Compute deterministic 2-character mod-31 checksum over prefix + random payload (13 chars).
 * Detects all single-character typos and adjacent character transpositions.
 */
function code_compute_checksum(string $bodyWithoutChecksum): string
{
    $alphabetLen = strlen(CODE_ALPHABET); // 31
    $expectedLen = strlen(CODE_PREFIX) + CODE_RANDOM_LENGTH; // 13

    if (strlen($bodyWithoutChecksum) !== $expectedLen) {
        throw new InvalidArgumentException('Invalid body length for checksum computation.');
    }

    $sum1 = 0;
    $sum2 = 0;

    for ($i = 0; $i < $expectedLen; $i++) {
        $char = $bodyWithoutChecksum[$i];
        $val = strpos(CODE_ALPHABET, $char);
        if ($val === false) {
            throw new InvalidArgumentException(sprintf('Invalid character "%s" in code body.', $char));
        }

        $weight1 = $i + 1;
        $weight2 = ($i + 2) * ($i + 2);

        $sum1 = ($sum1 + ($weight1 * $val)) % $alphabetLen;
        $sum2 = ($sum2 + ($weight2 * $val)) % $alphabetLen;
    }

    $c1Index = $sum1;
    $c2Index = ($sum2 + $c1Index) % $alphabetLen;

    return CODE_ALPHABET[$c1Index] . CODE_ALPHABET[$c2Index];
}

/**
 * Generate one cryptographically random box verification code using random_bytes()
 * with rejection sampling (eliminates modulo bias completely because 248 = 31 * 8).
 */
function code_generate_one(): string
{
    $alphabetLen = strlen(CODE_ALPHABET); // 31
    $maxValidByte = (int) floor(256 / $alphabetLen) * $alphabetLen; // 248
    $payload = '';

    while (strlen($payload) < CODE_RANDOM_LENGTH) {
        $bytes = random_bytes(CODE_RANDOM_LENGTH * 2);
        $len = strlen($bytes);
        for ($i = 0; $i < $len && strlen($payload) < CODE_RANDOM_LENGTH; $i++) {
            $byteVal = ord($bytes[$i]);
            if ($byteVal < $maxValidByte) {
                $payload .= CODE_ALPHABET[$byteVal % $alphabetLen];
            }
        }
    }

    $body = CODE_PREFIX . $payload;
    $checksum = code_compute_checksum($body);

    return code_format($body . $checksum);
}

/**
 * Validate format, allowed alphabet, prefix, and 2-character checksum.
 */
function code_is_valid_format(string $rawCode): bool
{
    $normalized = code_normalize($rawCode);

    if (strlen($normalized) !== CODE_NORMALIZED_LENGTH) {
        return false;
    }

    if (!str_starts_with($normalized, CODE_PREFIX)) {
        return false;
    }

    $len = strlen($normalized);
    for ($i = 0; $i < $len; $i++) {
        if (strpos(CODE_ALPHABET, $normalized[$i]) === false) {
            return false;
        }
    }

    $body = substr($normalized, 0, strlen(CODE_PREFIX) + CODE_RANDOM_LENGTH);
    $actualChecksum = substr($normalized, -CODE_CHECKSUM_LENGTH);
    $expectedChecksum = code_compute_checksum($body);

    return hash_equals($expectedChecksum, $actualChecksum);
}

/**
 * Return the last 4 normalized characters for UI references.
 */
function code_last4(string $rawCode): string
{
    $normalized = code_normalize($rawCode);
    if (strlen($normalized) < 4) {
        return str_pad($normalized, 4, '*', STR_PAD_LEFT);
    }

    return substr($normalized, -4);
}

/**
 * Mask a code safely for audit logs and UI display (e.g., VBX-****-****-8C3T).
 */
function code_mask(string $rawCode): string
{
    $normalized = code_normalize($rawCode);
    if (strlen($normalized) < 4) {
        return CODE_PREFIX . '-****-****-****';
    }

    return CODE_PREFIX . '-****-****-' . substr($normalized, -4);
}

/**
 * Compute deterministic HMAC-SHA256 digest (64 hex chars) for indexed DB lookups.
 */
function code_hmac_hash(string $rawCode, ?string $hmacKey = null): string
{
    $normalized = code_normalize($rawCode);
    if ($normalized === '') {
        throw new InvalidArgumentException('Cannot hash an empty code.');
    }

    $key = $hmacKey ?? app_require_crypto_key('APP_CODE_HMAC_KEY');
    return hash_hmac('sha256', $normalized, $key);
}

/**
 * Encrypt a verification code using authenticated AES-256-GCM encryption.
 * Returns a versioned Base64 envelope: "v1:<iv>:<tag>:<ciphertext>".
 */
function code_encrypt(string $rawCode, string $aad = 'verobox_product_code_v1', ?string $encKey = null): string
{
    $normalized = code_normalize($rawCode);
    if ($normalized === '') {
        throw new InvalidArgumentException('Cannot encrypt an empty code.');
    }

    $key = $encKey ?? app_require_crypto_key('APP_CODE_ENC_KEY');
    if (strlen($key) !== 32) {
        throw new InvalidArgumentException('AES-256-GCM encryption key must be exactly 32 bytes.');
    }

    $iv = random_bytes(CODE_GCM_IV_BYTES);
    $tag = '';

    $ciphertext = openssl_encrypt(
        $normalized,
        CODE_CIPHER,
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad,
        CODE_GCM_TAG_BYTES
    );

    if ($ciphertext === false || strlen($tag) !== CODE_GCM_TAG_BYTES) {
        throw new RuntimeException('Failed to encrypt product code with AES-256-GCM.');
    }

    return 'v1:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($ciphertext);
}

/**
 * Decrypt and authenticate an AES-256-GCM encrypted product code payload.
 * Fails closed with RuntimeException if tampered, wrong key, or wrong AAD.
 */
function code_decrypt(string $payload, string $aad = 'verobox_product_code_v1', ?string $encKey = null): string
{
    $parts = explode(':', trim($payload));
    if (count($parts) !== 4 || $parts[0] !== 'v1') {
        throw new RuntimeException('Unsupported or malformed encrypted code payload.');
    }

    $iv = base64_decode($parts[1], true);
    $tag = base64_decode($parts[2], true);
    $ciphertext = base64_decode($parts[3], true);

    if (
        $iv === false || strlen($iv) !== CODE_GCM_IV_BYTES ||
        $tag === false || strlen($tag) !== CODE_GCM_TAG_BYTES ||
        $ciphertext === false || $ciphertext === ''
    ) {
        throw new RuntimeException('Corrupted AES-256-GCM envelope parameters.');
    }

    $key = $encKey ?? app_require_crypto_key('APP_CODE_ENC_KEY');
    if (strlen($key) !== 32) {
        throw new InvalidArgumentException('AES-256-GCM decryption key must be exactly 32 bytes.');
    }

    $plaintext = openssl_decrypt(
        $ciphertext,
        CODE_CIPHER,
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        $aad
    );

    if ($plaintext === false) {
        throw new RuntimeException('AES-256-GCM authentication failed: invalid key, AAD, or tampered ciphertext.');
    }

    return $plaintext;
}
