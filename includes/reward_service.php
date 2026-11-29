<?php

declare(strict_types=1);

/**
 * Reward Catalog & Redemption Processing Service
 *
 * Inventory & Points Workflow:
 * 1. Customer submits redemption -> locks user + reward (FOR UPDATE), checks
 *    (points_balance - SUM(pending redemptions)) >= total_cost and stock >= qty,
 *    reserves stock immediately, and creates redemption with status = 'pending'.
 *    Points are NOT deducted yet.
 * 2. Admin approves pending redemption -> atomically deducts points via
 *    ledger_apply_entry() (UNIQUE reference_key 'redeem_reward:redemption:<id>'),
 *    updates status = 'approved', and logs audit_logs.
 * 3. Admin rejects pending redemption -> atomically restores reserved stock,
 *    marks status = 'rejected' with admin_notes, and logs audit_logs.
 * 4. Admin can advance approved -> dispatched -> completed.
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ledger_helper.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_catalog_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'notification_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'email_service.php';

const REWARD_ALLOWED_CATEGORIES = ['merchandise', 'voucher', 'cashback', 'product_bundle'];

function reward_upload_dir(): string
{
    return UPLOADS_PATH . DIRECTORY_SEPARATOR . 'rewards';
}

/**
 * Validate an optional uploaded reward image (JPEG, PNG, or WebP).
 *
 * @param array<string, mixed> $file
 * @return array{valid:bool,has_file:bool,safe_filename:?string,error:?string}
 */
