<?php

declare(strict_types=1);

/**
 * Admin Reports & Business Analytics Service (Task 14)
 *
 * Security & Accuracy Guarantees:
 * - Strictly read-only analytics over existing database tables (no fabricated metrics).
 * - Clearly distinguishes verified purchase claims and customer-declared purchase amounts
 *   from audited monetary revenue (no POS/invoice revenue table exists in schema).
 * - Uses PDO prepared statements exclusively and reuses catalog_csv_safe_cell() for CSV exports.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_catalog_service.php';

/**
 * Validate and normalize report filter inputs.
 *
 * @param array<string, mixed> $input
 * @return array{
 *   valid:bool,
 *   errors:array<string,string>,
 *   filters:array{
 *     start_date:string,
 *     end_date:string,
 *     product_id:int,
 *     claim_status:string,
 *     redemption_status:string
 *   }
 * }
 */
function admin_reports_validate_filters(array $input): array
{
    $defaultStart = date('Y-m-d', strtotime('-90 days'));
    $defaultEnd   = date('Y-m-d');

    $startDate        = trim((string) ($input['start_date'] ?? $defaultStart));
    $endDate          = trim((string) ($input['end_date'] ?? $defaultEnd));
    $productId        = max(0, (int) ($input['product_id'] ?? 0));
    $claimStatus      = trim((string) ($input['claim_status'] ?? 'all'));
    $redemptionStatus = trim((string) ($input['redemption_status'] ?? 'all'));

    $errors = [];

    $isValidDate = static function (string $d): bool {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            return false;
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $d);
        return $dt !== false && $dt->format('Y-m-d') === $d;
    };

    if (!$isValidDate($startDate)) {
        $errors['start_date'] = 'Invalid start date format (expected YYYY-MM-DD).';
        $startDate = $defaultStart;
    }

    if (!$isValidDate($endDate)) {
        $errors['end_date'] = 'Invalid end date format (expected YYYY-MM-DD).';
        $endDate = $defaultEnd;
    }

    if ($errors === [] && $startDate > $endDate) {
        $errors['date_range'] = 'Start date cannot be later than end date.';
    }

    if (!in_array($claimStatus, ['all', 'approved', 'pending_review', 'rejected'], true)) {
        $errors['claim_status'] = 'Invalid claim status filter.';
        $claimStatus = 'all';
    }

    if (!in_array($redemptionStatus, ['all', 'pending', 'approved', 'dispatched', 'completed', 'rejected'], true)) {
        $errors['redemption_status'] = 'Invalid redemption status filter.';
        $redemptionStatus = 'all';
    }

    return [
        'valid'   => $errors === [],
        'errors'  => $errors,
        'filters' => [
            'start_date'        => $startDate,
            'end_date'          => $endDate,
            'product_id'        => $productId,
            'claim_status'      => $claimStatus,
            'redemption_status' => $redemptionStatus,
        ],
    ];
}

/**
 * Fetch summary KPI metrics for the selected filters.
 *
 * @param array{start_date:string,end_date:string,product_id:int,claim_status:string,redemption_status:string} $filters
 * @return array<string, int|float>
 */
