<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/support_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$adminId        = (int) auth_current_user_id();
$search         = trim((string) ($_GET['q'] ?? ''));
$statusFilter   = trim((string) ($_GET['status'] ?? 'all'));
$priorityFilter = trim((string) ($_GET['priority'] ?? 'all'));
$categoryFilter = trim((string) ($_GET['category'] ?? 'all'));
$page           = max(1, (int) ($_GET['page'] ?? 1));
$selectedId     = isset($_GET['id']) ? max(0, (int) $_GET['id']) : 0;

$ticketsPage  = ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => 15, 'total_pages' => 1];
$ticketDetail = null;
$dbError      = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'admin_reply_update') {
            $tid       = (int) ($_POST['ticket_id'] ?? 0);
            $reply     = (string) ($_POST['reply_message'] ?? '');
            $newStatus = (string) ($_POST['new_status'] ?? '');

            $res = support_admin_reply_and_update($pdo, $adminId, $tid, $reply, $newStatus);
            flash_set(
                $res['success'] ? 'success' : 'error',
                $res['success'] ? 'Ticket updated and customer notified.' : ($res['error'] ?? 'Could not update ticket.')
            );
            header('Location: support.php?id=' . $tid);
            exit;
        }
    }

    if ($selectedId > 0) {
        $ticketDetail = support_get_ticket_for_admin($pdo, $selectedId);
        if ($ticketDetail === null) {
            flash_set('error', 'Support ticket not found.');
            header('Location: support.php');
            exit;
        }
    } else {
        $ticketsPage = support_list_admin_tickets($pdo, $search, $statusFilter, $priorityFilter, $categoryFilter, $page, 15);
    }
} catch (Throwable $e) {
    error_log('[VeroBox Admin Support Page Error] ' . $e->getMessage());
    $dbError = 'Unable to load support tickets right now.';
}

$flashes = flash_get_all();

function admin_support_status_badge(string $status): string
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
    <title>Support Desk — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/auth.css" rel="stylesheet">
    <link href="../assets/css/admin.css" rel="stylesheet">
