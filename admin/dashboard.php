<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/admin_dashboard_service.php';
require_once dirname(__DIR__) . '/includes/notification_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$user = auth_current_user();
$flashes = flash_get_all();

$dbError = null;
$metrics = [
    'total_customers'        => 0,
    'total_products'         => 0,
    'total_codes'            => 0,
    'pending_claims'         => 0,
    'approved_claims'        => 0,
    'total_redeemed_rewards' => 0,
];
$activity = [
    'recent_customers' => [],
    'recent_claims'    => [],
];
$chartData = [
    'claims_by_status' => ['approved' => 0, 'pending_review' => 0, 'rejected' => 0],
    'monthly_timeline' => ['labels' => [], 'registrations' => [], 'claims' => []],
];

$adminId = (int) auth_current_user_id();
$adminUnreadNotifCount = 0;
$adminPendingCounts = ['pending_claims_count' => 0, 'pending_redemptions_count' => 0, 'pending_total' => 0];

try {
    $pdo = get_pdo();
    $metrics   = admin_dashboard_get_metrics($pdo);
    $activity  = admin_dashboard_get_recent_activity($pdo);
    $chartData = admin_dashboard_get_chart_data($pdo);
    $adminPendingCounts    = notification_get_admin_pending_counts($pdo);
    $adminUnreadNotifCount = notification_get_unread_count($pdo, $adminId);
} catch (Throwable $e) {
    error_log('[VeroBox Admin Dashboard Error] ' . $e->getMessage());
    $dbError = 'Dashboard metrics are temporarily unavailable. Please verify your database connection.';
}

$totalClaimsForChart = $chartData['claims_by_status']['approved']
    + $chartData['claims_by_status']['pending_review']
    + $chartData['claims_by_status']['rejected'];
$hasTimelineData = count($chartData['monthly_timeline']['labels']) > 0;

