<?php

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/auth_service.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/flash.php';

app_send_security_headers();
auth_start_session();

if (auth_is_logged_in()) {
    header('Location: ' . auth_role_redirect_path((string) auth_current_role()));
    exit;
}

$errors = [];
$old = [
    'full_name' => '',
    'email'     => '',
    'phone'     => '',
];

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    csrf_require_valid_post();

    $old['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
    $old['email']     = trim((string) ($_POST['email'] ?? ''));
    $old['phone']     = trim((string) ($_POST['phone'] ?? ''));

    try {
        $pdo = get_pdo();
        $result = auth_register_customer($pdo, $_POST);

        if ($result['success']) {
            flash_set('success', 'Account created successfully! Please sign in with your email and password.');
            header('Location: login.php');
            exit;
        }

        $errors = $result['errors'];
    } catch (Throwable $e) {
        error_log('[VeroBox Register Page Error] ' . $e->getMessage());
        $errors['general'] = 'Registration is temporarily unavailable. Please verify database configuration.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Registration — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="assets/css/auth.css" rel="stylesheet">
</head>
<body class="vb-auth-body d-flex align-items-center py-4 py-md-5 px-3">
    <div class="container vb-auth-shell">
        <div class="vb-auth-card">
            <div class="row g-0">
                <div class="col-lg-5 vb-auth-aside p-4 p-md-5 d-flex flex-column justify-content-between">
                    <div>
                        <a href="index.php" class="text-decoration-none text-white d-inline-flex align-items-center gap-3 mb-4">
                            <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                            <div>
                                <div class="h5 mb-0 fw-bold vb-brand-font">VeroBox Rewards</div>
                                <div class="small text-white-50">Customer Loyalty Membership</div>
                            </div>
                        </a>

                        <span class="vb-pill-accent mb-3">
                            <i class="fa-solid fa-award"></i> Free Customer Account
                        </span>
                        <h1 class="h3 fw-bold mb-3">Start earning points from every box.</h1>
                        <p class="text-white-50 small mb-4">
                            Register once to verify inside-box codes, unlock Bronze to Platinum tiers, and claim genuine factory rewards.
                        </p>
                    </div>

                    <div class="d-flex flex-column gap-3">
                        <div class="vb-feature-item">
                            <span class="vb-feature-icon"><i class="fa-solid fa-shield-halved"></i></span>
                            <div class="small">
                                <div class="fw-semibold">Protected Balance</div>
                                <div class="text-white-50">Your loyalty points are tracked in an immutable, auditable ledger.</div>
                            </div>
                        </div>
                        <div class="vb-feature-item">
                            <span class="vb-feature-icon"><i class="fa-solid fa-gift"></i></span>
                            <div class="small">
                                <div class="fw-semibold">Curated Catalog</div>
                                <div class="text-white-50">Redeem vouchers, contractor gear, cashback, and factory bundles.</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-7 p-4 p-md-5">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <div>
                            <h2 class="h4 fw-bold mb-1">Create Customer Account</h2>
                            <p class="text-secondary small mb-0">Fill in your details below to join VeroBox Rewards.</p>
                        </div>
                        <a href="index.php" class="btn btn-sm vb-btn-outline">
                            <i class="fa-solid fa-house me-1"></i>Home
                        </a>
                    </div>

                    <?php if (isset($errors['general'])): ?>
                        <div class="alert alert-danger py-2 px-3 small" role="alert">
                            <i class="fa-solid fa-circle-exclamation me-2"></i><?= e($errors['general']) ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="register.php" data-auth-form novalidate>
                        <?= csrf_field() ?>

                        <div class="mb-3">
                            <label for="reg_full_name" class="form-label fw-semibold small">Full Name</label>
                            <input
                                type="text"
                                class="form-control vb-form-control <?= isset($errors['full_name']) ? 'is-invalid' : '' ?>"
                                id="reg_full_name"
                                name="full_name"
                                value="<?= e($old['full_name']) ?>"
                                placeholder="e.g. Ananya Sharma"
                                autocomplete="name"
                                required
                            >
                            <?php if (isset($errors['full_name'])): ?>
                                <div class="invalid-feedback"><?= e($errors['full_name']) ?></div>
                            <?php endif; ?>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="reg_email" class="form-label fw-semibold small">Email Address</label>
                                <input
                                    type="email"
                                    class="form-control vb-form-control <?= isset($errors['email']) ? 'is-invalid' : '' ?>"
                                    id="reg_email"
                                    name="email"
                                    value="<?= e($old['email']) ?>"
                                    placeholder="you@example.com"
                                    autocomplete="email"
                                    required
                                >
                                <?php if (isset($errors['email'])): ?>
                                    <div class="invalid-feedback"><?= e($errors['email']) ?></div>
                                <?php endif; ?>
                            </div>

                            <div class="col-md-6">
                                <label for="reg_phone" class="form-label fw-semibold small">Mobile Number</label>
                                <input
                                    type="tel"
                                    class="form-control vb-form-control <?= isset($errors['phone']) ? 'is-invalid' : '' ?>"
                                    id="reg_phone"
                                    name="phone"
                                    value="<?= e($old['phone']) ?>"
                                    placeholder="+91 98765 43210"
                                    autocomplete="tel"
                                    required
                                >
                                <?php if (isset($errors['phone'])): ?>
                                    <div class="invalid-feedback"><?= e($errors['phone']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="reg_password" class="form-label fw-semibold small">Password</label>
                            <div class="input-group">
                                <input
                                    type="password"
                                    class="form-control vb-form-control <?= isset($errors['password']) ? 'is-invalid' : '' ?>"
                                    id="reg_password"
                                    name="password"
                                    placeholder="Minimum 8 chars (letters + numbers)"
                                    autocomplete="new-password"
                                    required
                                >
                                <button
                                    type="button"
                                    class="btn btn-outline-secondary"
                                    data-toggle-password="reg_password"
                                    aria-label="Toggle password visibility"
                                >
                                    <i class="fa-regular fa-eye"></i>
                                </button>
                                <?php if (isset($errors['password'])): ?>
                                    <div class="invalid-feedback"><?= e($errors['password']) ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="vb-password-meter mt-2">
                                <div class="vb-password-meter-bar" id="passwordStrengthBar"></div>
                            </div>
                            <div class="form-text" id="passwordStrengthLabel">At least 8 characters with letters &amp; numbers</div>
                        </div>

                        <div class="mb-4">
                            <label for="reg_confirm_password" class="form-label fw-semibold small">Confirm Password</label>
                            <div class="input-group">
                                <input
                                    type="password"
                                    class="form-control vb-form-control <?= isset($errors['confirm_password']) ? 'is-invalid' : '' ?>"
                                    id="reg_confirm_password"
                                    name="confirm_password"
                                    placeholder="Re-enter your password"
                                    autocomplete="new-password"
                                    required
                                >
                                <button
                                    type="button"
                                    class="btn btn-outline-secondary"
                                    data-toggle-password="reg_confirm_password"
                                    aria-label="Toggle confirm password visibility"
                                >
                                    <i class="fa-regular fa-eye"></i>
                                </button>
                                <?php if (isset($errors['confirm_password'])): ?>
                                    <div class="invalid-feedback"><?= e($errors['confirm_password']) ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="form-text" id="passwordMatchHint"></div>
                        </div>

                        <button type="submit" class="btn vb-btn-primary w-100 mb-3">
                            <i class="fa-solid fa-user-plus me-2"></i>Create Account
                        </button>
                    </form>

                    <div class="text-center pt-3 border-top small text-secondary">
                        Already have an account? <a href="login.php" class="fw-semibold text-decoration-none" style="color: var(--vb-indigo);">Sign in here</a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/auth.js"></script>
</body>
</html>
