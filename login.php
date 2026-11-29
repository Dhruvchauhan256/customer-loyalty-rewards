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

$error = null;
$emailValue = '';

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    csrf_require_valid_post();

    $emailValue = trim((string) ($_POST['email'] ?? ''));
    $password   = (string) ($_POST['password'] ?? '');

    try {
        $pdo = get_pdo();
        $result = auth_attempt_login($pdo, $emailValue, $password);

        if ($result['success'] && $result['redirect'] !== null) {
            flash_set('success', 'Welcome back! You are now signed in.');
            header('Location: ' . $result['redirect']);
            exit;
        }

        $error = $result['error'] ?? 'Invalid email or password.';
    } catch (Throwable $e) {
        error_log('[VeroBox Login Page Error] ' . $e->getMessage());
        $error = 'Authentication service is temporarily unavailable. Please verify database configuration.';
    }
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                                <div class="small text-white-50">Factory Loyalty Portal</div>
                            </div>
                        </a>

                        <span class="vb-pill-accent mb-3">
                            <i class="fa-solid fa-shield-check"></i> Secure Session Access
                        </span>
                        <h1 class="h3 fw-bold mb-3">Sign in to your loyalty workspace.</h1>
                        <p class="text-white-50 small mb-4">
                            Customers can verify box purchases and redeem rewards. Factory owners access batch management and analytics.
                        </p>
                    </div>

                    <div class="d-flex flex-column gap-3">
                        <div class="vb-feature-item">
                            <span class="vb-feature-icon"><i class="fa-solid fa-key"></i></span>
                            <div class="small">
                                <div class="fw-semibold">Role-Aware Routing</div>
                                <div class="text-white-50">Automatically directs customers and factory administrators to their dedicated portal.</div>
                            </div>
                        </div>
                        <div class="vb-feature-item">
                            <span class="vb-feature-icon"><i class="fa-solid fa-user-shield"></i></span>
                            <div class="small">
                                <div class="fw-semibold">Session Fixation Defense</div>
                                <div class="text-white-50">Every sign-in regenerates session identifiers and enforces CSRF verification.</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-7 p-4 p-md-5">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <div>
                            <h2 class="h4 fw-bold mb-1">Welcome Back</h2>
                            <p class="text-secondary small mb-0">Enter your registered email and password to continue.</p>
                        </div>
                        <a href="index.php" class="btn btn-sm vb-btn-outline">
                            <i class="fa-solid fa-house me-1"></i>Home
                        </a>
                    </div>

                    <?php foreach ($flashes as $flash): ?>
                        <?php
                        $alertClass = match ($flash['type']) {
                            'success' => 'alert-success',
                            'error'   => 'alert-danger',
                            'warning' => 'alert-warning',
                            default   => 'alert-info',
                        };
                        ?>
                        <div class="alert <?= $alertClass ?> py-2 px-3 small" role="alert">
                            <?= e($flash['message']) ?>
                        </div>
                    <?php endforeach; ?>

                    <?php if ($error !== null): ?>
                        <div class="alert alert-danger py-2 px-3 small" role="alert">
                            <i class="fa-solid fa-circle-exclamation me-2"></i><?= e($error) ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="login.php" data-auth-form novalidate>
                        <?= csrf_field() ?>

                        <div class="mb-3">
                            <label for="login_email" class="form-label fw-semibold small">Email Address</label>
                            <input
                                type="email"
                                class="form-control vb-form-control"
                                id="login_email"
                                name="email"
                                value="<?= e($emailValue) ?>"
                                placeholder="you@example.com"
                                autocomplete="email"
                                required
                            >
                        </div>

                        <div class="mb-4">
                            <label for="login_password" class="form-label fw-semibold small">Password</label>
                            <div class="input-group">
                                <input
                                    type="password"
                                    class="form-control vb-form-control"
                                    id="login_password"
                                    name="password"
                                    placeholder="Enter your password"
                                    autocomplete="current-password"
                                    required
                                >
                                <button
                                    type="button"
                                    class="btn btn-outline-secondary"
                                    data-toggle-password="login_password"
                                    aria-label="Toggle password visibility"
                                >
                                    <i class="fa-regular fa-eye"></i>
                                </button>
                            </div>
                        </div>

                        <button type="submit" class="btn vb-btn-primary w-100 mb-3">
                            <i class="fa-solid fa-right-to-bracket me-2"></i>Sign In
                        </button>
                    </form>

                    <div class="text-center pt-3 border-top small text-secondary">
                        New customer? <a href="register.php" class="fw-semibold text-decoration-none" style="color: var(--vb-indigo);">Create a customer account</a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/auth.js"></script>
</body>
</html>
