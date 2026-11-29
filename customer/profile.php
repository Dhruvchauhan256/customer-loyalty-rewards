<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/customer_profile_service.php';
require_once dirname(__DIR__) . '/includes/notification_service.php';

app_send_security_headers();
auth_require_customer('../login.php');

$customerId       = (int) auth_current_user_id();
$profileErrors    = [];
$passwordErrors   = [];
$profile          = null;
$recentClaims     = [];
$recentRedemptions = [];
$unreadNotifCount = 0;
$dbError          = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'update_profile') {
            $res = customer_profile_update_info($pdo, $customerId, $_POST);
            if ($res['success']) {
                flash_set('success', 'Your profile details have been updated.');
                header('Location: profile.php');
                exit;
            }
            $profileErrors = $res['errors'];
        } elseif ($action === 'change_password') {
            $res = customer_profile_change_password($pdo, $customerId, $_POST);
            if ($res['success']) {
                flash_set('success', 'Your password has been changed securely.');
                header('Location: profile.php');
                exit;
            }
            $passwordErrors = $res['errors'];
        }
    }

    $profile           = customer_dashboard_get_profile($pdo, $customerId);
    $recentClaims      = array_slice(customer_dashboard_get_claims($pdo, $customerId), 0, 5);
    $recentRedemptions = array_slice(customer_dashboard_get_redemptions($pdo, $customerId), 0, 5);
    $unreadNotifCount  = notification_get_unread_count($pdo, $customerId);
} catch (Throwable $e) {
    error_log('[VeroBox Customer Profile Page Error] ' . $e->getMessage());
    $dbError = 'Unable to load your profile details right now.';
}

