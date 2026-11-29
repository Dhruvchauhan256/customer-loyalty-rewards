<?php

declare(strict_types=1);

/**
 * Customer Support & Ticket Management Service (Task 15)
 *
 * Security & Integrity Guarantees:
 * - Customers can only create, view, and reply to their own tickets (user_id = $customerId).
 * - Admins must be verified active admins; actions use InnoDB transactions + FOR UPDATE.
 * - Important admin responses and status updates record audit_logs and notify customers
 *   atomically via notification_service.php.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_catalog_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'notification_service.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'email_service.php';

const SUPPORT_CATEGORIES = ['Account', 'Purchase Claim', 'Points', 'Rewards', 'Technical Issue', 'Other'];
const SUPPORT_PRIORITIES = ['Low', 'Medium', 'High'];
const SUPPORT_STATUSES   = ['Open', 'In Progress', 'Resolved', 'Closed'];

/**
 * Validate customer support ticket submission fields.
 *
 * @param array<string, mixed> $input
 * @return array{
 *   valid:bool,
 *   errors:array<string,string>,
 *   clean:array{category:string,priority:string,subject:string,message:string}
 * }
 */
function support_validate_ticket_input(array $input): array
{
    $category = trim((string) ($input['category'] ?? ''));
    $priority = trim((string) ($input['priority'] ?? 'Medium'));
    $subject  = trim((string) ($input['subject'] ?? ''));
    $message  = trim((string) ($input['message'] ?? ''));

    $errors = [];

    if (!in_array($category, SUPPORT_CATEGORIES, true)) {
        $errors['category'] = 'Please select a valid support category.';
    }

    if (!in_array($priority, SUPPORT_PRIORITIES, true)) {
        $errors['priority'] = 'Please select a valid priority level.';
    }

    if ($subject === '' || mb_strlen($subject) < 5 || mb_strlen($subject) > 160) {
        $errors['subject'] = 'Subject must be between 5 and 160 characters.';
    }

    if ($message === '' || mb_strlen($message) < 10 || mb_strlen($message) > 2000) {
        $errors['message'] = 'Message must be between 10 and 2000 characters.';
    }

    return [
        'valid'  => $errors === [],
        'errors' => $errors,
        'clean'  => [
            'category' => $category,
            'priority' => $priority,
            'subject'  => $subject,
            'message'  => $message,
        ],
    ];
}

/**
 * Generate a unique support ticket reference number.
 */
function support_generate_ticket_number(): string
{
    return 'SUP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
}

/**
 * Create a new customer support ticket + initial conversation message atomically.
 *
 * @param array<string, mixed> $input
 * @return array{success:bool,ticket_id:?int,ticket_number:?string,errors:array<string,string>}
 */
