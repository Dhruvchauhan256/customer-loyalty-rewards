<?php

declare(strict_types=1);

/**
 * Admin Product Catalog, Batch & Box-Code Management Service
 *
 * Handles:
 * - Product SKU creation, editing, and activation/deactivation
 * - Manufacturing batch creation with CSPRNG unique box codes
 * - HMAC-SHA256 indexing + AES-256-GCM authenticated encryption
 * - Code revocation, batch recall, CSV export, and audit_logs recording
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'code_helper.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'fraud_helper.php';

/**
 * Record an administrative action in audit_logs.
 */
function catalog_log_audit(
    PDO $pdo,
    int $adminId,
    string $action,
    string $targetType,
    int|string $targetId,
    string $details
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (admin_id, action, target_type, target_id, details, ip_address)
         VALUES (:admin_id, :action, :target_type, :target_id, :details, :ip_address)'
    );
    $stmt->execute([
        ':admin_id'    => $adminId,
        ':action'      => mb_substr(trim($action), 0, 80),
        ':target_type' => mb_substr(trim($targetType), 0, 50),
        ':target_id'   => (string) $targetId,
        ':details'     => mb_substr(trim($details), 0, 1000),
        ':ip_address'  => fraud_get_client_ip(),
    ]);
}

/**
 * Validate product input fields.
 *
 * @param array<string, mixed> $input
 * @return array{valid:bool,errors:array<string,string>,clean:array<string,mixed>}
 */
function catalog_validate_product_input(array $input): array
{
    $sku         = strtoupper(trim((string) ($input['sku'] ?? '')));
    $name        = trim((string) ($input['name'] ?? ''));
    $category    = trim((string) ($input['category'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $boxSpec     = trim((string) ($input['box_spec'] ?? ''));
    $unitMrpRaw  = trim((string) ($input['unit_mrp'] ?? '0'));
    $pointsRaw   = trim((string) ($input['points_value'] ?? ''));
    $reqReceipt  = !empty($input['requires_receipt']) ? 1 : 0;
    $isActive    = isset($input['is_active']) ? (!empty($input['is_active']) ? 1 : 0) : 1;

    $errors = [];

    if ($sku === '' || !preg_match('/^[A-Z0-9_-]{3,50}$/', $sku)) {
        $errors['sku'] = 'SKU must be 3–50 characters (letters, numbers, hyphens, or underscores).';
    }

    if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 150) {
        $errors['name'] = 'Product name must be between 2 and 150 characters.';
    }

    if ($category === '' || mb_strlen($category) < 2 || mb_strlen($category) > 80) {
        $errors['category'] = 'Category must be between 2 and 80 characters.';
    }

    if (!is_numeric($unitMrpRaw) || (float) $unitMrpRaw < 0) {
        $errors['unit_mrp'] = 'Unit MRP must be a non-negative number.';
    }

    if (filter_var($pointsRaw, FILTER_VALIDATE_INT) === false || (int) $pointsRaw <= 0) {
        $errors['points_value'] = 'Points value must be a positive whole number.';
    }

    if (mb_strlen($boxSpec) > 100) {
        $errors['box_spec'] = 'Box specification cannot exceed 100 characters.';
    }

    return [
        'valid'  => $errors === [],
        'errors' => $errors,
        'clean'  => [
            'sku'              => $sku,
            'name'             => $name,
            'category'         => $category,
            'description'      => $description !== '' ? $description : null,
            'unit_mrp'         => number_format((float) $unitMrpRaw, 2, '.', ''),
            'points_value'     => (int) $pointsRaw,
            'box_spec'         => $boxSpec !== '' ? $boxSpec : null,
            'requires_receipt' => $reqReceipt,
            'is_active'        => $isActive,
        ],
    ];
}

/**
 * List all factory products with batch & generated code counts.
 *
 * @return array<int, array<string, mixed>>
 */
function catalog_list_products(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        'SELECT p.*,
                COUNT(DISTINCT b.id) AS batch_count,
                COUNT(pc.id) AS generated_codes_count
         FROM products p
         LEFT JOIN batches b ON b.product_id = p.id
         LEFT JOIN product_codes pc ON pc.batch_id = b.id
         GROUP BY p.id
         ORDER BY p.created_at DESC, p.id DESC'
    );
    $stmt->execute();
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch a single product by ID.
 *
 * @return array<string, mixed>|null
 */
function catalog_get_product(PDO $pdo, int $productId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $productId]);
    $row = $stmt->fetch();
    return $row !== false ? $row : null;
}

