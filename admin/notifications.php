<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/notification_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$adminId = (int) auth_current_user_id();
$filter  = (string) ($_GET['filter'] ?? 'all');
if (!in_array($filter, ['all', 'unread', 'read'], true)) {
    $filter = 'all';
}
$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 10;

$pendingCounts = [
    'pending_claims_count'      => 0,
    'pending_redemptions_count' => 0,
    'pending_total'             => 0,
];
$result = [
    'items'        => [],
    'total'        => 0,
    'page'         => 1,
    'per_page'     => $perPage,
    'total_pages'  => 1,
    'unread_count' => 0,
];
$dbError = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'mark_read') {
            $nid = (int) ($_POST['notification_id'] ?? 0);
            $ok  = notification_mark_read($pdo, $adminId, $nid);
            flash_set($ok ? 'success' : 'info', $ok ? 'Notification marked as read.' : 'Notification was already read or unavailable.');
            header('Location: notifications.php?filter=' . urlencode($filter) . '&page=' . $page);
            exit;
        }

        if ($action === 'mark_all_read') {
            $count = notification_mark_all_read($pdo, $adminId);
            flash_set('success', $count > 0 ? sprintf('Marked %d notification(s) as read.', $count) : 'All notifications are already read.');
            header('Location: notifications.php?filter=' . urlencode($filter));
            exit;
        }
    }

    $pendingCounts = notification_get_admin_pending_counts($pdo);
    $result        = notification_list_for_user($pdo, $adminId, $page, $perPage, $filter);
} catch (Throwable $e) {
    error_log('[VeroBox Admin Notifications Error] ' . $e->getMessage());
    $dbError = 'Unable to load admin notifications right now.';
}