function reward_validate_image_upload(array $file, bool $requireHttpUploadedFile = true): array
{
    if (!isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['valid' => true, 'has_file' => false, 'safe_filename' => null, 'error' => null];
    }

    if (is_array($file['error']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
        return ['valid' => false, 'has_file' => true, 'safe_filename' => null, 'error' => 'Reward image upload failed.'];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_file($tmpPath)) {
        return ['valid' => false, 'has_file' => true, 'safe_filename' => null, 'error' => 'Uploaded image file is missing.'];
    }

    if ($requireHttpUploadedFile && !is_uploaded_file($tmpPath)) {
        return ['valid' => false, 'has_file' => true, 'safe_filename' => null, 'error' => 'Untrusted upload source rejected.'];
    }

    $origExt = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if ($origExt !== '' && !in_array($origExt, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return ['valid' => false, 'has_file' => true, 'safe_filename' => null, 'error' => 'Only JPG, PNG, or WebP reward images are allowed.'];
    }

    $limit = max(102400, env_int('MAX_RECEIPT_UPLOAD_BYTES', 2097152));
    $size  = filesize($tmpPath);
    if ($size === false || $size <= 0 || $size > $limit) {
        return ['valid' => false, 'has_file' => true, 'safe_filename' => null, 'error' => 'Reward image must be under 2 MB.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = (string) $finfo->file($tmpPath);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    if (!array_key_exists($mime, $allowed) || @getimagesize($tmpPath) === false) {
        return ['valid' => false, 'has_file' => true, 'safe_filename' => null, 'error' => 'Uploaded file is not a valid JPEG, PNG, or WebP image.'];
    }

    return [
        'valid'         => true,
        'has_file'      => true,
        'safe_filename' => 'rwd_' . bin2hex(random_bytes(16)) . '.' . $allowed[$mime],
        'error'         => null,
    ];
}

/**
 * Safely resolve a stored reward image filename inside uploads/rewards/.
 */
function reward_resolve_safe_image_path(string $storedFilename, ?string $baseDir = null): ?string
{
    $clean = trim($storedFilename);
    if ($clean === '' || basename($clean) !== $clean || !preg_match('/^rwd_[a-f0-9]{32}\.(jpg|png|webp)$/', $clean)) {
        return null;
    }

    $realBase = realpath($baseDir ?? reward_upload_dir());
    if ($realBase === false) {
        return null;
    }

    $realFile = realpath($realBase . DIRECTORY_SEPARATOR . $clean);
    if ($realFile === false || !is_file($realFile) || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $realFile;
}

/**
 * Validate admin reward input fields.
 *
 * @param array<string, mixed> $input
 * @return array{valid:bool,errors:array<string,string>,clean:array<string,mixed>}
 */
function reward_validate_input(array $input): array
{
    $title       = trim((string) ($input['title'] ?? ''));
    $category    = trim((string) ($input['category'] ?? ''));
    $description = trim((string) ($input['description'] ?? ''));
    $valueRaw    = trim((string) ($input['monetary_value'] ?? '0'));
    $costRaw     = trim((string) ($input['points_cost'] ?? ''));
    $stockRaw    = trim((string) ($input['stock_quantity'] ?? '0'));
    $isActive    = isset($input['is_active']) ? (!empty($input['is_active']) ? 1 : 0) : 1;

    $errors = [];

    if ($title === '' || mb_strlen($title) < 2 || mb_strlen($title) > 150) {
        $errors['title'] = 'Reward title must be between 2 and 150 characters.';
    }

    if (!in_array($category, REWARD_ALLOWED_CATEGORIES, true)) {
        $errors['category'] = 'Please select a valid reward category.';
    }

    if (!is_numeric($valueRaw) || (float) $valueRaw < 0) {
        $errors['monetary_value'] = 'Monetary value must be non-negative.';
    }

    if (filter_var($costRaw, FILTER_VALIDATE_INT) === false || (int) $costRaw <= 0) {
        $errors['points_cost'] = 'Required points must be a positive whole number.';
    }

    if (filter_var($stockRaw, FILTER_VALIDATE_INT) === false || (int) $stockRaw < 0) {
        $errors['stock_quantity'] = 'Available quantity must be zero or greater.';
    }

    return [
        'valid'  => $errors === [],
        'errors' => $errors,
        'clean'  => [
            'title'          => $title,
            'category'       => $category,
            'description'    => $description !== '' ? $description : null,
            'monetary_value' => number_format((float) $valueRaw, 2, '.', ''),
            'points_cost'    => (int) $costRaw,
            'stock_quantity' => (int) $stockRaw,
            'is_active'      => $isActive,
        ],
    ];
}

/**
 * List all rewards for Admin management.
 *
 * @return array<int, array<string, mixed>>
 */
function reward_list_all(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT * FROM rewards ORDER BY created_at DESC, id DESC');
    $stmt->execute();
    return $stmt->fetchAll() ?: [];
}

/**
 * Fetch a single reward by ID.
 *
 * @return array<string, mixed>|null
 */
function reward_get_by_id(PDO $pdo, int $rewardId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM rewards WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $rewardId]);
    $row = $stmt->fetch();
    return $row !== false ? $row : null;
}

/**
 * Create a new reward catalog entry (with optional image upload).
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $fileInput
 * @return array{success:bool,reward_id:?int,errors:array<string,string>}
 */
function reward_create(
    PDO $pdo,
    int $adminId,
    array $input,
    array $fileInput = [],
    bool $requireHttpUploadedFile = true,
    ?string $uploadDir = null
): array {
    $val = reward_validate_input($input);
    $errors = $val['errors'];

    $imgCheck = reward_validate_image_upload($fileInput, $requireHttpUploadedFile);
    if (!$imgCheck['valid']) {
        $errors['image'] = (string) $imgCheck['error'];
    }

    if ($errors !== []) {
        return ['success' => false, 'reward_id' => null, 'errors' => $errors];
    }

    $destPath = null;
    $imageRef = null;
    if ($imgCheck['has_file'] && $imgCheck['safe_filename'] !== null) {
        $dir = $uploadDir ?? reward_upload_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return ['success' => false, 'reward_id' => null, 'errors' => ['image' => 'Image storage unavailable.']];
        }
        $destPath = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $imgCheck['safe_filename'];
        $moved = $requireHttpUploadedFile
            ? @move_uploaded_file((string) $fileInput['tmp_name'], $destPath)
            : @copy((string) $fileInput['tmp_name'], $destPath);
        if (!$moved) {
            return ['success' => false, 'reward_id' => null, 'errors' => ['image' => 'Failed to store reward image.']];
        }
        $imageRef = $imgCheck['safe_filename'];
    }

    $c = $val['clean'];
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO rewards (title, category, description, monetary_value, points_cost, stock_quantity, image_url, is_active)
             VALUES (:title, :category, :description, :monetary_value, :points_cost, :stock_quantity, :image_url, :is_active)'
        );
        $stmt->execute([
            ':title'          => $c['title'],
            ':category'       => $c['category'],
            ':description'    => $c['description'],
            ':monetary_value' => $c['monetary_value'],
            ':points_cost'    => $c['points_cost'],
            ':stock_quantity' => $c['stock_quantity'],
            ':image_url'      => $imageRef,
            ':is_active'      => $c['is_active'],
        ]);
        $rewardId = (int) $pdo->lastInsertId();

        catalog_log_audit(
            $pdo,
            $adminId,
            'create_reward',
            'reward',
            $rewardId,
            sprintf('Created reward "%s" (%d pts, stock %d).', $c['title'], $c['points_cost'], $c['stock_quantity'])
        );

        $pdo->commit();
        return ['success' => true, 'reward_id' => $rewardId, 'errors' => []];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($destPath !== null) {
            @unlink($destPath);
        }
        throw $e;
    }
}

