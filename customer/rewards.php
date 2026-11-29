<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/points_service.php';
require_once dirname(__DIR__) . '/includes/reward_service.php';
require_once dirname(__DIR__) . '/includes/notification_service.php';

app_send_security_headers();
auth_require_customer('../login.php');

$customerId = (int) auth_current_user_id();
$error = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();

        $rewardId     = (int) ($_POST['reward_id'] ?? 0);
        $quantity     = (int) ($_POST['quantity'] ?? 1);
        $deliveryInfo = (string) ($_POST['delivery_info'] ?? '');

        $res = redemption_submit_request($pdo, $customerId, $rewardId, $quantity, $deliveryInfo);
        if ($res['success']) {
            flash_set(
                'success',
                sprintf(
                    'Redemption request %s submitted! Status: Pending Approval. Points will be deducted upon admin approval.',
                    (string) $res['redemption_ref']
                )
            );
            header('Location: rewards.php#history');
            exit;
        }

        $error = $res['error'] ?? 'Could not submit redemption request.';
    }

    $balanceInfo     = points_get_customer_balance($pdo, $customerId);
    $pendingReserved = redemption_get_pending_reserved_points($pdo, $customerId);
    $spendablePoints = max(0, $balanceInfo['points_balance'] - $pendingReserved);
    $catalog         = reward_list_catalog_for_customer($pdo);
    $redemptions     = redemption_list_for_customer($pdo, $customerId);
    $unreadNotifCount = notification_get_unread_count($pdo, $customerId);
} catch (Throwable $e) {
    error_log('[VeroBox Customer Rewards Page Error] ' . $e->getMessage());
    $balanceInfo     = ['points_balance' => 0, 'lifetime_points' => 0, 'total_earned' => 0, 'total_redeemed' => 0];
    $pendingReserved = 0;
    $spendablePoints = 0;
    $catalog         = [];
    $redemptions     = [];
    $unreadNotifCount = 0;
    $error           = 'Unable to load rewards catalog right now.';
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rewards Catalog — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <a href="dashboard.php#overview" class="vb-nav-link"><span><i class="fa-solid fa-house me-2"></i>Overview</span></a>
                <a href="profile.php" class="vb-nav-link"><span><i class="fa-solid fa-id-card me-2"></i>My Profile</span></a>
                <a href="dashboard.php#registered-products" class="vb-nav-link"><span><i class="fa-solid fa-box-open me-2"></i>My Products</span></a>
                <a href="claim.php" class="vb-nav-link"><span><i class="fa-solid fa-qrcode me-2"></i>Register Box Code</span></a>
                <a href="dashboard.php#purchase-claims" class="vb-nav-link"><span><i class="fa-solid fa-receipt me-2"></i>My Purchase Claims</span></a>
                <a href="rewards.php" class="vb-nav-link active"><span><i class="fa-solid fa-gift me-2"></i>My Rewards</span></a>
                <a href="rewards.php#history" class="vb-nav-link"><span><i class="fa-solid fa-clock-rotate-left me-2"></i>Redemption History</span></a>
                <a href="notifications.php" class="vb-nav-link d-flex align-items-center justify-content-between">
                    <span><i class="fa-solid fa-bell me-2"></i>Notifications</span>
                    <?php if ($unreadNotifCount > 0): ?>
                        <span class="badge rounded-pill text-bg-warning text-dark"><?= e((string) $unreadNotifCount) ?></span>
                    <?php endif; ?>
                </a>
                <a href="support.php" class="vb-nav-link"><span><i class="fa-solid fa-circle-question me-2"></i>Help &amp; Support</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">Rewards Catalog &amp; Redemptions</h1>
                    <div class="small text-secondary">
                        Current Balance: <strong><?= e((string) $balanceInfo['points_balance']) ?> pts</strong>
                        <?php if ($pendingReserved > 0): ?>
                            • Spendable (after pending): <strong><?= e((string) $spendablePoints) ?> pts</strong>
                        <?php endif; ?>
                    </div>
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
                    <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : e($flash['type']) ?> small py-2 px-3"><?= e($flash['message']) ?></div>
                <?php endforeach; ?>
                <?php if ($error !== null): ?>
                    <div class="alert alert-danger small py-2 px-3"><i class="fa-solid fa-circle-exclamation me-2"></i><?= e($error) ?></div>
                <?php endif; ?>

                <div class="vb-panel-card p-3 p-md-4 mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h2 class="h6 fw-bold mb-0">Available Rewards</h2>
                        <span class="badge text-bg-primary"><?= e((string) $spendablePoints) ?> pts available to redeem</span>
                    </div>

                    <?php if ($catalog === []): ?>
                        <div class="text-center text-secondary py-4 small">No active rewards are currently available.</div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($catalog as $rw): ?>
                                <?php
                                $cost = (int) $rw['points_cost'];
                                $stock = (int) $rw['stock_quantity'];
                                $canAfford = $spendablePoints >= $cost;
                                $inStock   = $stock > 0;
                                $eligible  = $canAfford && $inStock;
                                ?>
                                <div class="col-12 col-md-6 col-xl-4">
                                    <div class="vb-reward-card d-flex flex-column justify-content-between">
                                        <div>
                                            <?php if (!empty($rw['image_url'])): ?>
                                                <img src="../reward_image.php?id=<?= e((string) $rw['id']) ?>" alt="<?= e($rw['title']) ?>" class="img-fluid rounded mb-3" style="max-height: 150px; width: 100%; object-fit: cover;">
                                            <?php endif; ?>
                                            <div class="d-flex justify-content-between align-items-center mb-2">
                                                <span class="badge text-bg-light border text-primary text-capitalize"><?= e(str_replace('_', ' ', (string) $rw['category'])) ?></span>
                                                <span class="fw-bold text-primary small"><?= e((string) $cost) ?> pts</span>
                                            </div>
                                            <h3 class="h6 fw-bold mb-1"><?= e($rw['title']) ?></h3>
                                            <p class="text-secondary small mb-3"><?= e($rw['description'] ?? '') ?></p>
                                        </div>

                                        <div>
                                            <div class="d-flex justify-content-between small mb-2 pt-2 border-top">
                                                <span class="<?= $inStock ? 'text-success' : 'text-danger' ?> fw-medium">
                                                    <?= $inStock ? e('In Stock (' . $stock . ')') : 'Out of Stock' ?>
                                                </span>
                                                <span class="<?= $canAfford ? 'text-success' : 'text-secondary' ?> fw-medium">
                                                    <?= $canAfford ? 'Eligible' : e('Need ' . ($cost - $spendablePoints) . ' more pts') ?>
                                                </span>
                                            </div>

                                            <?php if ($eligible): ?>
                                                <form method="POST" action="rewards.php">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="reward_id" value="<?= e((string) $rw['id']) ?>">
                                                    <input type="hidden" name="quantity" value="1">
                                                    <div class="mb-2">
                                                        <input type="text" class="form-control form-control-sm" name="delivery_info" placeholder="Shipping address or delivery email/phone" minlength="5" maxlength="500" required>
                                                    </div>
                                                    <button type="submit" class="btn vb-btn-primary btn-sm w-100">
                                                        <i class="fa-solid fa-gift me-1"></i>Redeem for <?= e((string) $cost) ?> pts
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-outline-secondary btn-sm w-100" disabled>
                                                    <?= !$inStock ? 'Out of Stock' : 'Insufficient Points' ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Customer Redemption History -->
                <div class="vb-panel-card p-3 p-md-4" id="history">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h2 class="h6 fw-bold mb-0">My Redemption History</h2>
                        <span class="badge text-bg-light border text-secondary"><?= e((string) count($redemptions)) ?> Requests</span>
                    </div>

                    <?php if ($redemptions === []): ?>
                        <div class="text-center text-secondary py-4 small">You have not submitted any reward redemptions yet.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 small">
                                <thead class="table-light">
                                    <tr>
                                        <th>Reference</th>
                                        <th>Reward</th>
                                        <th>Qty</th>
                                        <th class="text-end">Points</th>
                                        <th>Status</th>
                                        <th>Notes</th>
                                        <th>Requested</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($redemptions as $red): ?>
                                        <?php
                                        $rst = (string) $red['status'];
                                        $rpill = match ($rst) {
                                            'approved', 'dispatched', 'completed' => 'vb-status-approved',
                                            'rejected' => 'vb-status-rejected',
                                            default    => 'vb-status-pending',
                                        };
                                        ?>
                                        <tr>
                                            <td class="fw-semibold"><?= e($red['redemption_ref']) ?></td>
                                            <td><?= e($red['reward_title']) ?></td>
                                            <td><?= e((string) $red['quantity']) ?></td>
                                            <td class="text-end fw-semibold"><?= e((string) $red['points_spent']) ?></td>
                                            <td><span class="vb-status-pill <?= $rpill ?>"><?= e(ucfirst($rst)) ?></span></td>
                                            <td class="text-secondary"><?= !empty($red['admin_notes']) ? e($red['admin_notes']) : '—' ?></td>
                                            <td class="text-secondary"><?= e((string) $red['created_at']) ?></td>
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
