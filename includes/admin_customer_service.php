<?php

declare(strict_types=1);

/**
 * Admin Customer Management Service (Task 13)
 *
 * Security & Integrity Guarantees:
 * - Strictly scoped to role = 'customer' accounts; admin accounts cannot be viewed or modified here.
 * - Never selects password_hash or exposes financial write operations.
 * - Status transitions (active <-> suspended) use InnoDB transactions + FOR UPDATE row locking,
 *   require a reason, prevent self-suspension, and record audit_logs entries.
 * - Reuses customer_dashboard_service.php and points_service.php for read-only activity & ledger data.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'customer_dashboard_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'points_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_catalog_service.php';

/**
 * List & search registered customers with status filtering and pagination.
 *
 * @return array{
 *   items:array<int,array<string,mixed>>,
 *   total:int,
 *   page:int,
 *   per_page:int,
 *   total_pages:int
 * }
 */
function admin_customer_list(
    PDO $pdo,
    string $search = '',
    string $statusFilter = 'all',
    int $page = 1,
    int $perPage = 15
): array {
    $page    = max(1, $page);
    $perPage = max(1, min(50, $perPage));
    $cleanSearch = trim($search);

    if (!in_array($statusFilter, ['all', 'active', 'suspended'], true)) {
        $statusFilter = 'all';
    }

    $whereParts = ["role = 'customer'"];
    $params     = [];

    if ($statusFilter !== 'all') {
        $whereParts[]      = 'status = :status';
        $params[':status'] = $statusFilter;
    }

    if ($cleanSearch !== '') {
        $escapedLike = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanSearch) . '%';
        $whereParts[] = "(full_name LIKE :q1 ESCAPE '\\\\' OR email LIKE :q2 ESCAPE '\\\\' OR COALESCE(phone, '') LIKE :q3 ESCAPE '\\\\')";
        $params[':q1'] = $escapedLike;
        $params[':q2'] = $escapedLike;
        $params[':q3'] = $escapedLike;
    }

    $whereSql = implode(' AND ', $whereParts);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE {$whereSql}");
    foreach ($params as $k => $v) {
        $countStmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        "SELECT id, full_name, email, phone, points_balance, lifetime_points, status, last_login_at, created_at
         FROM users
         WHERE {$whereSql}
         ORDER BY created_at DESC, id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $k => $v) {
        $listStmt->bindValue($k, $v, PDO::PARAM_STR);
    }
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();

    return [
        'items'       => $listStmt->fetchAll(),
        'total'       => $total,
        'page'        => $page,
        'per_page'    => $perPage,
        'total_pages' => $totalPages,
    ];
}

/**
 * Fetch read-only customer profile, points summary, ledger history, claims, and redemptions.
 * Returns null if the user does not exist or is not a customer.
 *
 * @return array{
 *   profile:array<string,mixed>,
 *   balance:array<string,int>,
 *   tier:array<string,mixed>,
 *   transactions:array<int,array<string,mixed>>,
 *   claims:array<int,array<string,mixed>>,
 *   redemptions:array<int,array<string,mixed>>
 * }|null
 */
function admin_customer_get_detail(PDO $pdo, int $customerId): ?array
{
    $profile = customer_dashboard_get_profile($pdo, $customerId);
    if ($profile === null) {
        return null;
    }

    $balance = points_get_customer_balance($pdo, $customerId);

    return [
        'profile'      => $profile,
        'balance'      => $balance,
        'tier'         => ledger_compute_tier((int) $balance['lifetime_points']),
        'transactions' => points_get_customer_transactions($pdo, $customerId, 20),
        'claims'       => customer_dashboard_get_claims($pdo, $customerId),
        'redemptions'  => customer_dashboard_get_redemptions($pdo, $customerId),
    ];
}

/**
 * Activate or suspend a customer account atomically with row locking and audit logging.
 * Prevents modifying admin accounts and prevents self-suspension.
 *
 * @return array{success:bool,new_status:?string,error:?string}
 */
function admin_customer_update_status(
    PDO $pdo,
    int $adminId,
    int $customerId,
    string $targetStatus,
    string $reason
): array {
    if ($adminId <= 0 || $customerId <= 0) {
        return ['success' => false, 'new_status' => null, 'error' => 'Invalid administrator or customer reference.'];
    }

    if ($customerId === $adminId) {
        return ['success' => false, 'new_status' => null, 'error' => 'You cannot modify your own account status.'];
    }

    if (!in_array($targetStatus, ['active', 'suspended'], true)) {
        return ['success' => false, 'new_status' => null, 'error' => 'Invalid target account status.'];
    }

    $cleanReason = trim($reason);
    if (mb_strlen($cleanReason) < 3 || mb_strlen($cleanReason) > 255) {
        return ['success' => false, 'new_status' => null, 'error' => 'Please provide a reason (3 to 255 characters).'];
    }

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare(
            'SELECT id, full_name, email, role, status
             FROM users
             WHERE id = :id
             FOR UPDATE'
        );
        $lockStmt->execute([':id' => $customerId]);
        $userRow = $lockStmt->fetch();

        if ($userRow === false) {
            $pdo->rollBack();
            return ['success' => false, 'new_status' => null, 'error' => 'Customer account not found.'];
        }

        if ((string) $userRow['role'] !== 'customer') {
            $pdo->rollBack();
            return ['success' => false, 'new_status' => null, 'error' => 'Administrator accounts cannot be modified from Customer Management.'];
        }

        if ((string) $userRow['status'] === $targetStatus) {
            $pdo->rollBack();
            return ['success' => false, 'new_status' => null, 'error' => 'Customer account is already ' . $targetStatus . '.'];
        }

        $updStmt = $pdo->prepare(
            "UPDATE users
             SET status = :status
             WHERE id = :id AND role = 'customer'"
        );
        $updStmt->execute([
            ':status' => $targetStatus,
            ':id'     => $customerId,
        ]);

        if ($updStmt->rowCount() !== 1) {
            throw new RuntimeException('Failed to update customer status.');
        }

        catalog_log_audit(
            $pdo,
            $adminId,
            $targetStatus === 'suspended' ? 'suspend_customer' : 'activate_customer',
            'user',
            $customerId,
            sprintf(
                'Set customer #%d (%s) status to %s. Reason: %s',
                $customerId,
                (string) $userRow['email'],
                $targetStatus,
                $cleanReason
            )
        );

        $pdo->commit();
        return ['success' => true, 'new_status' => $targetStatus, 'error' => null];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Admin Customer Status Error] ' . $e->getMessage());
        return ['success' => false, 'new_status' => null, 'error' => 'Unable to update customer account status right now.'];
    }
}
