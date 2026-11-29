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
csrf_require_valid_post();

$adminId = (int) auth_current_user_id();
$batchId = (int) ($_POST['batch_id'] ?? 0);

if ($batchId <= 0) {
    flash_set('error', 'Invalid batch selected for CSV export.');
    header('Location: batches.php');
    exit;
}

try {
    $pdo = get_pdo();
    $export = catalog_export_batch_csv($pdo, $adminId, $batchId, true);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        foreach ($export['rows'] as $row) {
            fputcsv($out, $row);
        }
        fclose($out);
    }
    exit;
} catch (Throwable $e) {
    error_log('[VeroBox CSV Export Error] ' . $e->getMessage());
    flash_set('error', 'Unable to export batch CSV. Verify APP_CODE_ENC_KEY in .env.');
    header('Location: batches.php');
    exit;
}
