<?php

declare(strict_types=1);

/**
 * Purchase Claim Submission & Admin Verification Service
 *
 * Security & Integrity Guarantees:
 * - Reuses HMAC-SHA256 code indexing from code_helper.php (never stores raw codes).
 * - Uses InnoDB transactions + FOR UPDATE row locking + conditional status updates
 *   to eliminate duplicate and concurrent code claims or double admin reviews.
 * - Every newly submitted claim starts in 'pending_review' and awards ZERO points.
 * - Admin approval/rejection updates status & audit_logs only (no points awarding in Task 8).
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'code_helper.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fraud_helper.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_catalog_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'points_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'notification_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'email_service.php';

/**
 * Validate customer claim form inputs (excluding file upload).
 *
 * @param array<string, mixed> $input
 * @return array{valid:bool,errors:array<string,string>,clean:array<string,mixed>}
 */
function claim_validate_submission_input(array $input): array
{
    $rawCode      = (string) ($input['box_code'] ?? '');
    $normalized   = code_normalize($rawCode);
    $purchaseDate = trim((string) ($input['purchase_date'] ?? ''));
    $retailerName = trim((string) ($input['retailer_name'] ?? ''));
    $amountRaw    = trim((string) ($input['declared_purchase_amount'] ?? ''));

    $errors = [];

    if ($normalized === '' || !code_is_valid_format($normalized)) {
        $errors['box_code'] = 'Please enter a valid VeroBox verification code (e.g., VBX-XXXX-XXXX-XXXX).';
    }

    if ($purchaseDate === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $purchaseDate, $dm)) {
        $errors['purchase_date'] = 'Please enter a valid purchase date (YYYY-MM-DD).';
    } elseif (!checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])) {
        $errors['purchase_date'] = 'Purchase date is not a valid calendar date.';
    } else {
        $today = date('Y-m-d');
        if ($purchaseDate > $today) {
            $errors['purchase_date'] = 'Purchase date cannot be in the future.';
        } elseif ($purchaseDate < '2020-01-01') {
            $errors['purchase_date'] = 'Purchase date is outside the supported claim window.';
        }
    }

    if ($retailerName === '' || mb_strlen($retailerName) < 2 || mb_strlen($retailerName) > 120) {
        $errors['retailer_name'] = 'Please enter the store or dealer name (2–120 characters).';
    }

    $declaredAmount = null;
    if ($amountRaw !== '') {
        if (!is_numeric($amountRaw) || (float) $amountRaw < 0 || (float) $amountRaw > 9999999.99) {
            $errors['declared_purchase_amount'] = 'Purchase amount must be a valid non-negative number.';
        } else {
            $declaredAmount = number_format((float) $amountRaw, 2, '.', '');
        }
    }

    return [
        'valid'  => $errors === [],
        'errors' => $errors,
        'clean'  => [
            'normalized_code'          => $normalized,
            'purchase_date'            => $purchaseDate,
            'retailer_name'            => $retailerName,
            'declared_purchase_amount' => $declaredAmount,
        ],
    ];
}

/**
 * Submit a customer purchase claim atomically with secure receipt storage.
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $fileInput Single entry from $_FILES['receipt']
 * @return array{success:bool,claim_id:?int,errors:array<string,string>}
 */
