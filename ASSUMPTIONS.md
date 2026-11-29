# Project Assumptions — VeroBox Rewards

This document records every design, operational, security, and deployment assumption made to fill gaps in the specification for **VeroBox Rewards (Customer Loyalty Rewards System)**, along with alternatives considered and the rationale for each selected approach.

---

## 1. Purchase Proof & Physical Packaging Model
- **Assumption:** The factory distributes physical products in sealed retail boxes through stores, dealers, and wholesalers rather than selling exclusively through a single integrated online store. To prove purchase, each individual box contains a unique tamper-protected code (e.g., `VBX-7K9M-4P2Q-8C3T`) and optional QR deep-link inside the sealed packaging.
- **Alternatives Considered:**
  1. Scanning the external EAN/UPC barcode printed on the outer box.
  2. Requiring customers to enter a single shared batch number printed on all boxes.
  3. Integrating directly with point-of-sale (POS) billing APIs across third-party shops.
- **Why Selected:** External barcodes and batch numbers are identical across thousands of boxes and can be photographed in a store without purchasing. Independent retailers cannot realistically integrate custom POS webhooks for a single factory. Inside-box unique unit tokens give direct, reliable proof of physical box opening.

## 2. Cryptographic Key Handling & Authenticated Encryption (`AES-256-GCM`)
- **Assumption:** The factory owner may occasionally need to export printable batch CSV sheets or look up a specific support code in an audited admin screen, while database dumps must never expose usable unclaimed box codes. Therefore, each code is stored using both an indexed `HMAC-SHA256` hash (`code_hash`) and an authenticated `AES-256-GCM` ciphertext (`code_encrypted`). All keys (`APP_CODE_HMAC_KEY`, `APP_CODE_ENC_KEY`) live strictly in `.env` (git-ignored) and are never stored in PHP source code.
- **Alternatives Considered:**
  1. Storing plaintext box codes in MySQL.
  2. Storing only an irreversible one-way hash (no export or recovery after batch creation).
  3. Using unauthenticated `AES-256-CBC` encryption.
- **Why Selected:** Plaintext leaks all rewards if SQL backups leak. One-way hashes prevent admin support/reprint inspection during live demos. `AES-256-GCM` provides both confidentiality and built-in 128-bit authentication tags to detect tampering or wrong keys immediately.

## 3. Receipt Upload Review Policy (No Auto-Approval)
- **Assumption:** For standard low-to-mid-value SKUs (`requires_receipt = 0`), a valid sealed inside-box code earns points immediately. For high-value SKUs or flagged accounts (`requires_receipt = 1`), customers must upload an invoice/receipt photo in addition to entering the valid box code—and **uploading a receipt alone does NOT mean the purchase is genuine**.
- **Alternatives Considered:**
  1. Auto-crediting points immediately whenever any image file is uploaded.
  2. Integrating third-party paid OCR/AI invoice verification APIs.
- **Why Selected:** Auto-crediting on file upload is trivially abused by uploading blank or fake images. Third-party OCR APIs add paid external dependencies unsuitable for local XAMPP grading. Requiring Admin inspection (`pending_review` → Admin `approved` or `rejected`) ensures genuine human verification before points are credited, while locking the box code immediately so no one else can claim it while under review.

## 4. Atomic Transaction-Protected Points Ledger
- **Assumption:** Customer point balances are treated like financial balances. Every balance mutation must happen inside a MySQL `InnoDB` transaction using `SELECT ... FOR UPDATE` row locks, an immutable `points_ledger` row recording `balance_before` and `balance_after`, and a `UNIQUE` `reference_key` (e.g., `earn_purchase:claim:42`).
- **Alternatives Considered:**
  1. Incrementing `users.points_balance = points_balance + X` directly without a ledger table.
  2. Computing balance solely via `SUM()` without row locking or unique reference keys.
