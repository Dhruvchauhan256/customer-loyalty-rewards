<?php

declare(strict_types=1);

/**
 * Loyalty Points Processing & Transaction Ledger Service
 *
 * Security & Integrity Guarantees:
 * - Only approved claims can earn loyalty points.
 * - Every approved claim can be credited at most once (FOR UPDATE + UNIQUE reference_key + UNIQUE points_ledger_id).
 * - Never trusts client-supplied point amounts; calculates strictly from trusted DB batch/product values.
 * - All balance mutations occur inside an atomic InnoDB transaction with full rollback on any error.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ledger_helper.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_catalog_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'notification_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'email_service.php';

/**
 * Fetch real-time loyalty points balance and totals for a specific customer.
 *
 * @return array{
 *   points_balance:int,
 *   lifetime_points:int,
 *   total_earned:int,
 *   total_redeemed:int
 * }
 */
function points_get_customer_balance(PDO $pdo, int $customerId): array
{
    if ($customerId <= 0) {
        return [
            'points_balance'  => 0,
            'lifetime_points' => 0,
            'total_earned'    => 0,
            'total_redeemed'  => 0,
        ];
    }

    $userStmt = $pdo->prepare(
        "SELECT points_balance, lifetime_points
         FROM users
         WHERE id = :id AND role = 'customer'
         LIMIT 1"
    );
    $userStmt->execute([':id' => $customerId]);
    $user = $userStmt->fetch();

    if ($user === false) {
        return [
            'points_balance'  => 0,
            'lifetime_points' => 0,
            'total_earned'    => 0,
            'total_redeemed'  => 0,
        ];
    }

    $aggStmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN entry_type IN ('earn_purchase', 'admin_credit') THEN points_delta ELSE 0 END), 0) AS total_earned,
            COALESCE(SUM(CASE WHEN entry_type IN ('redeem_reward', 'admin_debit') THEN ABS(points_delta) ELSE 0 END), 0) AS gross_debited,
            COALESCE(SUM(CASE WHEN entry_type = 'refund_redemption' THEN points_delta ELSE 0 END), 0) AS refunded
         FROM points_ledger
         WHERE user_id = :user_id"
    );
    $aggStmt->execute([':user_id' => $customerId]);
    $agg = $aggStmt->fetch() ?: [];

    $grossDebited = (int) ($agg['gross_debited'] ?? 0);
    $refunded     = (int) ($agg['refunded'] ?? 0);

    return [
        'points_balance'  => (int) $user['points_balance'],
        'lifetime_points' => (int) $user['lifetime_points'],
        'total_earned'    => (int) ($agg['total_earned'] ?? 0),
        'total_redeemed'  => max(0, $grossDebited - $refunded),
    ];
}

/**
 * Calculate eligible integer points strictly from trusted DB batch/claim values.
 * Rejects zero, negative, or missing amounts.
 *
 * @param array<string, mixed> $claimRow
 */
function points_calculate_eligible_claim_points(array $claimRow): int
{
    $batchPoints = (int) ($claimRow['batch_points_per_code'] ?? 0);
    $claimSnap   = (int) ($claimRow['points_awarded'] ?? 0);

    $points = $batchPoints > 0 ? $batchPoints : $claimSnap;
    if ($points <= 0) {
        throw new RuntimeException('Eligible claim points must be a positive integer.');
    }

    return $points;
}

/**
 * Validate whether a locked claim row is eligible to receive a points credit.
 *
 * @param array<string, mixed> $claimRow
 * @return array{eligible:bool,already_processed:bool,reason:?string}
 */
function points_validate_claim_eligibility(array $claimRow): array
{
    if ((string) ($claimRow['points_status'] ?? '') === 'credited' || !empty($claimRow['points_ledger_id'])) {
        return [
            'eligible'          => false,
            'already_processed' => true,
            'reason'            => 'Points for this claim have already been credited.',
        ];
    }

    if ((string) ($claimRow['verification_status'] ?? '') !== 'approved') {
        return [
            'eligible'          => false,
            'already_processed' => false,
            'reason'            => 'Only approved purchase claims can be credited points.',
        ];
    }

    if ((string) ($claimRow['code_status'] ?? '') !== 'claimed') {
        return [
            'eligible'          => false,
            'already_processed' => false,
            'reason'            => 'Associated box code is not in claimed state.',
        ];
    }

    if ((string) ($claimRow['user_role'] ?? '') !== 'customer' || (string) ($claimRow['user_status'] ?? '') !== 'active') {
        return [
            'eligible'          => false,
            'already_processed' => false,
            'reason'            => 'Customer account is not active or eligible to receive points.',
        ];
    }

    return [
        'eligible'          => true,
        'already_processed' => false,
        'reason'            => null,
    ];
}

