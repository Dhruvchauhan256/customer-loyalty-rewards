<?php

declare(strict_types=1);

/**
 * Protected Admin Receipt Viewer
 *
 * Serves uploaded receipt files only to authenticated administrators after
 * verifying claim ownership, strict filename regex, and realpath confinement.
 */

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/claim_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$claimId = (int) ($_GET['claim_id'] ?? 0);
if ($claimId <= 0) {
    http_response_code(400);
    exit('Invalid claim reference.');
}

try {
    $pdo = get_pdo();
    $stmt = $pdo->prepare('SELECT receipt_path FROM purchase_claims WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $claimId]);
    $row = $stmt->fetch();

    if ($row === false || empty($row['receipt_path'])) {
        http_response_code(404);
        exit('Receipt attachment not found.');
    }

    $safePath = claim_resolve_safe_receipt_path((string) $row['receipt_path']);
    if ($safePath === null) {
        http_response_code(404);
        exit('Receipt file is unavailable.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string) $finfo->file($safePath);

    $allowedViewMimes = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'application/pdf' => 'pdf',
    ];

    if (!array_key_exists($mime, $allowedViewMimes)) {
        http_response_code(415);
        exit('Unsupported receipt format.');
    }

    $ext = $allowedViewMimes[$mime];
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($safePath));
    header('Content-Disposition: inline; filename="claim-' . $claimId . '-receipt.' . $ext . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');

    readfile($safePath);
    exit;
} catch (Throwable $e) {
    error_log('[VeroBox View Receipt Error] ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load receipt right now.');
}
