<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/admin_reports_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$adminId = (int) auth_current_user_id();
$isPost  = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';

$filterSource = $isPost ? $_POST : $_GET;
$filterCheck  = admin_reports_validate_filters($filterSource);
$filters      = $filterCheck['filters'];
$filterErrors = $filterCheck['errors'];

$summary = [
    'total_claims'             => 0,
    'approved_claims'          => 0,
    'pending_claims'           => 0,
    'rejected_claims'          => 0,
    'declared_approved_amount' => 0.0,
    'new_customers_in_range'   => 0,
    'total_customers'          => 0,
    'active_customers'         => 0,
    'suspended_customers'      => 0,
    'points_earned'            => 0,
    'points_redeemed'          => 0,
    'points_refunded'          => 0,
    'total_redemptions'        => 0,
    'pending_redemptions'      => 0,
    'approved_redemptions'     => 0,
    'dispatched_redemptions'   => 0,
    'completed_redemptions'    => 0,
    'rejected_redemptions'     => 0,
    'redemption_points_spent'  => 0,
];
$trends            = ['labels' => [], 'approved_claims' => [], 'points_earned' => [], 'points_redeemed' => []];
$productRows       = [];
$redemptionRows    = [];
$productsDropdown  = [];
$dbError           = null;

try {
    $pdo = get_pdo();

    if ($isPost) {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'export_csv') {
            if (!$filterCheck['valid']) {
                flash_set('error', implode(' ', $filterErrors));
                header('Location: reports.php');
                exit;
            }

            $dataset = (string) ($_POST['dataset'] ?? 'claims');
            $export  = admin_reports_build_csv($pdo, $adminId, $filters, $dataset);

            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
            header('Cache-Control: no-store, no-cache, must-revalidate');

            $out = fopen('php://output', 'wb');
            if ($out !== false) {
                foreach ($export['rows'] as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }
            exit;
        }
    }

    $productsDropdown = $pdo->query('SELECT id, sku, name FROM products ORDER BY name ASC')->fetchAll();

    if ($filterCheck['valid']) {
        $summary        = admin_reports_get_summary($pdo, $filters);
        $trends         = admin_reports_get_daily_trends($pdo, $filters);
        $productRows    = admin_reports_get_product_performance($pdo, $filters);
        $redemptionRows = admin_reports_get_redemption_breakdown($pdo, $filters);
    }
} catch (Throwable $e) {
    error_log('[VeroBox Admin Reports Error] ' . $e->getMessage());
    $dbError = 'Unable to load analytics reports right now.';
}

