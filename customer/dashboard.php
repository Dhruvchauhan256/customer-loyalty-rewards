<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/customer_dashboard_service.php';
require_once dirname(__DIR__) . '/includes/notification_service.php';

app_send_security_headers();
auth_require_customer('../login.php');

$sessionUser = auth_current_user();
$customerId  = (int) auth_current_user_id();
$flashes     = flash_get_all();

$dbError = null;
$profile = null;
$summary = [
    'registered_products'   => 0,
    'total_claims'          => 0,
    'pending_claims'        => 0,
    'approved_claims'       => 0,
    'rejected_claims'       => 0,
    'available_points'      => 0,
    'lifetime_points'       => 0,
    'total_earned_points'   => 0,
    'total_redeemed_points' => 0,
    'redeemed_rewards'      => 0,
    'tier'                  => ledger_compute_tier(0),
];
$registeredProducts = [];
$claims             = [];
$availableRewards   = [];
$redemptions        = [];
$recentActivity     = [];
$transactions       = [];
$unreadNotifCount   = 0;

try {
    $pdo = get_pdo();
    $profile = customer_dashboard_get_profile($pdo, $customerId);
    $summary = customer_dashboard_get_summary($pdo, $customerId, $profile);
    $registeredProducts = customer_dashboard_get_registered_products($pdo, $customerId);
    $claims             = customer_dashboard_get_claims($pdo, $customerId);
    $availableRewards   = customer_dashboard_get_available_rewards($pdo);
    $redemptions        = customer_dashboard_get_redemptions($pdo, $customerId);
    $recentActivity     = customer_dashboard_get_recent_activity($pdo, $customerId);
    $transactions       = customer_dashboard_get_transactions($pdo, $customerId, 15);
    $unreadNotifCount   = notification_get_unread_count($pdo, $customerId);
} catch (Throwable $e) {
    error_log('[VeroBox Customer Dashboard Error] ' . $e->getMessage());
    $dbError = 'Some loyalty account details could not be loaded right now. Please try again later.';
}

$displayName = (string) ($profile['full_name'] ?? ($sessionUser['full_name'] ?? 'Customer'));
$displayEmail = (string) ($profile['email'] ?? ($sessionUser['email'] ?? ''));
$tier = $summary['tier'];