function claim_submit_purchase(
    PDO $pdo,
    int $customerId,
    array $input,
    array $fileInput,
    bool $requireHttpUploadedFile = true,
    ?string $uploadDir = null
): array {
    if ($customerId <= 0) {
        return ['success' => false, 'claim_id' => null, 'errors' => ['general' => 'Authenticated customer session required.']];
    }

    $val = claim_validate_submission_input($input);
    $errors = $val['errors'];

    $uploadCheck = fraud_validate_receipt_upload($fileInput, null, $requireHttpUploadedFile);
    if (!$uploadCheck['valid']) {
        $errors['receipt'] = (string) ($uploadCheck['error'] ?? 'Invalid receipt upload.');
    }

    if ($errors !== []) {
        return ['success' => false, 'claim_id' => null, 'errors' => $errors];
    }

    $clean = $val['clean'];
    $targetDir = $uploadDir ?? RECEIPTS_UPLOAD_PATH;
    if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true)) {
        return ['success' => false, 'claim_id' => null, 'errors' => ['general' => 'Receipt storage is temporarily unavailable.']];
    }

    $safeFilename = (string) $uploadCheck['safe_filename'];
    $destPath = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $safeFilename;
    $tmpPath = (string) $fileInput['tmp_name'];

    $moved = $requireHttpUploadedFile ? @move_uploaded_file($tmpPath, $destPath) : @copy($tmpPath, $destPath);
    if (!$moved) {
        return ['success' => false, 'claim_id' => null, 'errors' => ['receipt' => 'Failed to save uploaded receipt securely.']];
    }

    $hmacKey  = app_require_crypto_key('APP_CODE_HMAC_KEY');
    $codeHash = code_hmac_hash($clean['normalized_code'], $hmacKey);
    $clientIp = fraud_get_client_ip();

    $pdo->beginTransaction();
    try {
        // Verify customer exists and is active.
        $userStmt = $pdo->prepare("SELECT id, role, status FROM users WHERE id = :id AND role = 'customer' LIMIT 1");
        $userStmt->execute([':id' => $customerId]);
        $custRow = $userStmt->fetch();
        if ($custRow === false || $custRow['status'] !== 'active') {
            $pdo->rollBack();
            @unlink($destPath);
            return ['success' => false, 'claim_id' => null, 'errors' => ['general' => 'Your account is not eligible to submit claims.']];
        }

        // Lock matching product_codes row to serialize concurrent submissions for the same box.
        $codeStmt = $pdo->prepare(
            'SELECT pc.id AS code_id,
                    pc.batch_id,
                    pc.status AS code_status,
                    b.product_id,
                    b.points_per_code,
                    b.status AS batch_status,
                    b.expires_at,
                    p.is_active AS product_is_active
             FROM product_codes pc
             INNER JOIN batches b ON b.id = pc.batch_id
             INNER JOIN products p ON p.id = b.product_id
             WHERE pc.code_hash = :code_hash
             FOR UPDATE'
        );
        $codeStmt->execute([':code_hash' => $codeHash]);
        $codeRow = $codeStmt->fetch();

        if ($codeRow === false) {
            $pdo->rollBack();
            @unlink($destPath);
            return ['success' => false, 'claim_id' => null, 'errors' => ['box_code' => 'The submitted box code is invalid or not eligible for claiming.']];
        }

        if ((string) $codeRow['code_status'] !== 'unclaimed') {
            $pdo->rollBack();
            @unlink($destPath);
            return ['success' => false, 'claim_id' => null, 'errors' => ['box_code' => 'This box code cannot be claimed. It may have already been used or revoked.']];
        }

        $today = date('Y-m-d');
        $expiresAt = $codeRow['expires_at'] !== null ? (string) $codeRow['expires_at'] : null;
        if (
            (string) $codeRow['batch_status'] !== 'active' ||
            (int) $codeRow['product_is_active'] !== 1 ||
            ($expiresAt !== null && $expiresAt < $today)
        ) {
            $pdo->rollBack();
            @unlink($destPath);
            return ['success' => false, 'claim_id' => null, 'errors' => ['box_code' => 'This product batch is not currently eligible for claims.']];
        }

        $codeId = (int) $codeRow['code_id'];

        // Atomic conditional update ensures only one concurrent transaction can claim this code.
        $updCode = $pdo->prepare(
            "UPDATE product_codes
             SET status = 'claimed', claimed_by = :uid, claimed_at = NOW()
             WHERE id = :cid AND status = 'unclaimed'"
        );
        $updCode->execute([':uid' => $customerId, ':cid' => $codeId]);
        if ($updCode->rowCount() !== 1) {
            $pdo->rollBack();
            @unlink($destPath);
            return ['success' => false, 'claim_id' => null, 'errors' => ['box_code' => 'This box code has already been claimed.']];
        }

        // Insert claim explicitly in pending_review status (zero points awarded).
        $insClaim = $pdo->prepare(
            "INSERT INTO purchase_claims
             (code_id, user_id, product_id, batch_id, points_awarded, verification_status, retailer_name, purchase_date, declared_purchase_amount, receipt_path, claim_source, ip_address)
             VALUES
             (:code_id, :user_id, :product_id, :batch_id, :points_awarded, 'pending_review', :retailer_name, :purchase_date, :declared_amount, :receipt_path, 'web_manual', :ip_address)"
        );
        $insClaim->execute([
            ':code_id'         => $codeId,
            ':user_id'         => $customerId,
            ':product_id'      => (int) $codeRow['product_id'],
            ':batch_id'        => (int) $codeRow['batch_id'],
            ':points_awarded'  => (int) $codeRow['points_per_code'],
            ':retailer_name'   => $clean['retailer_name'],
            ':purchase_date'   => $clean['purchase_date'],
            ':declared_amount' => $clean['declared_purchase_amount'],
            ':receipt_path'    => $safeFilename,
            ':ip_address'      => $clientIp,
        ]);

        $claimId = (int) $pdo->lastInsertId();

        notification_notify_active_admins(
            $pdo,
            'admin_pending_claim',
            'New Purchase Claim Pending Review',
            sprintf(
                'Claim #%d was submitted for %s and requires verification.',
                $claimId,
                (string) ($codeRow['product_name'] ?? 'a VeroBox product')
            ),
            'claims.php',
            'purchase_claim',
            $claimId
        );

        $pdo->commit();

        return ['success' => true, 'claim_id' => $claimId, 'errors' => []];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        @unlink($destPath);

        if ($e instanceof PDOException && str_starts_with((string) $e->getCode(), '23')) {
            return ['success' => false, 'claim_id' => null, 'errors' => ['box_code' => 'This box code has already been claimed.']];
        }

        error_log('[VeroBox Claim Submission Error] ' . $e->getMessage());
        return ['success' => false, 'claim_id' => null, 'errors' => ['general' => 'Unable to submit your claim right now. Please try again.']];
    }
}