function support_create_ticket(PDO $pdo, int $customerId, array $input): array
{
    if ($customerId <= 0) {
        return ['success' => false, 'ticket_id' => null, 'ticket_number' => null, 'errors' => ['general' => 'Authenticated customer session required.']];
    }

    $validation = support_validate_ticket_input($input);
    if (!$validation['valid']) {
        return ['success' => false, 'ticket_id' => null, 'ticket_number' => null, 'errors' => $validation['errors']];
    }

    $clean = $validation['clean'];

    $pdo->beginTransaction();
    try {
        $userStmt = $pdo->prepare(
            "SELECT id, full_name, status
             FROM users
             WHERE id = :uid AND role = 'customer'
             FOR UPDATE"
        );
        $userStmt->execute([':uid' => $customerId]);
        $userRow = $userStmt->fetch();

        if ($userRow === false || (string) $userRow['status'] !== 'active') {
            $pdo->rollBack();
            return ['success' => false, 'ticket_id' => null, 'ticket_number' => null, 'errors' => ['general' => 'Your account is not eligible to submit support tickets.']];
        }

        $ticketNumber = support_generate_ticket_number();

        $insTicket = $pdo->prepare(
            "INSERT INTO support_tickets (ticket_number, user_id, category, priority, status, subject, last_reply_at)
             VALUES (:tnum, :uid, :cat, :pri, 'Open', :subj, NOW())"
        );
        $insTicket->execute([
            ':tnum' => $ticketNumber,
            ':uid'  => $customerId,
            ':cat'  => $clean['category'],
            ':pri'  => $clean['priority'],
            ':subj' => $clean['subject'],
        ]);
        $ticketId = (int) $pdo->lastInsertId();

        $insMsg = $pdo->prepare(
            "INSERT INTO support_ticket_messages (ticket_id, sender_user_id, sender_role, message)
             VALUES (:tid, :sid, 'customer', :msg)"
        );
        $insMsg->execute([
            ':tid' => $ticketId,
            ':sid' => $customerId,
            ':msg' => $clean['message'],
        ]);

        notification_notify_active_admins(
            $pdo,
            'admin_support_ticket',
            'New Support Ticket: ' . $ticketNumber,
            sprintf(
                '%s opened a %s priority %s ticket: %s',
                (string) $userRow['full_name'],
                $clean['priority'],
                $clean['category'],
                mb_substr($clean['subject'], 0, 100)
            ),
            'support.php?id=' . $ticketId,
            'support_ticket',
            $ticketId
        );

        $emailId = email_queue_for_user(
            $pdo,
            $customerId,
            'support_ticket_received',
            'support_ticket_received:ticket:' . $ticketId . ':u' . $customerId,
            [
                'reference' => $ticketNumber,
                'note'      => $clean['subject'],
                'link_path' => 'customer/support.php?id=' . $ticketId,
            ]
        );

        $pdo->commit();
        if ($emailId !== null) {
            email_dispatch_queued($pdo, $emailId);
        }
        return [
            'success'       => true,
            'ticket_id'     => $ticketId,
            'ticket_number' => $ticketNumber,
            'errors'        => [],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Support Create Error] ' . $e->getMessage());
        return ['success' => false, 'ticket_id' => null, 'ticket_number' => null, 'errors' => ['general' => 'Unable to submit support ticket right now.']];
    }
}

/**
 * List paginated support tickets scoped strictly to $customerId.
 *
 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int}
 */