$navItems = [
    ['label' => 'Overview',           'icon' => 'fa-house',           'href' => '#overview',            'active' => true,  'upcoming' => false],
    ['label' => 'My Profile',         'icon' => 'fa-id-card',         'href' => 'profile.php',          'active' => false, 'upcoming' => false],
    ['label' => 'My Products',        'icon' => 'fa-box-open',        'href' => '#registered-products', 'active' => false, 'upcoming' => false],
    ['label' => 'Register Box Code',  'icon' => 'fa-qrcode',          'href' => 'claim.php',            'active' => false, 'upcoming' => false],
    ['label' => 'My Purchase Claims', 'icon' => 'fa-receipt',         'href' => '#purchase-claims',     'active' => false, 'upcoming' => false],
    ['label' => 'My Rewards',         'icon' => 'fa-gift',            'href' => 'rewards.php',          'active' => false, 'upcoming' => false],
    ['label' => 'Redemption History', 'icon' => 'fa-clock-rotate-left','href' => 'rewards.php#history', 'active' => false, 'upcoming' => false],
    ['label' => 'Notifications',      'icon' => 'fa-bell',            'href' => 'notifications.php',    'active' => false, 'upcoming' => false, 'badge' => $unreadNotifCount],
    ['label' => 'Help & Support',     'icon' => 'fa-circle-question', 'href' => 'support.php',          'active' => false, 'upcoming' => false],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Dashboard — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/auth.css" rel="stylesheet">
    <link href="../assets/css/admin.css" rel="stylesheet">
    <link href="../assets/css/customer.css" rel="stylesheet">
</head>
<body class="vb-admin-body">
    <div class="vb-admin-wrapper">
        <!-- Desktop Customer Sidebar -->
        <aside class="vb-sidebar d-none d-lg-flex">
            <div class="vb-sidebar-brand d-flex align-items-center gap-3">
                <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                <div>
                    <div class="fw-bold text-white vb-brand-font">VeroBox Rewards</div>
                    <div class="small text-white-50">Customer Loyalty Portal</div>
                </div>
            </div>

            <nav class="vb-sidebar-nav" aria-label="Customer Navigation">
                <div class="vb-nav-section-label">My Loyalty Account</div>
                <?php foreach ($navItems as $item): ?>
                    <?php if ($item['upcoming']): ?>
                        <span class="vb-nav-link vb-nav-disabled" aria-disabled="true" title="Upcoming module">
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
        <div class="offcanvas offcanvas-start vb-mobile-sidebar d-lg-none" tabindex="-1" id="customerMobileSidebar" aria-labelledby="customerMobileSidebarLabel">
            <div class="offcanvas-header border-bottom border-light border-opacity-10">
                <div class="d-flex align-items-center gap-2" id="customerMobileSidebarLabel">
                    <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                    <span class="fw-bold text-white vb-brand-font">VeroBox Rewards</span>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body d-flex flex-column justify-content-between">
                <nav class="vb-sidebar-nav p-0" aria-label="Mobile Customer Navigation">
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
                    <button class="btn vb-btn-outline btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#customerMobileSidebar" aria-controls="customerMobileSidebar" aria-label="Open menu">
                        <i class="fa-solid fa-bars"></i>
                    </button>
                    <div>
                        <h1 class="h5 mb-0 fw-bold">Welcome back, <?= e($displayName) ?></h1>
                        <div class="small text-secondary d-none d-sm-block">VeroBox Rewards — Your Loyalty &amp; Product Overview</div>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 gap-md-3">
                    <a href="notifications.php" class="btn btn-sm btn-outline-secondary position-relative" aria-label="Notifications">
                        <i class="fa-solid fa-bell"></i>
                        <?php if ($unreadNotifCount > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill text-bg-danger">
                                <?= e((string) $unreadNotifCount) ?>
                            </span>
                        <?php endif; ?>
                    </a>
                    <span class="badge rounded-pill px-3 py-2 d-none d-sm-inline-flex align-items-center gap-1" style="background: rgba(79, 70, 229, 0.12); color: #4F46E5;">
                        <i class="fa-solid fa-coins"></i> <?= e((string) $summary['available_points']) ?> pts
                    </span>

                    <div class="dropdown">
                        <button class="btn vb-btn-outline btn-sm dropdown-toggle d-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <span class="badge rounded-pill text-bg-success"><?= e($tier['tier']) ?></span>
                            <span class="d-none d-md-inline fw-semibold"><?= e($displayName) ?></span>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-sm border">
                            <li class="px-3 py-2 small">
                                <div class="fw-semibold"><?= e($displayName) ?></div>
                                <div class="text-secondary"><?= e($displayEmail) ?></div>
                            </li>
                            <li><a class="dropdown-item small" href="#profile"><i class="fa-regular fa-id-card me-2"></i>View Profile</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <form method="POST" action="../logout.php" class="px-2 py-1 m-0">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="dropdown-item text-danger rounded small">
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

            <main class="vb-content" id="overview">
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

                <!-- Loyalty Wallet Pass & Profile Row -->
                <div class="row g-3 mb-4">
                    <div class="col-12 col-lg-7">
                        <div class="vb-loyalty-pass h-100 d-flex flex-column justify-content-between">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                                <div>
                                    <div class="small text-white-50 text-uppercase fw-semibold">Available Loyalty Balance</div>
                                    <div class="vb-pass-balance mt-1"><?= e((string) $summary['available_points']) ?> <span class="fs-5 fw-semibold">pts</span></div>
                                </div>
                                <span class="vb-tier-badge">
                                    <i class="fa-solid fa-award"></i> <?= e($tier['tier']) ?> Tier
                                </span>
                            </div>

                            <div class="row g-2 mb-3 small">
                                <div class="col-4">
                                    <div class="text-white-50">Total Earned</div>
                                    <div class="fw-bold fs-6"><?= e((string) $summary['total_earned_points']) ?> pts</div>
                                </div>
                                <div class="col-4">
                                    <div class="text-white-50">Total Redeemed</div>
                                    <div class="fw-bold fs-6"><?= e((string) $summary['total_redeemed_points']) ?> pts</div>
                                </div>
                                <div class="col-4">
                                    <div class="text-white-50">Lifetime Score</div>
                                    <div class="fw-bold fs-6"><?= e((string) $summary['lifetime_points']) ?> pts</div>
                                </div>
                            </div>

                            <div>
                                <div class="d-flex justify-content-between small mb-1">
                                    <span>
                                        <?php if ($tier['next_tier'] !== null): ?>
                                            Progress to <?= e($tier['next_tier']) ?> (<?= e((string) $tier['points_to_next']) ?> pts away)
                                        <?php else: ?>
                                            Maximum Platinum Tier Achieved
                                        <?php endif; ?>
                                    </span>
                                    <span><?= e((string) $tier['progress_percent']) ?>%</span>
                                </div>
                                <div class="progress" style="height: 8px; background: rgba(255,255,255,0.2);">
                                    <div class="progress-bar bg-info" role="progressbar" style="width: <?= e((string) $tier['progress_percent']) ?>%;" aria-valuenow="<?= e((string) $tier['progress_percent']) ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                </div>
                                <div class="small text-white-50 mt-2">
                                    Points are credited from verified factory box purchases and tracked in your immutable points ledger.
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Read-Only Customer Profile Card -->
                    <div class="col-12 col-lg-5" id="profile">
                        <div class="vb-panel-card p-3 p-md-4 h-100">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0"><i class="fa-regular fa-id-card me-2 text-primary"></i>My Profile</h2>
                                <?php $acctStatus = (string) ($profile['status'] ?? 'active'); ?>
                                <span class="vb-status-pill <?= $acctStatus === 'active' ? 'vb-status-approved' : 'vb-status-suspended' ?>">
                                    <?= e(ucfirst($acctStatus)) ?>
                                </span>
                            </div>

                            <?php if ($profile === null): ?>
                                <p class="text-secondary small mb-0">Profile details are currently unavailable.</p>
                            <?php else: ?>
                                <dl class="row mb-0 small g-2">
                                    <dt class="col-4 text-secondary">Full Name</dt>
                                    <dd class="col-8 fw-semibold mb-1"><?= e($profile['full_name'] ?? '') ?></dd>

                                    <dt class="col-4 text-secondary">Email</dt>
                                    <dd class="col-8 text-break mb-1"><?= e($profile['email'] ?? '') ?></dd>

                                    <dt class="col-4 text-secondary">Mobile</dt>
                                    <dd class="col-8 mb-1"><?= e($profile['phone'] ?? 'Not provided') ?></dd>

                                    <dt class="col-4 text-secondary">Member Since</dt>
                                    <dd class="col-8 mb-0"><?= e((string) ($profile['created_at'] ?? '')) ?></dd>
                                </dl>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- 6 Customer Summary Cards -->
                <div class="row g-3 mb-4">
                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Registered Products</div>
                                <div class="vb-kpi-value"><?= e((string) $summary['registered_products']) ?></div>
                                <div class="small text-secondary mt-1">Claimed factory boxes</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(79, 70, 229, 0.12); color: #4F46E5;"><i class="fa-solid fa-box-open"></i></span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Submitted Purchase Claims</div>
                                <div class="vb-kpi-value"><?= e((string) $summary['total_claims']) ?></div>
                                <div class="small text-secondary mt-1">Total claims filed</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(6, 182, 212, 0.14); color: #0891B2;"><i class="fa-solid fa-file-invoice"></i></span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Pending Purchase Claims</div>
                                <div class="vb-kpi-value"><?= e((string) $summary['pending_claims']) ?></div>
                                <div class="small text-warning-emphasis mt-1">Under admin review</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(245, 158, 11, 0.15); color: #D97706;"><i class="fa-solid fa-hourglass-half"></i></span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Approved Purchase Claims</div>
                                <div class="vb-kpi-value"><?= e((string) $summary['approved_claims']) ?></div>
                                <div class="small text-success mt-1">Verified purchases</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(16, 185, 129, 0.14); color: #059669;"><i class="fa-solid fa-circle-check"></i></span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Available Loyalty Points</div>
                                <div class="vb-kpi-value"><?= e((string) $summary['available_points']) ?></div>
                                <div class="small text-secondary mt-1">Ready for redemption</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(124, 58, 237, 0.12); color: #7C3AED;"><i class="fa-solid fa-coins"></i></span>
                        </div>
                    </div>

                    <div class="col-12 col-sm-6 col-xl-4">
                        <div class="vb-kpi-card d-flex justify-content-between align-items-start">
                            <div>
                                <div class="text-secondary small fw-semibold mb-1">Redeemed Rewards</div>
                                <div class="vb-kpi-value"><?= e((string) $summary['redeemed_rewards']) ?></div>
                                <div class="small text-secondary mt-1">Approved or completed</div>
                            </div>
                            <span class="vb-kpi-icon" style="background: rgba(79, 70, 229, 0.12); color: #4F46E5;"><i class="fa-solid fa-gift"></i></span>
                        </div>
                    </div>
                </div>

                <!-- My Registered Products & Recent Activity -->
                <div class="row g-3 mb-4">
                    <div class="col-12 col-xl-7" id="registered-products">
                        <div class="vb-panel-card p-3 p-md-4 h-100">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">My Registered Products</h2>
                                <span class="badge text-bg-light border text-secondary">Your Box Claims</span>
                            </div>

                            <?php if (count($registeredProducts) === 0): ?>
                                <div class="text-center text-secondary py-4 small">
                                    You have not registered any boxed products yet.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0 small">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Product</th>
                                                <th>Box Code</th>
                                                <th>Registered</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($registeredProducts as $rp): ?>
                                                <?php
                                                $vStatus = (string) ($rp['verification_status'] ?? 'pending_review');
                                                $pillClass = match ($vStatus) {
                                                    'approved' => 'vb-status-approved',
                                                    'rejected' => 'vb-status-rejected',
                                                    default    => 'vb-status-pending',
                                                };
                                                $maskedCode = 'VBX-****-****-' . (string) ($rp['code_last4'] ?? '****');
                                                ?>
                                                <tr>
                                                    <td>
                                                        <div class="fw-semibold"><?= e($rp['product_name'] ?? '') ?></div>
                                                        <div class="text-secondary" style="font-size: 0.75rem;"><?= e($rp['category'] ?? '') ?> • <?= e($rp['sku'] ?? '') ?></div>
                                                    </td>
                                                    <td><span class="vb-code-masked"><?= e($maskedCode) ?></span></td>
                                                    <td class="text-secondary"><?= e((string) ($rp['registered_at'] ?? '')) ?></td>
                                                    <td><span class="vb-status-pill <?= $pillClass ?>"><?= e(ucwords(str_replace('_', ' ', $vStatus))) ?></span></td>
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
                                <h2 class="h6 fw-bold mb-0">Recent Activity</h2>
                                <span class="badge text-bg-light border text-secondary">Account Feed</span>
                            </div>

                            <?php if (count($recentActivity) === 0): ?>
                                <div class="text-center text-secondary py-4 small">
                                    No recent activity recorded on your account yet.
                                </div>
                            <?php else: ?>
                                <div class="list-group list-group-flush">
                                    <?php foreach ($recentActivity as $act): ?>
                                        <div class="list-group-item px-0 d-flex align-items-start gap-3">
                                            <span class="mt-1 <?= e($act['color']) ?>"><i class="fa-solid <?= e($act['icon']) ?>"></i></span>
                                            <div class="min-w-0">
                                                <div class="fw-semibold small"><?= e($act['title']) ?></div>
                                                <div class="text-secondary small"><?= e($act['detail']) ?></div>
                                                <div class="text-secondary" style="font-size: 0.74rem;"><?= e($act['timestamp']) ?></div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- My Purchase Claims -->
                <div class="vb-panel-card p-3 p-md-4 mb-4" id="purchase-claims">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h2 class="h6 fw-bold mb-0">My Purchase Claims</h2>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge text-bg-light border text-secondary">Latest <?= e((string) count($claims)) ?></span>
                            <a href="claim.php" class="btn vb-btn-primary btn-sm"><i class="fa-solid fa-plus me-1"></i>Submit Box Claim</a>
                        </div>
                    </div>

                    <?php if (count($claims) === 0): ?>
                        <div class="text-center text-secondary py-4 small">No purchase claims submitted yet.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 small">
                                <thead class="table-light">
                                    <tr>
                                        <th>Claim ID</th>
                                        <th>Product</th>
                                        <th>Purchase Date</th>
                                        <th>Submitted</th>
                                        <th class="text-end">Points</th>
                                        <th>Verification Status</th>
                                        <th>Admin Remarks</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($claims as $claim): ?>
                                        <?php
                                        $st = (string) ($claim['verification_status'] ?? 'pending_review');
                                        $pill = match ($st) {
                                            'approved' => 'vb-status-approved',
                                            'rejected' => 'vb-status-rejected',
                                            default    => 'vb-status-pending',
                                        };
                                        ?>
                                        <tr>
                                            <td class="fw-semibold">#<?= e((string) $claim['id']) ?></td>
                                            <td>
                                                <div class="fw-semibold"><?= e($claim['product_name'] ?? '') ?></div>
                                                <div class="text-secondary" style="font-size: 0.75rem;"><?= e($claim['sku'] ?? '') ?></div>
                                            </td>
                                            <td class="text-secondary"><?= e((string) ($claim['purchase_date'] ?? '—')) ?></td>
                                            <td class="text-secondary"><?= e((string) ($claim['created_at'] ?? '')) ?></td>
                                            <td class="text-end fw-semibold"><?= e((string) ($claim['points_awarded'] ?? 0)) ?></td>
                                            <td><span class="vb-status-pill <?= $pill ?>"><?= e(ucwords(str_replace('_', ' ', $st))) ?></span></td>
                                            <td class="text-secondary"><?= $claim['review_notes'] !== null && $claim['review_notes'] !== '' ? e($claim['review_notes']) : '—' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Available Rewards Catalog (Read-Only) -->
                <div class="vb-panel-card p-3 p-md-4 mb-4" id="available-rewards">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div>
                            <h2 class="h6 fw-bold mb-0">Available Rewards Catalog</h2>
                            <div class="small text-secondary">Read-only preview of rewards you can unlock with loyalty points</div>
                        </div>
                    </div>

                    <?php if (count($availableRewards) === 0): ?>
                        <div class="text-center text-secondary py-4 small">No active rewards are currently listed in the catalog.</div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($availableRewards as $reward): ?>
                                <?php
                                $cost = (int) ($reward['points_cost'] ?? 0);
                                $stock = (int) ($reward['stock_quantity'] ?? 0);
                                $canAfford = $summary['available_points'] >= $cost;
                                ?>
                                <div class="col-12 col-md-6 col-xl-4">
                                    <div class="vb-reward-card d-flex flex-column justify-content-between">
                                        <div>
                                            <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                                <span class="badge text-bg-light border text-primary text-capitalize"><?= e(str_replace('_', ' ', (string) ($reward['category'] ?? ''))) ?></span>
                                                <span class="fw-bold text-primary small"><?= e((string) $cost) ?> pts</span>
                                            </div>
                                            <h3 class="h6 fw-bold mb-1"><?= e($reward['title'] ?? '') ?></h3>
                                            <p class="text-secondary small mb-3"><?= e($reward['description'] ?? '') ?></p>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center pt-2 border-top small">
                                            <span class="<?= $stock > 0 ? 'text-success' : 'text-danger' ?> fw-medium">
                                                <?= $stock > 0 ? e('In Stock (' . $stock . ')') : 'Out of Stock' ?>
                                            </span>
                                            <span class="badge <?= $canAfford ? 'text-bg-success' : 'text-bg-secondary' ?>">
                                                <?= $canAfford ? 'Points Eligible' : e('Need ' . ($cost - $summary['available_points']) . ' pts') ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Redemption History -->
                <div class="vb-panel-card p-3 p-md-4" id="redemption-history">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h2 class="h6 fw-bold mb-0">Redemption History</h2>
                        <span class="badge text-bg-light border text-secondary">Your Orders</span>
                    </div>

                    <?php if (count($redemptions) === 0): ?>
                        <div class="text-center text-secondary py-4 small">You have not redeemed any rewards yet.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 small">
                                <thead class="table-light">
                                    <tr>
                                        <th>Reference</th>
                                        <th>Reward</th>
                                        <th>Date</th>
                                        <th class="text-end">Points Used</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($redemptions as $red): ?>
                                        <?php
                                        $rStatus = (string) ($red['status'] ?? 'pending');
                                        $rPill = match ($rStatus) {
                                            'completed', 'approved', 'dispatched' => 'vb-status-approved',
                                            'rejected' => 'vb-status-rejected',
                                            default    => 'vb-status-pending',
                                        };
                                        ?>
                                        <tr>
                                            <td class="fw-semibold"><?= e($red['redemption_ref'] ?? '') ?></td>
                                            <td><?= e($red['reward_title'] ?? '') ?></td>
                                            <td class="text-secondary"><?= e((string) ($red['created_at'] ?? '')) ?></td>
                                            <td class="text-end fw-semibold"><?= e((string) ($red['points_spent'] ?? 0)) ?></td>
                                            <td><span class="vb-status-pill <?= $rPill ?>"><?= e(ucfirst($rStatus)) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Points Transaction History -->
                <div class="vb-panel-card p-3 p-md-4" id="points-history">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div>
                            <h2 class="h6 fw-bold mb-0">Points Transaction History</h2>
                            <div class="small text-secondary">Immutable ledger of all credits and debits on your account</div>
                        </div>
                        <span class="badge text-bg-light border text-secondary">Latest <?= e((string) count($transactions)) ?></span>
                    </div>

                    <?php if (count($transactions) === 0): ?>
                        <div class="text-center text-secondary py-4 small">No loyalty points transactions recorded yet.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 small">
                                <thead class="table-light">
                                    <tr>
                                        <th>Txn ID</th>
                                        <th>Date</th>
                                        <th>Type</th>
                                        <th>Description</th>
                                        <th>Direction</th>
                                        <th class="text-end">Points</th>
                                        <th class="text-end">Balance After</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($transactions as $txn): ?>
                                        <?php
                                        $delta = (int) ($txn['points_delta'] ?? 0);
                                        $isCredit = $delta > 0;
                                        $typeLabel = ucwords(str_replace('_', ' ', (string) ($txn['entry_type'] ?? '')));
                                        ?>
                                        <tr>
                                            <td class="fw-semibold">#<?= e((string) $txn['id']) ?></td>
                                            <td class="text-secondary"><?= e((string) ($txn['created_at'] ?? '')) ?></td>
                                            <td><span class="badge text-bg-light border text-dark"><?= e($typeLabel) ?></span></td>
                                            <td><?= e($txn['note'] ?? '') ?></td>
                                            <td>
                                                <span class="vb-status-pill <?= $isCredit ? 'vb-status-approved' : 'vb-status-rejected' ?>">
                                                    <?= $isCredit ? 'Credit' : 'Debit' ?>
                                                </span>
                                            </td>
                                            <td class="text-end fw-bold <?= $isCredit ? 'text-success' : 'text-danger' ?>">
                                                <?= $isCredit ? '+' : '' ?><?= e((string) $delta) ?>
                                            </td>
                                            <td class="text-end fw-semibold"><?= e((string) ($txn['balance_after'] ?? 0)) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/app.js"></script>
</body>
</html>
