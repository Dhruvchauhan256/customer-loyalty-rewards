<?php

declare(strict_types=1);

/**
 * Admin Dashboard Read-Only Data Service
 *
 * Queries only verified tables and columns from sql/schema.sql using
 * PDO prepared statements. Returns safe zero/empty defaults on empty tables.
 */

/**
 * Fetch summary KPI counts for the Admin Dashboard.
 *
 * @return array{
 *   total_customers:int,
 *   total_products:int,
 *   total_codes:int,
 *   pending_claims:int,
 *   approved_claims:int,
 *   total_redeemed_rewards:int
 * }
 */
function admin_dashboard_get_metrics(PDO $pdo): array
{
    $stmtCustomers = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role = :role');
    $stmtCustomers->execute([':role' => 'customer']);

    $stmtProducts = $pdo->prepare('SELECT COUNT(*) FROM products');
    $stmtProducts->execute();

    $stmtCodes = $pdo->prepare('SELECT COUNT(*) FROM product_codes');
    $stmtCodes->execute();

    $stmtPendingClaims = $pdo->prepare('SELECT COUNT(*) FROM purchase_claims WHERE verification_status = :status');
    $stmtPendingClaims->execute([':status' => 'pending_review']);

    $stmtApprovedClaims = $pdo->prepare('SELECT COUNT(*) FROM purchase_claims WHERE verification_status = :status');
    $stmtApprovedClaims->execute([':status' => 'approved']);

    $stmtRedeemed = $pdo->prepare(
        'SELECT COUNT(*) FROM redemptions WHERE status IN (:s1, :s2, :s3)'
    );
    $stmtRedeemed->execute([
        ':s1' => 'approved',
        ':s2' => 'dispatched',
        ':s3' => 'completed',
    ]);

    return [
        'total_customers'        => (int) $stmtCustomers->fetchColumn(),
        'total_products'         => (int) $stmtProducts->fetchColumn(),
        'total_codes'            => (int) $stmtCodes->fetchColumn(),
        'pending_claims'         => (int) $stmtPendingClaims->fetchColumn(),
        'approved_claims'        => (int) $stmtApprovedClaims->fetchColumn(),
        'total_redeemed_rewards' => (int) $stmtRedeemed->fetchColumn(),
    ];
}

/**
 * Fetch recent customer registrations and recent purchase claims.
 *
 * @return array{
 *   recent_customers:array<int, array<string, mixed>>,
 *   recent_claims:array<int, array<string, mixed>>
 * }
 */
function admin_dashboard_get_recent_activity(PDO $pdo): array
{
    $custStmt = $pdo->prepare(
        'SELECT id, full_name, email, status, created_at
         FROM users
         WHERE role = :role
         ORDER BY created_at DESC, id DESC
         LIMIT 5'
    );
    $custStmt->execute([':role' => 'customer']);
    $recentCustomers = $custStmt->fetchAll() ?: [];

    $claimStmt = $pdo->prepare(
        'SELECT pc.id,
                pc.points_awarded,
                pc.verification_status,
                pc.claim_source,
                pc.created_at,
                u.full_name AS customer_name,
                p.name AS product_name,
                p.sku
         FROM purchase_claims pc
         INNER JOIN users u ON u.id = pc.user_id
         INNER JOIN products p ON p.id = pc.product_id
         ORDER BY pc.created_at DESC, pc.id DESC
         LIMIT 6'
    );
    $claimStmt->execute();
    $recentClaims = $claimStmt->fetchAll() ?: [];

    return [
        'recent_customers' => $recentCustomers,
        'recent_claims'    => $recentClaims,
    ];
}

/**
 * Fetch real historical chart datasets from existing database records.
 *
 * @return array{
 *   claims_by_status:array{approved:int,pending_review:int,rejected:int},
 *   monthly_timeline:array{labels:array<int,string>,registrations:array<int,int>,claims:array<int,int>}
 * }
 */
function admin_dashboard_get_chart_data(PDO $pdo): array
{
    $statusCounts = [
        'approved'       => 0,
        'pending_review' => 0,
        'rejected'       => 0,
    ];

    $statusStmt = $pdo->prepare(
        'SELECT verification_status, COUNT(*) AS total
         FROM purchase_claims
         GROUP BY verification_status'
    );
    $statusStmt->execute();
    foreach ($statusStmt->fetchAll() as $row) {
        $key = (string) ($row['verification_status'] ?? '');
        if (array_key_exists($key, $statusCounts)) {
            $statusCounts[$key] = (int) $row['total'];
        }
    }

    $regMonthlyStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, COUNT(*) AS total
         FROM users
         WHERE role = :role
         GROUP BY ym
         ORDER BY ym ASC
         LIMIT 12"
    );
    $regMonthlyStmt->execute([':role' => 'customer']);
    $regMap = [];
    foreach ($regMonthlyStmt->fetchAll() as $row) {
        $regMap[(string) $row['ym']] = (int) $row['total'];
    }

    $claimMonthlyStmt = $pdo->prepare(
        "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, COUNT(*) AS total
         FROM purchase_claims
         GROUP BY ym
         ORDER BY ym ASC
         LIMIT 12"
    );
    $claimMonthlyStmt->execute();
    $claimMap = [];
    foreach ($claimMonthlyStmt->fetchAll() as $row) {
        $claimMap[(string) $row['ym']] = (int) $row['total'];
    }

    $allMonths = array_values(array_unique(array_merge(array_keys($regMap), array_keys($claimMap))));
    sort($allMonths);

    $labels = [];
    $registrations = [];
    $claims = [];

    foreach ($allMonths as $ym) {
        $dt = DateTimeImmutable::createFromFormat('Y-m', $ym);
        $labels[] = $dt ? $dt->format('M Y') : $ym;
        $registrations[] = $regMap[$ym] ?? 0;
        $claims[] = $claimMap[$ym] ?? 0;
    }

    return [
        'claims_by_status' => $statusCounts,
        'monthly_timeline' => [
            'labels'        => $labels,
            'registrations' => $registrations,
            'claims'        => $claims,
        ],
    ];
}
