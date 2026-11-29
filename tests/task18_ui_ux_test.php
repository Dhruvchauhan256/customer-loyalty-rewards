<?php

declare(strict_types=1);

/**
 * Task 18 UI/UX Polish & Responsive Design Verification Suite
 *
 * Verifies:
 *  - Shared CSS responsive breakpoints, :focus-visible, reduced-motion, and card consistency
 *  - Shared app.js mobile offcanvas sidebar, confirmations, and form loading states
 *  - All 6 customer pages and 9 admin pages include viewport, CSS, app.js, and CSRF logout
 */

ob_start();

$root   = dirname(__DIR__);
$passed = 0;
$failed = 0;

function t18_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

echo "=== VeroBox Rewards: Task 18 UI/UX & Responsive Verification ===\n";

$adminCss = (string) file_get_contents($root . '/assets/css/admin.css');
$custCss  = (string) file_get_contents($root . '/assets/css/customer.css');
$appJs    = (string) file_get_contents($root . '/assets/js/app.js');

t18_assert(
    str_contains($adminCss, 'padding: 1.25rem;')
    && str_contains($adminCss, ':focus-visible')
    && str_contains($adminCss, '@media (max-width: 991.98px)')
    && str_contains($adminCss, '@media (max-width: 575.98px)')
    && str_contains($adminCss, '@media (prefers-reduced-motion: reduce)'),
    'admin.css defines responsive breakpoints, keyboard focus, and reduced-motion rules'
);

t18_assert(
    str_contains($custCss, '@media (max-width: 575.98px)'),
    'customer.css defines mobile responsive overrides'
);

t18_assert(
    str_contains($appJs, 'initMobileSidebar')
    && str_contains($appJs, 'initConfirmations')
    && str_contains($appJs, 'initFormLoadingStates')
    && str_contains($appJs, 'export_csv'),
    'assets/js/app.js implements mobile offcanvas drawer, confirmations, and safe loading states'
);

$customerPages = [
    'customer/dashboard.php',
    'customer/claim.php',
    'customer/rewards.php',
    'customer/notifications.php',
    'customer/profile.php',
    'customer/support.php',
];

$adminPages = [
    'admin/dashboard.php',
    'admin/products.php',
    'admin/batches.php',
    'admin/claims.php',
    'admin/rewards.php',
    'admin/customers.php',
    'admin/notifications.php',
    'admin/reports.php',
    'admin/support.php',
];

$allCustOk = true;
foreach ($customerPages as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    if (
        !str_contains($src, 'name="viewport"')
        || !str_contains($src, '../assets/css/admin.css')
        || !str_contains($src, '../assets/css/customer.css')
        || !str_contains($src, '../assets/js/app.js')
        || !str_contains($src, 'csrf_field()')
    ) {
        $allCustOk = false;
        echo "[INFO] Customer UI check failed on {$rel}\n";
    }
}
t18_assert($allCustOk, 'All 6 customer pages include viewport, consistent CSS, app.js, and CSRF forms');

$allAdminOk = true;
foreach ($adminPages as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    if (
        !str_contains($src, 'name="viewport"')
        || !str_contains($src, '../assets/css/admin.css')
        || !str_contains($src, '../assets/js/app.js')
        || !str_contains($src, 'csrf_field()')
    ) {
        $allAdminOk = false;
        echo "[INFO] Admin UI check failed on {$rel}\n";
    }
}
t18_assert($allAdminOk, 'All 9 admin pages include viewport, consistent CSS, app.js, and CSRF forms');

echo "-----------------------------------------------------\n";
echo "Summary: {$passed} passed, {$failed} failed.\n";

ob_end_flush();
exit($failed > 0 ? 1 : 0);
