# AI Development Log — VeroBox Rewards

This log records key architectural decisions made while directing AI during the development of **VeroBox Rewards**, as well as genuine AI/implementation mistakes identified and corrected through code review and real testing.

---

## Key Prompts & Architectural Decisions

1. **Task 1 — Verification & Anti-Fraud Strategy:**
   - **Decision:** Rejected external EAN/UPC barcode scanning in favor of unique, inside-box, single-use codes (`VBX-XXXX-XXXX-XXXX`) paired with optional receipt verification and `InnoDB` `FOR UPDATE` row locking.
   - **Rationale:** External barcodes are identical across boxes and do not prove purchase.

2. **Task 2 — Cryptographic & Ledger Hardening:**
   - **Decision:** Directed AI to upgrade stored code encryption from `AES-256-CBC` to authenticated **`AES-256-GCM`** with environment-only keys, and to protect `points_ledger` with unique `reference_key` constraints and `balance_before`/`balance_after` audit columns.

3. **Task 3 — Relational Schema & Seed Isolation:**
   - **Decision:** Separated `sql/schema.sql` and `sql/seed.sql`, generated real `password_hash()` bcrypt digests, and excluded usable raw production codes from seed data.

4. **Task 4 — Shared Auth Service & RBAC Boundary:**
   - **Decision:** Extracted database registration/login logic into `includes/auth_service.php` so both `login.php`/`register.php` and `tests/task4_auth_test.php` execute the exact same prepared-statement and session-regeneration code paths, while blocking role injection (`role = 'customer'` forced server-side).

5. **Task 14 — Admin Reports & Formula-Safe CSV Exports:**
   - **Decision:** Built `admin/reports.php` and `includes/admin_reports_service.php` using date-range, product, and status PDO prepared statements over existing verified tables, and applied spreadsheet formula-injection neutralization (`=`, `+`, `-`, `@` prefixes) to all exported CSV cells.

6. **Task 15 — Customer Support & Forward-Only Ticket Transitions:**
   - **Decision:** Implemented customer/admin ticket workflows (`support_tickets`, `support_ticket_messages`) with strict customer isolation, unique ticket numbers, transactional audit logging, customer notifications, and forward-only admin status transitions (`Open` -> `In Progress` -> `Resolved` -> `Closed`, verified in commit `efc7e46`).

7. **Task 16 — Transactional Email Outbox & SMTP Failure Isolation:**
   - **Decision:** Added `includes/email_service.php` with PHPMailer SMTP support, `MAIL_MODE=log` local development mode, and an `email_deliveries` outbox table using unique `dedup_key` constraints so SMTP outages never roll back or block core registration, claim, redemption, or support transactions.

8. **Task 17–20 — Security Audit, Responsive Polish, Browser QA & Production Readiness:**
   - **Decision:** Hardened Content-Security-Policy headers, login rate limiting, path-traversal checks (`docs/SECURITY_AUDIT.md`), responsive mobile navigation (`docs/QA_REPORT.md`), and production environment templates (`.env.production.example` with `SESSION_FORCE_SECURE=true`).

---

## Genuine AI Mistakes Identified & Fixed

### Mistake 1: `is_readable()` False-Negative on Windows NT ACLs (`config/config.php`)
- **What Happened:** In Task 2, the initial `app_load_env()` implementation gated file loading on `if (!is_file($envFilePath) || !is_readable($envFilePath))`. When Task 2 foundation tests were executed on Windows PHP 8.2.12, `is_readable()` returned `false` on `.env.example` even though `file_get_contents()` and `file()` could read all 1,200 bytes cleanly—causing `.env` parsing tests to fail (`[FAIL] Env parser reads quoted APP_NAME`).
- **How Identified & Fixed:** Caught immediately by executing `tests/task2_foundation_test.php` and diagnosing with `is_readable()` vs `file_get_contents()` and `Get-Acl`. Removed the unreliable `is_readable()` pre-check and used `is_file()` + `@file()` with explicit `=== false` error handling.

### Mistake 2: Unsafe Default `verification_status = 'approved'` on `purchase_claims` (`sql/schema.sql`)
- **What Happened:** In Task 3, `purchase_claims.verification_status` initially defaulted to `'approved'` at the SQL column level. If any future insertion omitted `verification_status`, the database would classify an unreviewed claim as `'approved'`.
- **How Identified & Fixed:** Caught during the Task 3.1 schema safety review. Changed the column default to `DEFAULT 'pending_review'` (fail-safe) so only explicitly validated instant-credit claims set `'approved'`, and added automated test assertions in `tests/task3_database_test.php` confirming default inserts remain `'pending_review'` with zero ledger points.

### Mistake 3: Unquoted Path With Spaces Launching `mysqld.exe` in Windows PowerShell (`tests/` runner)
- **What Happened:** When running live MariaDB 10.4 verification on Windows, passing `--datadir=$tmpData` unquoted inside `Start-Process -ArgumentList` truncated the path at the space in the Windows username (`C:\Users\DHRUV\`), causing `mysqld.exe` to abort with `Errcode: 2`.
- **How Identified & Fixed:** Diagnosed by redirecting `mysqld.exe` stderr output, then fixed by explicitly quoting `--basedir` and `--datadir` arguments in the test runner.

### Mistake 4: Mismatched Environment Variable Names in `docs/PRODUCTION_CHECKLIST.md`
- **What Happened:** While writing `docs/PRODUCTION_CHECKLIST.md` in Task 20, the checklist initially referenced `APP_HMAC_SECRET`, `APP_ENCRYPTION_KEY`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, and `MAIL_PASSWORD` instead of the actual variable names read by `config/config.php` and `.env.production.example` (`APP_CODE_HMAC_KEY`, `APP_CODE_ENC_KEY`, `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_USERNAME`, `SMTP_PASSWORD`).
- **How Identified & Fixed:** Caught by cross-checking `tests/task19_qa_test.php` and `.env.production.example` before finalizing Task 20 tests, and corrected in `docs/PRODUCTION_CHECKLIST.md` so all deployment instructions match the runtime environment parser.
