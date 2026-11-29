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

$user    = auth_current_user();
$adminId = (int) auth_current_user_id();
$errors  = [];
$editProduct = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'create_product') {
            $res = catalog_create_product($pdo, $adminId, $_POST);
            if ($res['success']) {
                flash_set('success', 'Product SKU created successfully.');
                header('Location: products.php');
                exit;
            }
            $errors = $res['errors'];
        } elseif ($action === 'update_product') {
            $pid = (int) ($_POST['product_id'] ?? 0);
            $res = catalog_update_product($pdo, $adminId, $pid, $_POST);
            if ($res['success']) {
                flash_set('success', 'Product SKU updated successfully.');
                header('Location: products.php');
                exit;
            }
            $errors = $res['errors'];
            $editProduct = catalog_get_product($pdo, $pid);
        } elseif ($action === 'toggle_status') {
            $pid = (int) ($_POST['product_id'] ?? 0);
            $res = catalog_toggle_product_status($pdo, $adminId, $pid);
            if ($res['success']) {
                flash_set('success', $res['new_status'] === 1 ? 'Product activated.' : 'Product deactivated.');
            } else {
                flash_set('error', $res['error'] ?? 'Could not update product status.');
            }
            header('Location: products.php');
            exit;
        }
    }

    if (isset($_GET['edit']) && $editProduct === null) {
        $editProduct = catalog_get_product($pdo, (int) $_GET['edit']);
    }

    $products = catalog_list_products($pdo);
} catch (Throwable $e) {
    error_log('[VeroBox Admin Products Error] ' . $e->getMessage());
    $products = [];
    $errors['general'] = 'Unable to load or save product records. Please check database configuration.';
}