/**
 * Update an existing reward (preserving existing image unless a new one is uploaded).
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $fileInput
 * @return array{success:bool,errors:array<string,string>}
 */
function reward_update(
    PDO $pdo,
    int $adminId,
    int $rewardId,
    array $input,
    array $fileInput = [],
    bool $requireHttpUploadedFile = true,
    ?string $uploadDir = null
): array {
    $existing = reward_get_by_id($pdo, $rewardId);
    if ($existing === null) {
        return ['success' => false, 'errors' => ['general' => 'Reward not found.']];
    }

    $val = reward_validate_input($input);
    $errors = $val['errors'];

    $imgCheck = reward_validate_image_upload($fileInput, $requireHttpUploadedFile);
    if (!$imgCheck['valid']) {
        $errors['image'] = (string) $imgCheck['error'];
    }

    if ($errors !== []) {
        return ['success' => false, 'errors' => $errors];
    }

    $destPath = null;
    $imageRef = $existing['image_url'];
    if ($imgCheck['has_file'] && $imgCheck['safe_filename'] !== null) {
        $dir = $uploadDir ?? reward_upload_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return ['success' => false, 'errors' => ['image' => 'Image storage unavailable.']];
        }
        $destPath = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $imgCheck['safe_filename'];
        $moved = $requireHttpUploadedFile
            ? @move_uploaded_file((string) $fileInput['tmp_name'], $destPath)
            : @copy((string) $fileInput['tmp_name'], $destPath);
        if (!$moved) {
            return ['success' => false, 'errors' => ['image' => 'Failed to store reward image.']];
        }
        $imageRef = $imgCheck['safe_filename'];
    }

    $c = $val['clean'];
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'UPDATE rewards
             SET title = :title,
                 category = :category,
                 description = :description,
                 monetary_value = :monetary_value,
                 points_cost = :points_cost,
                 stock_quantity = :stock_quantity,
                 image_url = :image_url,
                 is_active = :is_active
             WHERE id = :id'
        );
        $stmt->execute([
            ':title'          => $c['title'],
            ':category'       => $c['category'],
            ':description'    => $c['description'],
            ':monetary_value' => $c['monetary_value'],
            ':points_cost'    => $c['points_cost'],
            ':stock_quantity' => $c['stock_quantity'],
            ':image_url'      => $imageRef,
            ':is_active'      => $c['is_active'],
            ':id'             => $rewardId,
        ]);

        catalog_log_audit(
            $pdo,
            $adminId,
            'update_reward',
            'reward',
            $rewardId,
            sprintf('Updated reward "%s" (%d pts, stock %d, active %d).', $c['title'], $c['points_cost'], $c['stock_quantity'], $c['is_active'])
        );

        $pdo->commit();
        return ['success' => true, 'errors' => []];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($destPath !== null) {
            @unlink($destPath);
        }
        throw $e;
    }
}

/**
 * Toggle reward active status (1 <-> 0).
 *
 * @return array{success:bool,new_status:?int,error:?string}
 */