/**
 * List claims for Admin verification, ordered with pending_review claims first.
 *
 * @return array<int, array<string, mixed>>
 */
function claim_list_for_admin(PDO $pdo, ?string $statusFilter = null): array
{
    $sql = "SELECT pc.id,
                   pc.user_id,
                   pc.product_id,
                   pc.points_awarded,
                   pc.points_credited,
                   pc.points_status,
                   pc.points_credited_at,
                   pc.points_ledger_id,
                   pc.verification_status,
                   pc.retailer_name,
                   pc.purchase_date,
                   pc.declared_purchase_amount,
                   pc.receipt_path,
                   pc.reviewed_by,
                   pc.reviewed_at,
                   pc.review_notes,
                   pc.created_at,
                   u.full_name AS customer_name,
                   u.email AS customer_email,
                   p.name AS product_name,
                   p.sku,
                   b.batch_code,
                   pcode.code_last4,
                   rev.full_name AS reviewer_name,
                   pl.reference_key AS ledger_reference_key
            FROM purchase_claims pc
            INNER JOIN users u ON u.id = pc.user_id
            INNER JOIN products p ON p.id = pc.product_id
            INNER JOIN batches b ON b.id = pc.batch_id
            INNER JOIN product_codes pcode ON pcode.id = pc.code_id
            LEFT JOIN users rev ON rev.id = pc.reviewed_by
            LEFT JOIN points_ledger pl ON pl.id = pc.points_ledger_id";

    $params = [];
    if ($statusFilter !== null && in_array($statusFilter, ['pending_review', 'approved', 'rejected'], true)) {
        $sql .= ' WHERE pc.verification_status = :status';
        $params[':status'] = $statusFilter;
    }

    $sql .= " ORDER BY CASE WHEN pc.verification_status = 'pending_review' THEN 0 ELSE 1 END, pc.created_at DESC, pc.id DESC LIMIT 200";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch a single claim by ID for Admin review.
 *
 * @return array<string, mixed>|null
 */
function claim_get_for_admin(PDO $pdo, int $claimId): ?array
{
    if ($claimId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT pc.*,
                u.full_name AS customer_name,
                u.email AS customer_email,
                p.name AS product_name,
                p.sku,
                b.batch_code,
                pcode.code_last4,
                rev.full_name AS reviewer_name,
                pl.reference_key AS ledger_reference_key
         FROM purchase_claims pc
         INNER JOIN users u ON u.id = pc.user_id
         INNER JOIN products p ON p.id = pc.product_id
         INNER JOIN batches b ON b.id = pc.batch_id
         INNER JOIN product_codes pcode ON pcode.id = pc.code_id
         LEFT JOIN users rev ON rev.id = pc.reviewed_by
         LEFT JOIN points_ledger pl ON pl.id = pc.points_ledger_id
         WHERE pc.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $claimId]);
    $row = $stmt->fetch();
    return $row !== false ? $row : null;
}

