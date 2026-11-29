<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/support_service.php';
require_once dirname(__DIR__) . '/includes/notification_service.php';

app_send_security_headers();
auth_require_customer('../login.php');

$customerId   = (int) auth_current_user_id();
$statusFilter = trim((string) ($_GET['status'] ?? 'all'));
$page         = max(1, (int) ($_GET['page'] ?? 1));
$selectedId   = isset($_GET['id']) ? max(0, (int) $_GET['id']) : 0;

$errors           = [];
$replyError       = null;
$ticketDetail     = null;
$ticketsPage      = ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => 10, 'total_pages' => 1];
$unreadNotifCount = 0;
$dbError          = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'create_ticket') {
            $res = support_create_ticket($pdo, $customerId, $_POST);
            if ($res['success']) {
                flash_set('success', sprintf('Support ticket %s submitted. Our team will respond shortly.', (string) $res['ticket_number']));
                header('Location: support.php?id=' . (int) $res['ticket_id']);
                exit;
            }
            $errors = $res['errors'];
        } elseif ($action === 'reply_ticket') {
            $tid = (int) ($_POST['ticket_id'] ?? 0);
            $res = support_add_customer_reply($pdo, $customerId, $tid, (string) ($_POST['message'] ?? ''));
            if ($res['success']) {
                flash_set('success', 'Your reply has been added to the ticket.');
                header('Location: support.php?id=' . $tid);
                exit;
            }
            $replyError = $res['error'] ?? 'Could not send reply.';
            $selectedId = $tid;
        }
    }

    if ($selectedId > 0) {
        $ticketDetail = support_get_ticket_for_customer($pdo, $customerId, $selectedId);
        if ($ticketDetail === null) {
            flash_set('error', 'Support ticket not found.');
            header('Location: support.php');
            exit;
        }
    }

    $ticketsPage      = support_list_customer_tickets($pdo, $customerId, $statusFilter, $page, 10);
    $unreadNotifCount = notification_get_unread_count($pdo, $customerId);
} catch (Throwable $e) {
    error_log('[VeroBox Customer Support Page Error] ' . $e->getMessage());
    $dbError = 'Unable to load support center right now.';
}

$flashes = flash_get_all();

