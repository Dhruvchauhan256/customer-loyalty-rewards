<?php

declare(strict_types=1);

/**
 * Fraud Prevention, Rate Limiting & Receipt Review Policy Helpers
 *
 * Review Policy Enforced:
 * When a product requires receipt verification, uploading a receipt does NOT
 * automatically grant points. Claims enter "pending_review" until an Admin reviews
 * and approves the uploaded receipt.
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'code_helper.php';

const FRAUD_FAILURE_OUTCOMES = [
    'invalid_format',
    'not_found',
    'already_claimed',
    'batch_inactive',
    'code_voided',
    'rate_limited',
    'account_suspended',
    'receipt_required',
];

const FRAUD_ALLOWED_ALERT_TYPES = [
    'brute_force',
    'duplicate_collision',
    'high_velocity',
    'suspicious_receipt',
    'multi_account_ip',
];

const FRAUD_ALLOWED_SEVERITIES = ['low', 'medium', 'high'];

/**
 * Extract client IP reliably from REMOTE_ADDR without trusting spoofable proxy headers.
 */
function fraud_get_client_ip(): string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    if (filter_var($remote, FILTER_VALIDATE_IP) !== false) {
        return $remote;
    }

    return '0.0.0.0';
}

/**
 * Read sliding-window rate-limiting thresholds from environment configuration.
 *
 * @return array{window_minutes:int,user_max_fails:int,ip_max_fails:int}
 */
function fraud_get_rate_limit_config(): array
{
    return [
        'window_minutes' => max(1, env_int('RATE_LIMIT_WINDOW_MINUTES', 15)),
        'user_max_fails' => max(1, env_int('RATE_LIMIT_USER_MAX_FAILS', 5)),
        'ip_max_fails'   => max(1, env_int('RATE_LIMIT_IP_MAX_FAILS', 10)),
    ];
}

/**
 * Evaluate whether a customer or IP has exceeded the failed verification threshold.
 * Designed for use with the claim_attempts table created in Task 3.
 *
 * @return array{allowed:bool,user_failures:int,ip_failures:int,window_minutes:int,reason:?string}
 */
function fraud_check_rate_limit(PDO $pdo, ?int $userId, string $ipAddress): array
{
    $cfg = fraud_get_rate_limit_config();
    $windowMinutes = $cfg['window_minutes'];

    $placeholders = implode(',', array_fill(0, count(FRAUD_FAILURE_OUTCOMES), '?'));

    $ipSql = "SELECT COUNT(*) FROM claim_attempts
              WHERE ip_address = ?
                AND outcome IN ($placeholders)
                AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)";
    $ipParams = array_merge([$ipAddress], FRAUD_FAILURE_OUTCOMES, [$windowMinutes]);
    $ipStmt = $pdo->prepare($ipSql);
    $ipStmt->execute($ipParams);
    $ipFailures = (int) $ipStmt->fetchColumn();

    $userFailures = 0;
    if ($userId !== null && $userId > 0) {
        $userSql = "SELECT COUNT(*) FROM claim_attempts
                    WHERE user_id = ?
                      AND outcome IN ($placeholders)
                      AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)";
        $userParams = array_merge([$userId], FRAUD_FAILURE_OUTCOMES, [$windowMinutes]);
        $userStmt = $pdo->prepare($userSql);
        $userStmt->execute($userParams);
        $userFailures = (int) $userStmt->fetchColumn();
    }

    if ($userFailures >= $cfg['user_max_fails']) {
        return [
            'allowed'        => false,
            'user_failures'  => $userFailures,
            'ip_failures'    => $ipFailures,
            'window_minutes' => $windowMinutes,
            'reason'         => sprintf(
                'Too many failed verification attempts on your account. Please wait %d minutes before trying again.',
                $windowMinutes
            ),
        ];
    }

    if ($ipFailures >= $cfg['ip_max_fails']) {
        return [
            'allowed'        => false,
            'user_failures'  => $userFailures,
            'ip_failures'    => $ipFailures,
            'window_minutes' => $windowMinutes,
            'reason'         => sprintf(
                'Too many failed attempts from this network. Please wait %d minutes before trying again.',
                $windowMinutes
            ),
        ];
    }

    return [
        'allowed'        => true,
        'user_failures'  => $userFailures,
        'ip_failures'    => $ipFailures,
        'window_minutes' => $windowMinutes,
        'reason'         => null,
    ];
}

/**
 * Log every purchase verification attempt (always masking the submitted code).
 *
 * @param array{user_id:?int,ip_address:string,raw_code:string,outcome:string,details:?string} $attempt
 */
function fraud_log_claim_attempt(PDO $pdo, array $attempt): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO claim_attempts (user_id, ip_address, submitted_code_masked, outcome, details)
         VALUES (:user_id, :ip_address, :masked_code, :outcome, :details)'
    );

    $stmt->execute([
        ':user_id'     => $attempt['user_id'] ?? null,
        ':ip_address'  => (string) ($attempt['ip_address'] ?? fraud_get_client_ip()),
        ':masked_code' => code_mask((string) ($attempt['raw_code'] ?? '')),
        ':outcome'     => (string) $attempt['outcome'],
        ':details'     => isset($attempt['details']) ? mb_substr((string) $attempt['details'], 0, 255) : null,
    ]);
}

/**
 * Record an automated or manual fraud alert for Admin investigation.
 *
 * @param array{user_id?:?int,code_id?:?int,alert_type:string,severity:string,description:string,ip_address?:string} $alert
 */
