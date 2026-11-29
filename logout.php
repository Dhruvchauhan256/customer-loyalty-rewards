<?php

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/flash.php';

app_send_security_headers();

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    csrf_require_valid_post();
}

auth_logout_user();
flash_set('info', 'You have been signed out safely.');

header('Location: login.php');
exit;