function admin_reports_get_summary(PDO $pdo, array $filters): array
{
    $startDt = $filters['start_date'] . ' 00:00:00';
    $endDt   = $filters['end_date'] . ' 23:59:59';

    // 1. Purchase Claims & Customer-Declared Purchase Value
    $claimWhere  = ['pc.created_at BETWEEN :start_dt AND :end_dt'];
    $claimParams = [':start_dt' => $startDt, ':end_dt' => $endDt];

    if ($filters['product_id'] > 0) {
        $claimWhere[]         = 'pc.product_id = :pid';
        $claimParams[':pid']  = $filters['product_id'];
    }
    if ($filters['claim_status'] !== 'all') {
        $claimWhere[]           = 'pc.verification_status = :cstatus';
        $claimParams[':cstatus'] = $filters['claim_status'];
    }

    $claimSql = 'SELECT
                    COUNT(*) AS total_claims,
                    COALESCE(SUM(CASE WHEN pc.verification_status = \'approved\' THEN 1 ELSE 0 END), 0) AS approved_claims,
                    COALESCE(SUM(CASE WHEN pc.verification_status = \'pending_review\' THEN 1 ELSE 0 END), 0) AS pending_claims,
                    COALESCE(SUM(CASE WHEN pc.verification_status = \'rejected\' THEN 1 ELSE 0 END), 0) AS rejected_claims,
                    COALESCE(SUM(CASE WHEN pc.verification_status = \'approved\' THEN COALESCE(pc.declared_purchase_amount, 0) ELSE 0 END), 0) AS declared_approved_amount
                 FROM purchase_claims pc
                 WHERE ' . implode(' AND ', $claimWhere);
    $cStmt = $pdo->prepare($claimSql);
    $cStmt->execute($claimParams);
    $claimRow = $cStmt->fetch() ?: [];

    // 2. Customer Registrations & Status Counts
    $custRangeStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM users WHERE role = 'customer' AND created_at BETWEEN :start_dt AND :end_dt"
    );
    $custRangeStmt->execute([':start_dt' => $startDt, ':end_dt' => $endDt]);
    $newCustomers = (int) $custRangeStmt->fetchColumn();

    $custTotalsStmt = $pdo->query(
        "SELECT
            COUNT(*) AS total_customers,
            COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active_customers,
            COALESCE(SUM(CASE WHEN status = 'suspended' THEN 1 ELSE 0 END), 0) AS suspended_customers
         FROM users
         WHERE role = 'customer'"
    );
    $custTotals = $custTotalsStmt->fetch() ?: [];

    // 3. Loyalty Points Earned & Redeemed
    $ptsStmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN entry_type IN ('earn_purchase', 'admin_credit') THEN points_delta ELSE 0 END), 0) AS points_earned,
            COALESCE(SUM(CASE WHEN entry_type = 'redeem_reward' THEN ABS(points_delta) ELSE 0 END), 0) AS points_redeemed,
            COALESCE(SUM(CASE WHEN entry_type = 'refund_redemption' THEN points_delta ELSE 0 END), 0) AS points_refunded
         FROM points_ledger
         WHERE created_at BETWEEN :start_dt AND :end_dt"
    );
    $ptsStmt->execute([':start_dt' => $startDt, ':end_dt' => $endDt]);
    $ptsRow = $ptsStmt->fetch() ?: [];

    // 4. Reward Redemptions
    $redWhere  = ['r.created_at BETWEEN :start_dt AND :end_dt'];
    $redParams = [':start_dt' => $startDt, ':end_dt' => $endDt];
    if ($filters['redemption_status'] !== 'all') {
        $redWhere[]            = 'r.status = :rstatus';
        $redParams[':rstatus'] = $filters['redemption_status'];
    }

    $redSql = 'SELECT
                  COUNT(*) AS total_redemptions,
                  COALESCE(SUM(CASE WHEN r.status = \'pending\' THEN 1 ELSE 0 END), 0) AS pending_redemptions,
                  COALESCE(SUM(CASE WHEN r.status = \'approved\' THEN 1 ELSE 0 END), 0) AS approved_redemptions,
                  COALESCE(SUM(CASE WHEN r.status = \'dispatched\' THEN 1 ELSE 0 END), 0) AS dispatched_redemptions,
                  COALESCE(SUM(CASE WHEN r.status = \'completed\' THEN 1 ELSE 0 END), 0) AS completed_redemptions,
                  COALESCE(SUM(CASE WHEN r.status = \'rejected\' THEN 1 ELSE 0 END), 0) AS rejected_redemptions,
                  COALESCE(SUM(CASE WHEN r.status IN (\'approved\', \'dispatched\', \'completed\') THEN r.points_spent ELSE 0 END), 0) AS redemption_points_spent
               FROM redemptions r
               WHERE ' . implode(' AND ', $redWhere);
    $rStmt = $pdo->prepare($redSql);
    $rStmt->execute($redParams);
    $redRow = $rStmt->fetch() ?: [];

    return [
        'total_claims'             => (int) ($claimRow['total_claims'] ?? 0),
        'approved_claims'          => (int) ($claimRow['approved_claims'] ?? 0),
        'pending_claims'           => (int) ($claimRow['pending_claims'] ?? 0),
        'rejected_claims'          => (int) ($claimRow['rejected_claims'] ?? 0),
        'declared_approved_amount' => round((float) ($claimRow['declared_approved_amount'] ?? 0), 2),
        'new_customers_in_range'   => $newCustomers,
        'total_customers'          => (int) ($custTotals['total_customers'] ?? 0),
        'active_customers'         => (int) ($custTotals['active_customers'] ?? 0),
        'suspended_customers'      => (int) ($custTotals['suspended_customers'] ?? 0),
        'points_earned'            => (int) ($ptsRow['points_earned'] ?? 0),
        'points_redeemed'          => (int) ($ptsRow['points_redeemed'] ?? 0),
        'points_refunded'          => (int) ($ptsRow['points_refunded'] ?? 0),
        'total_redemptions'        => (int) ($redRow['total_redemptions'] ?? 0),
        'pending_redemptions'      => (int) ($redRow['pending_redemptions'] ?? 0),
        'approved_redemptions'     => (int) ($redRow['approved_redemptions'] ?? 0),
        'dispatched_redemptions'   => (int) ($redRow['dispatched_redemptions'] ?? 0),
        'completed_redemptions'    => (int) ($redRow['completed_redemptions'] ?? 0),
        'rejected_redemptions'     => (int) ($redRow['rejected_redemptions'] ?? 0),
        'redemption_points_spent'  => (int) ($redRow['redemption_points_spent'] ?? 0),
    ];
}

/**
 * Fetch daily claims & points trend series for Chart.js.
 *
 * @param array{start_date:string,end_date:string,product_id:int,claim_status:string,redemption_status:string} $filters
 * @return array{labels:array<int,string>,approved_claims:array<int,int>,points_earned:array<int,int>,points_redeemed:array<int,int>}
 */
function admin_reports_get_daily_trends(PDO $pdo, array $filters): array
{
    $startDt = $filters['start_date'] . ' 00:00:00';
    $endDt   = $filters['end_date'] . ' 23:59:59';

    $claimWhere  = ['pc.created_at BETWEEN :start_dt AND :end_dt'];
    $claimParams = [':start_dt' => $startDt, ':end_dt' => $endDt];
    if ($filters['product_id'] > 0) {
        $claimWhere[]        = 'pc.product_id = :pid';
        $claimParams[':pid'] = $filters['product_id'];
    }
    if ($filters['claim_status'] !== 'all') {
        $claimWhere[]            = 'pc.verification_status = :cstatus';
        $claimParams[':cstatus'] = $filters['claim_status'];
    }

    $cStmt = $pdo->prepare(
        'SELECT DATE(pc.created_at) AS day_key,
                COALESCE(SUM(CASE WHEN pc.verification_status = \'approved\' THEN 1 ELSE 0 END), 0) AS approved_cnt
         FROM purchase_claims pc
         WHERE ' . implode(' AND ', $claimWhere) . '
         GROUP BY DATE(pc.created_at)
         ORDER BY day_key ASC'
    );
    $cStmt->execute($claimParams);
    $claimMap = [];
    foreach ($cStmt->fetchAll() as $r) {
        $claimMap[(string) $r['day_key']] = (int) $r['approved_cnt'];
    }

    $pStmt = $pdo->prepare(
        "SELECT DATE(created_at) AS day_key,
                COALESCE(SUM(CASE WHEN entry_type IN ('earn_purchase', 'admin_credit') THEN points_delta ELSE 0 END), 0) AS earned_pts,
                COALESCE(SUM(CASE WHEN entry_type = 'redeem_reward' THEN ABS(points_delta) ELSE 0 END), 0) AS redeemed_pts
         FROM points_ledger
         WHERE created_at BETWEEN :start_dt AND :end_dt
         GROUP BY DATE(created_at)
         ORDER BY day_key ASC"
    );
    $pStmt->execute([':start_dt' => $startDt, ':end_dt' => $endDt]);
    $ptsMap = [];
    foreach ($pStmt->fetchAll() as $r) {
        $ptsMap[(string) $r['day_key']] = [
            'earned'   => (int) $r['earned_pts'],
            'redeemed' => (int) $r['redeemed_pts'],
        ];
    }

    $allDays = array_values(array_unique(array_merge(array_keys($claimMap), array_keys($ptsMap))));
    sort($allDays);

    $approvedSeries = [];
    $earnedSeries   = [];
    $redeemedSeries = [];
    foreach ($allDays as $day) {
        $approvedSeries[] = $claimMap[$day] ?? 0;
        $earnedSeries[]   = $ptsMap[$day]['earned'] ?? 0;
        $redeemedSeries[] = $ptsMap[$day]['redeemed'] ?? 0;
    }

    return [
        'labels'          => $allDays,
        'approved_claims' => $approvedSeries,
        'points_earned'   => $earnedSeries,
        'points_redeemed' => $redeemedSeries,
    ];
}

/**
 * Product & box-code performance breakdown.
 *
 * @param array{start_date:string,end_date:string,product_id:int,claim_status:string,redemption_status:string} $filters
 * @return array<int, array<string, mixed>>
 */
function admin_reports_get_product_performance(PDO $pdo, array $filters): array
{
    $startDt = $filters['start_date'] . ' 00:00:00';
    $endDt   = $filters['end_date'] . ' 23:59:59';

    $prodWhere  = [];
    $params     = [':start_dt' => $startDt, ':end_dt' => $endDt];
    $claimExtra = '';

    if ($filters['product_id'] > 0) {
        $prodWhere[]    = 'p.id = :pid';
        $params[':pid'] = $filters['product_id'];
    }
    if ($filters['claim_status'] !== 'all') {
        $claimExtra          = ' AND pc.verification_status = :cstatus';
        $params[':cstatus']  = $filters['claim_status'];
    }

    $whereSql = $prodWhere !== [] ? 'WHERE ' . implode(' AND ', $prodWhere) : '';

    $sql = "SELECT
                p.id,
                p.sku,
                p.name,
                p.category,
                p.is_active,
                COALESCE(code_stats.total_codes, 0) AS total_codes,
                COALESCE(code_stats.claimed_codes, 0) AS claimed_codes,
                COALESCE(claim_stats.claims_count, 0) AS claims_count,
                COALESCE(claim_stats.approved_claims, 0) AS approved_claims,
                COALESCE(claim_stats.declared_amount, 0) AS declared_amount
            FROM products p
            LEFT JOIN (
                SELECT b.product_id,
                       COUNT(*) AS total_codes,
                       SUM(CASE WHEN pcode.status = 'claimed' THEN 1 ELSE 0 END) AS claimed_codes
                FROM product_codes pcode
                INNER JOIN batches b ON b.id = pcode.batch_id
                GROUP BY b.product_id
            ) code_stats ON code_stats.product_id = p.id
            LEFT JOIN (
                SELECT pc.product_id,
                       COUNT(*) AS claims_count,
                       SUM(CASE WHEN pc.verification_status = 'approved' THEN 1 ELSE 0 END) AS approved_claims,
                       SUM(CASE WHEN pc.verification_status = 'approved' THEN COALESCE(pc.declared_purchase_amount, 0) ELSE 0 END) AS declared_amount
                FROM purchase_claims pc
                WHERE pc.created_at BETWEEN :start_dt AND :end_dt{$claimExtra}
                GROUP BY pc.product_id
            ) claim_stats ON claim_stats.product_id = p.id
            {$whereSql}
            ORDER BY approved_claims DESC, claims_count DESC, p.name ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Reward redemption breakdown by reward item within the selected date & status filters.
 *
 * @param array{start_date:string,end_date:string,product_id:int,claim_status:string,redemption_status:string} $filters
 * @return array<int, array<string, mixed>>
 */
function admin_reports_get_redemption_breakdown(PDO $pdo, array $filters): array
{
    $startDt = $filters['start_date'] . ' 00:00:00';
    $endDt   = $filters['end_date'] . ' 23:59:59';

    $where  = ['r.created_at BETWEEN :start_dt AND :end_dt'];
    $params = [':start_dt' => $startDt, ':end_dt' => $endDt];

    if ($filters['redemption_status'] !== 'all') {
        $where[]            = 'r.status = :rstatus';
        $params[':rstatus'] = $filters['redemption_status'];
    }

    $sql = 'SELECT
                rw.id AS reward_id,
                rw.title AS reward_title,
                rw.category,
                COUNT(r.id) AS request_count,
                COALESCE(SUM(r.quantity), 0) AS total_units,
                COALESCE(SUM(CASE WHEN r.status IN (\'approved\', \'dispatched\', \'completed\') THEN r.points_spent ELSE 0 END), 0) AS points_spent,
                COALESCE(SUM(CASE WHEN r.status = \'pending\' THEN 1 ELSE 0 END), 0) AS pending_cnt,
                COALESCE(SUM(CASE WHEN r.status = \'approved\' THEN 1 ELSE 0 END), 0) AS approved_cnt,
                COALESCE(SUM(CASE WHEN r.status = \'dispatched\' THEN 1 ELSE 0 END), 0) AS dispatched_cnt,
                COALESCE(SUM(CASE WHEN r.status = \'completed\' THEN 1 ELSE 0 END), 0) AS completed_cnt,
                COALESCE(SUM(CASE WHEN r.status = \'rejected\' THEN 1 ELSE 0 END), 0) AS rejected_cnt
            FROM redemptions r
            INNER JOIN rewards rw ON rw.id = r.reward_id
            WHERE ' . implode(' AND ', $where) . '
            GROUP BY rw.id, rw.title, rw.category
            ORDER BY request_count DESC, rw.title ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Build a formula-injection-safe CSV export for the filtered report dataset and log an audit entry.
 *
 * @param array{start_date:string,end_date:string,product_id:int,claim_status:string,redemption_status:string} $filters
 * @return array{filename:string,rows:array<int, array<int, string>>}
 */
function admin_reports_build_csv(PDO $pdo, int $adminId, array $filters, string $dataset = 'claims'): array
{
    $startDt = $filters['start_date'] . ' 00:00:00';
    $endDt   = $filters['end_date'] . ' 23:59:59';

    if (!in_array($dataset, ['claims', 'products', 'redemptions'], true)) {
        $dataset = 'claims';
    }

    $rows = [];

    if ($dataset === 'products') {
        $rows[] = ['SKU', 'Product Name', 'Category', 'Active', 'Total Box Codes', 'Claimed Codes', 'Filtered Claims', 'Approved Claims', 'Declared Purchase Value (Not Audited Revenue)'];
        foreach (admin_reports_get_product_performance($pdo, $filters) as $p) {
            $rows[] = [
                catalog_csv_safe_cell((string) $p['sku']),
                catalog_csv_safe_cell((string) $p['name']),
                catalog_csv_safe_cell((string) $p['category']),
                (int) $p['is_active'] === 1 ? 'Yes' : 'No',
                (string) (int) $p['total_codes'],
                (string) (int) $p['claimed_codes'],
                (string) (int) $p['claims_count'],
                (string) (int) $p['approved_claims'],
                number_format((float) $p['declared_amount'], 2, '.', ''),
            ];
        }
    } elseif ($dataset === 'redemptions') {
        $rows[] = ['Redemption Ref', 'Customer Name', 'Reward Title', 'Quantity', 'Points Spent', 'Status', 'Created At'];
        $where  = ['r.created_at BETWEEN :start_dt AND :end_dt'];
        $params = [':start_dt' => $startDt, ':end_dt' => $endDt];
        if ($filters['redemption_status'] !== 'all') {
            $where[]            = 'r.status = :rstatus';
            $params[':rstatus'] = $filters['redemption_status'];
        }
        $stmt = $pdo->prepare(
            'SELECT r.redemption_ref, u.full_name AS customer_name, rw.title AS reward_title, r.quantity, r.points_spent, r.status, r.created_at
             FROM redemptions r
             INNER JOIN users u ON u.id = r.user_id
             INNER JOIN rewards rw ON rw.id = r.reward_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY r.created_at DESC, r.id DESC'
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            $rows[] = [
                catalog_csv_safe_cell((string) $r['redemption_ref']),
                catalog_csv_safe_cell((string) $r['customer_name']),
                catalog_csv_safe_cell((string) $r['reward_title']),
                (string) (int) $r['quantity'],
                (string) (int) $r['points_spent'],
                catalog_csv_safe_cell((string) $r['status']),
                catalog_csv_safe_cell((string) $r['created_at']),
            ];
        }
    } else {
        $rows[] = ['Claim ID', 'Customer Name', 'Product SKU', 'Product Name', 'Verification Status', 'Points Credited', 'Declared Purchase Value', 'Retailer', 'Submitted At'];
        $where  = ['pc.created_at BETWEEN :start_dt AND :end_dt'];
        $params = [':start_dt' => $startDt, ':end_dt' => $endDt];
        if ($filters['product_id'] > 0) {
            $where[]        = 'pc.product_id = :pid';
            $params[':pid'] = $filters['product_id'];
        }
        if ($filters['claim_status'] !== 'all') {
            $where[]            = 'pc.verification_status = :cstatus';
            $params[':cstatus'] = $filters['claim_status'];
        }
        $stmt = $pdo->prepare(
            'SELECT pc.id, u.full_name AS customer_name, p.sku, p.name AS product_name, pc.verification_status, pc.points_credited, pc.declared_purchase_amount, pc.retailer_name, pc.created_at
             FROM purchase_claims pc
             INNER JOIN users u ON u.id = pc.user_id
             INNER JOIN products p ON p.id = pc.product_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY pc.created_at DESC, pc.id DESC'
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $c) {
            $rows[] = [
                (string) (int) $c['id'],
                catalog_csv_safe_cell((string) $c['customer_name']),
                catalog_csv_safe_cell((string) $c['sku']),
                catalog_csv_safe_cell((string) $c['product_name']),
                catalog_csv_safe_cell((string) $c['verification_status']),
                (string) (int) $c['points_credited'],
                $c['declared_purchase_amount'] !== null ? number_format((float) $c['declared_purchase_amount'], 2, '.', '') : '0.00',
                catalog_csv_safe_cell((string) ($c['retailer_name'] ?? '')),
                catalog_csv_safe_cell((string) $c['created_at']),
            ];
        }
    }

    if ($adminId > 0) {
        catalog_log_audit(
            $pdo,
            $adminId,
            'export_report_csv',
            'report',
            0,
            sprintf('Exported %s report CSV (%s to %s).', $dataset, $filters['start_date'], $filters['end_date'])
        );
    }

    return [
        'filename' => sprintf('verobox-report-%s-%s-to-%s.csv', $dataset, $filters['start_date'], $filters['end_date']),
        'rows'     => $rows,
    ];
}