/**
 * Create a new product SKU and record an audit log.
 *
 * @param array<string, mixed> $input
 * @return array{success:bool,product_id:?int,errors:array<string,string>}
 */
function catalog_create_product(PDO $pdo, int $adminId, array $input): array
{
    $val = catalog_validate_product_input($input);
    if (!$val['valid']) {
        return ['success' => false, 'product_id' => null, 'errors' => $val['errors']];
    }

    $c = $val['clean'];
    $dup = $pdo->prepare('SELECT id FROM products WHERE sku = :sku LIMIT 1');
    $dup->execute([':sku' => $c['sku']]);
    if ($dup->fetch() !== false) {
        return ['success' => false, 'product_id' => null, 'errors' => ['sku' => 'This SKU already exists.']];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO products (sku, name, category, description, unit_mrp, points_value, box_spec, requires_receipt, is_active)
             VALUES (:sku, :name, :category, :description, :unit_mrp, :points_value, :box_spec, :requires_receipt, :is_active)'
        );
        $stmt->execute([
            ':sku'              => $c['sku'],
            ':name'             => $c['name'],
            ':category'         => $c['category'],
            ':description'      => $c['description'],
            ':unit_mrp'         => $c['unit_mrp'],
            ':points_value'     => $c['points_value'],
            ':box_spec'         => $c['box_spec'],
            ':requires_receipt' => $c['requires_receipt'],
            ':is_active'        => $c['is_active'],
        ]);
        $productId = (int) $pdo->lastInsertId();

        catalog_log_audit(
            $pdo,
            $adminId,
            'create_product',
            'product',
            $productId,
            sprintf('Created product %s (%s) worth %d pts.', $c['sku'], $c['name'], $c['points_value'])
        );

        $pdo->commit();
        return ['success' => true, 'product_id' => $productId, 'errors' => []];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Update an existing product SKU and record an audit log.
 *
 * @param array<string, mixed> $input
 * @return array{success:bool,errors:array<string,string>}
 */
function catalog_update_product(PDO $pdo, int $adminId, int $productId, array $input): array
{
    $existing = catalog_get_product($pdo, $productId);
    if ($existing === null) {
        return ['success' => false, 'errors' => ['general' => 'Product not found.']];
    }

    $val = catalog_validate_product_input($input);
    if (!$val['valid']) {
        return ['success' => false, 'errors' => $val['errors']];
    }

    $c = $val['clean'];
    $dup = $pdo->prepare('SELECT id FROM products WHERE sku = :sku AND id <> :id LIMIT 1');
    $dup->execute([':sku' => $c['sku'], ':id' => $productId]);
    if ($dup->fetch() !== false) {
        return ['success' => false, 'errors' => ['sku' => 'Another product already uses this SKU.']];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'UPDATE products
             SET sku = :sku,
                 name = :name,
                 category = :category,
                 description = :description,
                 unit_mrp = :unit_mrp,
                 points_value = :points_value,
                 box_spec = :box_spec,
                 requires_receipt = :requires_receipt,
                 is_active = :is_active
             WHERE id = :id'
        );
        $stmt->execute([
            ':sku'              => $c['sku'],
            ':name'             => $c['name'],
            ':category'         => $c['category'],
            ':description'      => $c['description'],
            ':unit_mrp'         => $c['unit_mrp'],
            ':points_value'     => $c['points_value'],
            ':box_spec'         => $c['box_spec'],
            ':requires_receipt' => $c['requires_receipt'],
            ':is_active'        => $c['is_active'],
            ':id'               => $productId,
        ]);

        catalog_log_audit(
            $pdo,
            $adminId,
            'update_product',
            'product',
            $productId,
            sprintf('Updated product %s (%s), points=%d, active=%d.', $c['sku'], $c['name'], $c['points_value'], $c['is_active'])
        );

        $pdo->commit();
        return ['success' => true, 'errors' => []];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Toggle a product's active status (1 <-> 0) with audit logging.
 *
 * @return array{success:bool,new_status:?int,error:?string}
 */
function catalog_toggle_product_status(PDO $pdo, int $adminId, int $productId): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, sku, is_active FROM products WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $productId]);
        $row = $stmt->fetch();

        if ($row === false) {
            $pdo->rollBack();
            return ['success' => false, 'new_status' => null, 'error' => 'Product not found.'];
        }

        $newStatus = ((int) $row['is_active'] === 1) ? 0 : 1;
        $upd = $pdo->prepare('UPDATE products SET is_active = :status WHERE id = :id');
        $upd->execute([':status' => $newStatus, ':id' => $productId]);

        catalog_log_audit(
            $pdo,
            $adminId,
            $newStatus === 1 ? 'activate_product' : 'deactivate_product',
            'product',
            $productId,
            sprintf('Changed product %s active status to %d.', (string) $row['sku'], $newStatus)
        );

        $pdo->commit();
        return ['success' => true, 'new_status' => $newStatus, 'error' => null];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * List all manufacturing batches with code status breakdown.
 *
 * @return array<int, array<string, mixed>>
 */