$navItems = [
    ['label' => 'Dashboard',             'icon' => 'fa-chart-pie',        'active' => true,  'upcoming' => false, 'href' => 'dashboard.php'],
    ['label' => 'Customers',             'icon' => 'fa-users',            'active' => false, 'upcoming' => false, 'href' => 'customers.php'],
    ['label' => 'Products & Codes',      'icon' => 'fa-boxes-stacked',    'active' => false, 'upcoming' => false, 'href' => 'products.php'],
    ['label' => 'Purchase Verification', 'icon' => 'fa-receipt',          'active' => false, 'upcoming' => false, 'href' => 'claims.php'],
    ['label' => 'Reward Management',     'icon' => 'fa-gift',             'active' => false, 'upcoming' => false, 'href' => 'rewards.php'],
    ['label' => 'Notifications',         'icon' => 'fa-bell',             'active' => false, 'upcoming' => false, 'href' => 'notifications.php', 'badge' => max($adminUnreadNotifCount, $adminPendingCounts['pending_total'])],
    ['label' => 'Reports & Analytics',   'icon' => 'fa-chart-line',       'active' => false, 'upcoming' => false, 'href' => 'reports.php'],
    ['label' => 'Support Desk',          'icon' => 'fa-headset',          'active' => false, 'upcoming' => false, 'href' => 'support.php'],
    ['label' => 'Settings',              'icon' => 'fa-sliders',          'active' => false, 'upcoming' => true,  'href' => '#'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
        <!-- Desktop Sidebar -->
        <aside class="vb-sidebar d-none d-lg-flex">
            <div class="vb-sidebar-brand d-flex align-items-center gap-3">
                <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                <div>
                    <div class="fw-bold text-white vb-brand-font">VeroBox Rewards</div>
                    <div class="small text-white-50">Factory Owner Console</div>
                </div>
            </div>

            <nav class="vb-sidebar-nav" aria-label="Admin Navigation">
                <div class="vb-nav-section-label">Overview &amp; Modules</div>
                <?php foreach ($navItems as $item): ?>
                    <?php if ($item['upcoming']): ?>
                        <span class="vb-nav-link vb-nav-disabled" aria-disabled="true" title="Planned for upcoming task">
                            <span><i class="fa-solid <?= e($item['icon']) ?> me-2"></i><?= e($item['label']) ?></span>
                            <span class="vb-upcoming-pill">Soon</span>
                        </span>
                    <?php else: ?>
                        <a href="<?= e($item['href']) ?>" class="vb-nav-link <?= $item['active'] ? 'active' : '' ?> d-flex align-items-center justify-content-between">
                            <span><i class="fa-solid <?= e($item['icon']) ?> me-2"></i><?= e($item['label']) ?></span>
                            <?php if (!empty($item['badge']) && (int) $item['badge'] > 0): ?>
                                <span class="badge rounded-pill text-bg-warning text-dark"><?= e((string) $item['badge']) ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>

            <div class="vb-sidebar-footer">
                <form method="POST" action="../logout.php" class="m-0">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-outline-light btn-sm w-100">
                        <i class="fa-solid fa-right-from-bracket me-2"></i>Logout
                    </button>
                </form>
            </div>
        </aside>

        <!-- Mobile Offcanvas Sidebar -->
        <div class="offcanvas offcanvas-start vb-mobile-sidebar d-lg-none" tabindex="-1" id="adminMobileSidebar" aria-labelledby="adminMobileSidebarLabel">
            <div class="offcanvas-header border-bottom border-light border-opacity-10">
                <div class="d-flex align-items-center gap-2" id="adminMobileSidebarLabel">
                    <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                    <span class="fw-bold text-white vb-brand-font">VeroBox Rewards</span>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body d-flex flex-column justify-content-between">
                <nav class="vb-sidebar-nav p-0" aria-label="Mobile Admin Navigation">
                    <?php foreach ($navItems as $item): ?>
                        <?php if ($item['upcoming']): ?>
                            <span class="vb-nav-link vb-nav-disabled" aria-disabled="true">
                                <span><i class="fa-solid <?= e($item['icon']) ?> me-2"></i><?= e($item['label']) ?></span>
                                <span class="vb-upcoming-pill">Soon</span>
                            </span>
                        <?php else: ?>
                            <a href="<?= e($item['href']) ?>" class="vb-nav-link <?= $item['active'] ? 'active' : '' ?>">
                                <span><i class="fa-solid <?= e($item['icon']) ?> me-2"></i><?= e($item['label']) ?></span>
                            </a>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </nav>
                <form method="POST" action="../logout.php" class="pt-3 border-top border-light border-opacity-10">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-outline-light btn-sm w-100">
                        <i class="fa-solid fa-right-from-bracket me-2"></i>Logout
                    </button>
                </form>
            </div>
        </div>

        <!-- Main Workspace -->
        <div class="vb-main">
            <!-- Top Navigation Bar -->
            <header class="vb-topbar d-flex align-items-center justify-content-between gap-3">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn vb-btn-outline btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#adminMobileSidebar" aria-controls="adminMobileSidebar" aria-label="Open menu">
                        <i class="fa-solid fa-bars"></i>
                    </button>
                    <div>
                        <h1 class="h5 mb-0 fw-bold">Admin Dashboard</h1>
                        <div class="small text-secondary d-none d-sm-block">VeroBox Rewards — Loyalty Operations Overview</div>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-3">
                    <a href="notifications.php" class="btn btn-sm btn-outline-secondary position-relative" aria-label="Admin Notifications">
                        <i class="fa-solid fa-bell"></i>
                        <?php $adminBellBadge = max($adminUnreadNotifCount, $adminPendingCounts['pending_total']); ?>
                        <?php if ($adminBellBadge > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill text-bg-danger">
                                <?= e((string) $adminBellBadge) ?>
                            </span>
                        <?php endif; ?>
                    </a>
                    <div class="dropdown">
                        <button class="btn vb-btn-outline btn-sm dropdown-toggle d-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <span class="badge rounded-pill text-bg-primary">Admin</span>
                            <span class="d-none d-md-inline fw-semibold"><?= e($user['full_name'] ?? 'Administrator') ?></span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm border">
                            <li class="px-3 py-2 small">
                                <div class="fw-semibold"><?= e($user['full_name'] ?? 'Administrator') ?></div>
                                <div class="text-secondary"><?= e($user['email'] ?? '') ?></div>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <form method="POST" action="../logout.php" class="px-2 py-1 m-0">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="dropdown-item text-danger rounded">
                                        <i class="fa-solid fa-right-from-bracket me-2"></i>Sign Out
                                    </button>
                                </form>
                            </li>
                        </ul>
                    </div>

                    <form method="POST" action="../logout.php" class="m-0 d-none d-sm-block">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-danger">
                            <i class="fa-solid fa-right-from-bracket me-1"></i>Logout
                        </button>
                    </form>
                </div>
            </header>

            <!-- Dashboard Body -->
            <main class="vb-content">
                <?php foreach ($flashes as $flash): ?>
                    <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : e($flash['type']) ?> alert-dismissible fade show small" role="alert">
                        <?= e($flash['message']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endforeach; ?>

                <?php if ($dbError !== null): ?>
                    <div class="alert alert-warning small" role="alert">
                        <i class="fa-solid fa-triangle-exclamation me-2"></i><?= e($dbError) ?>
                    </div>
                <?php endif; ?>

                <!-- 6 KPI Summary Cards -->
                <div class="row g-3 mb-4">
                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Registered Customers</div>
                                <div class="vb-kpi-value"><?= e((string) $metrics['total_customers']) ?></div>
                                <div class="small text-secondary mt-1">All customer accounts</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(79, 70, 229, 0.12); color: #4F46E5;">
                                <i class="fa-solid fa-users"></i>
                            </span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Total Products</div>
                                <div class="vb-kpi-value"><?= e((string) $metrics['total_products']) ?></div>
                                <div class="small text-secondary mt-1">Boxed factory SKUs</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(124, 58, 237, 0.12); color: #7C3AED;">
                                <i class="fa-solid fa-box"></i>
                            </span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Generated Box Codes</div>
                                <div class="vb-kpi-value"><?= e((string) $metrics['total_codes']) ?></div>
                                <div class="small text-secondary mt-1">Issued across batches</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(6, 182, 212, 0.14); color: #0891B2;">
                                <i class="fa-solid fa-qrcode"></i>
                            </span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Pending Purchase Claims</div>
                                <div class="vb-kpi-value"><?= e((string) $metrics['pending_claims']) ?></div>
                                <div class="small text-warning-emphasis mt-1">Awaiting admin review</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(245, 158, 11, 0.15); color: #D97706;">
                                <i class="fa-solid fa-hourglass-half"></i>
                            </span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Approved Purchase Claims</div>
                                <div class="vb-kpi-value"><?= e((string) $metrics['approved_claims']) ?></div>
                                <div class="small text-success mt-1">Verified purchases</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(16, 185, 129, 0.14); color: #059669;">
                                <i class="fa-solid fa-circle-check"></i>
                            </span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Redeemed Rewards</div>
                                <div class="vb-kpi-value"><?= e((string) $metrics['total_redeemed_rewards']) ?></div>
                                <div class="small text-secondary mt-1">Approved or fulfilled</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(79, 70, 229, 0.12); color: #4F46E5;">
                                <i class="fa-solid fa-gift"></i>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Charts Row -->
                <div class="row g-3 mb-4">
                    <div class="col-12 col-lg-7">
                        <div class="vb-panel-card p-3 p-md-4 h-100">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <div>
                                    <h2 class="h6 fw-bold mb-0">Registrations &amp; Claims Over Time</h2>
                                    <div class="small text-secondary">Monthly historical activity from MySQL</div>
                                </div>
                            </div>
                            <?php if ($hasTimelineData): ?>
                                <div class="vb-chart-wrap">
                                    <canvas id="monthlyActivityChart"></canvas>
                                </div>
                            <?php else: ?>
                                <div class="text-center text-secondary py-5 small">
                                    <i class="fa-regular fa-chart-bar fa-2x mb-2 opacity-50 d-block"></i>
                                    No historical registrations or claims recorded yet.
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="col-12 col-lg-5">
                        <div class="vb-panel-card p-3 p-md-4 h-100">
                            <div class="mb-3">
                                <h2 class="h6 fw-bold mb-0">Purchase Claims Overview</h2>
                                <div class="small text-secondary">Approved vs. pending review vs. rejected</div>
                            </div>
                            <?php if ($totalClaimsForChart > 0): ?>
                                <div class="vb-chart-wrap">
                                    <canvas id="claimsStatusChart"></canvas>
                                </div>
                            <?php else: ?>
                                <div class="text-center text-secondary py-5 small">
                                    <i class="fa-solid fa-chart-pie fa-2x mb-2 opacity-50 d-block"></i>
                                    No purchase claims submitted yet.
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Recent Activity Row -->
                <div class="row g-3">
                    <div class="col-12 col-xl-7">
                        <div class="vb-panel-card p-3 p-md-4 h-100">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">Recent Purchase Claims</h2>
                                <span class="badge text-bg-light border text-secondary">Latest 6</span>
                            </div>

                            <?php if (count($activity['recent_claims']) === 0): ?>
                                <div class="text-center text-secondary py-4 small">
                                    No purchase claims found in the database.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0 small">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Customer</th>
                                                <th>Product</th>
                                                <th class="text-end">Points</th>
                                                <th>Status</th>
                                                <th>Submitted</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($activity['recent_claims'] as $claim): ?>
                                                <?php
                                                $st = (string) ($claim['verification_status'] ?? 'pending_review');
                                                $pillClass = match ($st) {
                                                    'approved' => 'vb-status-approved',
                                                    'rejected' => 'vb-status-rejected',
                                                    default    => 'vb-status-pending',
                                                };
                                                ?>
                                                <tr>
                                                    <td class="fw-semibold"><?= e($claim['customer_name'] ?? '') ?></td>
                                                    <td>
                                                        <div><?= e($claim['product_name'] ?? '') ?></div>
                                                        <div class="text-secondary" style="font-size: 0.75rem;"><?= e($claim['sku'] ?? '') ?></div>
                                                    </td>
                                                    <td class="text-end fw-semibold"><?= e((string) ($claim['points_awarded'] ?? 0)) ?></td>
                                                    <td><span class="vb-status-pill <?= $pillClass ?>"><?= e(str_replace('_', ' ', $st)) ?></span></td>
                                                    <td class="text-secondary"><?= e((string) ($claim['created_at'] ?? '')) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="col-12 col-xl-5">
                        <div class="vb-panel-card p-3 p-md-4 h-100">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">Recent Customer Registrations</h2>
                                <span class="badge text-bg-light border text-secondary">Latest 5</span>
                            </div>

                            <?php if (count($activity['recent_customers']) === 0): ?>
                                <div class="text-center text-secondary py-4 small">
                                    No customer registrations found in the database.
                                </div>
                            <?php else: ?>
                                <div class="list-group list-group-flush">
                                    <?php foreach ($activity['recent_customers'] as $cust): ?>
                                        <?php
                                        $custStatus = (string) ($cust['status'] ?? 'active');
                                        $custPill = $custStatus === 'active' ? 'vb-status-approved' : 'vb-status-suspended';
                                        ?>
                                        <div class="list-group-item px-0 d-flex justify-content-between align-items-center gap-2">
                                            <div class="min-w-0">
                                                <div class="fw-semibold small text-truncate"><?= e($cust['full_name'] ?? '') ?></div>
                                                <div class="text-secondary text-truncate" style="font-size: 0.78rem;"><?= e($cust['email'] ?? '') ?></div>
                                                <div class="text-secondary" style="font-size: 0.72rem;">Joined <?= e((string) ($cust['created_at'] ?? '')) ?></div>
                                            </div>
                                            <span class="vb-status-pill <?= $custPill ?>"><?= e($custStatus) ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script type="application/json" id="adminChartData"><?= json_encode($chartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/app.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
    <script src="../assets/js/admin_dashboard.js"></script>
</body>
</html>