$flashes = flash_get_all();
$formTarget = $editProduct !== null ? 'update_product' : 'create_product';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Products &amp; SKUs — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <a href="products.php" class="vb-nav-link active"><span><i class="fa-solid fa-box me-2"></i>Products &amp; SKUs</span></a>
                <a href="batches.php" class="vb-nav-link"><span><i class="fa-solid fa-qrcode me-2"></i>Batches &amp; Box Codes</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">Product &amp; SKU Management</h1>
                    <div class="small text-secondary">Create boxed factory products and manage reward point values</div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <a href="batches.php" class="btn vb-btn-primary btn-sm"><i class="fa-solid fa-qrcode me-1"></i>Generate Box Codes</a>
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
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0"><?= $editProduct !== null ? 'Edit Product SKU' : 'Add New Product' ?></h2>
                                <?php if ($editProduct !== null): ?>
                                    <a href="products.php" class="small text-decoration-none">Cancel Edit</a>
                                <?php endif; ?>
                            </div>

                            <form method="POST" action="products.php" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="<?= e($formTarget) ?>">
                                <?php if ($editProduct !== null): ?>
                                    <input type="hidden" name="product_id" value="<?= e((string) $editProduct['id']) ?>">
                                <?php endif; ?>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="prod_sku">SKU Code</label>
                                    <input type="text" class="form-control form-control-sm <?= isset($errors['sku']) ? 'is-invalid' : '' ?>" id="prod_sku" name="sku" value="<?= e($_POST['sku'] ?? ($editProduct['sku'] ?? '')) ?>" placeholder="VBX-SKU-501" required>
                                    <?php if (isset($errors['sku'])): ?><div class="invalid-feedback"><?= e($errors['sku']) ?></div><?php endif; ?>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="prod_name">Product Name</label>
                                    <input type="text" class="form-control form-control-sm <?= isset($errors['name']) ? 'is-invalid' : '' ?>" id="prod_name" name="name" value="<?= e($_POST['name'] ?? ($editProduct['name'] ?? '')) ?>" placeholder="VeroSeal Pro 5L" required>
                                    <?php if (isset($errors['name'])): ?><div class="invalid-feedback"><?= e($errors['name']) ?></div><?php endif; ?>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="prod_cat">Category</label>
                                    <input type="text" class="form-control form-control-sm <?= isset($errors['category']) ? 'is-invalid' : '' ?>" id="prod_cat" name="category" value="<?= e($_POST['category'] ?? ($editProduct['category'] ?? '')) ?>" placeholder="Coatings & Sealants" required>
                                    <?php if (isset($errors['category'])): ?><div class="invalid-feedback"><?= e($errors['category']) ?></div><?php endif; ?>
                                </div>

                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold" for="prod_mrp">Unit MRP</label>
                                        <input type="number" step="0.01" min="0" class="form-control form-control-sm <?= isset($errors['unit_mrp']) ? 'is-invalid' : '' ?>" id="prod_mrp" name="unit_mrp" value="<?= e($_POST['unit_mrp'] ?? ($editProduct['unit_mrp'] ?? '0.00')) ?>" required>
                                        <?php if (isset($errors['unit_mrp'])): ?><div class="invalid-feedback"><?= e($errors['unit_mrp']) ?></div><?php endif; ?>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold" for="prod_pts">Points / Box</label>
                                        <input type="number" min="1" class="form-control form-control-sm <?= isset($errors['points_value']) ? 'is-invalid' : '' ?>" id="prod_pts" name="points_value" value="<?= e($_POST['points_value'] ?? ($editProduct['points_value'] ?? '100')) ?>" required>
                                        <?php if (isset($errors['points_value'])): ?><div class="invalid-feedback"><?= e($errors['points_value']) ?></div><?php endif; ?>
                                    </div>
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="prod_spec">Box Specification</label>
                                    <input type="text" class="form-control form-control-sm" id="prod_spec" name="box_spec" value="<?= e($_POST['box_spec'] ?? ($editProduct['box_spec'] ?? '')) ?>" placeholder="e.g. 5kg Sealed Carton">
                                </div>

                                <div class="mb-2">
                                    <label class="form-label small fw-semibold" for="prod_desc">Description</label>
                                    <textarea class="form-control form-control-sm" id="prod_desc" name="description" rows="2"><?= e($_POST['description'] ?? ($editProduct['description'] ?? '')) ?></textarea>
                                </div>

                                <div class="form-check form-switch mb-2 small">
                                    <?php $reqRec = (int) ($_POST['requires_receipt'] ?? ($editProduct['requires_receipt'] ?? 0)); ?>
                                    <input class="form-check-input" type="checkbox" id="prod_req_receipt" name="requires_receipt" value="1" <?= $reqRec === 1 ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="prod_req_receipt">Require receipt upload &amp; admin review</label>
                                </div>

                                <div class="form-check form-switch mb-3 small">
                                    <?php $isAct = isset($_POST['action']) ? (!empty($_POST['is_active']) ? 1 : 0) : (int) ($editProduct['is_active'] ?? 1); ?>
                                    <input class="form-check-input" type="checkbox" id="prod_active" name="is_active" value="1" <?= $isAct === 1 ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="prod_active">Product Active</label>
                                </div>

                                <button type="submit" class="btn vb-btn-primary btn-sm w-100">
                                    <i class="fa-solid fa-floppy-disk me-1"></i><?= $editProduct !== null ? 'Update Product' : 'Create Product' ?>
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="col-12 col-xl-8">
                        <div class="vb-panel-card p-3 p-md-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h6 fw-bold mb-0">Factory Product Catalog</h2>
                                <span class="badge text-bg-light border text-secondary"><?= e((string) count($products)) ?> SKUs</span>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0 small">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Product</th>
                                            <th>Category</th>
                                            <th class="text-end">Points</th>
                                            <th class="text-end">Codes</th>
                                            <th>Status</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($products === []): ?>
                                            <tr><td colspan="6" class="text-center text-secondary py-4">No products found.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($products as $p): ?>
                                                <tr>
                                                    <td>
                                                        <div class="fw-semibold"><?= e($p['name']) ?></div>
                                                        <div class="text-secondary" style="font-size: 0.75rem;">
                                                            <?= e($p['sku']) ?> • MRP <?= e((string) $p['unit_mrp']) ?>
                                                            <?= (int) $p['requires_receipt'] === 1 ? '• <span class="text-warning-emphasis">Receipt Req</span>' : '' ?>
                                                        </div>
                                                    </td>
                                                    <td><?= e($p['category']) ?></td>
                                                    <td class="text-end fw-semibold"><?= e((string) $p['points_value']) ?></td>
                                                    <td class="text-end"><?= e((string) $p['generated_codes_count']) ?></td>
                                                    <td>
                                                        <span class="vb-status-pill <?= (int) $p['is_active'] === 1 ? 'vb-status-approved' : 'vb-status-rejected' ?>">
                                                            <?= (int) $p['is_active'] === 1 ? 'Active' : 'Inactive' ?>
                                                        </span>
                                                    </td>
                                                    <td class="text-end">
                                                        <div class="d-inline-flex gap-1">
                                                            <a href="products.php?edit=<?= e((string) $p['id']) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2">Edit</a>
                                                            <form method="POST" action="products.php" class="m-0">
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="action" value="toggle_status">
                                                                <input type="hidden" name="product_id" value="<?= e((string) $p['id']) ?>">
                                                                <button type="submit" class="btn btn-sm <?= (int) $p['is_active'] === 1 ? 'btn-outline-warning' : 'btn-outline-success' ?> py-0 px-2">
                                                                    <?= (int) $p['is_active'] === 1 ? 'Disable' : 'Enable' ?>
                                                                </button>
                                                            </form>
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