function reward_toggle_status(PDO $pdo, int $adminId, int $rewardId): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, title, is_active FROM rewards WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $rewardId]);
        $row = $stmt->fetch();

        if ($row === false) {
            $pdo->rollBack();
            return ['success' => false, 'new_status' => null, 'error' => 'Reward not found.'];
        }

        $newStatus = ((int) $row['is_active'] === 1) ? 0 : 1;
        $upd = $pdo->prepare('UPDATE rewards SET is_active = :st WHERE id = :id');
        $upd->execute([':st' => $newStatus, ':id' => $rewardId]);

        catalog_log_audit(
            $pdo,
            $adminId,
            $newStatus === 1 ? 'activate_reward' : 'deactivate_reward',
            'reward',
            $rewardId,
            sprintf('Changed reward "%s" active status to %d.', (string) $row['title'], $newStatus)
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
 * List active rewards for the customer catalog.
 *
 * @return array<int, array<string, mixed>>
 */
function reward_list_catalog_for_customer(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        'SELECT id, title, category, description, monetary_value, points_cost, stock_quantity, image_url
         FROM rewards
         WHERE is_active = 1
         ORDER BY points_cost ASC, id ASC'
    );
    $stmt->execute();
    return $stmt->fetchAll() ?: [];
}

/**
 * Compute points already committed to pending redemptions for $customerId.
 */
function redemption_get_pending_reserved_points(PDO $pdo, int $customerId): int
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(points_spent), 0)
         FROM redemptions
         WHERE user_id = :uid AND status = 'pending'"
    );
    $stmt->execute([':uid' => $customerId]);
    return (int) $stmt->fetchColumn();
}

/**
 * Submit a customer reward redemption request atomically:
 * - Locks user & reward rows (FOR UPDATE)
 * - Verifies (points_balance - pending_reserved_points) >= total_cost
 * - Reserves stock immediately (stock_quantity - quantity)
 * - Inserts redemption in 'pending' status (points deducted only on Admin approval)
 *
 * @return array{success:bool,redemption_id:?int,redemption_ref:?string,error:?string}
 */
function redemption_submit_request(
    PDO $pdo,
    int $customerId,
    int $rewardId,
    int $quantity,
    string $deliveryInfo
): array {
    $cleanDelivery = trim($deliveryInfo);

    if ($customerId <= 0 || $rewardId <= 0) {
        return ['success' => false, 'redemption_id' => null, 'redemption_ref' => null, 'error' => 'Invalid customer or reward selection.'];
    }

    if ($quantity < 1 || $quantity > 10) {
        return ['success' => false, 'redemption_id' => null, 'redemption_ref' => null, 'error' => 'Redemption quantity must be between 1 and 10.'];
    }

    if (mb_strlen($cleanDelivery) < 5 || mb_strlen($cleanDelivery) > 500) {
        return ['success' => false, 'redemption_id' => null, 'redemption_ref' => null, 'error' => 'Please provide delivery or voucher contact details (5–500 characters).'];
    }

    $pdo->beginTransaction();
    try {
        // Lock customer row to serialize concurrent redemption requests.
        $userStmt = $pdo->prepare(
            "SELECT id, points_balance, status
             FROM users
             WHERE id = :uid AND role = 'customer'
             FOR UPDATE"
        );
        $userStmt->execute([':uid' => $customerId]);
        $userRow = $userStmt->fetch();

        if ($userRow === false || $userRow['status'] !== 'active') {
            $pdo->rollBack();
            return ['success' => false, 'redemption_id' => null, 'redemption_ref' => null, 'error' => 'Your account is not eligible to redeem rewards.'];
        }

        // Lock reward row to serialize stock reservation.
        $rewStmt = $pdo->prepare(
            'SELECT id, title, points_cost, stock_quantity, is_active
             FROM rewards
             WHERE id = :rid
             FOR UPDATE'
        );
        $rewStmt->execute([':rid' => $rewardId]);
        $rewardRow = $rewStmt->fetch();

        if ($rewardRow === false || (int) $rewardRow['is_active'] !== 1) {
            $pdo->rollBack();
            return ['success' => false, 'redemption_id' => null, 'redemption_ref' => null, 'error' => 'This reward is currently unavailable.'];
        }

        $unitCost = (int) $rewardRow['points_cost'];
        $stock    = (int) $rewardRow['stock_quantity'];
        $totalCost = $unitCost * $quantity;

        if ($stock < $quantity) {
            $pdo->rollBack();
            return ['success' => false, 'redemption_id' => null, 'redemption_ref' => null, 'error' => 'Insufficient reward stock available.'];
        }

        $balance = (int) $userRow['points_balance'];
        $pendingReserved = redemption_get_pending_reserved_points($pdo, $customerId);
        $spendablePoints = $balance - $pendingReserved;

        if ($spendablePoints < $totalCost) {
            $pdo->rollBack();
            return [
                'success'        => false,
                'redemption_id'  => null,
                'redemption_ref' => null,
                'error'          => sprintf(
                    'Insufficient available points. You need %d pts (available after pending requests: %d pts).',
                    $totalCost,
                    max(0, $spendablePoints)
                ),
            ];
        }

        // Reserve stock atomically.
        $updStock = $pdo->prepare(
            'UPDATE rewards
             SET stock_quantity = stock_quantity - :qty
             WHERE id = :rid AND stock_quantity >= :qty_check AND is_active = 1'
        );
        $updStock->execute([
            ':qty'       => $quantity,
            ':rid'       => $rewardId,
            ':qty_check' => $quantity,
        ]);
        if ($updStock->rowCount() !== 1) {
            $pdo->rollBack();
            return ['success' => false, 'redemption_id' => null, 'redemption_ref' => null, 'error' => 'Reward stock is no longer available.'];
        }

        $redemptionRef = 'RDM-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

        $insRed = $pdo->prepare(
            "INSERT INTO redemptions (redemption_ref, user_id, reward_id, quantity, points_spent, delivery_info, status)
             VALUES (:ref, :uid, :rid, :qty, :pts, :delivery, 'pending')"
        );
        $insRed->execute([
            ':ref'      => $redemptionRef,
            ':uid'      => $customerId,
            ':rid'      => $rewardId,
            ':qty'      => $quantity,
            ':pts'      => $totalCost,
            ':delivery' => $cleanDelivery,
        ]);
        $redemptionId = (int) $pdo->lastInsertId();

        notification_notify_active_admins(
            $pdo,
            'admin_pending_redemption',
            'New Reward Redemption Request',
            sprintf(
                'Redemption %s for %s (%d pts) is awaiting approval.',
                $redemptionRef,
                (string) $rewardRow['title'],
                $totalCost
            ),
            'rewards.php#redemptions',
            'redemption',
            $redemptionId
        );

        $pdo->commit();
        return [
            'success'        => true,
            'redemption_id'  => $redemptionId,
            'redemption_ref' => $redemptionRef,
            'error'          => null,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Redemption Request Error] ' . $e->getMessage());
        return ['success' => false, 'redemption_id' => null, 'redemption_ref' => null, 'error' => 'Unable to submit redemption request right now.'];
    }
}