function support_list_customer_tickets(
    PDO $pdo,
    int $customerId,
    string $statusFilter = 'all',
    int $page = 1,
    int $perPage = 10
): array {
    $page    = max(1, $page);
    $perPage = max(1, min(50, $perPage));

    if ($customerId <= 0) {
        return ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
    }

    $where  = ['user_id = :uid'];
    $params = [':uid' => $customerId];

    if (in_array($statusFilter, SUPPORT_STATUSES, true)) {
        $where[]           = 'status = :status';
        $params[':status'] = $statusFilter;
    }

    $whereSql = implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM support_tickets WHERE {$whereSql}");
    foreach ($params as $k => $v) {
        $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        "SELECT id, ticket_number, category, priority, status, subject, last_reply_at, resolved_at, closed_at, created_at
         FROM support_tickets
         WHERE {$whereSql}
         ORDER BY created_at DESC, id DESC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $k => $v) {
        $listStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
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
 * Fetch a single ticket and its messages strictly owned by $customerId.
 *
 * @return array{ticket:array<string,mixed>,messages:array<int,array<string,mixed>>}|null
 */
function support_get_ticket_for_customer(PDO $pdo, int $customerId, int $ticketId): ?array
{
    if ($customerId <= 0 || $ticketId <= 0) {
        return null;
    }

    $tStmt = $pdo->prepare(
        'SELECT id, ticket_number, user_id, category, priority, status, subject, last_reply_at, resolved_at, closed_at, created_at
         FROM support_tickets
         WHERE id = :tid AND user_id = :uid
         LIMIT 1'
    );
    $tStmt->execute([':tid' => $ticketId, ':uid' => $customerId]);
    $ticket = $tStmt->fetch();

    if ($ticket === false) {
        return null;
    }

    $mStmt = $pdo->prepare(
        'SELECT m.id, m.sender_user_id, m.sender_role, m.message, m.created_at, u.full_name AS sender_name
         FROM support_ticket_messages m
         INNER JOIN users u ON u.id = m.sender_user_id
         WHERE m.ticket_id = :tid
         ORDER BY m.created_at ASC, m.id ASC'
    );
    $mStmt->execute([':tid' => $ticketId]);

    return [
        'ticket'   => $ticket,
        'messages' => $mStmt->fetchAll(),
    ];
}

/**
 * Append a customer follow-up reply to an existing non-closed ticket owned by $customerId.
 *
 * @return array{success:bool,error:?string}
 */
function support_add_customer_reply(PDO $pdo, int $customerId, int $ticketId, string $message): array
{
    $cleanMsg = trim($message);
    if ($customerId <= 0 || $ticketId <= 0) {
        return ['success' => false, 'error' => 'Invalid ticket reference.'];
    }

    if (mb_strlen($cleanMsg) < 3 || mb_strlen($cleanMsg) > 2000) {
        return ['success' => false, 'error' => 'Reply must be between 3 and 2000 characters.'];
    }

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare(
            'SELECT id, ticket_number, user_id, status
             FROM support_tickets
             WHERE id = :tid AND user_id = :uid
             FOR UPDATE'
        );
        $lockStmt->execute([':tid' => $ticketId, ':uid' => $customerId]);
        $ticket = $lockStmt->fetch();

        if ($ticket === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Support ticket not found.'];
        }

        if ((string) $ticket['status'] === 'Closed') {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Closed tickets cannot receive new replies. Please open a new ticket.'];
        }

        $insMsg = $pdo->prepare(
            "INSERT INTO support_ticket_messages (ticket_id, sender_user_id, sender_role, message)
             VALUES (:tid, :sid, 'customer', :msg)"
        );
        $insMsg->execute([
            ':tid' => $ticketId,
            ':sid' => $customerId,
            ':msg' => $cleanMsg,
        ]);
        $msgId = (int) $pdo->lastInsertId();

        $nextStatus = (string) $ticket['status'] === 'Resolved' ? 'Open' : (string) $ticket['status'];
        $updTicket  = $pdo->prepare(
            'UPDATE support_tickets
             SET status = :st, last_reply_at = NOW(), resolved_at = CASE WHEN :st2 = \'Open\' THEN NULL ELSE resolved_at END
             WHERE id = :tid'
        );
        $updTicket->execute([
            ':st'  => $nextStatus,
            ':st2' => $nextStatus,
            ':tid' => $ticketId,
        ]);

        notification_notify_active_admins(
            $pdo,
            'admin_support_reply',
            'Customer Reply on ' . (string) $ticket['ticket_number'],
            'Customer posted a follow-up reply: ' . mb_substr($cleanMsg, 0, 120),
            'support.php?id=' . $ticketId,
            'support_message',
            $msgId
        );

        $pdo->commit();
        return ['success' => true, 'error' => null];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Support Customer Reply Error] ' . $e->getMessage());
        return ['success' => false, 'error' => 'Unable to send reply right now.'];
    }
}

/**
 * List & search support tickets for the Admin dashboard.
 *
 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int}
 */
function support_list_admin_tickets(
    PDO $pdo,
    string $search = '',
    string $statusFilter = 'all',
    string $priorityFilter = 'all',
    string $categoryFilter = 'all',
    int $page = 1,
    int $perPage = 15
): array {
    $page        = max(1, $page);
    $perPage     = max(1, min(50, $perPage));
    $cleanSearch = trim($search);

    $whereParts = ['1 = 1'];
    $params     = [];

    if (in_array($statusFilter, SUPPORT_STATUSES, true)) {
        $whereParts[]      = 't.status = :status';
        $params[':status'] = $statusFilter;
    }
    if (in_array($priorityFilter, SUPPORT_PRIORITIES, true)) {
        $whereParts[]        = 't.priority = :priority';
        $params[':priority'] = $priorityFilter;
    }
    if (in_array($categoryFilter, SUPPORT_CATEGORIES, true)) {
        $whereParts[]        = 't.category = :category';
        $params[':category'] = $categoryFilter;
    }
    if ($cleanSearch !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanSearch) . '%';
        $whereParts[]  = "(t.ticket_number LIKE :q1 ESCAPE '\\\\' OR t.subject LIKE :q2 ESCAPE '\\\\' OR u.full_name LIKE :q3 ESCAPE '\\\\' OR u.email LIKE :q4 ESCAPE '\\\\')";
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
    }

    $whereSql = implode(' AND ', $whereParts);

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM support_tickets t
         INNER JOIN users u ON u.id = t.user_id
         WHERE {$whereSql}"
    );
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
        "SELECT t.id, t.ticket_number, t.category, t.priority, t.status, t.subject, t.last_reply_at, t.created_at,
                u.id AS customer_id, u.full_name AS customer_name, u.email AS customer_email
         FROM support_tickets t
         INNER JOIN users u ON u.id = t.user_id
         WHERE {$whereSql}
         ORDER BY FIELD(t.status, 'Open', 'In Progress', 'Resolved', 'Closed'), FIELD(t.priority, 'High', 'Medium', 'Low'), t.created_at DESC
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
 * Fetch full ticket details and messages for Admin view (excludes sensitive user columns).
 *
 * @return array{ticket:array<string,mixed>,messages:array<int,array<string,mixed>>}|null
 */
