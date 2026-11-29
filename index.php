<?php

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/auth_service.php';
require_once __DIR__ . '/includes/csrf.php';

app_send_security_headers();
auth_start_session();

if (auth_is_logged_in()) {
    header('Location: ' . auth_role_redirect_path((string) auth_current_role()));
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?> — Factory Loyalty Platform</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="assets/css/auth.css" rel="stylesheet">
</head>
<body class="vb-auth-body d-flex align-items-center py-5 px-3">
    <div class="container vb-auth-shell">
        <div class="vb-auth-card">
            <div class="row g-0">
                <div class="col-lg-7 p-4 p-md-5 d-flex flex-column justify-content-between">
                    <div>
                        <div class="d-flex align-items-center gap-3 mb-4">
                            <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                            <div>
                                <h1 class="h4 mb-0 fw-bold">VeroBox Rewards</h1>
                                <span class="text-secondary small">Verified Factory Loyalty Platform</span>
                            </div>
                        </div>

                        <span class="badge rounded-pill text-bg-light border px-3 py-2 mb-3 text-primary fw-semibold">
                            <i class="fa-solid fa-shield-halved me-1 text-success"></i> Authentic Box Purchase Verification
                        </span>

                        <h2 class="display-6 fw-bold mb-3">Turn Every Sealed Box Purchase Into Real Rewards.</h2>
                        <p class="text-secondary mb-4">
                            Verify the unique security code sealed inside your VeroBox product package, collect loyalty points, and redeem exclusive factory rewards.
                        </p>

                        <div class="d-flex flex-wrap gap-3">
                            <a href="login.php" class="btn vb-btn-primary px-4">
                                <i class="fa-solid fa-right-to-bracket me-2"></i>Sign In to Account
                            </a>
                            <a href="register.php" class="btn vb-btn-outline px-4">
                                <i class="fa-solid fa-user-plus me-2"></i>Create Customer Account
                            </a>
                        </div>
                    </div>

                    <div class="pt-4 mt-4 border-top d-flex flex-wrap gap-4 small text-secondary">
                        <span><i class="fa-solid fa-lock text-primary me-1"></i> Session &amp; CSRF Protected</span>
                        <span><i class="fa-solid fa-fingerprint text-info me-1"></i> Single-Use Box Codes</span>
                        <span><i class="fa-solid fa-award text-success me-1"></i> Auditable Points Ledger</span>
                    </div>
                </div>

                <div class="col-lg-5 vb-auth-aside p-4 p-md-5 d-flex flex-column justify-content-center gap-3">
                    <span class="vb-pill-accent align-self-start">
                        <i class="fa-solid fa-sparkles"></i> How VeroBox Works
                    </span>

                    <div class="vb-feature-item">
                        <span class="vb-feature-icon"><i class="fa-solid fa-box"></i></span>
                        <div>
                            <div class="fw-semibold">1. Unseal Your Product Box</div>
                            <div class="small text-white-50">Locate the tamper-protected verification code printed inside the factory box.</div>
                        </div>
                    </div>

                    <div class="vb-feature-item">
                        <span class="vb-feature-icon"><i class="fa-solid fa-circle-check"></i></span>
                        <div>
                            <div class="fw-semibold">2. Verify &amp; Earn Points</div>
                            <div class="small text-white-50">Each unique code is verified once against factory batches to credit your wallet.</div>
                        </div>
                    </div>

                    <div class="vb-feature-item">
                        <span class="vb-feature-icon"><i class="fa-solid fa-gift"></i></span>
                        <div>
                            <div class="fw-semibold">3. Redeem Factory Rewards</div>
                            <div class="small text-white-50">Exchange points for vouchers, merchandise, cashback, and product bundles.</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