/**
 * List redemption history scoped strictly to $customerId.
 *
 * @return array<int, array<string, mixed>>
 */
function redemption_list_for_customer(PDO $pdo, int $customerId): array
{
    $stmt = $pdo->prepare(
        'SELECT r.*, rw.title AS reward_title, rw.category
         FROM redemptions r
         INNER JOIN rewards rw ON rw.id = r.reward_id
         WHERE r.user_id = :uid
         ORDER BY r.created_at DESC, r.id DESC
         LIMIT 30'
    );
    $stmt->execute([':uid' => $customerId]);
    return $stmt->fetchAll() ?: [];
}

/**
 * List all redemption requests for Admin (pending ordered first).
 *
 * @return array<int, array<string, mixed>>
 */
function redemption_list_for_admin(PDO $pdo, ?string $statusFilter = null): array
{
    $sql = 'SELECT r.*,
                   u.full_name AS customer_name,
                   u.email AS customer_email,
                   u.points_balance AS customer_balance,
                   rw.title AS reward_title,
                   rw.category AS reward_category,
                   proc.full_name AS processor_name
            FROM redemptions r
            INNER JOIN users u ON u.id = r.user_id
            INNER JOIN rewards rw ON rw.id = r.reward_id
            LEFT JOIN users proc ON proc.id = r.processed_by';

    $params = [];
    if ($statusFilter !== null && in_array($statusFilter, ['pending', 'approved', 'dispatched', 'completed', 'rejected'], true)) {
        $sql .= ' WHERE r.status = :status';
        $params[':status'] = $statusFilter;
    }

    $sql .= " ORDER BY CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END, r.created_at DESC, r.id DESC LIMIT 200";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll() ?: [];
}

