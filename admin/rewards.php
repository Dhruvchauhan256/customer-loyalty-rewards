<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/reward_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$adminId    = (int) auth_current_user_id();
$errors     = [];
$editReward = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'create_reward') {
            $res = reward_create($pdo, $adminId, $_POST, $_FILES['image'] ?? []);
            if ($res['success']) {
                flash_set('success', 'Reward added to catalog.');
                header('Location: rewards.php');
                exit;
            }
            $errors = $res['errors'];
        } elseif ($action === 'update_reward') {
            $rid = (int) ($_POST['reward_id'] ?? 0);
            $res = reward_update($pdo, $adminId, $rid, $_POST, $_FILES['image'] ?? []);
            if ($res['success']) {
                flash_set('success', 'Reward updated successfully.');
                header('Location: rewards.php');
                exit;
            }
            $errors = $res['errors'];
            $editReward = reward_get_by_id($pdo, $rid);
        } elseif ($action === 'toggle_reward') {
            $rid = (int) ($_POST['reward_id'] ?? 0);
            $res = reward_toggle_status($pdo, $adminId, $rid);
            flash_set($res['success'] ? 'success' : 'error', $res['success'] ? ($res['new_status'] === 1 ? 'Reward activated.' : 'Reward deactivated.') : ($res['error'] ?? 'Failed.'));
            header('Location: rewards.php');
            exit;
        } elseif ($action === 'redemption_decision') {
            $redId    = (int) ($_POST['redemption_id'] ?? 0);
            $decision = (string) ($_POST['decision'] ?? '');
            $notes    = (string) ($_POST['admin_notes'] ?? '');
            $res = redemption_process_decision($pdo, $adminId, $redId, $decision, $notes);
            flash_set(
                $res['success'] ? 'success' : 'error',
                $res['success']
                    ? ($decision === 'approved' ? 'Redemption approved and loyalty points deducted.' : 'Redemption rejected and reserved stock restored.')
                    : ($res['error'] ?? 'Failed to process redemption.')
            );
            header('Location: rewards.php#redemptions');
            exit;
        } elseif ($action === 'advance_fulfillment') {
            $redId = (int) ($_POST['redemption_id'] ?? 0);
            $next  = (string) ($_POST['next_status'] ?? '');
            $notes = (string) ($_POST['admin_notes'] ?? '');
            $res = redemption_advance_fulfillment($pdo, $adminId, $redId, $next, $notes);
            flash_set($res['success'] ? 'success' : 'error', $res['success'] ? 'Redemption status updated to ' . $next . '.' : ($res['error'] ?? 'Failed.'));
            header('Location: rewards.php#redemptions');
            exit;
        }
    }

    if (isset($_GET['edit']) && $editReward === null) {
        $editReward = reward_get_by_id($pdo, (int) $_GET['edit']);
    }

    $rewards     = reward_list_all($pdo);
    $redemptions = redemption_list_for_admin($pdo);
} catch (Throwable $e) {
    error_log('[VeroBox Admin Rewards Error] ' . $e->getMessage());
    $rewards     = [];
    $redemptions = [];
    $errors['general'] = 'Unable to load or update rewards right now.';
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reward Management — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <a href="rewards.php" class="vb-nav-link active"><span><i class="fa-solid fa-gift me-2"></i>Reward Management</span></a>
                <a href="notifications.php" class="vb-nav-link"><span><i class="fa-solid fa-bell me-2"></i>Notifications</span></a>
                <a href="reports.php" class="vb-nav-link"><span><i class="fa-solid fa-chart-line me-2"></i>Reports &amp; Analytics</span></a>
                <a href="support.php" class="vb-nav-link"><span><i class="fa-solid fa-headset me-2"></i>Support Desk</span></a>
                <a href="customers.php" class="vb-nav-link"><span><i class="fa-solid fa-users me-2"></i>Customers</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">Reward Catalog &amp; Redemptions</h1>
                    <div class="small text-secondary">Manage redeemable catalog items and approve or reject customer redemption requests</div>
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
                <?php if (isset($errors['general'])): ?>
                    <div class="alert alert-danger small py-2 px-3"><?= e($errors['general']) ?></div>
                <?php endif; ?>

                <div class="row g-3 mb-4">
                    <div class="col-12 col-xl-4">
                        <div class="vb-panel-card p-3 p-md-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0"><?= $editReward !== null ? 'Edit Reward' : 'Add New Reward' ?></h2>
                                <?php if ($editReward !== null): ?><a href="rewards.php" class="small text-decoration-none">Cancel</a><?php endif; ?>
                            </div>

                            <form method="POST" action="rewards.php" enctype="multipart/form-data" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="<?= $editReward !== null ? 'update_reward' : 'create_reward' ?>">
                                <?php if ($editReward !== null): ?>
                                    <input type="hidden" name="reward_id" value="<?= e((string) $editReward['id']) ?>">
                                <?php endif; ?>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="rw_title">Reward Title</label>
                                    <input type="text" class="form-control form-control-sm <?= isset($errors['title']) ? 'is-invalid' : '' ?>" id="rw_title" name="title" value="<?= e($_POST['title'] ?? ($editReward['title'] ?? '')) ?>" required>
                                    <?php if (isset($errors['title'])): ?><div class="invalid-feedback"><?= e($errors['title']) ?></div><?php endif; ?>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="rw_cat">Category</label>
                                    <?php $selCat = (string) ($_POST['category'] ?? ($editReward['category'] ?? 'merchandise')); ?>
                                    <select class="form-select form-select-sm <?= isset($errors['category']) ? 'is-invalid' : '' ?>" id="rw_cat" name="category">
                                        <?php foreach (REWARD_ALLOWED_CATEGORIES as $cat): ?>
                                            <option value="<?= e($cat) ?>" <?= $selCat === $cat ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $cat))) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (isset($errors['category'])): ?><div class="invalid-feedback"><?= e($errors['category']) ?></div><?php endif; ?>
                                </div>

                                <div class="row g-2 mb-2">
                                    <div class="col-4">
                                        <label class="form-label small fw-semibold" for="rw_val">Value</label>
                                        <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="rw_val" name="monetary_value" value="<?= e($_POST['monetary_value'] ?? ($editReward['monetary_value'] ?? '0.00')) ?>">
                                    </div>
                                    <div class="col-4">
                                        <label class="form-label small fw-semibold" for="rw_cost">Points</label>
                                        <input type="number" min="1" class="form-control form-control-sm <?= isset($errors['points_cost']) ? 'is-invalid' : '' ?>" id="rw_cost" name="points_cost" value="<?= e($_POST['points_cost'] ?? ($editReward['points_cost'] ?? '150')) ?>" required>
                                        <?php if (isset($errors['points_cost'])): ?><div class="invalid-feedback"><?= e($errors['points_cost']) ?></div><?php endif; ?>
                                    </div>
                                    <div class="col-4">
                                        <label class="form-label small fw-semibold" for="rw_stock">Stock</label>
                                        <input type="number" min="0" class="form-control form-control-sm <?= isset($errors['stock_quantity']) ? 'is-invalid' : '' ?>" id="rw_stock" name="stock_quantity" value="<?= e($_POST['stock_quantity'] ?? ($editReward['stock_quantity'] ?? '10')) ?>" required>
                                        <?php if (isset($errors['stock_quantity'])): ?><div class="invalid-feedback"><?= e($errors['stock_quantity']) ?></div><?php endif; ?>
                                    </div>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="rw_desc">Description</label>
                                    <textarea class="form-control form-control-sm" id="rw_desc" name="description" rows="2"><?= e($_POST['description'] ?? ($editReward['description'] ?? '')) ?></textarea>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="rw_img">Reward Image (Optional JPG/PNG/WebP)</label>
                                    <input type="file" class="form-control form-control-sm <?= isset($errors['image']) ? 'is-invalid' : '' ?>" id="rw_img" name="image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                                    <?php if (isset($errors['image'])): ?><div class="invalid-feedback"><?= e($errors['image']) ?></div><?php endif; ?>
                                </div>

                                <div class="form-check form-switch mb-3 small">
                                    <?php $rwActive = isset($_POST['action']) ? (!empty($_POST['is_active']) ? 1 : 0) : (int) ($editReward['is_active'] ?? 1); ?>
                                    <input class="form-check-input" type="checkbox" id="rw_active" name="is_active" value="1" <?= $rwActive === 1 ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="rw_active">Reward Active</label>
                                </div>

                                <button type="submit" class="btn vb-btn-primary btn-sm w-100">
                                    <i class="fa-solid fa-floppy-disk me-1"></i><?= $editReward !== null ? 'Update Reward' : 'Create Reward' ?>
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="col-12 col-xl-8">
                        <div class="vb-panel-card p-3 p-md-4">
                            <h2 class="h6 fw-bold mb-3">Reward Catalog Items</h2>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0 small">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Reward</th>
                                            <th class="text-end">Points</th>
                                            <th class="text-end">Stock</th>
                                            <th>Status</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($rewards as $rw): ?>
                                            <tr>
                                                <td>
                                                    <div class="fw-semibold"><?= e($rw['title']) ?></div>
                                                    <div class="text-secondary text-capitalize" style="font-size: 0.75rem;"><?= e(str_replace('_', ' ', (string) $rw['category'])) ?></div>
                                                </td>
                                                <td class="text-end fw-semibold"><?= e((string) $rw['points_cost']) ?></td>
                                                <td class="text-end"><?= e((string) $rw['stock_quantity']) ?></td>
                                                <td>
                                                    <span class="vb-status-pill <?= (int) $rw['is_active'] === 1 ? 'vb-status-approved' : 'vb-status-rejected' ?>">
                                                        <?= (int) $rw['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                                                    </span>
                                                </td>
                                                <td class="text-end">
                                                    <div class="d-inline-flex gap-1">
                                                        <a href="rewards.php?edit=<?= e((string) $rw['id']) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2">Edit</a>
                                                        <form method="POST" action="rewards.php" class="m-0">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="toggle_reward">
                                                            <input type="hidden" name="reward_id" value="<?= e((string) $rw['id']) ?>">
                                                            <button type="submit" class="btn btn-sm <?= (int) $rw['is_active'] === 1 ? 'btn-outline-warning' : 'btn-outline-success' ?> py-0 px-2">
                                                                <?= (int) $rw['is_active'] === 1 ? 'Disable' : 'Enable' ?>
                                                            </button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Redemption Requests Queue -->
                <div class="vb-panel-card p-3 p-md-4" id="redemptions">
                    <h2 class="h6 fw-bold mb-3">Customer Redemption Requests</h2>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th>Ref</th>
                                    <th>Customer</th>
                                    <th>Reward</th>
                                    <th class="text-end">Points</th>
                                    <th>Delivery Info</th>
                                    <th>Status</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($redemptions === []): ?>
                                    <tr><td colspan="7" class="text-center text-secondary py-4">No redemption requests found.</td></tr>
                                <?php else: ?>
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
                                            <td>
                                                <div class="fw-semibold"><?= e($red['customer_name']) ?></div>
                                                <div class="text-secondary" style="font-size: 0.75rem;">Bal: <?= e((string) $red['customer_balance']) ?> pts</div>
                                            </td>
                                            <td><?= e($red['reward_title']) ?> (x<?= e((string) $red['quantity']) ?>)</td>
                                            <td class="text-end fw-semibold"><?= e((string) $red['points_spent']) ?></td>
                                            <td class="text-secondary" style="max-width: 220px;"><?= e($red['delivery_info']) ?></td>
                                            <td><span class="vb-status-pill <?= $rpill ?>"><?= e(ucfirst($rst)) ?></span></td>
                                            <td class="text-end">
                                                <?php if ($rst === 'pending'): ?>
                                                    <div class="d-inline-flex gap-1">
                                                        <form method="POST" action="rewards.php" class="m-0">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="redemption_decision">
                                                            <input type="hidden" name="redemption_id" value="<?= e((string) $red['id']) ?>">
                                                            <input type="hidden" name="decision" value="approved">
                                                            <button type="submit" class="btn btn-sm btn-success py-0 px-2">Approve</button>
                                                        </form>
                                                        <form method="POST" action="rewards.php" class="m-0 d-inline-flex gap-1">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="action" value="redemption_decision">
                                                            <input type="hidden" name="redemption_id" value="<?= e((string) $red['id']) ?>">
                                                            <input type="hidden" name="decision" value="rejected">
                                                            <input type="text" name="admin_notes" class="form-control form-control-sm py-0" style="width: 110px;" placeholder="Reason" required minlength="3">
                                                            <button type="submit" class="btn btn-sm btn-danger py-0 px-2">Reject</button>
                                                        </form>
                                                    </div>
                                                <?php elseif ($rst === 'approved'): ?>
                                                    <form method="POST" action="rewards.php" class="m-0">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="advance_fulfillment">
                                                        <input type="hidden" name="redemption_id" value="<?= e((string) $red['id']) ?>">
                                                        <input type="hidden" name="next_status" value="dispatched">
                                                        <button type="submit" class="btn btn-sm btn-outline-primary py-0 px-2">Mark Dispatched</button>
                                                    </form>
                                                <?php elseif ($rst === 'dispatched'): ?>
                                                    <form method="POST" action="rewards.php" class="m-0">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="advance_fulfillment">
                                                        <input type="hidden" name="redemption_id" value="<?= e((string) $red['id']) ?>">
                                                        <input type="hidden" name="next_status" value="completed">
                                                        <button type="submit" class="btn btn-sm btn-outline-success py-0 px-2">Mark Completed</button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="text-secondary">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </main>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/app.js"></script>
</body>
</html>
