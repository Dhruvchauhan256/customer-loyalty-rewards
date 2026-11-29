# VeroBox Rewards — Comprehensive QA Report (Task 19)

## 1. Test Environment

- **Runtime:** PHP `8.2.12` (XAMPP) + MariaDB `10.4.32-MariaDB`
- **Live QA Server:** `http://127.0.0.1:8088` (temporary isolated instance with `schema.sql`, `seed.sql`, and migrations `002`–`004`, `MAIL_MODE=log`)
- **Browser Tested:** Built-in Chromium browser subagent across viewports `375x812`, `430x932`, `768x1024`, `1366x768`, and `1920x1080`

---

## 2. Browser QA Scenarios & Results

| Flow / Page | Viewports Tested | Result | Notes |
| --- | --- | --- | --- |
| Unauthenticated redirects (`/customer/dashboard.php`, `/admin/dashboard.php`) | `1366x768` | **PASS** | Redirected cleanly to `/login.php` |
| Public pages (`/index.php`, `/login.php`, `/register.php`) | `375x812`, `1366x768` | **PASS** | 0 console errors, 0 failed requests, 0 horizontal scroll |
| Customer flow (`/customer/dashboard.php`, `profile.php`, `claim.php`, `rewards.php`, `notifications.php`, `support.php`) | `375x812`, `430x932`, `768x1024`, `1366x768`, `1920x1080` | **PASS** | Offcanvas mobile drawer worked at `375px` & `768px`; support ticket `SUP-20261130-548F64D2` submitted; `/admin/dashboard.php` blocked (`Access denied`); logout cleared session |
| Admin flow (`/admin/dashboard.php`, `products.php`, `batches.php`, `claims.php`, `rewards.php`, `customers.php`, `notifications.php`, `reports.php`, `support.php`) | `375x812`, `430x932`, `768x1024`, `1366x768`, `1920x1080` | **PASS** | Chart.js canvases rendered on `dashboard.php` and `reports.php`; customer ticket visible in `support.php`; 0 console errors, 0 failed network requests |

---

## 3. Bugs Found & Fixed

1. **QA-01 (Medium) — Mobile Topbar Action Button Clipping (`375x812`, `430x932`)**
   - **Symptom:** On narrow mobile viewports, `.vb-topbar` did not wrap when displaying title + `Dashboard` + `Logout` (and `All Tickets` / `Generate Box Codes`), pushing `Logout` past the right edge of `.vb-main`.
   - **Fix:** Added `flex-wrap: wrap; row-gap: 0.5rem;` on `.vb-topbar` and `min-width: 0;` on `.vb-topbar > div` in `assets/css/admin.css`.
   - **Re-verification:** Re-tested `admin/products.php` and `admin/support.php` at `375x812` in real browser; all topbar buttons wrapped onto a second row with `right <= 344.0` (0 clipping).

---

## 4. Minor Observations / Untested Items

- **Cosmetic `<select>` Caret in Headless Chromium:** `<select class="form-select">` controls display Bootstrap's SVG chevron plus a secondary native `▼` indicator in the headless Chromium webview (`51.6px` height), without affecting functionality or causing overflow.
- **Not Tested in Live Browser:** Live SMTP delivery to an external mail server (tested via mock/failing SMTP transport in `tests/task16_email_test.php`), and live Apache `.htaccess` enforcement (tested via file inspection and unit tests).

---

## 5. Automated Regression & Lint Summary

- **PHP Syntax Lint (`php -l`):** All `.php` files passed with 0 errors.
- **Automated Suites (`task2`–`task19`):** All 18 test suites passed against live `10.4.32-MariaDB` with 0 failures (exact counts reported in the final Task 19 summary).