</head>
<body class="vb-admin-body">
    <div class="vb-admin-wrapper">
        <aside class="vb-sidebar d-none d-lg-flex">
            <div class="vb-sidebar-brand d-flex align-items-center gap-3">
                <span class="vb-brand-badge"><i class="fa-solid fa-box-open"></i></span>
                <div>
                    <div class="fw-bold text-white vb-brand-font">VeroBox Rewards</div>
                    <div class="small text-white-50">Factory Owner Console</div>
                </div>
            </div>
            <nav class="vb-sidebar-nav" aria-label="Admin Navigation">
                <div class="vb-nav-section-label">Overview &amp; Operations</div>
                <a href="dashboard.php" class="vb-nav-link"><span><i class="fa-solid fa-chart-pie me-2"></i>Dashboard</span></a>
                <a href="products.php" class="vb-nav-link"><span><i class="fa-solid fa-box me-2"></i>Products &amp; SKUs</span></a>
                <a href="batches.php" class="vb-nav-link"><span><i class="fa-solid fa-qrcode me-2"></i>Batches &amp; Box Codes</span></a>
                <a href="claims.php" class="vb-nav-link"><span><i class="fa-solid fa-receipt me-2"></i>Purchase Verification</span></a>
                <a href="rewards.php" class="vb-nav-link"><span><i class="fa-solid fa-gift me-2"></i>Reward Management</span></a>
                <a href="customers.php" class="vb-nav-link"><span><i class="fa-solid fa-users me-2"></i>Customers</span></a>
                <a href="notifications.php" class="vb-nav-link"><span><i class="fa-solid fa-bell me-2"></i>Notifications</span></a>
                <a href="reports.php" class="vb-nav-link"><span><i class="fa-solid fa-chart-line me-2"></i>Reports &amp; Analytics</span></a>
                <a href="support.php" class="vb-nav-link active"><span><i class="fa-solid fa-headset me-2"></i>Support Desk</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">
                        <?= $ticketDetail !== null ? 'Ticket ' . e((string) $ticketDetail['ticket']['ticket_number']) : 'Admin Support Desk' ?>
                    </h1>
                    <div class="small text-secondary">Respond to customer inquiries and manage ticket resolution statuses</div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($ticketDetail !== null): ?>
                        <a href="support.php" class="btn vb-btn-outline btn-sm"><i class="fa-solid fa-arrow-left me-1"></i>All Tickets</a>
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
                    <div class="row g-4">
                        <div class="col-lg-8">
                            <div class="vb-panel-card mb-4">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                                    <div>
                                        <div class="small text-secondary fw-semibold"><?= e((string) $t['ticket_number']) ?> • <?= e((string) $t['category']) ?> • Priority: <?= e((string) $t['priority']) ?></div>
                                        <h2 class="h5 fw-bold mb-1"><?= e((string) $t['subject']) ?></h2>
                                        <div class="small text-secondary">
                                            Customer: <strong><?= e((string) $t['customer_name']) ?></strong> (<?= e((string) $t['customer_email']) ?>)
                                        </div>
                                    </div>
                                    <span class="badge rounded-pill <?= e(admin_support_status_badge((string) $t['status'])) ?>"><?= e((string) $t['status']) ?></span>
                                </div>
                                <hr>
                                <div class="d-flex flex-column gap-3">
                                    <?php foreach ($ticketDetail['messages'] as $msg): ?>
                                        <?php $isAdmin = (string) $msg['sender_role'] === 'admin'; ?>
                                        <div class="p-3 rounded border <?= $isAdmin ? 'bg-primary-subtle bg-opacity-25 border-primary-subtle' : 'bg-light' ?>">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <span class="fw-semibold small">
                                                    <?= e((string) $msg['sender_name']) ?>
                                                    <span class="badge <?= $isAdmin ? 'text-bg-primary' : 'text-bg-secondary' ?> ms-1"><?= $isAdmin ? 'Admin' : 'Customer' ?></span>
                                                </span>
                                                <span class="small text-secondary"><?= e((string) $msg['created_at']) ?></span>
                                            </div>
                                            <div class="small text-dark" style="white-space: pre-wrap;"><?= e((string) $msg['message']) ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-4">
                            <div class="vb-panel-card">
                                <h2 class="h6 fw-bold mb-3">Respond &amp; Update Status</h2>
                                <form method="POST">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="admin_reply_update">
                                    <input type="hidden" name="ticket_id" value="<?= e((string) $t['id']) ?>">

                                    <div class="mb-3">
                                        <label for="new_status" class="form-label small fw-semibold">Ticket Status</label>
                                        <select id="new_status" name="new_status" class="form-select form-select-sm" required>
                                            <?php foreach (SUPPORT_STATUSES as $st): ?>
                                                <option value="<?= e($st) ?>" <?= (string) $t['status'] === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="mb-3">
                                        <label for="reply_message" class="form-label small fw-semibold">Admin Response (Optional if changing status)</label>
                                        <textarea id="reply_message" name="reply_message" rows="5" class="form-control form-control-sm" placeholder="Write a helpful response to the customer..." maxlength="2000"></textarea>
                                    </div>

                                    <button type="submit" class="btn btn-sm btn-primary w-100">
                                        <i class="fa-solid fa-paper-plane me-1"></i>Save Update &amp; Notify Customer
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="vb-panel-card">
                        <form method="GET" class="row g-2 align-items-center mb-3">
                            <div class="col-md-4">
                                <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Search ticket #, subject, customer...">
                            </div>
                            <div class="col-md-2">
                                <select name="status" class="form-select form-select-sm">
                                    <option value="all">All Statuses</option>
                                    <?php foreach (SUPPORT_STATUSES as $st): ?>
                                        <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <select name="priority" class="form-select form-select-sm">
                                    <option value="all">All Priorities</option>
                                    <?php foreach (SUPPORT_PRIORITIES as $pri): ?>
                                        <option value="<?= e($pri) ?>" <?= $priorityFilter === $pri ? 'selected' : '' ?>><?= e($pri) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <select name="category" class="form-select form-select-sm">
                                    <option value="all">All Categories</option>
                                    <?php foreach (SUPPORT_CATEGORIES as $cat): ?>
                                        <option value="<?= e($cat) ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2 d-flex gap-2">
                                <button type="submit" class="btn btn-sm btn-primary">Filter</button>
                                <a href="support.php" class="btn btn-sm btn-outline-secondary">Reset</a>
                            </div>
                        </form>

                        <?php if (empty($ticketsPage['items'])): ?>
                            <div class="text-center py-5 text-secondary small">No support tickets match the selected filters.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr class="small text-secondary">
                                            <th>Ticket</th>
                                            <th>Customer</th>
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
                                                <td class="small">
                                                    <div><?= e((string) $tk['customer_name']) ?></div>
                                                    <div class="text-secondary"><?= e((string) $tk['customer_email']) ?></div>
                                                </td>
                                                <td class="small"><?= e((string) $tk['category']) ?></td>
                                                <td class="small"><?= e((string) $tk['priority']) ?></td>
                                                <td class="small"><span class="badge rounded-pill <?= e(admin_support_status_badge((string) $tk['status'])) ?>"><?= e((string) $tk['status']) ?></span></td>
                                                <td class="text-end"><a href="support.php?id=<?= e((string) $tk['id']) ?>" class="btn btn-sm btn-outline-primary">Open</a></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <?php if ($ticketsPage['total_pages'] > 1): ?>
                                <nav class="mt-3 d-flex justify-content-between align-items-center" aria-label="Support ticket pagination">
                                    <span class="small text-secondary">
                                        Page <?= e((string) $ticketsPage['page']) ?> of <?= e((string) $ticketsPage['total_pages']) ?> (<?= e((string) $ticketsPage['total']) ?> tickets)
                                    </span>
                                    <ul class="pagination pagination-sm mb-0">
                                        <li class="page-item <?= $ticketsPage['page'] <= 1 ? 'disabled' : '' ?>">
                                            <a class="page-link" href="support.php?q=<?= e(urlencode($search)) ?>&status=<?= e(urlencode($statusFilter)) ?>&priority=<?= e(urlencode($priorityFilter)) ?>&category=<?= e(urlencode($categoryFilter)) ?>&page=<?= e((string) max(1, $ticketsPage['page'] - 1)) ?>">Previous</a>
                                        </li>
                                        <li class="page-item <?= $ticketsPage['page'] >= $ticketsPage['total_pages'] ? 'disabled' : '' ?>">
                                            <a class="page-link" href="support.php?q=<?= e(urlencode($search)) ?>&status=<?= e(urlencode($statusFilter)) ?>&priority=<?= e(urlencode($priorityFilter)) ?>&category=<?= e(urlencode($categoryFilter)) ?>&page=<?= e((string) min($ticketsPage['total_pages'], $ticketsPage['page'] + 1)) ?>">Next</a>
                                        </li>
                                    </ul>
                                </nav>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/app.js"></script>
</body>
</html>
