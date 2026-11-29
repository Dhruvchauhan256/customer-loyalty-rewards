<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/admin_catalog_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$adminId = (int) auth_current_user_id();
$errors  = [];

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'create_batch') {
            $res = catalog_create_batch_with_codes($pdo, $adminId, $_POST);
            if ($res['success']) {
                flash_set('success', sprintf('Batch created and %d unique box codes generated.', $res['generated_count']));
                header('Location: batches.php');
                exit;
            }
            $errors = $res['errors'];
        } elseif ($action === 'update_batch_status') {
            $bid = (int) ($_POST['batch_id'] ?? 0);
            $newStatus = (string) ($_POST['status'] ?? '');
            $res = catalog_update_batch_status($pdo, $adminId, $bid, $newStatus);
            if ($res['success']) {
                $msg = $newStatus === 'recalled'
                    ? sprintf('Batch recalled. %d unclaimed codes were revoked.', $res['voided_codes'])
                    : 'Batch status updated to ' . $newStatus . '.';
                flash_set('success', $msg);
            } else {
                flash_set('error', $res['error'] ?? 'Could not update batch status.');
            }
            header('Location: batches.php');
            exit;
        }
    }

    $products = array_values(array_filter(catalog_list_products($pdo), static fn(array $p): bool => (int) $p['is_active'] === 1));
    $batches  = catalog_list_batches($pdo);
} catch (Throwable $e) {
    error_log('[VeroBox Admin Batches Error] ' . $e->getMessage());
    $products = [];
    $batches  = [];
    $errors['general'] = 'Unable to load or generate batch codes. Check database and encryption keys in .env.';
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Batches &amp; Box Codes — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <div class="vb-nav-section-label">Overview &amp; Catalog</div>
                <a href="dashboard.php" class="vb-nav-link"><span><i class="fa-solid fa-chart-pie me-2"></i>Dashboard</span></a>
                <a href="products.php" class="vb-nav-link"><span><i class="fa-solid fa-box me-2"></i>Products &amp; SKUs</span></a>
                <a href="batches.php" class="vb-nav-link active"><span><i class="fa-solid fa-qrcode me-2"></i>Batches &amp; Box Codes</span></a>
                <a href="claims.php" class="vb-nav-link"><span><i class="fa-solid fa-receipt me-2"></i>Purchase Verification</span></a>
                <a href="rewards.php" class="vb-nav-link"><span><i class="fa-solid fa-gift me-2"></i>Reward Management</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">Batch &amp; Box-Code Generation</h1>
                    <div class="small text-secondary">Generate unique encrypted box codes and export manufacturing CSV sheets</div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <a href="products.php" class="btn vb-btn-outline btn-sm">Products</a>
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

                <div class="row g-3">
                    <div class="col-12 col-xl-4">
                        <div class="vb-panel-card p-3 p-md-4">
                            <h2 class="h6 fw-bold mb-3">Generate New Box-Code Batch</h2>
                            <form method="POST" action="batches.php" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="create_batch">

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="batch_code">Batch Identifier</label>
                                    <input type="text" class="form-control form-control-sm <?= isset($errors['batch_code']) ? 'is-invalid' : '' ?>" id="batch_code" name="batch_code" value="<?= e($_POST['batch_code'] ?? ('BATCH-' . date('Ymd') . '-01')) ?>" required>
                                    <?php if (isset($errors['batch_code'])): ?><div class="invalid-feedback"><?= e($errors['batch_code']) ?></div><?php endif; ?>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="batch_product">Active Product SKU</label>
                                    <select class="form-select form-select-sm <?= isset($errors['product_id']) ? 'is-invalid' : '' ?>" id="batch_product" name="product_id" required>
                                        <option value="">Select active product...</option>
                                        <?php foreach ($products as $p): ?>
                                            <option value="<?= e((string) $p['id']) ?>" <?= ((int) ($_POST['product_id'] ?? 0) === (int) $p['id']) ? 'selected' : '' ?>>
                                                <?= e($p['sku'] . ' — ' . $p['name'] . ' (' . $p['points_value'] . ' pts)') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (isset($errors['product_id'])): ?><div class="invalid-feedback"><?= e($errors['product_id']) ?></div><?php endif; ?>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="total_codes">Number of Box Codes (1–5,000)</label>
                                    <input type="number" min="1" max="5000" class="form-control form-control-sm <?= isset($errors['total_codes']) ? 'is-invalid' : '' ?>" id="total_codes" name="total_codes" value="<?= e($_POST['total_codes'] ?? '25') ?>" required>
                                    <?php if (isset($errors['total_codes'])): ?><div class="invalid-feedback"><?= e($errors['total_codes']) ?></div><?php endif; ?>
                                </div>

                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold" for="mfg_date">Manufactured</label>
                                        <input type="date" class="form-control form-control-sm <?= isset($errors['manufactured_date']) ? 'is-invalid' : '' ?>" id="mfg_date" name="manufactured_date" value="<?= e($_POST['manufactured_date'] ?? date('Y-m-d')) ?>" required>
                                        <?php if (isset($errors['manufactured_date'])): ?><div class="invalid-feedback"><?= e($errors['manufactured_date']) ?></div><?php endif; ?>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold" for="exp_date">Expires (Optional)</label>
                                        <input type="date" class="form-control form-control-sm <?= isset($errors['expires_at']) ? 'is-invalid' : '' ?>" id="exp_date" name="expires_at" value="<?= e($_POST['expires_at'] ?? '') ?>">
                                        <?php if (isset($errors['expires_at'])): ?><div class="invalid-feedback"><?= e($errors['expires_at']) ?></div><?php endif; ?>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-semibold" for="batch_notes">Manufacturing Notes</label>
                                    <input type="text" class="form-control form-control-sm" id="batch_notes" name="notes" value="<?= e($_POST['notes'] ?? '') ?>" placeholder="Packaging line / carton run notes">
                                </div>

                                <button type="submit" class="btn vb-btn-primary btn-sm w-100">
                                    <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Generate Secure Box Codes
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="col-12 col-xl-8">
                        <div class="vb-panel-card p-3 p-md-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">Manufacturing Batches</h2>
                                <span class="badge text-bg-light border text-secondary"><?= e((string) count($batches)) ?> Batches</span>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0 small">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Batch</th>
                                            <th>Product</th>
                                            <th>Codes (Unused / Claimed / Voided)</th>
                                            <th>Status</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($batches === []): ?>
                                            <tr><td colspan="5" class="text-center text-secondary py-4">No batches generated yet.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($batches as $b): ?>
                                                <?php
                                                $bst = (string) $b['status'];
                                                $bpill = $bst === 'active' ? 'vb-status-approved' : ($bst === 'paused' ? 'vb-status-pending' : 'vb-status-rejected');
                                                ?>
                                                <tr>
                                                    <td>
                                                        <div class="fw-semibold"><?= e($b['batch_code']) ?></div>
                                                        <div class="text-secondary" style="font-size: 0.75rem;">Mfg: <?= e($b['manufactured_date']) ?></div>
                                                    </td>
                                                    <td>
                                                        <div><?= e($b['product_name']) ?></div>
                                                        <div class="text-secondary" style="font-size: 0.75rem;"><?= e($b['sku']) ?> • <?= e((string) $b['points_per_code']) ?> pts</div>
                                                    </td>
                                                    <td>
                                                        <span class="badge text-bg-success-subtle text-success-emphasis"><?= e((string) $b['unclaimed_count']) ?> unused</span>
                                                        <span class="badge text-bg-primary-subtle text-primary-emphasis"><?= e((string) $b['claimed_count']) ?> claimed</span>
                                                        <span class="badge text-bg-danger-subtle text-danger-emphasis"><?= e((string) $b['voided_count']) ?> voided</span>
                                                    </td>
                                                    <td><span class="vb-status-pill <?= $bpill ?>"><?= e(ucfirst($bst)) ?></span></td>
                                                    <td class="text-end">
                                                        <div class="d-inline-flex flex-wrap gap-1 justify-content-end">
                                                            <a href="batch_codes.php?batch_id=<?= e((string) $b['id']) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2">Codes</a>
                                                            <form method="POST" action="export_batch_csv.php" class="m-0">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="batch_id" value="<?= e((string) $b['id']) ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-primary py-0 px-2">CSV</button>
                                                            </form>
                                                            <?php if ($bst !== 'recalled'): ?>
                                                                <form method="POST" action="batches.php" class="m-0">
                                                                    <?= csrf_field() ?>
                                                                    <input type="hidden" name="action" value="update_batch_status">
                                                                    <input type="hidden" name="batch_id" value="<?= e((string) $b['id']) ?>">
                                                                    <input type="hidden" name="status" value="recalled">
                                                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">Recall</button>
                                                                </form>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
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
