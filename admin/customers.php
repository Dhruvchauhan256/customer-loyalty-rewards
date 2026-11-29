<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/csrf.php';
require_once dirname(__DIR__) . '/includes/flash.php';
require_once dirname(__DIR__) . '/includes/admin_customer_service.php';

app_send_security_headers();
auth_require_admin('../login.php');

$adminId      = (int) auth_current_user_id();
$search       = trim((string) ($_GET['q'] ?? ''));
$statusFilter = (string) ($_GET['status'] ?? 'all');
if (!in_array($statusFilter, ['all', 'active', 'suspended'], true)) {
    $statusFilter = 'all';
}
$page       = max(1, (int) ($_GET['page'] ?? 1));
$selectedId = isset($_GET['id']) ? max(0, (int) $_GET['id']) : 0;

$directory = [
    'items'       => [],
    'total'       => 0,
    'page'        => 1,
    'per_page'    => 15,
    'total_pages' => 1,
];
$detail  = null;
$dbError = null;

try {
    $pdo = get_pdo();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_require_valid_post();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'toggle_status') {
            $cid          = (int) ($_POST['customer_id'] ?? 0);
            $targetStatus = (string) ($_POST['target_status'] ?? '');
            $reason       = (string) ($_POST['reason'] ?? '');

            $res = admin_customer_update_status($pdo, $adminId, $cid, $targetStatus, $reason);
            flash_set(
                $res['success'] ? 'success' : 'error',
                $res['success']
                    ? sprintf('Customer account marked as %s.', (string) $res['new_status'])
                    : ($res['error'] ?? 'Could not update customer status.')
            );
            header('Location: customers.php?id=' . $cid);
            exit;
        }
    }

    if ($selectedId > 0) {
        $detail = admin_customer_get_detail($pdo, $selectedId);
        if ($detail === null) {
            flash_set('error', 'Customer account not found.');
            header('Location: customers.php');
            exit;
        }
    } else {
        $directory = admin_customer_list($pdo, $search, $statusFilter, $page, 15);
    }
} catch (Throwable $e) {
    error_log('[VeroBox Admin Customers Error] ' . $e->getMessage());
    $dbError = 'Unable to load customer records right now.';
}

