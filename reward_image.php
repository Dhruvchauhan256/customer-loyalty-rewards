<?php

declare(strict_types=1);

/**
 * Authenticated Reward Image Viewer
 *
 * Serves uploaded reward images stored in uploads/rewards/ to authenticated
 * customers and administrators without exposing filesystem paths.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/reward_service.php';

app_send_security_headers();
auth_require_login('login.php');

$rewardId = (int) ($_GET['id'] ?? 0);
if ($rewardId <= 0) {
    http_response_code(400);
    exit('Invalid reward reference.');
}

try {
    $pdo = get_pdo();
    $reward = reward_get_by_id($pdo, $rewardId);
    if ($reward === null || empty($reward['image_url'])) {
        http_response_code(404);
        exit('Reward image not found.');
    }

    $safePath = reward_resolve_safe_image_path((string) $reward['image_url']);
    if ($safePath === null) {
        http_response_code(404);
        exit('Reward image unavailable.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string) $finfo->file($safePath);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(415);
        exit('Unsupported image format.');
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($safePath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    readfile($safePath);
    exit;
} catch (Throwable $e) {
    error_log('[VeroBox Reward Image Error] ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load image.');
}