- **Why Selected:** Updating only a counter leaves zero audit trail if a dispute or bug occurs. Without row locks and unique `reference_key` constraints, double-click submissions or race conditions can credit or spend points twice.

## 5. Two Core System Roles (`customer` and `admin`)
- **Assumption:** The platform serves one factory organization with two distinct user roles: `customer` (end buyers) and `admin` (factory owner/manager).
- **Alternatives Considered:**
  1. Multi-tenant SaaS supporting multiple factories.
  2. Granular sub-roles (`batch_operator`, `fraud_analyst`, `dispatch_clerk`, `super_admin`).
- **Why Selected:** Keeps role-based access control (`auth_require_admin()`, `auth_require_customer()`) clear, secure, and straightforward for an MCA student to demonstrate and defend in a viva without diluting core functionality.

## 6. Manual Reward Fulfillment Workflow
- **Assumption:** Physical merchandise, gift vouchers, and cashback/store-credit rewards are fulfilled offline by the factory team after reviewing redemption requests (`pending` → `approved` → `dispatched` → `completed`, or `rejected` with automatic points and stock refund).
- **Alternatives Considered:**
  1. Integrating live payment gateways (Razorpay/Stripe) or courier APIs.
- **Why Selected:** Avoids paid merchant API accounts and keeps the entire application self-contained and demonstrable inside XAMPP.

## 7. Deterministic Points Economics & Tiers
- **Assumption:** Each product SKU has a fixed `points_value` (snapshotted onto claims at verification time). Points do not expire automatically, and loyalty tiers (`Bronze`, `Silver`, `Gold`, `Platinum`) are derived from cumulative `lifetime_points`.
- **Alternatives Considered:**
  1. Time-limited expiring points with scheduled cron jobs and dynamic tier multipliers.
- **Why Selected:** Fixed SKU snapshots and non-expiring balances ensure `SUM(points_delta)` in `points_ledger` always reconciles identically with `users.points_balance`, while avoiding OS-dependent cron tasks on local Windows XAMPP.

## 8. Client IP Attribution Under Local XAMPP
- **Assumption:** Rate limiting and attempt telemetry extract client IP addresses exclusively from `$_SERVER['REMOTE_ADDR']` rather than trusting `X-Forwarded-For` or `Client-IP` HTTP headers.
- **Alternatives Considered:**
  1. Reading `HTTP_X_FORWARDED_FOR` unconditionally.
- **Why Selected:** Unauthenticated clients can spoof `X-Forwarded-For` headers with arbitrary IPs on every request, completely bypassing IP-based brute-force rate limiting. Under XAMPP/direct Apache hosting, `REMOTE_ADDR` cannot be forged by the client.

## 9. In-App Notifications Instead of Live SMTP
- **Assumption:** Local XAMPP installations do not come configured with a production SMTP relay. Therefore, feedback and status updates are delivered via session flash notifications and real-time status trackers inside the customer and admin dashboards.
- **Alternatives Considered:**
  1. Requiring external SMTP/Gmail credentials for email verification and redemption notices.
- **Why Selected:** Prevents blocked logins or failed redemptions during evaluation if internet/SMTP credentials are unavailable.

## 10. XAMPP Folder Structure & `.htaccess` Access Boundaries
- **Assumption:** The project is structured to run directly inside an Apache subdirectory (e.g., `htdocs/customer-loyalty-rewards/`) without requiring custom VirtualHost modifications, using `.htaccess` files to block web access to `config/`, `includes/`, `sql/`, `logs/`, `tests/`, `uploads/`, and `.env`.
- **Alternatives Considered:**
  1. Placing all internal folders above `htdocs` or requiring custom `httpd-vhosts.conf` edits to point `DocumentRoot` to a `public/` directory.
- **Why Selected:** Dropping the repository folder into `htdocs` works immediately on any standard XAMPP setup while still keeping internal PHP helpers, SQL scripts, private receipt uploads, and `.env` unreachable over HTTP.