function support_status_badge(string $status): string
{
    return match ($status) {
        'Open'        => 'text-bg-primary',
        'In Progress' => 'text-bg-warning text-dark',
        'Resolved'    => 'text-bg-success',
        'Closed'      => 'text-bg-secondary',
        default       => 'text-bg-light text-dark',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Help &amp; Support — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/auth.css" rel="stylesheet">
    <link href="../assets/css/admin.css" rel="stylesheet">
    <link href="../assets/css/customer.css" rel="stylesheet">
</head>
<body class="vb-admin-body">
    <div class="vb-admin-wrapper">
        <aside class="vb-sidebar d-none d-lg-flex">
            <div class="vb-sidebar-brand d-flex align-items-center gap-3">
                <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                <div>
                    <div class="fw-bold text-white vb-brand-font">VeroBox Rewards</div>
                    <div class="small text-white-50">Customer Loyalty Portal</div>
                </div>
            </div>
            <nav class="vb-sidebar-nav" aria-label="Customer Navigation">
                <div class="vb-nav-section-label">My Loyalty Account</div>
                <a href="dashboard.php#overview" class="vb-nav-link"><span><i class="fa-solid fa-house me-2"></i>Overview</span></a>
                <a href="profile.php" class="vb-nav-link"><span><i class="fa-solid fa-id-card me-2"></i>My Profile</span></a>
                <a href="dashboard.php#registered-products" class="vb-nav-link"><span><i class="fa-solid fa-box-open me-2"></i>My Products</span></a>
                <a href="claim.php" class="vb-nav-link"><span><i class="fa-solid fa-qrcode me-2"></i>Register Box Code</span></a>
                <a href="dashboard.php#purchase-claims" class="vb-nav-link"><span><i class="fa-solid fa-receipt me-2"></i>My Purchase Claims</span></a>
                <a href="rewards.php" class="vb-nav-link"><span><i class="fa-solid fa-gift me-2"></i>My Rewards</span></a>
                <a href="rewards.php#history" class="vb-nav-link"><span><i class="fa-solid fa-clock-rotate-left me-2"></i>Redemption History</span></a>
                <a href="notifications.php" class="vb-nav-link d-flex align-items-center justify-content-between">
                    <span><i class="fa-solid fa-bell me-2"></i>Notifications</span>
                    <?php if ($unreadNotifCount > 0): ?>
                        <span class="badge rounded-pill text-bg-warning text-dark"><?= e((string) $unreadNotifCount) ?></span>
                    <?php endif; ?>
                </a>
                <a href="support.php" class="vb-nav-link active"><span><i class="fa-solid fa-circle-question me-2"></i>Help &amp; Support</span></a>
            </nav>
            <div class="vb-sidebar-footer">
                <form method="POST" action="../logout.php" class="m-0">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-outline-light btn-sm w-100"><i class="fa-solid fa-right-from-bracket me-2"></i>Logout</button>
                </form>
            </div>
        </aside>

        <div class="vb-main">
            <header class="vb-topbar d-flex align-items-center justify-content-between gap-3">
                <div>
                    <h1 class="h5 mb-0 fw-bold">Help &amp; Support Center</h1>
                    <div class="small text-secondary">Submit a support request or track responses from our factory team</div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($ticketDetail !== null): ?>
                        <a href="support.php" class="btn vb-btn-outline btn-sm">All Tickets</a>
                    <?php endif; ?>
                    <a href="dashboard.php" class="btn vb-btn-outline btn-sm">Dashboard</a>
                    <form method="POST" action="../logout.php" class="m-0">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fa-solid fa-right-from-bracket me-1"></i>Logout</button>
                    </form>
                </div>
            </header>

            <main class="vb-content">
                <?php foreach ($flashes as $flash): ?>
                    <div class="alert alert-<?= $flash['type'] === 'error' ? 'danger' : e($flash['type']) ?> alert-dismissible fade show">
                        <?= e($flash['message']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endforeach; ?>

                <?php if ($dbError !== null): ?>
                    <div class="alert alert-warning"><?= e($dbError) ?></div>
                <?php endif; ?>

                <?php if ($ticketDetail !== null): ?>
                    <?php $t = $ticketDetail['ticket']; ?>
                    <div class="vb-panel-card mb-4">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                            <div>
                                <div class="small text-secondary fw-semibold"><?= e((string) $t['ticket_number']) ?> • <?= e((string) $t['category']) ?> • Priority: <?= e((string) $t['priority']) ?></div>
                                <h2 class="h5 fw-bold mb-1"><?= e((string) $t['subject']) ?></h2>
                                <div class="small text-secondary">Opened on <?= e((string) $t['created_at']) ?></div>
                            </div>
                            <span class="badge rounded-pill <?= e(support_status_badge((string) $t['status'])) ?>"><?= e((string) $t['status']) ?></span>
                        </div>

                        <hr>

                        <h3 class="h6 fw-bold mb-3">Conversation History</h3>
                        <div class="d-flex flex-column gap-3 mb-4">
                            <?php foreach ($ticketDetail['messages'] as $msg): ?>
                                <?php $isAdmin = (string) $msg['sender_role'] === 'admin'; ?>
                                <div class="p-3 rounded border <?= $isAdmin ? 'bg-primary-subtle bg-opacity-25 border-primary-subtle' : 'bg-light' ?>">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="fw-semibold small">
                                            <?= e((string) $msg['sender_name']) ?>
                                            <span class="badge <?= $isAdmin ? 'text-bg-primary' : 'text-bg-secondary' ?> ms-1">
                                                <?= $isAdmin ? 'Support Team' : 'You' ?>
                                            </span>
                                        </span>
                                        <span class="small text-secondary"><?= e((string) $msg['created_at']) ?></span>
                                    </div>
                                    <div class="small text-dark" style="white-space: pre-wrap;"><?= e((string) $msg['message']) ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php if ((string) $t['status'] === 'Closed'): ?>
                            <div class="alert alert-secondary small mb-0">
                                This ticket is closed. If you still need assistance, please open a new support ticket.
                            </div>
                        <?php else: ?>
                            <?php if ($replyError !== null): ?>
                                <div class="alert alert-danger py-2 small"><?= e($replyError) ?></div>
                            <?php endif; ?>
                            <form method="POST">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="reply_ticket">
                                <input type="hidden" name="ticket_id" value="<?= e((string) $t['id']) ?>">
                                <div class="mb-2">
                                    <label for="reply_message" class="form-label small fw-semibold">Add Follow-up Reply</label>
                                    <textarea id="reply_message" name="message" rows="3" class="form-control form-control-sm" placeholder="Provide additional details..." required minlength="3" maxlength="2000"></textarea>
                                </div>
                                <button type="submit" class="btn btn-sm btn-primary"><i class="fa-solid fa-paper-plane me-1"></i>Send Reply</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="row g-4">
                    <div class="col-lg-5">
                        <div class="vb-panel-card h-100">
                            <h2 class="h6 fw-bold mb-3"><i class="fa-solid fa-headset me-2 text-primary"></i>Submit New Support Ticket</h2>
                            <?php if (isset($errors['general'])): ?>
                                <div class="alert alert-danger py-2 small"><?= e($errors['general']) ?></div>
                            <?php endif; ?>
                            <form method="POST" novalidate>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="create_ticket">

                                <div class="mb-3">
                                    <label for="category" class="form-label small fw-semibold">Category</label>
                                    <select id="category" name="category" class="form-select form-select-sm <?= isset($errors['category']) ? 'is-invalid' : '' ?>" required>
                                        <option value="">Select category...</option>
                                        <?php foreach (SUPPORT_CATEGORIES as $cat): ?>
                                            <option value="<?= e($cat) ?>" <?= (string) ($_POST['category'] ?? '') === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (isset($errors['category'])): ?>
                                        <div class="invalid-feedback"><?= e($errors['category']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <div class="mb-3">
                                    <label for="priority" class="form-label small fw-semibold">Priority</label>
                                    <select id="priority" name="priority" class="form-select form-select-sm <?= isset($errors['priority']) ? 'is-invalid' : '' ?>">
                                        <?php foreach (SUPPORT_PRIORITIES as $pri): ?>
                                            <option value="<?= e($pri) ?>" <?= (string) ($_POST['priority'] ?? 'Medium') === $pri ? 'selected' : '' ?>><?= e($pri) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (isset($errors['priority'])): ?>
                                        <div class="invalid-feedback"><?= e($errors['priority']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <div class="mb-3">
                                    <label for="subject" class="form-label small fw-semibold">Subject</label>
                                    <input type="text" id="subject" name="subject" class="form-control form-control-sm <?= isset($errors['subject']) ? 'is-invalid' : '' ?>" value="<?= e((string) ($_POST['subject'] ?? '')) ?>" placeholder="Brief summary of your issue" required>
                                    <?php if (isset($errors['subject'])): ?>
                                        <div class="invalid-feedback"><?= e($errors['subject']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <div class="mb-3">
                                    <label for="message" class="form-label small fw-semibold">Message</label>
                                    <textarea id="message" name="message" rows="4" class="form-control form-control-sm <?= isset($errors['message']) ? 'is-invalid' : '' ?>" placeholder="Describe your question or issue in detail..." required><?= e((string) ($_POST['message'] ?? '')) ?></textarea>
                                    <?php if (isset($errors['message'])): ?>
                                        <div class="invalid-feedback"><?= e($errors['message']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <button type="submit" class="btn btn-sm btn-primary">
                                    <i class="fa-solid fa-ticket me-1"></i>Submit Ticket
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="col-lg-7">
                        <div class="vb-panel-card h-100">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                <h2 class="h6 fw-bold mb-0">My Support Tickets</h2>
                                <div class="btn-group btn-group-sm">
                                    <a href="support.php?status=all" class="btn <?= !in_array($statusFilter, SUPPORT_STATUSES, true) ? 'btn-primary' : 'btn-outline-secondary' ?>">All</a>
                                    <?php foreach (SUPPORT_STATUSES as $st): ?>
                                        <a href="support.php?status=<?= e(urlencode($st)) ?>" class="btn <?= $statusFilter === $st ? 'btn-primary' : 'btn-outline-secondary' ?>"><?= e($st) ?></a>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <?php if (empty($ticketsPage['items'])): ?>
                                <div class="text-center py-4 text-secondary small">
                                    No support tickets found. Use the form to contact VeroBox Support.
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover align-middle mb-0">
                                        <thead>
                                            <tr class="small text-secondary">
                                                <th>Ticket</th>
                                                <th>Category</th>
                                                <th>Priority</th>
                                                <th>Status</th>
                                                <th class="text-end">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($ticketsPage['items'] as $tk): ?>
                                                <tr>
                                                    <td class="small">
                                                        <div class="fw-semibold"><?= e((string) $tk['subject']) ?></div>
                                                        <div class="text-secondary"><?= e((string) $tk['ticket_number']) ?></div>
                                                    </td>
                                                    <td class="small"><?= e((string) $tk['category']) ?></td>
                                                    <td class="small"><?= e((string) $tk['priority']) ?></td>
                                                    <td class="small"><span class="badge rounded-pill <?= e(support_status_badge((string) $tk['status'])) ?>"><?= e((string) $tk['status']) ?></span></td>
                                                    <td class="text-end">
                                                        <a href="support.php?id=<?= e((string) $tk['id']) ?>" class="btn btn-sm btn-outline-primary">View</a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/app.js"></script>
</body>
</html>