/**
 * Process an Admin approval or rejection decision on a pending_review claim.
 * When approved, atomically awards loyalty points via points_award_for_approved_claim().
 *
 * @return array{success:bool,points_credited:int,ledger_reference:?string,error:?string}
 */
function claim_process_admin_decision(
    PDO $pdo,
    int $adminId,
    int $claimId,
    string $decision,
    string $reviewNotes = ''
): array {
    if ($adminId <= 0 || $claimId <= 0) {
        return ['success' => false, 'points_credited' => 0, 'ledger_reference' => null, 'error' => 'Invalid claim or administrator reference.'];
    }

    if (!in_array($decision, ['approved', 'rejected'], true)) {
        return ['success' => false, 'points_credited' => 0, 'ledger_reference' => null, 'error' => 'Invalid verification decision.'];
    }

    $cleanNotes = trim($reviewNotes);
    if ($decision === 'rejected' && mb_strlen($cleanNotes) < 3) {
        return ['success' => false, 'points_credited' => 0, 'ledger_reference' => null, 'error' => 'Please provide a rejection reason (at least 3 characters).'];
    }

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare(
            'SELECT id, user_id, verification_status
             FROM purchase_claims
             WHERE id = :id
             FOR UPDATE'
        );
        $lockStmt->execute([':id' => $claimId]);
        $claim = $lockStmt->fetch();

        if ($claim === false) {
            $pdo->rollBack();
            return ['success' => false, 'points_credited' => 0, 'ledger_reference' => null, 'error' => 'Purchase claim not found.'];
        }

        if ((string) $claim['verification_status'] !== 'pending_review') {
            $pdo->rollBack();
            return ['success' => false, 'points_credited' => 0, 'ledger_reference' => null, 'error' => 'Only pending_review claims can be processed.'];
        }

        $pointsStatus = $decision === 'rejected' ? 'not_eligible' : 'unprocessed';

        $updStmt = $pdo->prepare(
            "UPDATE purchase_claims
             SET verification_status = :status,
                 points_status = :points_status,
                 reviewed_by = :admin_id,
                 reviewed_at = NOW(),
                 review_notes = :notes
             WHERE id = :id AND verification_status = 'pending_review'"
        );
        $updStmt->execute([
            ':status'        => $decision,
            ':points_status' => $pointsStatus,
            ':admin_id'      => $adminId,
            ':notes'         => $cleanNotes !== '' ? mb_substr($cleanNotes, 0, 255) : null,
            ':id'            => $claimId,
        ]);

        if ($updStmt->rowCount() !== 1) {
            $pdo->rollBack();
            return ['success' => false, 'points_credited' => 0, 'ledger_reference' => null, 'error' => 'This claim was already processed by another review.'];
        }

        catalog_log_audit(
            $pdo,
            $adminId,
            $decision === 'approved' ? 'approve_claim' : 'reject_claim',
            'purchase_claim',
            $claimId,
            sprintf(
                'Marked claim #%d (user #%d) as %s.%s',
                $claimId,
                (int) $claim['user_id'],
                $decision,
                $cleanNotes !== '' ? ' Notes: ' . mb_substr($cleanNotes, 0, 180) : ''
            )
        );

        $pointsCredited  = 0;
        $ledgerRef       = null;
        $queuedEmailIds  = [];

        if ($decision === 'approved') {
            $awardRes = points_award_for_approved_claim($pdo, $adminId, $claimId);
            if (!$awardRes['success']) {
                $pdo->rollBack();
                return [
                    'success'          => false,
                    'points_credited'  => 0,
                    'ledger_reference' => null,
                    'error'            => $awardRes['error'] ?? 'Could not credit points for approved claim.',
                ];
            }
            $pointsCredited = $awardRes['points_credited'];
            $ledgerRef      = $awardRes['reference_key'];
            $queuedEmailIds[] = $awardRes['email_delivery_id'] ?? null;

            notification_create($pdo, [
                'user_id'           => (int) $claim['user_id'],
                'notification_type' => 'claim_approved',
                'title'             => 'Purchase Claim Approved',
                'message'           => sprintf(
                    'Your purchase claim #%d has been approved (%d loyalty points awarded).',
                    $claimId,
                    $pointsCredited
                ),
                'link_url'          => 'claim.php',
                'reference_type'    => 'purchase_claim',
                'reference_id'      => $claimId,
            ]);

            $queuedEmailIds[] = email_queue_for_user(
                $pdo,
                (int) $claim['user_id'],
                'claim_approved',
                'claim_approved:claim:' . $claimId . ':u' . (int) $claim['user_id'],
                ['reference' => 'Claim #' . $claimId]
            );
        } else {
            notification_create($pdo, [
                'user_id'           => (int) $claim['user_id'],
                'notification_type' => 'claim_rejected',
                'title'             => 'Purchase Claim Rejected',
                'message'           => sprintf(
                    'Your purchase claim #%d was rejected. Reason: %s',
                    $claimId,
                    mb_substr($cleanNotes, 0, 220)
                ),
                'link_url'          => 'claim.php',
                'reference_type'    => 'purchase_claim',
                'reference_id'      => $claimId,
            ]);

            $queuedEmailIds[] = email_queue_for_user(
                $pdo,
                (int) $claim['user_id'],
                'claim_rejected',
                'claim_rejected:claim:' . $claimId . ':u' . (int) $claim['user_id'],
                ['reference' => 'Claim #' . $claimId, 'note' => $cleanNotes]
            );
        }

        $pdo->commit();
        email_dispatch_many($pdo, $queuedEmailIds);

        return [
            'success'          => true,
            'points_credited'  => $pointsCredited,
            'ledger_reference' => $ledgerRef,
            'error'            => null,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Admin Claim Decision Error] ' . $e->getMessage());
        return ['success' => false, 'points_credited' => 0, 'ledger_reference' => null, 'error' => 'Unable to record claim decision right now.'];
    }
}

/**
 * Safely resolve a stored receipt filename to an absolute path inside the approved
 * receipt storage directory. Rejects traversal, invalid names, and missing files.
 */
function claim_resolve_safe_receipt_path(string $storedFilename, ?string $baseDir = null): ?string
{
    $clean = trim($storedFilename);
    if ($clean === '' || basename($clean) !== $clean) {
        return null;
    }

    if (!preg_match('/^rcpt_[a-f0-9]{32}\.(jpg|png|pdf)$/', $clean)) {
        return null;
    }

    $dir = $baseDir ?? RECEIPTS_UPLOAD_PATH;
    $realBase = realpath($dir);
    if ($realBase === false) {
        return null;
    }

    $candidate = $realBase . DIRECTORY_SEPARATOR . $clean;
    $realFile = realpath($candidate);
    if ($realFile === false || !is_file($realFile)) {
        return null;
    }

    if (!str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $realFile;
}
