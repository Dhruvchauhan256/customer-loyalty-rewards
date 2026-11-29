<?php

declare(strict_types=1);

/**
 * Atomic Points Ledger & Loyalty Tier Helpers
 *
 * Security & Integrity Guarantees:
 * - Every balance change must occur inside an atomic InnoDB transaction (FOR UPDATE row lock).
 * - Every entry requires a unique reference_key to prevent duplicate credits or double refunds.
 * - Records both balance_before and balance_after for deterministic audit reconciliation.
 */

const LEDGER_CREDIT_TYPES = ['earn_purchase', 'refund_redemption', 'admin_credit'];
const LEDGER_DEBIT_TYPES  = ['redeem_reward', 'admin_debit'];
const LEDGER_ALLOWED_TYPES = ['earn_purchase', 'refund_redemption', 'admin_credit', 'redeem_reward', 'admin_debit'];

/**
 * Build a deterministic, collision-resistant unique reference key for points_ledger.
 */
function ledger_build_reference_key(string $entryType, string $referenceType, int|string $referenceId): string
{
    $cleanEntry = strtolower(trim($entryType));
    $cleanRefType = strtolower(trim($referenceType));
    $cleanRefId = trim((string) $referenceId);

    if ($cleanEntry === '' || $cleanRefType === '' || $cleanRefId === '') {
        throw new InvalidArgumentException('Ledger reference key components cannot be empty.');
    }

    return $cleanEntry . ':' . $cleanRefType . ':' . $cleanRefId;
}

/**
 * Validate a ledger entry payload before opening locks or modifying balances.
 *
 * @param array{
 *   user_id:int,
 *   entry_type:string,
 *   points_delta:int,
 *   reference_type:string,
 *   reference_id:int|string,
 *   reference_key?:string,
 *   note:string,
 *   created_by:int
 * } $entry
 * @return array<string, mixed> Normalized entry array
 */
function ledger_validate_entry_payload(array $entry): array
{
    $userId = (int) ($entry['user_id'] ?? 0);
    $entryType = (string) ($entry['entry_type'] ?? '');
    $delta = (int) ($entry['points_delta'] ?? 0);
    $refType = trim((string) ($entry['reference_type'] ?? ''));
    $refId = $entry['reference_id'] ?? '';
    $note = trim((string) ($entry['note'] ?? ''));
    $createdBy = (int) ($entry['created_by'] ?? 0);

    if ($userId <= 0) {
        throw new InvalidArgumentException('Valid user_id is required for ledger entry.');
    }

    if (!in_array($entryType, LEDGER_ALLOWED_TYPES, true)) {
        throw new InvalidArgumentException(sprintf('Unsupported ledger entry_type "%s".', $entryType));
    }

    if (in_array($entryType, LEDGER_CREDIT_TYPES, true) && $delta <= 0) {
        throw new InvalidArgumentException(sprintf('Credit entry "%s" requires a positive points_delta.', $entryType));
    }

    if (in_array($entryType, LEDGER_DEBIT_TYPES, true) && $delta >= 0) {
        throw new InvalidArgumentException(sprintf('Debit entry "%s" requires a negative points_delta.', $entryType));
    }

    if ($refType === '' || trim((string) $refId) === '') {
        throw new InvalidArgumentException('Ledger entry requires reference_type and reference_id.');
    }

    if ($note === '') {
        throw new InvalidArgumentException('Auditable ledger entry requires a non-empty note.');
    }

    if ($createdBy <= 0) {
        throw new InvalidArgumentException('Ledger entry requires a valid created_by actor ID.');
    }

    $referenceKey = isset($entry['reference_key']) && trim((string) $entry['reference_key']) !== ''
        ? trim((string) $entry['reference_key'])
        : ledger_build_reference_key($entryType, $refType, $refId);

    return [
        'user_id'        => $userId,
        'entry_type'     => $entryType,
        'points_delta'   => $delta,
        'reference_type' => $refType,
        'reference_id'   => (string) $refId,
        'reference_key'  => $referenceKey,
        'note'           => mb_substr($note, 0, 255),
        'created_by'     => $createdBy,
    ];
}

/**
 * Compute and validate the resulting balance after applying a points delta.
 * Rejects any transition that would result in a negative balance.
 */
function ledger_calculate_balance_transition(int $balanceBefore, int $pointsDelta): int
{
    if ($balanceBefore < 0) {
        throw new RuntimeException('Corrupted starting balance detected (< 0).');
    }

    $balanceAfter = $balanceBefore + $pointsDelta;
    if ($balanceAfter < 0) {
        throw new RuntimeException('Insufficient points balance for requested transaction.');
    }

    return $balanceAfter;
}

/**
 * Atomically lock the user row, verify balance invariants, update user balance,
 * and append an immutable audit record to points_ledger.
 *
 * Requires either an active caller transaction ($manageTransaction = false)
 * or starts/commits its own transaction ($manageTransaction = true).
 *
 * @param array<string, mixed> $entry
 * @return array{ledger_id:int,balance_before:int,points_delta:int,balance_after:int,reference_key:string}
 */
