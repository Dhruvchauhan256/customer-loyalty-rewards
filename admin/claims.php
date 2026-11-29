<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/claim_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$adminId      = (int) auth_current_user_id();
$statusFilter = isset($_GET['status']) && $_GET['status'] !== '' ? (string) $_GET['status'] : null;
$reviewId     = (int) ($_GET['review_id'] ?? 0);
$error        = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();

        $action  = (string) ($_POST['action'] ?? 'decision');
        $claimId = (int) ($_POST['claim_id'] ?? 0);

        if ($action === 'retry_credit_points') {
            $awardRes = points_award_for_approved_claim($pdo, $adminId, $claimId);
            if ($awardRes['success']) {
                flash_set(
                    'success',
                    sprintf('Credited %d loyalty points for Claim #%d (Ref: %s).', $awardRes['points_credited'], $claimId, (string) $awardRes['reference_key'])
                );
            } else {
                flash_set('error', $awardRes['error'] ?? 'Could not process points credit.');
            }
            header('Location: claims.php?review_id=' . $claimId);
            exit;
        }

        $decision = (string) ($_POST['decision'] ?? '');
        $notes    = (string) ($_POST['review_notes'] ?? '');

        $res = claim_process_admin_decision($pdo, $adminId, $claimId, $decision, $notes);
        if ($res['success']) {
            $msg = $decision === 'approved'
                ? sprintf('Claim #%d approved and %d loyalty points credited (Ref: %s).', $claimId, $res['points_credited'], (string) $res['ledger_reference'])
                : sprintf('Claim #%d marked as Rejected.', $claimId);
            flash_set('success', $msg);
            header('Location: claims.php' . ($statusFilter !== null ? '?status=' . urlencode($statusFilter) : ''));
            exit;
        }

        flash_set('error', $res['error'] ?? 'Could not process decision.');
        header('Location: claims.php?review_id=' . $claimId);
        exit;
    }

    $claims      = claim_list_for_admin($pdo, $statusFilter);
    $reviewClaim = $reviewId > 0 ? claim_get_for_admin($pdo, $reviewId) : null;
} catch (Throwable $e) {
    error_log('[VeroBox Admin Claims Page Error] ' . $e->getMessage());
    $claims      = [];
    $reviewClaim = null;
    $error       = 'Unable to load purchase claims right now.';
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Verification — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <a href="claims.php" class="vb-nav-link active"><span><i class="fa-solid fa-receipt me-2"></i>Purchase Verification</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">Purchase Claim Verification</h1>
                    <div class="small text-secondary">Inspect customer purchase details, review receipts, and record approval decisions</div>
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
                    <div class="alert alert-warning small"><?= e($error) ?></div>
                <?php endif; ?>

                <div class="row g-3">
                    <div class="col-12 <?= $reviewClaim !== null ? 'col-xl-7' : '' ?>">
                        <div class="vb-panel-card p-3 p-md-4">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                <h2 class="h6 fw-bold mb-0">Submitted Purchase Claims</h2>
                                <div class="d-flex gap-1 flex-wrap">
                                    <a href="claims.php" class="btn btn-sm <?= $statusFilter === null ? 'btn-primary' : 'btn-outline-secondary' ?>">All</a>
                                    <a href="claims.php?status=pending_review" class="btn btn-sm <?= $statusFilter === 'pending_review' ? 'btn-primary' : 'btn-outline-secondary' ?>">Pending Review</a>
                                    <a href="claims.php?status=approved" class="btn btn-sm <?= $statusFilter === 'approved' ? 'btn-primary' : 'btn-outline-secondary' ?>">Approved</a>
                                    <a href="claims.php?status=rejected" class="btn btn-sm <?= $statusFilter === 'rejected' ? 'btn-primary' : 'btn-outline-secondary' ?>">Rejected</a>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0 small">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Claim</th>
                                            <th>Customer</th>
                                            <th>Product</th>
                                            <th>Purchase Date</th>
                                            <th>Status</th>
                                            <th class="text-end">Review</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if ($claims === []): ?>
                                            <tr><td colspan="6" class="text-center text-secondary py-4">No purchase claims match this filter.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($claims as $c): ?>
                                                <?php
                                                $st = (string) $c['verification_status'];
                                                $pill = match ($st) {
                                                    'approved' => 'vb-status-approved',
                                                    'rejected' => 'vb-status-rejected',
                                                    default    => 'vb-status-pending',
                                                };
                                                ?>
                                                <tr>
                                                    <td class="fw-semibold">#<?= e((string) $c['id']) ?></td>
                                                    <td>
                                                        <div class="fw-semibold"><?= e($c['customer_name']) ?></div>
                                                        <div class="text-secondary" style="font-size: 0.75rem;"><?= e($c['customer_email']) ?></div>
                                                    </td>
                                                    <td>
                                                        <div><?= e($c['product_name']) ?></div>
                                                        <div class="text-secondary" style="font-size: 0.75rem;"><?= e($c['sku']) ?> • Code ...<?= e($c['code_last4']) ?></div>
                                                    </td>
                                                    <td class="text-secondary"><?= e((string) ($c['purchase_date'] ?? '—')) ?></td>
                                                    <td><span class="vb-status-pill <?= $pill ?>"><?= e(ucwords(str_replace('_', ' ', $st))) ?></span></td>
                                                    <td class="text-end">
                                                        <a href="claims.php?review_id=<?= e((string) $c['id']) ?><?= $statusFilter !== null ? '&status=' . e(urlencode($statusFilter)) : '' ?>" class="btn btn-sm btn-outline-primary py-0 px-2">
                                                            Inspect
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <?php if ($reviewClaim !== null): ?>
                        <div class="col-12 col-xl-5">
                            <div class="vb-panel-card p-3 p-md-4">
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h2 class="h6 fw-bold mb-0">Claim #<?= e((string) $reviewClaim['id']) ?> Details</h2>
                                    <a href="claims.php" class="small text-decoration-none">Close</a>
                                </div>

                                <dl class="row small g-2 mb-3">
                                    <dt class="col-5 text-secondary">Customer</dt>
                                    <dd class="col-7 mb-1 fw-semibold"><?= e($reviewClaim['customer_name']) ?> (<?= e($reviewClaim['customer_email']) ?>)</dd>

                                    <dt class="col-5 text-secondary">Product / Batch</dt>
                                    <dd class="col-7 mb-1"><?= e($reviewClaim['product_name']) ?> (<?= e($reviewClaim['batch_code']) ?>)</dd>

                                    <dt class="col-5 text-secondary">Masked Box Code</dt>
                                    <dd class="col-7 mb-1"><code>VBX-****-****-<?= e($reviewClaim['code_last4']) ?></code></dd>

                                    <dt class="col-5 text-secondary">Purchase Date</dt>
                                    <dd class="col-7 mb-1"><?= e((string) ($reviewClaim['purchase_date'] ?? '—')) ?></dd>

                                    <dt class="col-5 text-secondary">Store / Dealer</dt>
                                    <dd class="col-7 mb-1"><?= e((string) ($reviewClaim['retailer_name'] ?? '—')) ?></dd>

                                    <dt class="col-5 text-secondary">Declared Amount</dt>
                                    <dd class="col-7 mb-1"><?= $reviewClaim['declared_purchase_amount'] !== null ? e((string) $reviewClaim['declared_purchase_amount']) : '—' ?></dd>

                                    <dt class="col-5 text-secondary">Status</dt>
                                    <dd class="col-7 mb-1 fw-semibold"><?= e(ucwords(str_replace('_', ' ', (string) $reviewClaim['verification_status']))) ?></dd>

                                    <dt class="col-5 text-secondary">Expected Points</dt>
                                    <dd class="col-7 mb-1 fw-semibold"><?= e((string) ($reviewClaim['points_awarded'] ?? 0)) ?> pts</dd>

                                    <dt class="col-5 text-secondary">Credited Points</dt>
                                    <dd class="col-7 mb-1 fw-semibold text-success"><?= e((string) ($reviewClaim['points_credited'] ?? 0)) ?> pts</dd>

                                    <dt class="col-5 text-secondary">Points Status</dt>
                                    <dd class="col-7 mb-1"><?= e(ucwords(str_replace('_', ' ', (string) ($reviewClaim['points_status'] ?? 'unprocessed')))) ?></dd>

                                    <?php if (!empty($reviewClaim['ledger_reference_key'])): ?>
                                        <dt class="col-5 text-secondary">Ledger Ref</dt>
                                        <dd class="col-7 mb-1"><code><?= e($reviewClaim['ledger_reference_key']) ?></code></dd>

                                        <dt class="col-5 text-secondary">Credited At</dt>
                                        <dd class="col-7 mb-1"><?= e((string) ($reviewClaim['points_credited_at'] ?? '—')) ?></dd>
                                    <?php endif; ?>
                                </dl>

                                <?php if (!empty($reviewClaim['receipt_path'])): ?>
                                    <div class="mb-3 p-3 rounded border bg-light d-flex justify-content-between align-items-center">
                                        <span class="small fw-semibold"><i class="fa-solid fa-file-shield me-2 text-primary"></i>Receipt Attachment</span>
                                        <a href="view_receipt.php?claim_id=<?= e((string) $reviewClaim['id']) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary">
                                            <i class="fa-solid fa-eye me-1"></i>View Receipt
                                        </a>
                                    </div>
                                <?php endif; ?>

                                <?php if ((string) $reviewClaim['verification_status'] === 'pending_review'): ?>
                                    <form method="POST" action="claims.php" class="mb-2" onsubmit="return confirm('Approve this purchase claim?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="claim_id" value="<?= e((string) $reviewClaim['id']) ?>">
                                        <input type="hidden" name="decision" value="approved">
                                        <div class="mb-2">
                                            <label class="form-label small fw-semibold" for="approve_notes">Approval Note (Optional)</label>
                                            <input type="text" class="form-control form-control-sm" id="approve_notes" name="review_notes" placeholder="e.g. Receipt matched store invoice">
                                        </div>
                                        <button type="submit" class="btn btn-success btn-sm w-100">
                                            <i class="fa-solid fa-check me-1"></i>Approve Claim
                                        </button>
                                    </form>

                                    <hr>

                                    <form method="POST" action="claims.php" onsubmit="return confirm('Reject this purchase claim? This decision is final.');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="claim_id" value="<?= e((string) $reviewClaim['id']) ?>">
                                        <input type="hidden" name="decision" value="rejected">
                                        <div class="mb-2">
                                            <label class="form-label small fw-semibold" for="reject_notes">Rejection Reason (Required)</label>
                                            <input type="text" class="form-control form-control-sm" id="reject_notes" name="review_notes" placeholder="e.g. Unreadable or mismatched invoice" required minlength="3">
                                        </div>
                                        <button type="submit" class="btn btn-danger btn-sm w-100">
                                            <i class="fa-solid fa-xmark me-1"></i>Reject Claim
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <div class="alert alert-secondary small mb-2">
                                        Reviewed by <strong><?= e($reviewClaim['reviewer_name'] ?? 'System') ?></strong>
                                        on <?= e((string) ($reviewClaim['reviewed_at'] ?? $reviewClaim['updated_at'])) ?>.
                                        <?php if (!empty($reviewClaim['review_notes'])): ?>
                                            <div class="mt-1">Remarks: <?= e($reviewClaim['review_notes']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ((string) $reviewClaim['verification_status'] === 'approved' && (string) ($reviewClaim['points_status'] ?? '') === 'unprocessed'): ?>
                                        <form method="POST" action="claims.php" onsubmit="return confirm('Process pending loyalty points credit for this approved claim?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="retry_credit_points">
                                            <input type="hidden" name="claim_id" value="<?= e((string) $reviewClaim['id']) ?>">
                                            <button type="submit" class="btn btn-primary btn-sm w-100">
                                                <i class="fa-solid fa-coins me-1"></i>Process Points Credit
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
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