function catalog_list_batches(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        "SELECT b.*,
                p.sku,
                p.name AS product_name,
                COUNT(pc.id) AS actual_codes,
                COALESCE(SUM(CASE WHEN pc.status = 'unclaimed' THEN 1 ELSE 0 END), 0) AS unclaimed_count,
                COALESCE(SUM(CASE WHEN pc.status = 'claimed' THEN 1 ELSE 0 END), 0) AS claimed_count,
                COALESCE(SUM(CASE WHEN pc.status = 'voided' THEN 1 ELSE 0 END), 0) AS voided_count
         FROM batches b
         INNER JOIN products p ON p.id = b.product_id
         LEFT JOIN product_codes pc ON pc.batch_id = b.id
         GROUP BY b.id
         ORDER BY b.created_at DESC, b.id DESC"
    );
    $stmt->execute();
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch a single batch with product metadata.
 *
 * @return array<string, mixed>|null
 */
function catalog_get_batch(PDO $pdo, int $batchId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT b.*, p.sku, p.name AS product_name
         FROM batches b
         INNER JOIN products p ON p.id = b.product_id
         WHERE b.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => $batchId]);
    $row = $stmt->fetch();
    return $row !== false ? $row : null;
}

/**
 * Create a manufacturing batch and atomically generate N unique CSPRNG box codes.
 *
 * @param array<string, mixed> $input
 * @return array{success:bool,batch_id:?int,generated_count:int,errors:array<string,string>}
 */