function support_get_ticket_for_admin(PDO $pdo, int $ticketId): ?array
{
    if ($ticketId <= 0) {
        return null;
    }

    $tStmt = $pdo->prepare(
        'SELECT t.id, t.ticket_number, t.user_id, t.category, t.priority, t.status, t.subject, t.assigned_admin_id, t.last_reply_at, t.resolved_at, t.closed_at, t.created_at,
                u.full_name AS customer_name, u.email AS customer_email, u.phone AS customer_phone, u.status AS customer_status
         FROM support_tickets t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.id = :tid
         LIMIT 1'
    );
    $tStmt->execute([':tid' => $ticketId]);
    $ticket = $tStmt->fetch();

    if ($ticket === false) {
        return null;
    }

    $mStmt = $pdo->prepare(
        'SELECT m.id, m.sender_user_id, m.sender_role, m.message, m.created_at, u.full_name AS sender_name
         FROM support_ticket_messages m
         INNER JOIN users u ON u.id = m.sender_user_id
         WHERE m.ticket_id = :tid
         ORDER BY m.created_at ASC, m.id ASC'
    );
    $mStmt->execute([':tid' => $ticketId]);

    return [
        'ticket'   => $ticket,
        'messages' => $mStmt->fetchAll(),
    ];
}

/**
 * Admin responds to a ticket and/or updates its status atomically, logging audit_logs
 * and notifying the customer.
 *
 * @return array{success:bool,error:?string}
 */
