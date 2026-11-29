<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/claim_service.php';
require_once dirname(__DIR__) . '/includes/notification_service.php';

app_send_security_headers();
auth_require_customer('../login.php');

$sessionUser = auth_current_user();
$customerId  = (int) auth_current_user_id();
$errors      = [];
$old         = [
    'box_code'                 => '',
    'purchase_date'            => date('Y-m-d'),
    'retailer_name'            => '',
    'declared_purchase_amount' => '',
];

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    csrf_require_valid_post();

    $old['box_code']                 = trim((string) ($_POST['box_code'] ?? ''));
    $old['purchase_date']            = trim((string) ($_POST['purchase_date'] ?? ''));
    $old['retailer_name']            = trim((string) ($_POST['retailer_name'] ?? ''));
    $old['declared_purchase_amount'] = trim((string) ($_POST['declared_purchase_amount'] ?? ''));

    try {
        $pdo = get_pdo();
        $result = claim_submit_purchase($pdo, $customerId, $_POST, $_FILES['receipt'] ?? []);

        if ($result['success']) {
            flash_set(
                'success',
                sprintf(
                    'Purchase claim #%d submitted successfully! Status: Pending Review. An administrator will verify your receipt shortly.',
                    (int) $result['claim_id']
                )
            );
            header('Location: dashboard.php#purchase-claims');
            exit;
        }

        $errors = $result['errors'];
    } catch (Throwable $e) {
        error_log('[VeroBox Customer Claim Page Error] ' . $e->getMessage());
        $errors['general'] = 'Unable to submit your claim right now. Please try again.';
    }
}