$flashes = flash_get_all();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Management — <?= e(env_value('APP_NAME', 'VeroBox Rewards')) ?></title>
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
                <a href="customers.php" class="vb-nav-link active"><span><i class="fa-solid fa-users me-2"></i>Customers</span></a>
                <a href="notifications.php" class="vb-nav-link"><span><i class="fa-solid fa-bell me-2"></i>Notifications</span></a>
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
                    <h1 class="h5 mb-0 fw-bold">
                        <?= $detail !== null ? 'Customer Profile #' . e((string) $detail['profile']['id']) : 'Customer Management' ?>
                    </h1>
                    <div class="small text-secondary">
                        <?= $detail !== null ? 'Read-only financial records and account status controls' : 'Search registered customers, inspect activity, and manage account status' ?>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <?php if ($detail !== null): ?>
                        <a href="customers.php" class="btn vb-btn-outline btn-sm"><i class="fa-solid fa-arrow-left me-1"></i>All Customers</a>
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

                <?php if ($detail !== null): ?>
                    <?php
                    $prof     = $detail['profile'];
                    $bal      = $detail['balance'];
                    $isActive = (string) $prof['status'] === 'active';
                    $nextStatus = $isActive ? 'suspended' : 'active';
                    ?>
                    <div class="row g-4 mb-4">
                        <div class="col-lg-7">
                            <div class="vb-panel-card h-100">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <div>
                                        <h2 class="h5 fw-bold mb-1"><?= e((string) $prof['full_name']) ?></h2>
                                        <div class="small text-secondary"><?= e((string) $prof['email']) ?> • <?= e((string) ($prof['phone'] ?? 'No phone')) ?></div>
                                    </div>
                                    <span class="badge rounded-pill <?= $isActive ? 'text-bg-success' : 'text-bg-danger' ?>">
                                        <?= e(ucfirst((string) $prof['status'])) ?>
                                    </span>
                                </div>
                                <div class="row g-3 small">
                                    <div class="col-sm-4">
                                        <div class="text-secondary">Loyalty Tier</div>
                                        <div class="fw-semibold"><?= e((string) $detail['tier']['tier']) ?></div>
                                    </div>
                                    <div class="col-sm-4">
                                        <div class="text-secondary">Registered On</div>
                                        <div class="fw-semibold"><?= e((string) $prof['created_at']) ?></div>
                                    </div>
                                    <div class="col-sm-4">
                                        <div class="text-secondary">Last Login</div>
                                        <div class="fw-semibold"><?= e((string) ($prof['last_login_at'] ?? 'Never')) ?></div>
                                    </div>
                                </div>
                                <hr>
                                <div class="row g-3 text-center">
                                    <div class="col-4">
                                        <div class="small text-secondary">Available Balance</div>
                                        <div class="h5 fw-bold mb-0"><?= e((string) $bal['points_balance']) ?> pts</div>
                                    </div>
                                    <div class="col-4">
                                        <div class="small text-secondary">Total Earned</div>
                                        <div class="h5 fw-bold text-success mb-0"><?= e((string) $bal['total_earned']) ?> pts</div>
                                    </div>
                                    <div class="col-4">
                                        <div class="small text-secondary">Total Redeemed</div>
                                        <div class="h5 fw-bold text-primary mb-0"><?= e((string) $bal['total_redeemed']) ?> pts</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-5">
                            <div class="vb-panel-card h-100">
                                <h2 class="h6 fw-bold mb-2">Account Status Control</h2>
                                <p class="small text-secondary mb-3">
                                    Financial balances and ledger records are strictly read-only here. Only account access status may be changed with an audited reason.
                                </p>
                                <form method="POST">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_status">
                                    <input type="hidden" name="customer_id" value="<?= e((string) $prof['id']) ?>">
                                    <input type="hidden" name="target_status" value="<?= e($nextStatus) ?>">

                                    <div class="mb-3">
                                        <label for="status_reason" class="form-label small fw-semibold">Audit Reason (Required)</label>
                                        <input type="text" id="status_reason" name="reason" class="form-control form-control-sm" placeholder="<?= $isActive ? 'e.g. Suspicious duplicate claims' : 'e.g. Verification completed by support' ?>" required minlength="3" maxlength="255">
                                    </div>

                                    <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-danger' : 'btn-success' ?>">
                                        <i class="fa-solid <?= $isActive ? 'fa-user-slash' : 'fa-user-check' ?> me-1"></i>
                                        <?= $isActive ? 'Suspend Customer Account' : 'Activate Customer Account' ?>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>

                    <div class="vb-panel-card mb-4">
                        <h2 class="h6 fw-bold mb-3">Points Ledger History (Read-Only)</h2>
                        <?php if (empty($detail['transactions'])): ?>
                            <p class="small text-secondary mb-0">No points ledger entries recorded for this customer.</p>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead>
                                        <tr class="small text-secondary">
                                            <th>Date</th>
                                            <th>Type</th>
                                            <th>Note</th>
                                            <th class="text-end">Delta</th>
                                            <th class="text-end">Balance After</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($detail['transactions'] as $tx): ?>
                                            <tr>
                                                <td class="small"><?= e((string) $tx['created_at']) ?></td>
                                                <td class="small"><span class="badge text-bg-light border"><?= e((string) $tx['entry_type']) ?></span></td>
                                                <td class="small"><?= e((string) $tx['note']) ?></td>
                                                <td class="small text-end fw-semibold <?= (int) $tx['points_delta'] >= 0 ? 'text-success' : 'text-danger' ?>">
                                                    <?= (int) $tx['points_delta'] >= 0 ? '+' : '' ?><?= e((string) $tx['points_delta']) ?>
                                                </td>
                                                <td class="small text-end"><?= e((string) $tx['balance_after']) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="row g-4">
                        <div class="col-lg-6">
                            <div class="vb-panel-card h-100">
                                <h2 class="h6 fw-bold mb-3">Purchase Claims (<?= e((string) count($detail['claims'])) ?>)</h2>
                                <?php if (empty($detail['claims'])): ?>
                                    <p class="small text-secondary mb-0">No purchase claims submitted.</p>
                                <?php else: ?>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr class="small text-secondary">
                                                    <th>Product</th>
                                                    <th>Status</th>
                                                    <th class="text-end">Points</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach (array_slice($detail['claims'], 0, 10) as $c): ?>
                                                    <tr>
                                                        <td class="small"><?= e((string) $c['product_name']) ?></td>
                                                        <td class="small"><span class="badge text-bg-light border"><?= e((string) $c['verification_status']) ?></span></td>
                                                        <td class="small text-end"><?= e((string) $c['points_awarded']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="col-lg-6">
                            <div class="vb-panel-card h-100">
                                <h2 class="h6 fw-bold mb-3">Reward Redemptions (<?= e((string) count($detail['redemptions'])) ?>)</h2>
                                <?php if (empty($detail['redemptions'])): ?>
                                    <p class="small text-secondary mb-0">No reward redemptions submitted.</p>
                                <?php else: ?>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr class="small text-secondary">
                                                    <th>Ref</th>
                                                    <th>Reward</th>
                                                    <th>Status</th>
                                                    <th class="text-end">Spent</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach (array_slice($detail['redemptions'], 0, 10) as $r): ?>
                                                    <tr>
                                                        <td class="small"><?= e((string) $r['redemption_ref']) ?></td>
                                                        <td class="small"><?= e((string) $r['reward_title']) ?></td>
                                                        <td class="small"><span class="badge text-bg-light border"><?= e((string) $r['status']) ?></span></td>
                                                        <td class="small text-end"><?= e((string) $r['points_spent']) ?> pts</td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="vb-panel-card">
                        <form method="GET" class="row g-2 align-items-center mb-3">
                            <div class="col-md-5">
                                <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Search by name, email, or phone...">
                            </div>
                            <div class="col-md-3">
                                <select name="status" class="form-select form-select-sm">
                                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
                                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active Only</option>
                                    <option value="suspended" <?= $statusFilter === 'suspended' ? 'selected' : '' ?>>Suspended Only</option>
                                </select>
                            </div>
                            <div class="col-md-4 d-flex gap-2">
                                <button type="submit" class="btn btn-sm btn-primary"><i class="fa-solid fa-magnifying-glass me-1"></i>Search</button>
                                <?php if ($search !== '' || $statusFilter !== 'all'): ?>
                                    <a href="customers.php" class="btn btn-sm btn-outline-secondary">Reset</a>
                                <?php endif; ?>
                            </div>
                        </form>

                        <?php if (empty($directory['items'])): ?>
                            <div class="text-center py-5 text-secondary">
                                <div class="fs-1 mb-2 opacity-50"><i class="fa-solid fa-users-slash"></i></div>
                                <h2 class="h6 fw-semibold text-dark mb-1">No matching customers found</h2>
                                <p class="small mb-0">Try clearing your search or status filter.</p>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr class="small text-secondary">
                                            <th>Customer</th>
                                            <th>Phone</th>
                                            <th>Status</th>
                                            <th class="text-end">Points Balance</th>
                                            <th>Joined</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($directory['items'] as $cust): ?>
                                            <tr>
                                                <td>
                                                    <div class="fw-semibold small"><?= e((string) $cust['full_name']) ?></div>
                                                    <div class="small text-secondary"><?= e((string) $cust['email']) ?></div>
                                                </td>
                                                <td class="small"><?= e((string) ($cust['phone'] ?? '—')) ?></td>
                                                <td class="small">
                                                    <span class="badge rounded-pill <?= (string) $cust['status'] === 'active' ? 'text-bg-success' : 'text-bg-danger' ?>">
                                                        <?= e(ucfirst((string) $cust['status'])) ?>
                                                    </span>
                                                </td>
                                                <td class="small text-end fw-semibold"><?= e((string) $cust['points_balance']) ?> pts</td>
                                                <td class="small text-secondary"><?= e((string) $cust['created_at']) ?></td>
                                                <td class="text-end">
                                                    <a href="customers.php?id=<?= e((string) $cust['id']) ?>" class="btn btn-sm btn-outline-primary">View Profile</a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <?php if ($directory['total_pages'] > 1): ?>
                                <nav class="mt-3 d-flex justify-content-between align-items-center" aria-label="Customer pagination">
                                    <span class="small text-secondary">
                                        Page <?= e((string) $directory['page']) ?> of <?= e((string) $directory['total_pages']) ?> (<?= e((string) $directory['total']) ?> customers)
                                    </span>
                                    <ul class="pagination pagination-sm mb-0">
                                        <li class="page-item <?= $directory['page'] <= 1 ? 'disabled' : '' ?>">
                                            <a class="page-link" href="customers.php?q=<?= e(urlencode($search)) ?>&status=<?= e(urlencode($statusFilter)) ?>&page=<?= e((string) max(1, $directory['page'] - 1)) ?>">Previous</a>
                                        </li>
                                        <li class="page-item <?= $directory['page'] >= $directory['total_pages'] ? 'disabled' : '' ?>">
                                            <a class="page-link" href="customers.php?q=<?= e(urlencode($search)) ?>&status=<?= e(urlencode($statusFilter)) ?>&page=<?= e((string) min($directory['total_pages'], $directory['page'] + 1)) ?>">Next</a>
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