## 11. Frontend Assets via Official CDNs
- **Assumption:** Bootstrap 5, Font Awesome 6, Chart.js 4, and Google Fonts (`Plus Jakarta Sans`, `Inter`) are loaded via official CDNs.
- **Alternatives Considered:**
  1. Installing frontend packages via `npm` / Vite / Webpack or committing large third-party vendor directories into Git.
- **Why Selected:** Adheres strictly to the no-Node.js / pure Core PHP stack constraint and keeps the Git repository clean and lightweight.

## 12. MySQL 8.0.16+ & XAMPP MariaDB 10.4+ Cross-Compatibility
- **Assumption:** The schema uses standard `InnoDB`, `utf8mb4_unicode_ci`, `TEXT` for `audit_logs.details` (rather than engine-specific `JSON` column nuances), and avoids stored `DELIMITER //` triggers so `sql/schema.sql` imports cleanly via phpMyAdmin, `mysql` CLI, and PHP PDO on **MySQL 8.0.16+** and **MariaDB 10.4+** (which enforce `CHECK` constraints; older MySQL versions prior to 8.0.16 do not enforce `CHECK` constraints).
- **Alternatives Considered:**
  1. Adding `BEFORE UPDATE` / `BEFORE DELETE` MySQL triggers on `points_ledger` requiring `DELIMITER` syntax and trigger privileges.
- **Why Selected:** `ON DELETE RESTRICT` foreign keys, application-layer immutability (no update/delete endpoints for ledger rows), and table-level `CHECK` constraints enforce integrity reliably across MySQL 8.0.16+ and XAMPP MariaDB 10.4+ without import privilege failures.

## 13. Soft Deactivation Over Hard Deletion (`ON DELETE RESTRICT`)
- **Assumption:** Core transactional entities (`users`, `products`, `batches`, `product_codes`, `purchase_claims`, `rewards`, `redemptions`, `points_ledger`, `audit_logs`) use `ON DELETE RESTRICT` rather than cascading deletes.
- **Alternatives Considered:**
  1. Using `ON DELETE CASCADE` on user or product foreign keys.
- **Why Selected:** Cascading deletes could erase financial ledger records, redeemed voucher histories, or fraud evidence if a record were removed. Instead, users are suspended (`status = 'suspended'`), products/rewards deactivated (`is_active = 0`), and batches recalled (`status = 'recalled'`).

## 14. Currency-Agnostic Monetary Precision (`DECIMAL(10,2)`)
- **Assumption:** Product retail MRPs (`products.unit_mrp`), reward values (`rewards.monetary_value`), and declared receipt amounts (`purchase_claims.declared_purchase_amount`) use `DECIMAL(10,2)` (seeded using INR-scale sample prices) while points are strictly signed/unsigned integers.
- **Alternatives Considered:**
  1. Storing prices as `FLOAT`/`DOUBLE` or omitting monetary reference values.
- **Why Selected:** Fixed-point `DECIMAL(10,2)` prevents binary floating-point rounding drift and allows the owner dashboard to evaluate reward cost versus product value accurately.

## 15. Non-Usable Development-Only Seed Data
- **Assumption:** `sql/seed.sql` seeds realistic development users (with real `password_hash()` bcrypt digests), 6 boxed products, 5 batches, historical claimed/voided `product_codes`, `purchase_claims` (including one `pending_review` receipt claim with zero credited points), rewards, redemptions, balanced `points_ledger` rows, telemetry, fraud alerts, and audit logs—without exposing usable raw production claim codes.
- **Alternatives Considered:**
  1. Hardcoding raw unclaimed plaintext codes in `seed.sql` or inventing dummy hashes.
- **Why Selected:** Prevents leaking static production-like reward tokens in a public GitHub repository; live unclaimed box codes will be generated cleanly using the user's own `.env` keys in Task 5.