$unreadNotifCount = 0;
try {
    $unreadNotifCount = notification_get_unread_count(get_pdo(), $customerId);
} catch (Throwable $e) {
    $unreadNotifCount = 0;
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Submit Box Claim — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <a href="claim.php" class="vb-nav-link active"><span><i class="fa-solid fa-qrcode me-2"></i>Register Box Code</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">Verify Box Purchase</h1>
                    <div class="small text-secondary">Enter your inside-box security code and upload your purchase receipt</div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <a href="dashboard.php" class="btn vb-btn-outline btn-sm"><i class="fa-solid fa-arrow-left me-1"></i>Back to Dashboard</a>
                    <form method="POST" action="../logout.php" class="m-0">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-right-from-bracket me-1"></i>Logout</button>
                    </form>
                </div>
            </header>

            <main class="vb-content">
                <div class="row justify-content-center">
                    <div class="col-12 col-lg-8">
                        <?php foreach ($flashes as $flash): ?>
                            <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : e($flash['type']) ?> small py-2 px-3"><?= e($flash['message']) ?></div>
                        <?php endforeach; ?>

                        <?php if (isset($errors['general'])): ?>
                            <div class="alert alert-danger small py-2 px-3"><i class="fa-solid fa-circle-exclamation me-2"></i><?= e($errors['general']) ?></div>
                        <?php endif; ?>

                        <div class="vb-panel-card p-4 p-md-5">
                            <div class="d-flex align-items-center gap-3 mb-4">
                                <span class="vb-brand-badge"><i class="fa-solid fa-shield-check"></i></span>
                                <div>
                                    <h2 class="h5 fw-bold mb-0">Submit Purchase Claim</h2>
                                    <div class="small text-secondary">All new claims enter <strong>Pending Review</strong> until verified by the factory owner.</div>
                                </div>
                            </div>

                            <form method="POST" action="claim.php" enctype="multipart/form-data" novalidate>
                                <?= csrf_field() ?>

                                <div class="mb-3">
                                    <label for="claim_box_code" class="form-label fw-semibold small">Unique Box Verification Code</label>
                                    <input
                                        type="text"
                                        class="form-control vb-form-control text-uppercase <?= isset($errors['box_code']) ? 'is-invalid' : '' ?>"
                                        id="claim_box_code"
                                        name="box_code"
                                        value="<?= e($old['box_code']) ?>"
                                        placeholder="VBX-XXXX-XXXX-XXXX"
                                        maxlength="24"
                                        autocomplete="off"
                                        required
                                    >
                                    <?php if (isset($errors['box_code'])): ?>
                                        <div class="invalid-feedback"><?= e($errors['box_code']) ?></div>
                                    <?php else: ?>
                                        <div class="form-text">Printed on the sealed card inside your VeroBox package.</div>
                                    <?php endif; ?>
                                </div>

                                <div class="row g-3 mb-3">
                                    <div class="col-md-6">
                                        <label for="claim_purchase_date" class="form-label fw-semibold small">Purchase Date</label>
                                        <input
                                            type="date"
                                            class="form-control vb-form-control <?= isset($errors['purchase_date']) ? 'is-invalid' : '' ?>"
                                            id="claim_purchase_date"
                                            name="purchase_date"
                                            value="<?= e($old['purchase_date']) ?>"
                                            max="<?= e(date('Y-m-d')) ?>"
                                            min="2020-01-01"
                                            required
                                        >
                                        <?php if (isset($errors['purchase_date'])): ?>
                                            <div class="invalid-feedback"><?= e($errors['purchase_date']) ?></div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="col-md-6">
                                        <label for="claim_amount" class="form-label fw-semibold small">Purchase Amount (Optional)</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            max="9999999.99"
                                            class="form-control vb-form-control <?= isset($errors['declared_purchase_amount']) ? 'is-invalid' : '' ?>"
                                            id="claim_amount"
                                            name="declared_purchase_amount"
                                            value="<?= e($old['declared_purchase_amount']) ?>"
                                            placeholder="e.g. 1250.00"
                                        >
                                        <?php if (isset($errors['declared_purchase_amount'])): ?>
                                            <div class="invalid-feedback"><?= e($errors['declared_purchase_amount']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label for="claim_retailer" class="form-label fw-semibold small">Store / Dealer Name</label>
                                    <input
                                        type="text"
                                        class="form-control vb-form-control <?= isset($errors['retailer_name']) ? 'is-invalid' : '' ?>"
                                        id="claim_retailer"
                                        name="retailer_name"
                                        value="<?= e($old['retailer_name']) ?>"
                                        placeholder="e.g. BuildMart Hardware, Pune"
                                        maxlength="120"
                                        required
                                    >
                                    <?php if (isset($errors['retailer_name'])): ?>
                                        <div class="invalid-feedback"><?= e($errors['retailer_name']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <div class="mb-4">
                                    <label for="claim_receipt" class="form-label fw-semibold small">Purchase Receipt (JPEG, PNG, or PDF — Max 2 MB)</label>
                                    <input
                                        type="file"
                                        class="form-control vb-form-control <?= isset($errors['receipt']) ? 'is-invalid' : '' ?>"
                                        id="claim_receipt"
                                        name="receipt"
                                        accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                        required
                                    >
                                    <?php if (isset($errors['receipt'])): ?>
                                        <div class="invalid-feedback"><?= e($errors['receipt']) ?></div>
                                    <?php else: ?>
                                        <div class="form-text" id="receiptFileFeedback">Upload a clear photo or PDF of your store invoice.</div>
                                    <?php endif; ?>
                                </div>

                                <button type="submit" class="btn vb-btn-primary w-100">
                                    <i class="fa-solid fa-paper-plane me-2"></i>Submit Claim for Verification
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/app.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const fileInput = document.getElementById('claim_receipt');
            const feedback = document.getElementById('receiptFileFeedback');
            if (fileInput && feedback) {
                fileInput.addEventListener('change', () => {
                    const f = fileInput.files && fileInput.files[0];
                    if (!f) {
                        feedback.textContent = 'Upload a clear photo or PDF of your store invoice.';
                        return;
                    }
                    const kb = Math.round(f.size / 1024);
                    feedback.textContent = `Selected: ${f.name} (${kb} KB)`;
                });
            }
        });
    </script>
</body>
</html>
