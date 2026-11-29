<?php

declare(strict_types=1);

/**
 * Customer Dashboard Read-Only Data Service
 *
 * Security & Isolation Guarantees:
 * - Every customer-specific query is strictly scoped to the verified session $customerId.
 * - Never selects password_hash or code_encrypted.
 * - Uses PDO prepared statements exclusively.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ledger_helper.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'points_service.php';

/**
 * Fetch safe, read-only profile fields for the authenticated customer.
 *
 * @return array<string, mixed>|null
 */
function customer_dashboard_get_profile(PDO $pdo, int $customerId): ?array
{
    if ($customerId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare(
        "SELECT id, full_name, email, phone, points_balance, lifetime_points, status, last_login_at, created_at
         FROM users
         WHERE id = :id AND role = 'customer'
         LIMIT 1"
    );
    $stmt->execute([':id' => $customerId]);
    $row = $stmt->fetch();

    return $row !== false ? $row : null;
}

/**
 * Fetch summary counts and loyalty points overview for the authenticated customer.
 *
 * @param array<string, mixed>|null $profile
 * @return array{
 *   registered_products:int,
 *   total_claims:int,
 *   pending_claims:int,
 *   approved_claims:int,
 *   rejected_claims:int,
 *   available_points:int,
 *   lifetime_points:int,
 *   total_earned_points:int,
 *   total_redeemed_points:int,
 *   redeemed_rewards:int,
 *   tier:array<string, mixed>
 * }
 */
function customer_dashboard_get_summary(PDO $pdo, int $customerId, ?array $profile = null): array
{
    $prof = $profile ?? customer_dashboard_get_profile($pdo, $customerId);
    $availablePoints = $prof !== null ? (int) ($prof['points_balance'] ?? 0) : 0;
    $lifetimePoints  = $prof !== null ? (int) ($prof['lifetime_points'] ?? 0) : 0;

    $prodStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM product_codes WHERE claimed_by = :user_id AND status = 'claimed'"
    );
    $prodStmt->execute([':user_id' => $customerId]);
    $registeredProducts = (int) $prodStmt->fetchColumn();

    $claimsStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_claims,
            COALESCE(SUM(CASE WHEN verification_status = 'pending_review' THEN 1 ELSE 0 END), 0) AS pending_claims,
            COALESCE(SUM(CASE WHEN verification_status = 'approved' THEN 1 ELSE 0 END), 0) AS approved_claims,
            COALESCE(SUM(CASE WHEN verification_status = 'rejected' THEN 1 ELSE 0 END), 0) AS rejected_claims
         FROM purchase_claims
         WHERE user_id = :user_id"
    );
    $claimsStmt->execute([':user_id' => $customerId]);
    $claimCounts = $claimsStmt->fetch() ?: [];

    $ledgerStmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN entry_type IN ('earn_purchase', 'admin_credit') THEN points_delta ELSE 0 END), 0) AS earned_pts,
            COALESCE(SUM(CASE WHEN entry_type = 'redeem_reward' THEN ABS(points_delta) ELSE 0 END), 0) AS gross_redeemed,
            COALESCE(SUM(CASE WHEN entry_type = 'refund_redemption' THEN points_delta ELSE 0 END), 0) AS refunded_pts
         FROM points_ledger
         WHERE user_id = :user_id"
    );
    $ledgerStmt->execute([':user_id' => $customerId]);
    $ledgerAgg = $ledgerStmt->fetch() ?: [];

    $redeemedStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM redemptions WHERE user_id = :user_id AND status IN ('approved', 'dispatched', 'completed')"
    );
    $redeemedStmt->execute([':user_id' => $customerId]);
    $redeemedRewards = (int) $redeemedStmt->fetchColumn();

    $grossRedeemed = (int) ($ledgerAgg['gross_redeemed'] ?? 0);
    $refundedPts   = (int) ($ledgerAgg['refunded_pts'] ?? 0);

    return [
        'registered_products'   => $registeredProducts,
        'total_claims'          => (int) ($claimCounts['total_claims'] ?? 0),
        'pending_claims'        => (int) ($claimCounts['pending_claims'] ?? 0),
        'approved_claims'       => (int) ($claimCounts['approved_claims'] ?? 0),
        'rejected_claims'       => (int) ($claimCounts['rejected_claims'] ?? 0),
        'available_points'      => $availablePoints,
        'lifetime_points'       => $lifetimePoints,
        'total_earned_points'   => (int) ($ledgerAgg['earned_pts'] ?? 0),
        'total_redeemed_points' => max(0, $grossRedeemed - $refundedPts),
        'redeemed_rewards'      => $redeemedRewards,
        'tier'                  => ledger_compute_tier($lifetimePoints),
    ];
}

/**
 * Fetch the customer's registered/claimed boxed products (masked codes only).
 *
 * @return array<int, array<string, mixed>>
 */