## 16. Rejected Claims Permanently Consume Box Codes
- **Assumption:** When a customer submits a valid box code, `product_codes.status` transitions to `claimed` and `purchase_claims.code_id` enforces a `UNIQUE` 1-to-1 link. If an administrator later rejects the claim (e.g., forged or invalid receipt), the box code remains `claimed` and is **not** automatically released back to `unclaimed`.
- **Alternatives Considered:**
  1. Automatically resetting `product_codes.status = 'unclaimed'` and deleting the rejected `purchase_claims` row so the customer can resubmit.
- **Why Selected:** Releasing a rejected code back to `unclaimed` would allow fraudulent actors to repeatedly retry forged receipts across accounts until an approval slips through, and would erase 1-to-1 forensic auditability between the physical box code and the rejected claim. Any future appeal/re-submission for legitimate blurry receipts must go through an explicit, audited admin re-open workflow rather than automatic code release.

## 17. Reward Stock Reservation & Approval-Time Points Deduction
- **Assumption:** When a customer submits a reward redemption request, `rewards.stock_quantity` is reserved immediately (`stock_quantity - quantity`) and `(users.points_balance - pending_reserved_points) >= total_cost` is enforced so concurrent requests cannot oversell stock or over-commit points. Actual points deduction (`users.points_balance` & `points_ledger`) occurs **only when an Administrator approves** the pending redemption; if rejected, reserved stock is atomically restored without any ledger mutation.
- **Alternatives Considered:**
  1. Deducting points immediately on submission and issuing a `refund_redemption` entry on rejection.
  2. Reserving stock only at admin approval time.
- **Why Selected:** Matches the requirement to deduct points only upon successful approval while still preventing race-condition overselling of limited reward stock. (`seed.sql` historical `RDM-2026-0001..0003` rows remain preserved as-is.)

## 18. Formula-Safe CSV Exports for Admin Reports
- **Assumption:** Administrative CSV exports (`admin/reports.php`, `admin/export_batch_csv.php`) may be opened in Microsoft Excel or LibreOffice Calc, where cell values starting with `=`, `+`, `-`, `@`, tab, or carriage return can trigger spreadsheet formula injection.
- **Alternatives Considered:**
  1. Exporting raw strings with standard `fputcsv()` quoting only.
- **Why Selected:** Prefixing dangerous leading characters (including after leading whitespace) with a single-quote neutralization prefix preserves exported reporting data while protecting administrators' workstations from formula execution.

## 19. Forward-Only Support Ticket Status Transitions & Customer Reopen Rule
- **Assumption:** Administrators advance support tickets strictly forward (`Open` -> `In Progress` -> `Resolved` -> `Closed`) and cannot reopen a `Closed` ticket. Customers can reply to `Open`, `In Progress`, or `Resolved` tickets (a customer reply on a `Resolved` ticket reopens it to `Open`), whereas `Closed` tickets block all further replies.
- **Alternatives Considered:**
  1. Allowing arbitrary bidirectional status jumps by admins and post-closure replies.
- **Why Selected:** Prevents accidental status regressions in audit logs and gives clear lifecycle finality once a support issue is closed.

## 20. Non-Blocking Transactional Email Outbox (`MAIL_MODE=log` / `smtp`)
- **Assumption:** Transactional emails (registration, claim decisions, points credits, reward fulfillment, support replies) are persisted in `email_deliveries` with a unique `dedup_key` and dispatched via PHPMailer when `MAIL_MODE=smtp`, or logged safely without network calls when `MAIL_MODE=log`. SMTP connection failures mark the outbox row `failed` for retry (`email_retry_failed()`) without rolling back the business transaction.
- **Alternatives Considered:**
  1. Synchronous inline `mail()` / SMTP calls that abort registration or claim approval on relay timeout.
- **Why Selected:** Ensures local XAMPP evaluation works offline in `log` mode and prevents external SMTP outages from corrupting or blocking core loyalty transactions.