$flashes   = flash_get_all();
$chartJson = json_encode($trends, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
if ($chartJson === false) {
    $chartJson = '{"labels":[],"approved_claims":[],"points_earned":[],"points_redeemed":[]}';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports &amp; Analytics — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/auth.css" rel="stylesheet">
    <link href="../assets/css/admin.css" rel="stylesheet">
</head>
<body class="vb-admin-body">
    <div class="vb-admin-wrapper">
        <aside class="vb-sidebar d-none d-lg-flex">
            <div class="vb-sidebar-brand d-flex align-items-center gap-3">
                <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                <div>
                    <div class="fw-bold text-white vb-brand-font">VeroBox Rewards</div>
                    <div class="small text-white-50">Factory Owner Console</div>
                </div>
            </div>
            <nav class="vb-sidebar-nav" aria-label="Admin Navigation">
                <div class="vb-nav-section-label">Overview &amp; Operations</div>
                <a href="dashboard.php" class="vb-nav-link"><span><i class="fa-solid fa-chart-pie me-2"></i>Dashboard</span></a>
                <a href="products.php" class="vb-nav-link"><span><i class="fa-solid fa-box me-2"></i>Products &amp; SKUs</span></a>
                <a href="batches.php" class="vb-nav-link"><span><i class="fa-solid fa-qrcode me-2"></i>Batches &amp; Box Codes</span></a>
                <a href="claims.php" class="vb-nav-link"><span><i class="fa-solid fa-receipt me-2"></i>Purchase Verification</span></a>
                <a href="rewards.php" class="vb-nav-link"><span><i class="fa-solid fa-gift me-2"></i>Reward Management</span></a>
                <a href="customers.php" class="vb-nav-link"><span><i class="fa-solid fa-users me-2"></i>Customers</span></a>
                <a href="notifications.php" class="vb-nav-link"><span><i class="fa-solid fa-bell me-2"></i>Notifications</span></a>
                <a href="reports.php" class="vb-nav-link active"><span><i class="fa-solid fa-chart-line me-2"></i>Reports &amp; Analytics</span></a>
                <a href="support.php" class="vb-nav-link"><span><i class="fa-solid fa-headset me-2"></i>Support Desk</span></a>
            </nav>
            <div class="vb-sidebar-footer">
                <form method="POST" action="../logout.php" class="m-0">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-outline-light btn-sm w-100"><i class="fa-solid fa-right-from-bracket me-2"></i>Logout</button>
                </form>
            </div>
        </aside>

        <div class="vb-main">
            <header class="vb-topbar d-flex align-items-center justify-content-between gap-3">
                <div>
                    <h1 class="h5 mb-0 fw-bold">Reports &amp; Business Analytics</h1>
                    <div class="small text-secondary">Verified purchase claims, loyalty points flow, product performance, and redemptions</div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <a href="dashboard.php" class="btn vb-btn-outline btn-sm">Dashboard</a>
                    <form method="POST" action="../logout.php" class="m-0">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-right-from-bracket me-1"></i>Logout</button>
                    </form>
                </div>
            </header>

            <main class="vb-content">
                <?php foreach ($flashes as $flash): ?>
                    <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : e($flash['type']) ?> alert-dismissible fade show">
                        <?= e($flash['message']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endforeach; ?>

                <?php if ($dbError !== null): ?>
                    <div class="alert alert-warning"><?= e($dbError) ?></div>
                <?php endif; ?>

                <?php if ($filterErrors !== []): ?>
                    <div class="alert alert-danger"><?= e(implode(' ', $filterErrors)) ?></div>
                <?php endif; ?>

                <div class="vb-panel-card mb-4">
                    <form method="GET" class="row g-2 align-items-end">
                        <div class="col-md-2">
                            <label for="start_date" class="form-label small fw-semibold mb-1">Start Date</label>
                            <input type="date" id="start_date" name="start_date" class="form-control form-control-sm" value="<?= e($filters['start_date']) ?>" required>
                        </div>
                        <div class="col-md-2">
                            <label for="end_date" class="form-label small fw-semibold mb-1">End Date</label>
                            <input type="date" id="end_date" name="end_date" class="form-control form-control-sm" value="<?= e($filters['end_date']) ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label for="product_id" class="form-label small fw-semibold mb-1">Product</label>
                            <select id="product_id" name="product_id" class="form-select form-select-sm">
                                <option value="0">All Products</option>
                                <?php foreach ($productsDropdown as $prod): ?>
                                    <option value="<?= e((string) $prod['id']) ?>" <?= $filters['product_id'] === (int) $prod['id'] ? 'selected' : '' ?>>
                                        <?= e((string) $prod['sku'] . ' — ' . (string) $prod['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label for="claim_status" class="form-label small fw-semibold mb-1">Claim Status</label>
                            <select id="claim_status" name="claim_status" class="form-select form-select-sm">
                                <option value="all" <?= $filters['claim_status'] === 'all' ? 'selected' : '' ?>>All</option>
                                <option value="approved" <?= $filters['claim_status'] === 'approved' ? 'selected' : '' ?>>Approved</option>
                                <option value="pending_review" <?= $filters['claim_status'] === 'pending_review' ? 'selected' : '' ?>>Pending Review</option>
                                <option value="rejected" <?= $filters['claim_status'] === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label for="redemption_status" class="form-label small fw-semibold mb-1">Redemption Status</label>
                            <select id="redemption_status" name="redemption_status" class="form-select form-select-sm">
                                <option value="all" <?= $filters['redemption_status'] === 'all' ? 'selected' : '' ?>>All</option>
                                <option value="pending" <?= $filters['redemption_status'] === 'pending' ? 'selected' : '' ?>>Pending</option>
                                <option value="approved" <?= $filters['redemption_status'] === 'approved' ? 'selected' : '' ?>>Approved</option>
                                <option value="dispatched" <?= $filters['redemption_status'] === 'dispatched' ? 'selected' : '' ?>>Dispatched</option>
                                <option value="completed" <?= $filters['redemption_status'] === 'completed' ? 'selected' : '' ?>>Completed</option>
                                <option value="rejected" <?= $filters['redemption_status'] === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                            </select>
                        </div>
                        <div class="col-md-1 d-grid">
                            <button type="submit" class="btn btn-sm btn-primary">Apply</button>
                        </div>
                    </form>

                    <div class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top align-items-center justify-content-between">
                        <span class="small text-secondary">
                            <i class="fa-solid fa-circle-info me-1"></i>
                            <strong>Accounting Note:</strong> Declared Purchase Value sums customer-entered receipt amounts on approved claims; VeroBox Rewards does not store audited POS/invoice revenue.
                        </span>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach (['claims' => 'Export Claims CSV', 'products' => 'Export Products CSV', 'redemptions' => 'Export Redemptions CSV'] as $ds => $label): ?>
                                <form method="POST" class="m-0">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="export_csv">
                                    <input type="hidden" name="dataset" value="<?= e($ds) ?>">
                                    <input type="hidden" name="start_date" value="<?= e($filters['start_date']) ?>">
                                    <input type="hidden" name="end_date" value="<?= e($filters['end_date']) ?>">
                                    <input type="hidden" name="product_id" value="<?= e((string) $filters['product_id']) ?>">
                                    <input type="hidden" name="claim_status" value="<?= e($filters['claim_status']) ?>">
                                    <input type="hidden" name="redemption_status" value="<?= e($filters['redemption_status']) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary">
                                        <i class="fa-solid fa-file-csv me-1"></i><?= e($label) ?>
                                    </button>
                                </form>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Summary KPI Cards -->
                <div class="row g-3 mb-4">
                    <div class="col-md-6 col-xl-3">
                        <div class="vb-panel-card h-100">
                            <div class="small text-secondary fw-semibold">Verified Purchase Claims</div>
                            <div class="h3 fw-bold mb-1"><?= e((string) $summary['approved_claims']) ?> <span class="fs-6 text-secondary fw-normal">/ <?= e((string) $summary['total_claims']) ?></span></div>
                            <div class="small text-secondary">Pending: <?= e((string) $summary['pending_claims']) ?> • Rejected: <?= e((string) $summary['rejected_claims']) ?></div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <div class="vb-panel-card h-100">
                            <div class="small text-secondary fw-semibold">Declared Purchase Value</div>
                            <div class="h3 fw-bold mb-1">₹<?= e(number_format((float) $summary['declared_approved_amount'], 2)) ?></div>
                            <div class="small text-secondary">Customer-declared on approved claims</div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <div class="vb-panel-card h-100">
                            <div class="small text-secondary fw-semibold">Customers (New in Range: <?= e((string) $summary['new_customers_in_range']) ?>)</div>
                            <div class="h3 fw-bold mb-1"><?= e((string) $summary['total_customers']) ?></div>
                            <div class="small text-secondary">Active: <?= e((string) $summary['active_customers']) ?> • Suspended: <?= e((string) $summary['suspended_customers']) ?></div>
                        </div>
                    </div>
                    <div class="col-md-6 col-xl-3">
                        <div class="vb-panel-card h-100">
                            <div class="small text-secondary fw-semibold">Loyalty Points &amp; Redemptions</div>
                            <div class="h3 fw-bold mb-1"><?= e((string) $summary['points_earned']) ?> <span class="fs-6 text-success fw-normal">earned</span></div>
                            <div class="small text-secondary">Redeemed: <?= e((string) $summary['points_redeemed']) ?> pts • Requests: <?= e((string) $summary['total_redemptions']) ?></div>
                        </div>
                    </div>
                </div>

                <!-- Trends Chart -->
                <div class="vb-panel-card mb-4">
                    <h2 class="h6 fw-bold mb-3">Daily Verified Claims &amp; Loyalty Points Flow</h2>
                    <?php if (empty($trends['labels'])): ?>
                        <div class="text-center py-4 text-secondary small">No claim or ledger activity matched the selected date range and filters.</div>
                    <?php else: ?>
                        <div style="height: 260px;">
                            <canvas id="reportsTrendChart"></canvas>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="row g-4">
                    <div class="col-lg-7">
                        <div class="vb-panel-card h-100">
                            <h2 class="h6 fw-bold mb-3">Product &amp; Box-Code Performance</h2>
                            <?php if (empty($productRows)): ?>
                                <p class="small text-secondary mb-0">No products matched the selected filter.</p>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead>
                                            <tr class="small text-secondary">
                                                <th>Product</th>
                                                <th class="text-end">Codes (Claimed/Total)</th>
                                                <th class="text-end">Approved Claims</th>
                                                <th class="text-end">Declared Value</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($productRows as $pr): ?>
                                                <tr>
                                                    <td class="small">
                                                        <div class="fw-semibold"><?= e((string) $pr['name']) ?></div>
                                                        <div class="text-secondary"><?= e((string) $pr['sku']) ?></div>
                                                    </td>
                                                    <td class="small text-end"><?= e((string) $pr['claimed_codes']) ?> / <?= e((string) $pr['total_codes']) ?></td>
                                                    <td class="small text-end fw-semibold"><?= e((string) $pr['approved_claims']) ?></td>
                                                    <td class="small text-end">₹<?= e(number_format((float) $pr['declared_amount'], 2)) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="col-lg-5">
                        <div class="vb-panel-card h-100">
                            <h2 class="h6 fw-bold mb-3">Reward Redemption Breakdown</h2>
                            <?php if (empty($redemptionRows)): ?>
                                <p class="small text-secondary mb-0">No reward redemptions matched the selected date range and status filter.</p>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead>
                                            <tr class="small text-secondary">
                                                <th>Reward</th>
                                                <th class="text-end">Requests</th>
                                                <th class="text-end">Fulfilled</th>
                                                <th class="text-end">Pts Spent</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($redemptionRows as $rr): ?>
                                                <tr>
                                                    <td class="small fw-semibold"><?= e((string) $rr['reward_title']) ?></td>
                                                    <td class="small text-end"><?= e((string) $rr['request_count']) ?></td>
                                                    <td class="small text-end"><?= e((string) ((int) $rr['approved_cnt'] + (int) $rr['dispatched_cnt'] + (int) $rr['completed_cnt'])) ?></td>
                                                    <td class="small text-end fw-semibold"><?= e((string) $rr['points_spent']) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/app.js"></script>
    <?php if (!empty($trends['labels'])): ?>
        <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
        <script>
            (function () {
                const payload = <?= $chartJson ?>;
                const ctx = document.getElementById('reportsTrendChart');
                if (!ctx || !payload.labels || payload.labels.length === 0) return;
                new Chart(ctx, {
                    type: 'bar',
                    data: {
                        labels: payload.labels,
                        datasets: [
                            { label: 'Points Earned', data: payload.points_earned, backgroundColor: 'rgba(16, 185, 129, 0.7)' },
                            { label: 'Points Redeemed', data: payload.points_redeemed, backgroundColor: 'rgba(79, 70, 229, 0.7)' }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        scales: { y: { beginAtZero: true } }
                    }
                });
            })();
        </script>
    <?php endif; ?>
</body>
</html>
