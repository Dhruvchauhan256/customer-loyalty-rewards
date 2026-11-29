# VeroBox Rewards — Security Audit & Hardening Report (Task 17)

## 1. Audit Scope

This security review inspected the complete Core PHP 8+ / MariaDB / PDO codebase across authentication, RBAC, session management, SQL queries, XSS/CSRF/IDOR defenses, file uploads, SMTP email outbox, rate limiting, HTTP security headers, `.htaccess` protections, and financial/points concurrency.

> **Scope Note:** This review was conducted via static code inspection and automated CLI/MariaDB test suites (`tests/task2_foundation_test.php` through `tests/task17_security_audit_test.php`). No live web-server penetration testing or DAST scanning was performed.

---

## 2. Verified Findings & Fixes Implemented

| ID | Severity | Finding | Affected Files | Fix Implemented |
| --- | --- | --- | --- | --- |
| SEC-01 | **High** | Missing `Content-Security-Policy` header and `display_errors` not explicitly suppressed when `APP_DEBUG=false` (default XAMPP `php.ini` may expose stack traces). | `config/config.php` | Added strict `Content-Security-Policy` (`object-src 'none'`, `base-uri 'self'`, `frame-ancestors 'self'`, `form-action 'self'`) to `app_send_security_headers()` and forced `ini_set('display_errors', '0')` / `ini_set('log_errors', '1')` when `APP_DEBUG=false`. |
| SEC-02 | **Medium** | `auth_attempt_login()` lacked brute-force rate limiting on repeated failed sign-in attempts (unlike `claim_attempts`). | `includes/auth_service.php`, `.gitignore` | Added sliding-window rate limiting (`auth_login_rate_limit_allowed()`, `auth_login_rate_limit_record_failure()`, `auth_login_rate_limit_clear()`) stored in `logs/login_ratelimit_<sha256>.json` (gitignored & blocked by `logs/.htaccess`), using `RATE_LIMIT_WINDOW_MINUTES` and `RATE_LIMIT_IP_MAX_FAILS`. |
| SEC-03 | **Low** | `catalog_csv_safe_cell()` only checked index `0` (`$value[0]`), missing leading-whitespace formula payloads such as `" =SUM(1,2)"`. | `includes/admin_catalog_service.php` | Updated `catalog_csv_safe_cell()` to match `/^\s*[=+\-@\t\r]/` so leading-whitespace formula payloads are neutralized with a leading apostrophe. |

---

## 3. Verified Existing Controls (No Defects Found)

- **Authentication & RBAC:** All customer pages enforce `auth_require_customer()`, all admin pages enforce `auth_require_admin()`, `auth_require_role()` verifies live `users.status === 'active'` in the database, `auth_login_user()` regenerates session IDs and rotates CSRF tokens, and `logout.php` enforces `POST` + CSRF.
- **SQL Injection:** All database queries across services use PDO prepared statements with `ATTR_EMULATE_PREPARES => false` and `ERRMODE_EXCEPTION`.
- **XSS & Output Escaping:** Templates consistently escape dynamic values using `e()` (`htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`), and Chart.js JSON payloads use `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`.
- **File Uploads & Path Traversal:** Receipts (`uploads/receipts/`) and reward images (`uploads/rewards/`) are stored outside web-accessible browsing (`uploads/.htaccess` denies direct HTTP access and disables PHP execution), validated with `finfo` MIME inspection, renamed via CSPRNG, and served exclusively via authenticated endpoints (`admin/view_receipt.php`, `reward_image.php`) with `realpath()` confinement.
- **Financial & Concurrency Integrity:** Points credits, redemptions, and stock reservations run inside InnoDB transactions with `FOR UPDATE` row locks, `UNIQUE` idempotency keys (`points_ledger.reference_key`, `purchase_claims.code_id`), and non-negative balance checks.
- **Email & Secret Management:** `.env` is gitignored, cryptographic keys fail closed on placeholder values (`app_require_crypto_key()`), SMTP passwords are redacted from `email_deliveries.last_error`, and recipient/header inputs reject `\r`, `\n`, and `%0a`/`%0d`.

---

## 4. Remaining Risks & Production Recommendations

1. **Cross-Device Session Invalidation:** Because VeroBox Rewards uses PHP's default file-based `$_SESSION` storage without a database session-version column, changing a customer password regenerates the current session ID (`session_regenerate_id(true)`) but cannot invalidate active sessions on other browsers/devices. *Recommendation:* Add a `users.session_version` column or database-backed session handler if cross-device revocation is required.
2. **CDN Subresource Integrity (SRI):** Bootstrap, Font Awesome, and Chart.js are loaded from public CDNs (`cdn.jsdelivr.net`, `cdnjs.cloudflare.com`), requiring `'unsafe-inline'` for inline dashboard scripts/styles. *Recommendation:* Self-host frontend assets and add `integrity="..."` SRI hashes before production deployment.
3. **HTTPS / HSTS Termination:** `session.cookie_secure` adapts to HTTPS (`auth_is_https()`). In production behind a TLS reverse proxy, terminate HTTPS at the proxy and enable HSTS (`Strict-Transport-Security`).
4. **Live Web Server / DAST Testing:** Only CLI and live MariaDB automated tests were executed in this environment; run an authenticated web-server smoke test under Apache/XAMPP before production launch.
