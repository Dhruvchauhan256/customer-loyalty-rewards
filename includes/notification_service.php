<?php

declare(strict_types=1);

/**
 * VeroBox Rewards — In-App Notification Service (Task 11)
 *
 * Provides transactional, deduplicated in-app notifications for customers and admins,
 * strictly scoped to the authenticated recipient user_id.
 */

/**
 * Check whether the notifications table exists in the connected database.
 */
function notification_table_exists(PDO $pdo): bool
{
    try {
        return $pdo->query("SHOW TABLES LIKE 'notifications'")->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Build a deterministic deduplication key for a notification event.
 */
function notification_build_dedup_key(string $type, string $refType, int|string $refId, int $userId): string
{
    $cleanType = strtolower(preg_replace('/[^a-z0-9_]/i', '_', $type) ?? $type);
    $cleanRef  = strtolower(preg_replace('/[^a-z0-9_]/i', '_', $refType) ?? $refType);
    return mb_substr(sprintf('%s:%s:%s:u%d', $cleanType, $cleanRef, (string) $refId, $userId), 0, 120);
}

/**
 * Insert a notification inside the active PDO transaction (or standalone if none).
 * Uses INSERT IGNORE + UNIQUE dedup_key to prevent duplicate notifications on retries.
 *
 * @param array{
 *   user_id:int,
 *   notification_type:string,
 *   title:string,
 *   message:string,
 *   link_url?:?string,
 *   reference_type?:?string,
 *   reference_id?:?int,
 *   dedup_key?:?string
 * } $data
 */
function notification_create(PDO $pdo, array $data): bool
{
    $userId  = (int) ($data['user_id'] ?? 0);
    $type    = trim((string) ($data['notification_type'] ?? ''));
    $title   = trim((string) ($data['title'] ?? ''));
    $message = trim((string) ($data['message'] ?? ''));

    if ($userId <= 0 || $type === '' || $title === '' || $message === '') {
        return false;
    }

    if (!notification_table_exists($pdo)) {
        return false;
    }

    $refType = isset($data['reference_type']) && trim((string) $data['reference_type']) !== ''
        ? trim((string) $data['reference_type'])
        : null;
    $refId   = isset($data['reference_id']) && (int) $data['reference_id'] > 0
        ? (int) $data['reference_id']
        : null;
    $linkUrl = isset($data['link_url']) && trim((string) $data['link_url']) !== ''
        ? mb_substr(trim((string) $data['link_url']), 0, 255)
        : null;

    $dedupKey = isset($data['dedup_key']) && trim((string) $data['dedup_key']) !== ''
        ? mb_substr(trim((string) $data['dedup_key']), 0, 120)
        : notification_build_dedup_key($type, $refType ?? 'general', $refId ?? 0, $userId);

    $stmt = $pdo->prepare(
        'INSERT IGNORE INTO notifications
         (user_id, notification_type, title, message, link_url, reference_type, reference_id, dedup_key)
         VALUES
         (:uid, :ntype, :title, :msg, :link, :rtype, :rid, :dkey)'
    );
    $stmt->execute([
        ':uid'   => $userId,
        ':ntype' => mb_substr($type, 0, 50),
        ':title' => mb_substr($title, 0, 150),
        ':msg'   => mb_substr($message, 0, 500),
        ':link'  => $linkUrl,
        ':rtype' => $refType !== null ? mb_substr($refType, 0, 50) : null,
        ':rid'   => $refId,
        ':dkey'  => $dedupKey,
    ]);

    return $stmt->rowCount() === 1;
}

/**
 * Notify all active administrators about an actionable pending item.
 */
function notification_notify_active_admins(
    PDO $pdo,
    string $type,
    string $title,
    string $message,
    string $linkUrl,
    string $refType,
    int $refId
): int {
    if (!notification_table_exists($pdo)) {
        return 0;
    }

    $stmt = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active'");
    $adminIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $sent = 0;
    foreach ($adminIds as $aid) {
        $adminId = (int) $aid;
        if ($adminId <= 0) {
            continue;
        }
        if (notification_create($pdo, [
            'user_id'           => $adminId,
            'notification_type' => $type,
            'title'             => $title,
            'message'           => $message,
            'link_url'          => $linkUrl,
            'reference_type'    => $refType,
            'reference_id'      => $refId,
        ])) {
            $sent++;
        }
    }

    return $sent;
}

/**
 * Count unread notifications strictly for $userId.
 */
function notification_get_unread_count(PDO $pdo, int $userId): int
{
    if ($userId <= 0 || !notification_table_exists($pdo)) {
        return 0;
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND is_read = 0');
    $stmt->execute([':uid' => $userId]);
    return (int) $stmt->fetchColumn();
}

/**
 * List paginated notifications strictly scoped to $userId.
 *
 * @return array{
 *   items:array<int,array<string,mixed>>,
 *   total:int,
 *   page:int,
 *   per_page:int,
 *   total_pages:int,
 *   unread_count:int
 * }
 */
function notification_list_for_user(
    PDO $pdo,
    int $userId,
    int $page = 1,
    int $perPage = 10,
    string $filter = 'all'
): array {
    $page    = max(1, $page);
    $perPage = max(1, min(50, $perPage));

    if ($userId <= 0 || !notification_table_exists($pdo)) {
        return [
            'items'        => [],
            'total'        => 0,
            'page'         => 1,
            'per_page'     => $perPage,
            'total_pages'  => 1,
            'unread_count' => 0,
        ];
    }

    $where = 'user_id = :uid';
    if ($filter === 'unread') {
        $where .= ' AND is_read = 0';
    } elseif ($filter === 'read') {
        $where .= ' AND is_read = 1';
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE {$where}");
    $countStmt->execute([':uid' => $userId]);
    $total = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        "SELECT id, notification_type, title, message, link_url, reference_type, reference_id, is_read, read_at, created_at
         FROM notifications
         WHERE {$where}
         ORDER BY created_at DESC, id DESC
         LIMIT :limit OFFSET :offset"
    );
    $listStmt->bindValue(':uid', $userId, PDO::PARAM_INT);
    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();

    return [
        'items'        => $listStmt->fetchAll(),
        'total'        => $total,
        'page'         => $page,
        'per_page'     => $perPage,
        'total_pages'  => $totalPages,
        'unread_count' => notification_get_unread_count($pdo, $userId),
    ];
}

/**
 * Mark a single notification as read, strictly scoped to $userId.
 */
function notification_mark_read(PDO $pdo, int $userId, int $notificationId): bool
{
    if ($userId <= 0 || $notificationId <= 0 || !notification_table_exists($pdo)) {
        return false;
    }

    $stmt = $pdo->prepare(
        'UPDATE notifications
         SET is_read = 1, read_at = COALESCE(read_at, NOW())
         WHERE id = :id AND user_id = :uid AND is_read = 0'
    );
    $stmt->execute([
        ':id'  => $notificationId,
        ':uid' => $userId,
    ]);

    return $stmt->rowCount() === 1;
}

/**
 * Mark all unread notifications as read for $userId.
 */
function notification_mark_all_read(PDO $pdo, int $userId): int
{
    if ($userId <= 0 || !notification_table_exists($pdo)) {
        return 0;
    }

    $stmt = $pdo->prepare(
        'UPDATE notifications
         SET is_read = 1, read_at = COALESCE(read_at, NOW())
         WHERE user_id = :uid AND is_read = 0'
    );
    $stmt->execute([':uid' => $userId]);

    return $stmt->rowCount();
}

/**
 * Fetch live pending operational queues for Admin notification visibility.
 *
 * @return array{
 *   pending_claims_count:int,
 *   pending_redemptions_count:int,
 *   pending_total:int
 * }
 */
function notification_get_admin_pending_counts(PDO $pdo): array
{
    $claimsStmt = $pdo->query("SELECT COUNT(*) FROM purchase_claims WHERE verification_status = 'pending_review'");
    $pendingClaims = (int) $claimsStmt->fetchColumn();

    $redStmt = $pdo->query("SELECT COUNT(*) FROM redemptions WHERE status = 'pending'");
    $pendingRedemptions = (int) $redStmt->fetchColumn();

    return [
        'pending_claims_count'      => $pendingClaims,
        'pending_redemptions_count' => $pendingRedemptions,
        'pending_total'             => $pendingClaims + $pendingRedemptions,
    ];
}