function catalog_create_batch_with_codes(PDO $pdo, int $adminId, array $input): array
{
    $batchCode = strtoupper(trim((string) ($input['batch_code'] ?? '')));
    $productId = (int) ($input['product_id'] ?? 0);
    $totalRaw  = trim((string) ($input['total_codes'] ?? ''));
    $mfgDate   = trim((string) ($input['manufactured_date'] ?? ''));
    $expDate   = trim((string) ($input['expires_at'] ?? ''));
    $notes     = trim((string) ($input['notes'] ?? ''));

    $errors = [];

    if ($batchCode === '' || !preg_match('/^[A-Z0-9_-]{3,50}$/', $batchCode)) {
        $errors['batch_code'] = 'Batch code must be 3–50 characters (letters, numbers, hyphens, underscores).';
    }

    if ($productId <= 0) {
        $errors['product_id'] = 'Please select a valid product.';
    }

    $totalCodes = filter_var($totalRaw, FILTER_VALIDATE_INT);
    if ($totalCodes === false || (int) $totalCodes < 1 || (int) $totalCodes > 5000) {
        $errors['total_codes'] = 'Quantity must be between 1 and 5,000 codes per batch.';
    }

    if ($mfgDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $mfgDate)) {
        $errors['manufactured_date'] = 'Please enter a valid manufacturing date (YYYY-MM-DD).';
    }

    if ($expDate !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expDate) || ($mfgDate !== '' && $expDate < $mfgDate))) {
        $errors['expires_at'] = 'Expiry date must be a valid date on or after manufacturing date.';
    }

    if ($errors !== []) {
        return ['success' => false, 'batch_id' => null, 'generated_count' => 0, 'errors' => $errors];
    }

    $product = catalog_get_product($pdo, $productId);
    if ($product === null || (int) $product['is_active'] !== 1) {
        return [
            'success'         => false,
            'batch_id'        => null,
            'generated_count' => 0,
            'errors'          => ['product_id' => 'Selected product must exist and be active.'],
        ];
    }

    $dupBatch = $pdo->prepare('SELECT id FROM batches WHERE batch_code = :code LIMIT 1');
    $dupBatch->execute([':code' => $batchCode]);
    if ($dupBatch->fetch() !== false) {
        return [
            'success'         => false,
            'batch_id'        => null,
            'generated_count' => 0,
            'errors'          => ['batch_code' => 'This batch code already exists.'],
        ];
    }

    // Validate crypto keys up front before opening a DB transaction.
    $hmacKey = app_require_crypto_key('APP_CODE_HMAC_KEY');
    $encKey  = app_require_crypto_key('APP_CODE_ENC_KEY');

    $qty = (int) $totalCodes;
    $pointsPerCode = (int) $product['points_value'];

    $pdo->beginTransaction();
    try {
        $batchStmt = $pdo->prepare(
            "INSERT INTO batches (batch_code, product_id, total_codes, points_per_code, manufactured_date, expires_at, status, notes, created_by)
             VALUES (:batch_code, :product_id, :total_codes, :points_per_code, :manufactured_date, :expires_at, 'active', :notes, :created_by)"
        );
        $batchStmt->execute([
            ':batch_code'        => $batchCode,
            ':product_id'        => $productId,
            ':total_codes'       => $qty,
            ':points_per_code'   => $pointsPerCode,
            ':manufactured_date' => $mfgDate,
            ':expires_at'        => $expDate !== '' ? $expDate : null,
            ':notes'             => $notes !== '' ? mb_substr($notes, 0, 255) : null,
            ':created_by'        => $adminId,
        ]);
        $batchId = (int) $pdo->lastInsertId();

        $codeInsertStmt = $pdo->prepare(
            "INSERT INTO product_codes (batch_id, code_hash, code_encrypted, code_last4, status)
             VALUES (:batch_id, :code_hash, :code_encrypted, :code_last4, 'unclaimed')"
        );

        $seenHashes = [];
        for ($i = 0; $i < $qty; $i++) {
            $attempts = 0;
            do {
                $attempts++;
                if ($attempts > 10) {
                    throw new RuntimeException('Unable to generate unique box code after retries.');
                }
                $plainCode = code_generate_one();
                $codeHash  = code_hmac_hash($plainCode, $hmacKey);
            } while (isset($seenHashes[$codeHash]));

            $seenHashes[$codeHash] = true;
            $encrypted = code_encrypt($plainCode, $codeHash, $encKey);
            $last4     = code_last4($plainCode);

            $codeInsertStmt->execute([
                ':batch_id'       => $batchId,
                ':code_hash'      => $codeHash,
                ':code_encrypted' => $encrypted,
                ':code_last4'     => $last4,
            ]);
        }

        catalog_log_audit(
            $pdo,
            $adminId,
            'create_batch',
            'batch',
            $batchId,
            sprintf('Created batch %s for %s with %d unique codes (%d pts each).', $batchCode, (string) $product['sku'], $qty, $pointsPerCode)
        );

        $pdo->commit();
        return ['success' => true, 'batch_id' => $batchId, 'generated_count' => $qty, 'errors' => []];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Update a batch status (active, paused, recalled).
 * Recalling a batch automatically voids all remaining unclaimed codes.
 *
 * @return array{success:bool,voided_codes:int,error:?string}
 */
function catalog_update_batch_status(PDO $pdo, int $adminId, int $batchId, string $newStatus): array
{
    if (!in_array($newStatus, ['active', 'paused', 'recalled'], true)) {
        return ['success' => false, 'voided_codes' => 0, 'error' => 'Invalid batch status.'];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, batch_code, status FROM batches WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $batchId]);
        $batch = $stmt->fetch();

        if ($batch === false) {
            $pdo->rollBack();
            return ['success' => false, 'voided_codes' => 0, 'error' => 'Batch not found.'];
        }

        $upd = $pdo->prepare('UPDATE batches SET status = :status WHERE id = :id');
        $upd->execute([':status' => $newStatus, ':id' => $batchId]);

        $voidedCount = 0;
        if ($newStatus === 'recalled') {
            $voidStmt = $pdo->prepare(
                "UPDATE product_codes SET status = 'voided' WHERE batch_id = :batch_id AND status = 'unclaimed'"
            );
            $voidStmt->execute([':batch_id' => $batchId]);
            $voidedCount = $voidStmt->rowCount();
        }

        catalog_log_audit(
            $pdo,
            $adminId,
            $newStatus === 'recalled' ? 'recall_batch' : 'update_batch_status',
            'batch',
            $batchId,
            sprintf(
                'Batch %s status set to %s (voided %d unclaimed codes).',
                (string) $batch['batch_code'],
                $newStatus,
                $voidedCount
            )
        );

        $pdo->commit();
        return ['success' => true, 'voided_codes' => $voidedCount, 'error' => null];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Revoke (void) a single unclaimed box code. Claimed codes cannot be voided.
 *
 * @return array{success:bool,error:?string}
 */
function catalog_void_single_code(PDO $pdo, int $adminId, int $codeId): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, batch_id, code_last4, status FROM product_codes WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $codeId]);
        $code = $stmt->fetch();

        if ($code === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Box code not found.'];
        }

        if ($code['status'] !== 'unclaimed') {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Only unclaimed (unused) codes can be revoked.'];
        }

        $upd = $pdo->prepare("UPDATE product_codes SET status = 'voided' WHERE id = :id");
        $upd->execute([':id' => $codeId]);

        catalog_log_audit(
            $pdo,
            $adminId,
            'void_code',
            'product_code',
            $codeId,
            sprintf('Revoked unclaimed box code ...%s in batch #%d.', (string) $code['code_last4'], (int) $code['batch_id'])
        );

        $pdo->commit();
        return ['success' => true, 'error' => null];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * List masked codes in a batch for Admin tracking (never decrypts in list view).
 *
 * @return array<int, array<string, mixed>>
 */