$flashes     = flash_get_all();
$displayName = (string) ($_POST['full_name'] ?? ($profile['full_name'] ?? 'Customer'));
$displayPhone = (string) ($_POST['phone'] ?? ($profile['phone'] ?? ''));
$tier        = ledger_compute_tier((int) ($profile['lifetime_points'] ?? 0));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <a href="profile.php" class="vb-nav-link active"><span><i class="fa-solid fa-id-card me-2"></i>My Profile</span></a>
                <a href="dashboard.php#registered-products" class="vb-nav-link"><span><i class="fa-solid fa-box-open me-2"></i>My Products</span></a>
                <a href="claim.php" class="vb-nav-link"><span><i class="fa-solid fa-qrcode me-2"></i>Register Box Code</span></a>
                <a href="dashboard.php#purchase-claims" class="vb-nav-link"><span><i class="fa-solid fa-receipt me-2"></i>My Purchase Claims</span></a>
                <a href="rewards.php" class="vb-nav-link"><span><i class="fa-solid fa-gift me-2"></i>My Rewards</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">My Profile &amp; Account Security</h1>
                    <div class="small text-secondary">Manage your personal details, password, and recent loyalty activity</div>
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

                <?php if ($profile !== null): ?>
                    <div class="vb-panel-card mb-4">
                        <div class="row g-3 align-items-center">
                            <div class="col-md-3">
                                <div class="small text-secondary">Account Holder</div>
                                <div class="fw-bold fs-6"><?= e((string) $profile['full_name']) ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-secondary">Email Address</div>
                                <div class="fw-semibold"><?= e((string) $profile['email']) ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-secondary">Mobile Number</div>
                                <div class="fw-semibold"><?= e((string) ($profile['phone'] ?? 'Not set')) ?></div>
                            </div>
                            <div class="col-md-3">
                                <div class="small text-secondary">Member Since</div>
                                <div class="fw-semibold"><?= e((string) $profile['created_at']) ?></div>
                                <span class="badge text-bg-light border mt-1"><?= e((string) $tier['tier']) ?> Tier • <?= e((string) $profile['points_balance']) ?> pts</span>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="row g-4 mb-4">
                    <div class="col-lg-6">
                        <div class="vb-panel-card h-100">
                            <h2 class="h6 fw-bold mb-3"><i class="fa-solid fa-user-pen me-2 text-primary"></i>Update Personal Information</h2>
                            <?php if (isset($profileErrors['general'])): ?>
                                <div class="alert alert-danger py-2 small"><?= e($profileErrors['general']) ?></div>
                            <?php endif; ?>
                            <form method="POST" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="update_profile">

                                <div class="mb-3">
                                    <label for="full_name" class="form-label small fw-semibold">Full Name</label>
                                    <input type="text" id="full_name" name="full_name" class="form-control <?= isset($profileErrors['full_name']) ? 'is-invalid' : '' ?>" value="<?= e($displayName) ?>" required>
                                    <?php if (isset($profileErrors['full_name'])): ?>
                                        <div class="invalid-feedback"><?= e($profileErrors['full_name']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <div class="mb-3">
                                    <label for="email_ro" class="form-label small fw-semibold">Email Address (Read-only)</label>
                                    <input type="email" id="email_ro" class="form-control" value="<?= e((string) ($profile['email'] ?? '')) ?>" disabled readonly>
                                    <div class="form-text">Registered email addresses cannot be changed from self-service.</div>
                                </div>

                                <div class="mb-3">
                                    <label for="phone" class="form-label small fw-semibold">Mobile Number</label>
                                    <input type="text" id="phone" name="phone" class="form-control <?= isset($profileErrors['phone']) ? 'is-invalid' : '' ?>" value="<?= e($displayPhone) ?>" required>
                                    <?php if (isset($profileErrors['phone'])): ?>
                                        <div class="invalid-feedback"><?= e($profileErrors['phone']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="fa-solid fa-floppy-disk me-1"></i>Save Profile Changes
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="col-lg-6">
                        <div class="vb-panel-card h-100">
                            <h2 class="h6 fw-bold mb-3"><i class="fa-solid fa-shield-halved me-2 text-primary"></i>Change Password</h2>
                            <?php if (isset($passwordErrors['general'])): ?>
                                <div class="alert alert-danger py-2 small"><?= e($passwordErrors['general']) ?></div>
                            <?php endif; ?>
                            <form method="POST" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="change_password">

                                <div class="mb-3">
                                    <label for="current_password" class="form-label small fw-semibold">Current Password</label>
                                    <input type="password" id="current_password" name="current_password" class="form-control <?= isset($passwordErrors['current_password']) ? 'is-invalid' : '' ?>" required autocomplete="current-password">
                                    <?php if (isset($passwordErrors['current_password'])): ?>
                                        <div class="invalid-feedback"><?= e($passwordErrors['current_password']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <div class="mb-3">
                                    <label for="new_password" class="form-label small fw-semibold">New Password</label>
                                    <input type="password" id="new_password" name="new_password" class="form-control <?= isset($passwordErrors['new_password']) ? 'is-invalid' : '' ?>" required autocomplete="new-password">
                                    <div class="form-text">At least 8 characters including letters and numbers.</div>
                                    <?php if (isset($passwordErrors['new_password'])): ?>
                                        <div class="invalid-feedback"><?= e($passwordErrors['new_password']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <div class="mb-3">
                                    <label for="confirm_password" class="form-label small fw-semibold">Confirm New Password</label>
                                    <input type="password" id="confirm_password" name="confirm_password" class="form-control <?= isset($passwordErrors['confirm_password']) ? 'is-invalid' : '' ?>" required autocomplete="new-password">
                                    <?php if (isset($passwordErrors['confirm_password'])): ?>
                                        <div class="invalid-feedback"><?= e($passwordErrors['confirm_password']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <button type="submit" class="btn btn-outline-primary btn-sm">
                                    <i class="fa-solid fa-key me-1"></i>Update Password
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="row g-4">
                    <div class="col-lg-6">
                        <div class="vb-panel-card h-100">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">Recent Purchase Claims</h2>
                                <a href="dashboard.php#purchase-claims" class="small text-decoration-none">View all</a>
                            </div>
                            <?php if (empty($recentClaims)): ?>
                                <p class="small text-secondary mb-0">No purchase claims submitted yet.</p>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead>
                                            <tr class="small text-secondary">
                                                <th>Product</th>
                                                <th>Status</th>
                                                <th class="text-end">Points</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($recentClaims as $c): ?>
                                                <tr>
                                                    <td class="small"><?= e((string) $c['product_name']) ?></td>
                                                    <td class="small"><span class="badge text-bg-light border"><?= e((string) $c['verification_status']) ?></span></td>
                                                    <td class="small text-end fw-semibold"><?= e((string) $c['points_awarded']) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="col-lg-6">
                        <div class="vb-panel-card h-100">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">Recent Reward Redemptions</h2>
                                <a href="rewards.php#history" class="small text-decoration-none">View all</a>
                            </div>
                            <?php if (empty($recentRedemptions)): ?>
                                <p class="small text-secondary mb-0">No reward redemptions yet.</p>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead>
                                            <tr class="small text-secondary">
                                                <th>Reward</th>
                                                <th>Status</th>
                                                <th class="text-end">Spent</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($recentRedemptions as $r): ?>
                                                <tr>
                                                    <td class="small"><?= e((string) $r['reward_title']) ?></td>
                                                    <td class="small"><span class="badge text-bg-light border"><?= e((string) $r['status']) ?></span></td>
                                                    <td class="small text-end fw-semibold"><?= e((string) $r['points_spent']) ?> pts</td>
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
</body>
</html>