$unreadCount = (int) $result['unread_count'];
$flashes     = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Notifications — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <a href="notifications.php" class="vb-nav-link active d-flex align-items-center justify-content-between">
                    <span><i class="fa-solid fa-bell me-2"></i>Notifications</span>
                    <?php if ($unreadCount > 0 || $pendingCounts['pending_total'] > 0): ?>
                        <span class="badge rounded-pill text-bg-warning text-dark"><?= e((string) max($unreadCount, $pendingCounts['pending_total'])) ?></span>
                    <?php endif; ?>
                </a>
                <a href="reports.php" class="vb-nav-link"><span><i class="fa-solid fa-chart-line me-2"></i>Reports &amp; Analytics</span></a>
                <a href="support.php" class="vb-nav-link"><span><i class="fa-solid fa-headset me-2"></i>Support Desk</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">Admin Notifications &amp; Pending Queues</h1>
                    <div class="small text-secondary">Track pending purchase claims and reward redemption requests</div>
                </div>
                <div class="d-flex align-items-center gap-2">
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

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <div class="vb-panel-card h-100 d-flex align-items-center justify-content-between">
                            <div>
                                <div class="small text-secondary fw-semibold text-uppercase">Pending Purchase Claims</div>
                                <div class="h3 fw-bold mb-1"><?= e((string) $pendingCounts['pending_claims_count']) ?></div>
                                <div class="small text-secondary">Awaiting receipt &amp; code verification</div>
                            </div>
                            <a href="claims.php" class="btn btn-sm btn-primary">Review Claims</a>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="vb-panel-card h-100 d-flex align-items-center justify-content-between">
                            <div>
                                <div class="small text-secondary fw-semibold text-uppercase">Pending Reward Redemptions</div>
                                <div class="h3 fw-bold mb-1"><?= e((string) $pendingCounts['pending_redemptions_count']) ?></div>
                                <div class="small text-secondary">Awaiting approval or rejection</div>
                            </div>
                            <a href="rewards.php#redemptions" class="btn btn-sm btn-primary">Review Redemptions</a>
                        </div>
                    </div>
                </div>

                <div class="vb-panel-card">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Filter admin notifications">
                            <a href="notifications.php?filter=all" class="btn <?= $filter === 'all' ? 'btn-primary' : 'btn-outline-secondary' ?>">All</a>
                            <a href="notifications.php?filter=unread" class="btn <?= $filter === 'unread' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                                Unread <?php if ($unreadCount > 0): ?>(<?= e((string) $unreadCount) ?>)<?php endif; ?>
                            </a>
                            <a href="notifications.php?filter=read" class="btn <?= $filter === 'read' ? 'btn-primary' : 'btn-outline-secondary' ?>">Read</a>
                        </div>

                        <?php if ($unreadCount > 0): ?>
                            <form method="POST" class="m-0">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="mark_all_read">
                                <button type="submit" class="btn btn-sm btn-outline-primary">
                                    <i class="fa-solid fa-check-double me-1"></i>Mark All Read
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($result['items'])): ?>
                        <div class="text-center py-5 text-secondary">
                            <div class="fs-1 mb-2 opacity-50"><i class="fa-regular fa-bell-slash"></i></div>
                            <h2 class="h6 fw-semibold text-dark mb-1">No admin notifications</h2>
                            <p class="small mb-0">New customer claims and reward redemption requests will trigger alerts here.</p>
                        </div>
                    <?php else: ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($result['items'] as $n): ?>
                                <?php
                                $isRead   = (int) $n['is_read'] === 1;
                                $isClaim  = (string) $n['notification_type'] === 'admin_pending_claim';
                                $safeLink = is_string($n['link_url']) && preg_match('/^[a-z0-9_]+\.php(\?id=\d+)?(#[a-z0-9_-]+)?$/i', $n['link_url']) ? $n['link_url'] : null;
                                ?>
                                <div class="list-group-item px-3 py-3 <?= $isRead ? 'bg-white' : 'bg-warning-subtle bg-opacity-25 border-start border-4 border-warning' ?>">
                                    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                                        <div class="d-flex align-items-start gap-3">
                                            <span class="badge <?= $isClaim ? 'text-bg-primary' : 'text-bg-warning text-dark' ?> p-2 mt-1">
                                                <i class="fa-solid <?= $isClaim ? 'fa-receipt' : 'fa-gift' ?>"></i>
                                            </span>
                                            <div>
                                                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                                    <span class="fw-semibold text-dark"><?= e((string) $n['title']) ?></span>
                                                    <span class="badge rounded-pill <?= $isRead ? 'text-bg-light text-secondary border' : 'text-bg-warning text-dark' ?>">
                                                        <?= $isRead ? 'Read' : 'Unread' ?>
                                                    </span>
                                                </div>
                                                <p class="mb-1 small text-dark"><?= e((string) $n['message']) ?></p>
                                                <div class="small text-secondary">
                                                    <?= e((string) $n['created_at']) ?>
                                                    <?php if ($safeLink !== null): ?>
                                                        • <a href="<?= e($safeLink) ?>" class="text-decoration-none">Open queue</a>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>

                                        <?php if (!$isRead): ?>
                                            <form method="POST" class="m-0">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="mark_read">
                                                <input type="hidden" name="notification_id" value="<?= e((string) $n['id']) ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-secondary">Mark Read</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php if ($result['total_pages'] > 1): ?>
                            <nav class="mt-3 d-flex justify-content-between align-items-center" aria-label="Admin notification pagination">
                                <span class="small text-secondary">
                                    Page <?= e((string) $result['page']) ?> of <?= e((string) $result['total_pages']) ?> (<?= e((string) $result['total']) ?> total)
                                </span>
                                <ul class="pagination pagination-sm mb-0">
                                    <li class="page-item <?= $result['page'] <= 1 ? 'disabled' : '' ?>">
                                        <a class="page-link" href="notifications.php?filter=<?= e(urlencode($filter)) ?>&page=<?= e((string) max(1, $result['page'] - 1)) ?>">Previous</a>
                                    </li>
                                    <li class="page-item <?= $result['page'] >= $result['total_pages'] ? 'disabled' : '' ?>">
                                        <a class="page-link" href="notifications.php?filter=<?= e(urlencode($filter)) ?>&page=<?= e((string) min($result['total_pages'], $result['page'] + 1)) ?>">Next</a>
                                    </li>
                                </ul>
                            </nav>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </main>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets/js/app.js"></script>
</body>
</html>
