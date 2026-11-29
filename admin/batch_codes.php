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
$batchId = (int) ($_GET['batch_id'] ?? ($_POST['batch_id'] ?? 0));
$statusFilter = isset($_GET['status']) ? (string) $_GET['status'] : null;

$batch = null;
$codes = [];
$error = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        if (($_POST['action'] ?? '') === 'void_code') {
            $codeId = (int) ($_POST['code_id'] ?? 0);
            $res = catalog_void_single_code($pdo, $adminId, $codeId);
            if ($res['success']) {
                flash_set('success', 'Box code revoked successfully.');
            } else {
                flash_set('error', $res['error'] ?? 'Could not revoke code.');
            }
            header('Location: batch_codes.php?batch_id=' . $batchId);
            exit;
        }
    }

    if ($batchId > 0) {
        $batch = catalog_get_batch($pdo, $batchId);
        if ($batch !== null) {
            $codes = catalog_get_batch_codes($pdo, $batchId, $statusFilter);
        } else {
            $error = 'Batch not found.';
        }
    } else {
        $error = 'Select a batch from Batches & Box Codes to inspect its codes.';
    }
} catch (Throwable $e) {
    error_log('[VeroBox Admin Batch Codes Error] ' . $e->getMessage());
    $error = 'Unable to load batch codes.';
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Batch Codes — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/auth.css" rel="stylesheet">
    <link href="../assets/css/admin.css" rel="stylesheet">
</head>
<body class="vb-admin-body">
    <div class="container py-4">
        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
            <div>
                <h1 class="h5 fw-bold mb-0">
                    Batch Code Tracker <?= $batch !== null ? '— ' . e($batch['batch_code']) : '' ?>
                </h1>
                <?php if ($batch !== null): ?>
                    <div class="small text-secondary"><?= e($batch['product_name']) ?> (<?= e($batch['sku']) ?>) • <?= e((string) $batch['points_per_code']) ?> pts/box</div>
                <?php endif; ?>
            </div>
            <div class="d-flex gap-2">
                <?php if ($batch !== null): ?>
                    <form method="POST" action="export_batch_csv.php" class="m-0">
                        <?= csrf_field() ?>
                        <input type="hidden" name="batch_id" value="<?= e((string) $batch['id']) ?>">
                        <button type="submit" class="btn vb-btn-primary btn-sm"><i class="fa-solid fa-file-csv me-1"></i>Export CSV</button>
                    </form>
                <?php endif; ?>
                <a href="batches.php" class="btn vb-btn-outline btn-sm">Back to Batches</a>
            </div>
        </div>

        <?php foreach ($flashes as $flash): ?>
            <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : e($flash['type']) ?> small py-2 px-3"><?= e($flash['message']) ?></div>
        <?php endforeach; ?>
        <?php if ($error !== null): ?>
            <div class="alert alert-warning small"><?= e($error) ?></div>
        <?php else: ?>
            <div class="vb-panel-card p-3 p-md-4">
                <div class="d-flex gap-2 mb-3 flex-wrap">
                    <a href="batch_codes.php?batch_id=<?= e((string) $batchId) ?>" class="btn btn-sm <?= $statusFilter === null ? 'btn-primary' : 'btn-outline-secondary' ?>">All</a>
                    <a href="batch_codes.php?batch_id=<?= e((string) $batchId) ?>&status=unclaimed" class="btn btn-sm <?= $statusFilter === 'unclaimed' ? 'btn-primary' : 'btn-outline-secondary' ?>">Unused</a>
                    <a href="batch_codes.php?batch_id=<?= e((string) $batchId) ?>&status=claimed" class="btn btn-sm <?= $statusFilter === 'claimed' ? 'btn-primary' : 'btn-outline-secondary' ?>">Claimed</a>
                    <a href="batch_codes.php?batch_id=<?= e((string) $batchId) ?>&status=voided" class="btn btn-sm <?= $statusFilter === 'voided' ? 'btn-primary' : 'btn-outline-secondary' ?>">Revoked</a>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th>ID</th>
                                <th>Masked Box Code</th>
                                <th>Status</th>
                                <th>Claimed By</th>
                                <th>Claimed At</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($codes === []): ?>
                                <tr><td colspan="6" class="text-center text-secondary py-4">No codes found for this filter.</td></tr>
                            <?php else: ?>
                                <?php foreach ($codes as $c): ?>
                                    <?php
                                    $st = (string) $c['status'];
                                    $pill = $st === 'unclaimed' ? 'vb-status-approved' : ($st === 'claimed' ? 'vb-status-pending' : 'vb-status-rejected');
                                    $label = $st === 'unclaimed' ? 'Unused' : ($st === 'voided' ? 'Revoked' : 'Claimed');
                                    ?>
                                    <tr>
                                        <td>#<?= e((string) $c['id']) ?></td>
                                        <td><code>VBX-****-****-<?= e($c['code_last4']) ?></code></td>
                                        <td><span class="vb-status-pill <?= $pill ?>"><?= e($label) ?></span></td>
                                        <td><?= $c['claimed_by_email'] !== null ? e($c['claimed_by_email']) : '—' ?></td>
                                        <td class="text-secondary"><?= $c['claimed_at'] !== null ? e((string) $c['claimed_at']) : '—' ?></td>
                                        <td class="text-end">
                                            <?php if ($st === 'unclaimed'): ?>
                                                <form method="POST" action="batch_codes.php" class="m-0">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="void_code">
                                                    <input type="hidden" name="batch_id" value="<?= e((string) $batchId) ?>">
                                                    <input type="hidden" name="code_id" value="<?= e((string) $c['id']) ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">Revoke</button>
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
        <?php endif; ?>
    </div>
</body>
</html>