/**
 * Admin processes a pending redemption (approve -> deduct points; reject -> restore reserved stock).
 *
 * @return array{success:bool,error:?string}
 */
function redemption_process_decision(
    PDO $pdo,
    int $adminId,
    int $redemptionId,
    string $decision,
    string $adminNotes = ''
): array {
    if ($adminId <= 0 || $redemptionId <= 0 || !in_array($decision, ['approved', 'rejected'], true)) {
        return ['success' => false, 'error' => 'Invalid redemption decision request.'];
    }

    $cleanNotes = trim($adminNotes);
    if ($decision === 'rejected' && mb_strlen($cleanNotes) < 3) {
        return ['success' => false, 'error' => 'Please provide a rejection reason (at least 3 characters).'];
    }

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare(
            'SELECT r.*, rw.title AS reward_title
             FROM redemptions r
             INNER JOIN rewards rw ON rw.id = r.reward_id
             WHERE r.id = :id
             FOR UPDATE'
        );
        $lockStmt->execute([':id' => $redemptionId]);
        $red = $lockStmt->fetch();

        if ($red === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Redemption request not found.'];
        }

        if ((string) $red['status'] !== 'pending') {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Only pending redemption requests can be approved or rejected.'];
        }

        if ($decision === 'approved') {
            $pointsSpent = (int) $red['points_spent'];
            $refKey = ledger_build_reference_key('redeem_reward', 'redemption', $redemptionId);

            // Deduct points atomically via ledger_apply_entry (locks users row & enforces balance >= 0 + UNIQUE reference_key).
            ledger_apply_entry($pdo, [
                'user_id'        => (int) $red['user_id'],
                'entry_type'     => 'redeem_reward',
                'points_delta'   => -$pointsSpent,
                'reference_type' => 'redemption',
                'reference_id'   => (string) $redemptionId,
                'reference_key'  => $refKey,
                'note'           => sprintf('Approved redemption %s for %s', (string) $red['redemption_ref'], (string) $red['reward_title']),
                'created_by'     => $adminId,
            ], false);
        } else {
            // Restore reserved stock on rejection (no points were deducted while pending).
            $restStmt = $pdo->prepare('UPDATE rewards SET stock_quantity = stock_quantity + :qty WHERE id = :rid');
            $restStmt->execute([
                ':qty' => (int) $red['quantity'],
                ':rid' => (int) $red['reward_id'],
            ]);
        }

        $updRed = $pdo->prepare(
            "UPDATE redemptions
             SET status = :status,
                 admin_notes = :notes,
                 processed_by = :admin_id,
                 processed_at = NOW()
             WHERE id = :id AND status = 'pending'"
        );
        $updRed->execute([
            ':status'   => $decision,
            ':notes'    => $cleanNotes !== '' ? mb_substr($cleanNotes, 0, 255) : null,
            ':admin_id' => $adminId,
            ':id'       => $redemptionId,
        ]);

        if ($updRed->rowCount() !== 1) {
            throw new RuntimeException('Redemption status changed concurrently.');
        }

        catalog_log_audit(
            $pdo,
            $adminId,
            $decision === 'approved' ? 'approve_redemption' : 'reject_redemption',
            'redemption',
            $redemptionId,
            sprintf(
                'Marked redemption %s (%s, %d pts) as %s.',
                (string) $red['redemption_ref'],
                (string) $red['reward_title'],
                (int) $red['points_spent'],
                $decision
            )
        );

        notification_create($pdo, [
            'user_id'           => (int) $red['user_id'],
            'notification_type' => $decision === 'approved' ? 'redemption_approved' : 'redemption_rejected',
            'title'             => $decision === 'approved' ? 'Reward Redemption Approved' : 'Reward Redemption Rejected',
            'message'           => $decision === 'approved'
                ? sprintf(
                    'Your redemption %s for %s (%d pts) has been approved and is being prepared.',
                    (string) $red['redemption_ref'],
                    (string) $red['reward_title'],
                    (int) $red['points_spent']
                )
                : sprintf(
                    'Your redemption %s for %s was rejected (%s). Reserved stock was released and no points were deducted.',
                    (string) $red['redemption_ref'],
                    (string) $red['reward_title'],
                    mb_substr($cleanNotes, 0, 180)
                ),
            'link_url'          => 'rewards.php#history',
            'reference_type'    => 'redemption',
            'reference_id'      => $redemptionId,
        ]);

        $emailId = email_queue_for_user(
            $pdo,
            (int) $red['user_id'],
            $decision === 'approved' ? 'redemption_approved' : 'redemption_rejected',
            ($decision === 'approved' ? 'redemption_approved' : 'redemption_rejected') . ':redemption:' . $redemptionId . ':u' . (int) $red['user_id'],
            [
                'reference' => (string) $red['redemption_ref'],
                'note'      => $decision === 'approved' ? (string) $red['reward_title'] : $cleanNotes,
            ]
        );

        $pdo->commit();
        if ($emailId !== null) {
            email_dispatch_queued($pdo, $emailId);
        }
        return ['success' => true, 'error' => null];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Redemption Decision Error] ' . $e->getMessage());
        return ['success' => false, 'error' => $e->getMessage() === 'Insufficient points balance for requested transaction.' ? 'Customer no longer has sufficient points balance.' : 'Unable to process redemption decision.'];
    }
}