function support_admin_reply_and_update(
    PDO $pdo,
    int $adminId,
    int $ticketId,
    string $replyMessage,
    string $newStatus
): array {
    if ($adminId <= 0 || $ticketId <= 0) {
        return ['success' => false, 'error' => 'Invalid administrator or ticket reference.'];
    }

    if (!in_array($newStatus, SUPPORT_STATUSES, true)) {
        return ['success' => false, 'error' => 'Invalid target ticket status.'];
    }

    $cleanReply = trim($replyMessage);
    if ($cleanReply !== '' && (mb_strlen($cleanReply) < 3 || mb_strlen($cleanReply) > 2000)) {
        return ['success' => false, 'error' => 'Response message must be between 3 and 2000 characters.'];
    }

    $pdo->beginTransaction();
    try {
        $admStmt = $pdo->prepare("SELECT id FROM users WHERE id = :aid AND role = 'admin' AND status = 'active' FOR UPDATE");
        $admStmt->execute([':aid' => $adminId]);
        if ($admStmt->fetch() === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Administrator authorization required.'];
        }

        $lockStmt = $pdo->prepare(
            'SELECT id, ticket_number, user_id, status
             FROM support_tickets
             WHERE id = :tid
             FOR UPDATE'
        );
        $lockStmt->execute([':tid' => $ticketId]);
        $ticket = $lockStmt->fetch();

        if ($ticket === false) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Support ticket not found.'];
        }

        $oldStatus     = (string) $ticket['status'];
        $statusChanged = ($oldStatus !== $newStatus);

        $allowedTransitions = [
            'Open'        => ['Open', 'In Progress', 'Resolved', 'Closed'],
            'In Progress' => ['In Progress', 'Resolved', 'Closed'],
            'Resolved'    => ['Resolved', 'Closed'],
            'Closed'      => [],
        ];

        if (!isset($allowedTransitions[$oldStatus]) || !in_array($newStatus, $allowedTransitions[$oldStatus], true)) {
            $pdo->rollBack();
            return ['success' => false, 'error' => sprintf('Invalid status transition from %s to %s.', $oldStatus, $newStatus)];
        }

        if ($cleanReply === '' && !$statusChanged) {
            $pdo->rollBack();
            return ['success' => false, 'error' => 'Please provide a response message or select a different status.'];
        }

        $msgId = null;
        if ($cleanReply !== '') {
            $insMsg = $pdo->prepare(
                "INSERT INTO support_ticket_messages (ticket_id, sender_user_id, sender_role, message)
                 VALUES (:tid, :sid, 'admin', :msg)"
            );
            $insMsg->execute([
                ':tid' => $ticketId,
                ':sid' => $adminId,
                ':msg' => $cleanReply,
            ]);
            $msgId = (int) $pdo->lastInsertId();
        }

        $updTicket = $pdo->prepare(
            "UPDATE support_tickets
             SET status = :st,
                 assigned_admin_id = :aid,
                 last_reply_at = CASE WHEN :has_reply = 1 THEN NOW() ELSE last_reply_at END,
                 resolved_at = CASE WHEN :st_res = 'Resolved' THEN COALESCE(resolved_at, NOW()) ELSE resolved_at END,
                 closed_at = CASE WHEN :st_cls = 'Closed' THEN COALESCE(closed_at, NOW()) ELSE closed_at END
             WHERE id = :tid"
        );
        $updTicket->execute([
            ':st'        => $newStatus,
            ':aid'       => $adminId,
            ':has_reply' => $cleanReply !== '' ? 1 : 0,
            ':st_res'    => $newStatus,
            ':st_cls'    => $newStatus,
            ':tid'       => $ticketId,
        ]);

        catalog_log_audit(
            $pdo,
            $adminId,
            $cleanReply !== '' ? 'reply_support_ticket' : 'update_support_ticket_status',
            'support_ticket',
            $ticketId,
            sprintf(
                'Ticket %s: status %s -> %s%s',
                (string) $ticket['ticket_number'],
                $oldStatus,
                $newStatus,
                $cleanReply !== '' ? ' (replied)' : ''
            )
        );

        // Notify customer on admin reply and/or status change.
        if ($cleanReply !== '' && $msgId !== null) {
            notification_create($pdo, [
                'user_id'           => (int) $ticket['user_id'],
                'notification_type' => 'support_reply',
                'title'             => 'Support Reply: ' . (string) $ticket['ticket_number'],
                'message'           => sprintf(
                    'Support responded to ticket %s (Status: %s): %s',
                    (string) $ticket['ticket_number'],
                    $newStatus,
                    mb_substr($cleanReply, 0, 140)
                ),
                'link_url'          => 'support.php?id=' . $ticketId,
                'reference_type'    => 'support_message',
                'reference_id'      => $msgId,
            ]);
        } elseif ($statusChanged) {
            notification_create($pdo, [
                'user_id'           => (int) $ticket['user_id'],
                'notification_type' => 'support_status',
                'title'             => 'Ticket Status Updated: ' . (string) $ticket['ticket_number'],
                'message'           => sprintf(
                    'Your support ticket %s status changed from %s to %s.',
                    (string) $ticket['ticket_number'],
                    $oldStatus,
                    $newStatus
                ),
                'link_url'          => 'support.php?id=' . $ticketId,
                'reference_type'    => 'support_ticket',
                'reference_id'      => $ticketId,
                'dedup_key'         => notification_build_dedup_key('support_status_' . $newStatus, 'support_ticket', $ticketId, (int) $ticket['user_id']),
            ]);
        }

        $emailId = null;
        if (($cleanReply !== '' && $msgId !== null) || $statusChanged) {
            $dedupPart = $msgId !== null ? ('msg:' . $msgId) : ('status:' . $newStatus . ':ticket:' . $ticketId);
            $emailId = email_queue_for_user(
                $pdo,
                (int) $ticket['user_id'],
                'support_ticket_updated',
                'support_ticket_updated:' . $dedupPart . ':u' . (int) $ticket['user_id'],
                [
                    'reference'     => (string) $ticket['ticket_number'],
                    'ticket_status' => $newStatus,
                    'note'          => $cleanReply,
                    'link_path'     => 'customer/support.php?id=' . $ticketId,
                ]
            );
        }

        $pdo->commit();
        if ($emailId !== null) {
            email_dispatch_queued($pdo, $emailId);
        }
        return ['success' => true, 'error' => null];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[VeroBox Support Admin Update Error] ' . $e->getMessage());
        return ['success' => false, 'error' => 'Unable to update support ticket right now.'];
    }
}