/**
 * Atomically award loyalty points for an approved purchase claim.
 * Joins an active PDO transaction if one is open, or manages its own transaction.
 *
 * @return array{
 *   success:bool,
 *   already_processed:bool,
 *   points_credited:int,
 *   ledger_id:?int,
 *   reference_key:?string,
 *   balance_after:?int,
 *   error:?string
 * }
 */
function points_award_for_approved_claim(PDO $pdo, int $adminId, int $claimId): array
{
    if ($adminId <= 0 || $claimId <= 0) {
        return [
            'success'           => false,
            'already_processed' => false,
            'points_credited'   => 0,
            'ledger_id'         => null,
            'reference_key'     => null,
            'balance_after'     => null,
            'error'             => 'Invalid administrator or claim reference.',
        ];
    }

    $startedLocalTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedLocalTx = true;
    }

    try {
        // Lock the claim row to serialize concurrent award attempts.
        $stmt = $pdo->prepare(
            'SELECT pc.id,
                    pc.user_id,
                    pc.product_id,
                    pc.batch_id,
                    pc.code_id,
                    pc.points_awarded,
                    pc.points_credited,
                    pc.points_status,
                    pc.points_ledger_id,
                    pc.verification_status,
                    pcode.status AS code_status,
                    pcode.code_last4,
                    b.points_per_code AS batch_points_per_code,
                    p.name AS product_name,
                    u.role AS user_role,
                    u.status AS user_status
             FROM purchase_claims pc
             INNER JOIN product_codes pcode ON pcode.id = pc.code_id
             INNER JOIN batches b ON b.id = pc.batch_id
             INNER JOIN products p ON p.id = pc.product_id
             INNER JOIN users u ON u.id = pc.user_id
             WHERE pc.id = :claim_id
             FOR UPDATE'
        );
        $stmt->execute([':claim_id' => $claimId]);
        $claimRow = $stmt->fetch();

        if ($claimRow === false) {
            if ($startedLocalTx) {
                $pdo->rollBack();
            }
            return [
                'success'           => false,
                'already_processed' => false,
                'points_credited'   => 0,
                'ledger_id'         => null,
                'reference_key'     => null,
                'balance_after'     => null,
                'error'             => 'Purchase claim not found.',
            ];
        }

        $eligibility = points_validate_claim_eligibility($claimRow);
        if (!$eligibility['eligible']) {
            if ($startedLocalTx) {
                $pdo->rollBack();
            }
            return [
                'success'           => false,
                'already_processed' => $eligibility['already_processed'],
                'points_credited'   => 0,
                'ledger_id'         => $claimRow['points_ledger_id'] !== null ? (int) $claimRow['points_ledger_id'] : null,
                'reference_key'     => null,
                'balance_after'     => null,
                'error'             => $eligibility['reason'],
            ];
        }

        $points = points_calculate_eligible_claim_points($claimRow);
        $referenceKey = ledger_build_reference_key('earn_purchase', 'claim', $claimId);

        // Apply atomic ledger entry & customer balance update inside this transaction.
        $ledgerResult = ledger_apply_entry($pdo, [
            'user_id'        => (int) $claimRow['user_id'],
            'entry_type'     => 'earn_purchase',
            'points_delta'   => $points,
            'reference_type' => 'claim',
            'reference_id'   => (string) $claimId,
            'reference_key'  => $referenceKey,
            'note'           => sprintf(
                'Approved box claim #%d for %s (Code ...%s)',
                $claimId,
                (string) $claimRow['product_name'],
                (string) $claimRow['code_last4']
            ),
            'created_by'     => $adminId,
        ], false);

        // Conditional claim state update ensures 1-to-1 finality.
        $updClaim = $pdo->prepare(
            "UPDATE purchase_claims
             SET points_credited = :pts,
                 points_status = 'credited',
                 points_credited_at = NOW(),
                 points_ledger_id = :ledger_id
             WHERE id = :claim_id
               AND verification_status = 'approved'
               AND points_status = 'unprocessed'
               AND points_ledger_id IS NULL"
        );
        $updClaim->execute([
            ':pts'       => $points,
            ':ledger_id' => $ledgerResult['ledger_id'],
            ':claim_id'  => $claimId,
        ]);

        if ($updClaim->rowCount() !== 1) {
            throw new RuntimeException('Failed to finalize claim points processing state.');
        }

        catalog_log_audit(
            $pdo,
            $adminId,
            'award_claim_points',
            'purchase_claim',
            $claimId,
            sprintf(
                'Credited %d pts to user #%d for approved claim #%d (Ledger #%d, ref %s).',
                $points,
                (int) $claimRow['user_id'],
                $claimId,
                $ledgerResult['ledger_id'],
                $referenceKey
            )
        );

        notification_create($pdo, [
            'user_id'           => (int) $claimRow['user_id'],
            'notification_type' => 'points_credited',
            'title'             => 'Loyalty Points Credited',
            'message'           => sprintf(
                '+%d loyalty points were credited to your account for %s (Claim #%d). New balance: %d pts.',
                $points,
                (string) $claimRow['product_name'],
                $claimId,
                $ledgerResult['balance_after']
            ),
            'link_url'          => 'dashboard.php#points-history',
            'reference_type'    => 'points_ledger',
            'reference_id'      => $ledgerResult['ledger_id'],
            'dedup_key'         => notification_build_dedup_key('points_credited', 'purchase_claim', $claimId, (int) $claimRow['user_id']),
        ]);

        $emailDeliveryId = email_queue_for_user(
            $pdo,
            (int) $claimRow['user_id'],
            'points_credited',
            'points_credited:claim:' . $claimId . ':u' . (int) $claimRow['user_id'],
            [
                'reference'     => sprintf('Claim #%d (%s)', $claimId, (string) $claimRow['product_name']),
                'points'        => $points,
                'balance_after' => (int) $ledgerResult['balance_after'],
            ]
        );

        if ($startedLocalTx) {
            $pdo->commit();
            if ($emailDeliveryId !== null) {
                email_dispatch_queued($pdo, $emailDeliveryId);
            }
        }

        return [
            'success'           => true,
            'already_processed' => false,
            'points_credited'   => $points,
            'ledger_id'         => $ledgerResult['ledger_id'],
            'reference_key'     => $ledgerResult['reference_key'],
            'balance_after'     => $ledgerResult['balance_after'],
            'email_delivery_id' => $emailDeliveryId,
            'error'             => null,
        ];
    } catch (Throwable $e) {
        if ($startedLocalTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Retrieve points transaction history scoped strictly to $customerId.
 *
 * @return array<int, array<string, mixed>>
 */
function points_get_customer_transactions(PDO $pdo, int $customerId, int $limit = 20): array
{
    if ($customerId <= 0) {
        return [];
    }

    $safeLimit = max(1, min(100, $limit));
    $stmt = $pdo->prepare(
        'SELECT id,
                entry_type,
                points_delta,
                balance_before,
                balance_after,
                reference_type,
                reference_id,
                reference_key,
                note,
                created_at
         FROM points_ledger
         WHERE user_id = :user_id
         ORDER BY created_at DESC, id DESC
         LIMIT :lim'
    );
    $stmt->bindValue(':user_id', $customerId, PDO::PARAM_INT);
    $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll() ?: [];
}

/**
 * Reconcile a customer's cached points_balance against SUM(points_ledger.points_delta).
 *
 * @return array{balanced:bool,user_balance:int,ledger_sum:int}
 */
function points_reconcile_customer_balance(PDO $pdo, int $customerId): array
{
    $uStmt = $pdo->prepare('SELECT points_balance FROM users WHERE id = :id LIMIT 1');
    $uStmt->execute([':id' => $customerId]);
    $userBalance = (int) ($uStmt->fetchColumn() ?: 0);

    $lStmt = $pdo->prepare('SELECT COALESCE(SUM(points_delta), 0) FROM points_ledger WHERE user_id = :uid');
    $lStmt->execute([':uid' => $customerId]);
    $ledgerSum = (int) $lStmt->fetchColumn();

    return [
        'balanced'     => $userBalance === $ledgerSum,
        'user_balance' => $userBalance,
        'ledger_sum'   => $ledgerSum,
    ];
}