/**
 * Advance fulfillment status for already-approved redemptions (approved -> dispatched -> completed).
 *
 * @return array{success:bool,error:?string}
 */
function redemption_advance_fulfillment(PDO $pdo, int $adminId, int $redemptionId, string $nextStatus, string $notes = ''): array
{
    $allowedTransitions = [
        'approved'   => 'dispatched',
        'dispatched' => 'completed',
    ];

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT r.id, r.user_id, r.redemption_ref, r.status, rw.title AS reward_title
             FROM redemptions r
             INNER JOIN rewards rw ON rw.id = r.reward_id
             WHERE r.id = :id
             FOR UPDATE'
        );
        $stmt->execute([':id' => $redemptionId]);
        $row = $stmt->fetch();

        if ($row === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Redemption not found.'];
        }

        $current = (string) $row['status'];
        if (!isset($allowedTransitions[$current]) || $allowedTransitions[$current] !== $nextStatus) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Invalid fulfillment status transition.'];
        }

        $upd = $pdo->prepare(
            'UPDATE redemptions SET status = :next_st, admin_notes = COALESCE(NULLIF(:notes, ""), admin_notes), processed_by = :aid, processed_at = NOW() WHERE id = :id'
        );
        $upd->execute([
            ':next_st' => $nextStatus,
            ':notes'   => trim($notes),
            ':aid'     => $adminId,
            ':id'      => $redemptionId,
        ]);

        catalog_log_audit(
            $pdo,
            $adminId,
            'update_redemption_fulfillment',
            'redemption',
            $redemptionId,
            sprintf('Transitioned %s from %s to %s.', (string) $row['redemption_ref'], $current, $nextStatus)
        );

        notification_create($pdo, [
            'user_id'           => (int) $row['user_id'],
            'notification_type' => $nextStatus === 'dispatched' ? 'redemption_dispatched' : 'redemption_completed',
            'title'             => $nextStatus === 'dispatched' ? 'Reward Dispatched' : 'Reward Completed',
            'message'           => $nextStatus === 'dispatched'
                ? sprintf('Your reward %s (%s) has been dispatched!', (string) $row['reward_title'], (string) $row['redemption_ref'])
                : sprintf('Your reward %s (%s) has been marked completed. Enjoy your VeroBox reward!', (string) $row['reward_title'], (string) $row['redemption_ref']),
            'link_url'          => 'rewards.php#history',
            'reference_type'    => 'redemption',
            'reference_id'      => $redemptionId,
        ]);

        $emailId = email_queue_for_user(
            $pdo,
            (int) $row['user_id'],
            $nextStatus === 'dispatched' ? 'redemption_dispatched' : 'redemption_completed',
            ($nextStatus === 'dispatched' ? 'redemption_dispatched' : 'redemption_completed') . ':redemption:' . $redemptionId . ':u' . (int) $row['user_id'],
            [
                'reference' => (string) $row['redemption_ref'],
                'note'      => (string) $row['reward_title'],
            ]
        );

        $pdo->commit();
        if ($emailId !== null) {
            email_dispatch_queued($pdo, $emailId);
        }
        return ['success' => true, 'error' => null];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
