<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';

app_send_security_headers();
auth_require_customer('../login.php');

$user = auth_current_user();
$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Portal — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/auth.css" rel="stylesheet">
</head>
<body class="vb-auth-body d-flex align-items-center py-5 px-3">
    <div class="container" style="max-width: 680px;">
        <div class="vb-auth-card p-4 p-md-5">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div class="d-flex align-items-center gap-3">
                    <span class="vb-brand-badge"><i class="fa-solid fa-user-check"></i></span>
                    <div>
                        <h1 class="h4 mb-0 fw-bold">Customer Session Active</h1>
                        <span class="text-secondary small">Role: <?= e($user['role'] ?? 'customer') ?></span>
                    </div>
                </div>
                <form method="POST" action="../logout.php" class="m-0">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn vb-btn-outline btn-sm">
                        <i class="fa-solid fa-right-from-bracket me-1"></i>Sign Out
                    </button>
                </form>
            </div>

            <?php foreach ($flashes as $flash): ?>
                <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : e($flash['type']) ?> py-2 px-3 small">
                    <?= e($flash['message']) ?>
                </div>
            <?php endforeach; ?>

            <p class="mb-2">Signed in as <strong><?= e($user['full_name'] ?? '') ?></strong> (<?= e($user['email'] ?? '') ?>).</p>
            <p class="text-secondary small mb-0">
                Authentication and customer RBAC protection are verified. Full customer dashboard, purchase claims, and rewards catalog will be built in Tasks 6–8.
            </p>
        </div>
    </div>
</body>
</html>