function customer_dashboard_get_registered_products(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare(
        "SELECT pc.id AS claim_id,
                p.name AS product_name,
                p.sku,
                p.category,
                p.box_spec,
                pcode.code_last4,
                pcode.status AS code_status,
                pc.verification_status,
                pc.created_at AS registered_at
         FROM purchase_claims pc
         INNER JOIN product_codes pcode ON pcode.id = pc.code_id
         INNER JOIN products p ON p.id = pc.product_id
         WHERE pc.user_id = :user_id
         ORDER BY pc.created_at DESC, pc.id DESC
         LIMIT 8"
    );
    $stmt->execute([':user_id' => $customerId]);
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch the customer's recent purchase claims.
 *
 * @return array<int, array<string, mixed>>
 */
function customer_dashboard_get_claims(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare(
        "SELECT pc.id,
                pc.points_awarded,
                pc.verification_status,
                pc.retailer_name,
                pc.purchase_date,
                pc.claim_source,
                pc.review_notes,
                pc.created_at,
                p.name AS product_name,
                p.sku
         FROM purchase_claims pc
         INNER JOIN products p ON p.id = pc.product_id
         WHERE pc.user_id = :user_id
         ORDER BY pc.created_at DESC, pc.id DESC
         LIMIT 8"
    );
    $stmt->execute([':user_id' => $customerId]);
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch active reward catalog items (read-only).
 *
 * @return array<int, array<string, mixed>>
 */
function customer_dashboard_get_available_rewards(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        "SELECT id, title, category, description, monetary_value, points_cost, stock_quantity, image_url
         FROM rewards
         WHERE is_active = 1
         ORDER BY points_cost ASC, id ASC
         LIMIT 12"
    );
    $stmt->execute();
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch the authenticated customer's reward redemption history.
 *
 * @return array<int, array<string, mixed>>
 */
function customer_dashboard_get_redemptions(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare(
        "SELECT r.id,
                r.redemption_ref,
                r.quantity,
                r.points_spent,
                r.status,
                r.admin_notes,
                r.created_at,
                rw.title AS reward_title,
                rw.category
         FROM redemptions r
         INNER JOIN rewards rw ON rw.id = r.reward_id
         WHERE r.user_id = :user_id
         ORDER BY r.created_at DESC, r.id DESC
         LIMIT 8"
    );
    $stmt->execute([':user_id' => $customerId]);
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch recent ledger transactions and build a chronological activity feed
 * strictly from real database records owned by $customerId.
 *
 * @return array<int, array{icon:string,color:string,title:string,detail:string,timestamp:string}>
 */
function customer_dashboard_get_recent_activity(PDO $pdo, int $customerId): array
{
    $events = [];

    $claimStmt = $pdo->prepare(
        "SELECT pc.id, pc.verification_status, pc.points_awarded, pc.created_at, pc.reviewed_at, p.name AS product_name
         FROM purchase_claims pc
         INNER JOIN products p ON p.id = pc.product_id
         WHERE pc.user_id = :user_id
         ORDER BY pc.created_at DESC
         LIMIT 5"
    );
    $claimStmt->execute([':user_id' => $customerId]);
    foreach ($claimStmt->fetchAll() as $c) {
        $status = (string) ($c['verification_status'] ?? 'pending_review');
        $events[] = [
            'icon'      => $status === 'approved' ? 'fa-circle-check' : ($status === 'rejected' ? 'fa-circle-xmark' : 'fa-hourglass-half'),
            'color'     => $status === 'approved' ? 'text-success' : ($status === 'rejected' ? 'text-danger' : 'text-warning'),
            'title'     => 'Box Claim #' . (int) $c['id'] . ' (' . str_replace('_', ' ', $status) . ')',
            'detail'    => (string) $c['product_name'] . ' — ' . (int) $c['points_awarded'] . ' pts',
            'timestamp' => (string) ($c['reviewed_at'] ?: $c['created_at']),
        ];
    }

    $redStmt = $pdo->prepare(
        "SELECT r.redemption_ref, r.status, r.points_spent, r.created_at, rw.title AS reward_title
         FROM redemptions r
         INNER JOIN rewards rw ON rw.id = r.reward_id
         WHERE r.user_id = :user_id
         ORDER BY r.created_at DESC
         LIMIT 5"
    );
    $redStmt->execute([':user_id' => $customerId]);
    foreach ($redStmt->fetchAll() as $r) {
        $events[] = [
            'icon'      => 'fa-gift',
            'color'     => 'text-primary',
            'title'     => 'Redemption ' . (string) $r['redemption_ref'] . ' (' . (string) $r['status'] . ')',
            'detail'    => (string) $r['reward_title'] . ' — ' . (int) $r['points_spent'] . ' pts',
            'timestamp' => (string) $r['created_at'],
        ];
    }

    usort($events, static fn(array $a, array $b): int => strcmp($b['timestamp'], $a['timestamp']));

    return array_slice($events, 0, 8);
}

/**
 * Fetch real points transaction history scoped strictly to $customerId.
 *
 * @return array<int, array<string, mixed>>
 */
function customer_dashboard_get_transactions(PDO $pdo, int $customerId, int $limit = 15): array
{
    return points_get_customer_transactions($pdo, $customerId, $limit);
}