function ledger_apply_entry(PDO $pdo, array $entry, bool $manageTransaction = false): array
{
    $normalized = ledger_validate_entry_payload($entry);
    $startedLocalTx = false;

    if (!$pdo->inTransaction()) {
        if (!$manageTransaction) {
            throw new LogicException('ledger_apply_entry() must run inside an active PDO transaction.');
        }
        $pdo->beginTransaction();
        $startedLocalTx = true;
    }

    try {
        // Lock user row to serialize concurrent balance updates for this customer.
        $lockStmt = $pdo->prepare(
            'SELECT id, points_balance, lifetime_points, status
             FROM users
             WHERE id = :id
             FOR UPDATE'
        );
        $lockStmt->execute([':id' => $normalized['user_id']]);
        $userRow = $lockStmt->fetch();

        if ($userRow === false) {
            throw new RuntimeException('Target user not found for ledger update.');
        }

        if (($userRow['status'] ?? '') !== 'active' &&
            in_array($normalized['entry_type'], ['earn_purchase', 'redeem_reward'], true)) {
            throw new RuntimeException('Suspended accounts cannot earn or redeem loyalty points.');
        }

        $balanceBefore = (int) $userRow['points_balance'];
        $balanceAfter = ledger_calculate_balance_transition($balanceBefore, $normalized['points_delta']);

        // Only purchase earnings (and explicit admin credits if desired) increment lifetime tier points.
        $lifetimeDelta = $normalized['entry_type'] === 'earn_purchase' ? $normalized['points_delta'] : 0;

        $updateUserStmt = $pdo->prepare(
            'UPDATE users
             SET points_balance = :balance_after,
                 lifetime_points = lifetime_points + :lifetime_delta
             WHERE id = :id'
        );
        $updateUserStmt->execute([
            ':balance_after'  => $balanceAfter,
            ':lifetime_delta' => $lifetimeDelta,
            ':id'             => $normalized['user_id'],
        ]);

        // UNIQUE constraint on reference_key protects against duplicate replay.
        $insertLedgerStmt = $pdo->prepare(
            'INSERT INTO points_ledger
             (user_id, entry_type, points_delta, balance_before, balance_after, reference_type, reference_id, reference_key, note, created_by)
             VALUES
             (:user_id, :entry_type, :points_delta, :balance_before, :balance_after, :reference_type, :reference_id, :reference_key, :note, :created_by)'
        );
        $insertLedgerStmt->execute([
            ':user_id'        => $normalized['user_id'],
            ':entry_type'     => $normalized['entry_type'],
            ':points_delta'   => $normalized['points_delta'],
            ':balance_before' => $balanceBefore,
            ':balance_after'  => $balanceAfter,
            ':reference_type' => $normalized['reference_type'],
            ':reference_id'   => $normalized['reference_id'],
            ':reference_key'  => $normalized['reference_key'],
            ':note'           => $normalized['note'],
            ':created_by'     => $normalized['created_by'],
        ]);

        $ledgerId = (int) $pdo->lastInsertId();

        if ($startedLocalTx) {
            $pdo->commit();
        }

        return [
            'ledger_id'      => $ledgerId,
            'balance_before' => $balanceBefore,
            'points_delta'   => $normalized['points_delta'],
            'balance_after'  => $balanceAfter,
            'reference_key'  => $normalized['reference_key'],
        ];
    } catch (Throwable $e) {
        if ($startedLocalTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Compute loyalty tier and progress metrics from cumulative lifetime points.
 *
 * @return array{
 *   tier:string,
 *   badge_color:string,
 *   next_tier:?string,
 *   points_to_next:int,
 *   progress_percent:int
 * }
 */
function ledger_compute_tier(int $lifetimePoints): array
{
    $pts = max(0, $lifetimePoints);

    $tiers = [
        ['name' => 'Bronze',   'min' => 0,    'next_min' => 500,  'next' => 'Silver',   'color' => '#CD7F32'],
        ['name' => 'Silver',   'min' => 500,  'next_min' => 1500, 'next' => 'Gold',     'color' => '#64748B'],
        ['name' => 'Gold',     'min' => 1500, 'next_min' => 5000, 'next' => 'Platinum', 'color' => '#F59E0B'],
        ['name' => 'Platinum', 'min' => 5000, 'next_min' => null, 'next' => null,       'color' => '#7C3AED'],
    ];

    foreach ($tiers as $t) {
        if ($t['next_min'] === null || $pts < $t['next_min']) {
            if ($t['next_min'] === null) {
                return [
                    'tier'             => $t['name'],
                    'badge_color'      => $t['color'],
                    'next_tier'        => null,
                    'points_to_next'   => 0,
                    'progress_percent' => 100,
                ];
            }

            $span = $t['next_min'] - $t['min'];
            $earnedInTier = $pts - $t['min'];
            $progress = (int) min(100, max(0, (int) floor(($earnedInTier / $span) * 100)));

            return [
                'tier'             => $t['name'],
                'badge_color'      => $t['color'],
                'next_tier'        => $t['next'],
                'points_to_next'   => $t['next_min'] - $pts,
                'progress_percent' => $progress,
            ];
        }
    }

    return [
        'tier'             => 'Bronze',
        'badge_color'      => '#CD7F32',
        'next_tier'        => 'Silver',
        'points_to_next'   => 500,
        'progress_percent' => 0,
    ];
}