function fraud_create_alert(PDO $pdo, array $alert): int
{
    $alertType = (string) ($alert['alert_type'] ?? '');
    $severity = (string) ($alert['severity'] ?? 'medium');

    if (!in_array($alertType, FRAUD_ALLOWED_ALERT_TYPES, true)) {
        throw new InvalidArgumentException('Invalid fraud alert type.');
    }

    if (!in_array($severity, FRAUD_ALLOWED_SEVERITIES, true)) {
        throw new InvalidArgumentException('Invalid fraud alert severity.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO fraud_alerts (user_id, code_id, alert_type, severity, description, ip_address, status)
         VALUES (:user_id, :code_id, :alert_type, :severity, :description, :ip_address, :status)'
    );

    $stmt->execute([
        ':user_id'     => $alert['user_id'] ?? null,
        ':code_id'     => $alert['code_id'] ?? null,
        ':alert_type'  => $alertType,
        ':severity'    => $severity,
        ':description' => mb_substr(trim((string) $alert['description']), 0, 500),
        ':ip_address'  => (string) ($alert['ip_address'] ?? fraud_get_client_ip()),
        ':status'      => 'open',
    ]);

    return (int) $pdo->lastInsertId();
}

/**
 * Determine verification & point-crediting policy for a purchase claim.
 *
 * Enforces: Receipt upload alone NEVER auto-credits points; Admin review is mandatory.
 *
 * @return array{requires_receipt:bool,initial_verification_status:string,credit_immediately:bool}
 */
function fraud_evaluate_receipt_requirement(bool $productRequiresReceipt, bool $accountFlagged = false): array
{
    $needsReview = $productRequiresReceipt || $accountFlagged;

    return [
        'requires_receipt'            => $needsReview,
        'initial_verification_status' => $needsReview ? 'pending_review' : 'approved',
        'credit_immediately'          => !$needsReview,
    ];
}

/**
 * Validate an uploaded receipt file (JPEG, PNG, or PDF) safely using extension,
 * MIME inspection (finfo), and header/image integrity checks.
 * Never trusts $_FILES['type'] or user-provided filenames.
 *
 * @param array<string, mixed> $file Single entry from $_FILES['receipt']
 * @return array{valid:bool,mime:?string,extension:?string,safe_filename:?string,error:?string}
 */
function fraud_validate_receipt_upload(
    array $file,
    ?int $maxBytes = null,
    bool $requireHttpUploadedFile = true
): array {
    $limit = $maxBytes ?? max(102400, env_int('MAX_RECEIPT_UPLOAD_BYTES', 2097152));

    if (!isset($file['error']) || is_array($file['error'])) {
        return ['valid' => false, 'mime' => null, 'extension' => null, 'safe_filename' => null, 'error' => 'Invalid upload payload.'];
    }

    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        return ['valid' => false, 'mime' => null, 'extension' => null, 'safe_filename' => null, 'error' => 'Please upload a valid receipt file (JPEG, PNG, or PDF).'];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_file($tmpPath)) {
        return ['valid' => false, 'mime' => null, 'extension' => null, 'safe_filename' => null, 'error' => 'Uploaded temporary file is missing.'];
    }

    if ($requireHttpUploadedFile && !is_uploaded_file($tmpPath)) {
        return ['valid' => false, 'mime' => null, 'extension' => null, 'safe_filename' => null, 'error' => 'Untrusted upload source rejected.'];
    }

    $originalName = (string) ($file['name'] ?? '');
    $origExt = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if ($origExt !== '' && !in_array($origExt, ['jpg', 'jpeg', 'png', 'pdf'], true)) {
        return ['valid' => false, 'mime' => null, 'extension' => null, 'safe_filename' => null, 'error' => 'Unsupported file extension. Only JPG, PNG, and PDF receipts are allowed.'];
    }

    $size = filesize($tmpPath);
    if ($size === false || $size <= 0 || $size > $limit) {
        return [
            'valid' => false,
            'mime' => null,
            'extension' => null,
            'safe_filename' => null,
            'error' => sprintf('Receipt file must be between 1 byte and %d MB.', (int) ceil($limit / 1048576)),
        ];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpPath);

    $allowedMimes = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'application/pdf' => 'pdf',
    ];

    if (!array_key_exists($mime, $allowedMimes)) {
        return [
            'valid' => false,
            'mime' => $mime,
            'extension' => null,
            'safe_filename' => null,
            'error' => 'Only JPEG, PNG, or PDF receipt files are permitted.',
        ];
    }

    if ($mime === 'application/pdf') {
        $handle = @fopen($tmpPath, 'rb');
        $header = $handle !== false ? (string) fread($handle, 8) : '';
        if ($handle !== false) {
            fclose($handle);
        }
        if (!str_starts_with($header, '%PDF-')) {
            return [
                'valid' => false,
                'mime' => $mime,
                'extension' => null,
                'safe_filename' => null,
                'error' => 'Uploaded PDF failed header integrity verification.',
            ];
        }
    } elseif (@getimagesize($tmpPath) === false) {
        return [
            'valid' => false,
            'mime' => $mime,
            'extension' => null,
            'safe_filename' => null,
            'error' => 'Uploaded image failed integrity verification.',
        ];
    }

    $ext = $allowedMimes[$mime];
    $safeFilename = 'rcpt_' . bin2hex(random_bytes(16)) . '.' . $ext;

    return [
        'valid'         => true,
        'mime'          => $mime,
        'extension'     => $ext,
        'safe_filename' => $safeFilename,
        'error'         => null,
    ];
}