function catalog_get_batch_codes(PDO $pdo, int $batchId, ?string $statusFilter = null): array
{
    $sql = 'SELECT pc.id, pc.batch_id, pc.code_last4, pc.status, pc.claimed_at, pc.created_at,
                   u.email AS claimed_by_email
            FROM product_codes pc
            LEFT JOIN users u ON u.id = pc.claimed_by
            WHERE pc.batch_id = :batch_id';
    $params = [':batch_id' => $batchId];

    if ($statusFilter !== null && in_array($statusFilter, ['unclaimed', 'claimed', 'voided'], true)) {
        $sql .= ' AND pc.status = :status';
        $params[':status'] = $statusFilter;
    }

    $sql .= ' ORDER BY pc.id ASC LIMIT 500';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll() ?: [];
}

/**
 * Neutralize potential spreadsheet formula injection in CSV cell values.
 */
function catalog_csv_safe_cell(string $value): string
{
    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

/**
 * Decrypt and prepare manufacturing CSV rows for an authorized Admin export.
 *
 * @return array{filename:string,rows:array<int, array<int, string>>}
 */
function catalog_export_batch_csv(PDO $pdo, int $adminId, int $batchId, bool $unclaimedOnly = true): array
{
    $batch = catalog_get_batch($pdo, $batchId);
    if ($batch === null) {
        throw new RuntimeException('Batch not found for export.');
    }

    $encKey = app_require_crypto_key('APP_CODE_ENC_KEY');

    $sql = 'SELECT code_hash, code_encrypted, status
            FROM product_codes
            WHERE batch_id = :batch_id';
    if ($unclaimedOnly) {
        $sql .= " AND status = 'unclaimed'";
    }
    $sql .= ' ORDER BY id ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':batch_id' => $batchId]);
    $codes = $stmt->fetchAll() ?: [];

    $rows = [
        ['Batch Code', 'Product SKU', 'Product Name', 'Points Value', 'Verification Code', 'Status', 'Expires At'],
    ];

    foreach ($codes as $row) {
        $normalized = code_decrypt((string) $row['code_encrypted'], (string) $row['code_hash'], $encKey);
        $formatted  = code_format($normalized);

        $rows[] = [
            catalog_csv_safe_cell((string) $batch['batch_code']),
            catalog_csv_safe_cell((string) $batch['sku']),
            catalog_csv_safe_cell((string) $batch['product_name']),
            (string) $batch['points_per_code'],
            $formatted,
            (string) $row['status'],
            (string) ($batch['expires_at'] ?? 'No Expiry'),
        ];
    }

    catalog_log_audit(
        $pdo,
        $adminId,
        'export_batch_csv',
        'batch',
        $batchId,
        sprintf('Exported %d box codes for batch %s (unclaimed_only=%d).', count($codes), (string) $batch['batch_code'], $unclaimedOnly ? 1 : 0)
    );

    $safeBatch = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $batch['batch_code']);
    return [
        'filename' => 'verobox-batch-' . $safeBatch . '.csv',
        'rows'     => $rows,
    ];
}
