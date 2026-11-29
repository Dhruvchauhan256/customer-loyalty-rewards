# VeroBox Rewards — Customer Loyalty Rewards System

VeroBox Rewards is a Core PHP 8+ and MariaDB/MySQL loyalty platform for factory-packaged products. Customers verify inside-box security codes and purchase receipts to earn loyalty points, redeem catalog rewards, manage their profile, receive in-app & SMTP email updates, and contact support. Administrators manage SKUs, encrypted box-code batches, purchase claim verification, customer accounts, rewards, analytics, and support tickets.

---

## Key Features

- **Authentication & RBAC:** Session-hardened login/registration, CSRF tokens on all state-changing forms, login brute-force rate limiting, and strict `customer` / `admin` role separation.
- **Box-Code Security:** CSPRNG-generated `VBX-XXXX-XXXX-XXXX` codes with mod-31 checksums, HMAC-SHA256 lookup hashes, and AES-256-GCM encrypted storage.
- **Purchase Verification & Loyalty Ledger:** Fail-safe `pending_review` claim intake, receipt upload validation, atomic InnoDB `points_ledger` transactions (`FOR UPDATE` + `UNIQUE` idempotency keys), and tier tracking (`Bronze`, `Silver`, `Gold`, `Platinum`).
- **Reward Catalog & Redemptions:** Stock reservation on submission, spendable-points checks, approval-time atomic points deduction, and fulfillment tracking (`pending` -> `approved` -> `dispatched` -> `completed`, or `rejected` with stock restoration).
- **Notifications & Email Outbox:** In-app notification center (`notifications`) plus transactional `email_deliveries` outbox supporting SMTP (PHPMailer) and local `log` mode.
- **Customer Support Desk:** Ticket submission with unique ticket numbers, categories, priorities, forward-only admin status workflows (`Open` -> `In Progress` -> `Resolved` -> `Closed`), and conversation history.
- **Admin Operations & Analytics:** Dashboard KPIs, product/batch/CSV management, customer activation/suspension, date/product/status reports with formula-safe CSV exports, and audit logging.

---

## Tech Stack

- **Backend:** Core PHP `8.2+` (`declare(strict_types=1);`), PDO with native prepared statements (`ATTR_EMULATE_PREPARES = false`)
- **Database:** MariaDB `10.4.32+` / MySQL `8.0.16+` (`InnoDB`, `utf8mb4_unicode_ci`, 15 tables)
- **Frontend:** HTML5, CSS3, Vanilla JS, Bootstrap 5, Font Awesome 6, Chart.js 4
- **Email:** PHPMailer (via Composer) with transactional `email_deliveries` outbox
- **Web Server:** Apache `2.4+` with `mod_rewrite`, `mod_headers`, and `.htaccess` directory protection

---

## Setup & Run Instructions (Local XAMPP)

1. **Place Project in Web Root:**
   Clone or copy the repository into your Apache document root (e.g., `C:\xampp\htdocs\customer-loyalty-rewards`).
2. **Install PHP Dependencies:**
   ```bash
   composer install
   ```
3. **Configure Environment:**
   Copy `.env.example` to `.env` (never commit `.env`), then generate two 64-hex-character keys (`php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"`) for `APP_CODE_HMAC_KEY` and `APP_CODE_ENC_KEY`. Keep `MAIL_MODE=log` for offline/local testing or configure SMTP credentials for live email.
4. **Create Database & Run Migrations:**
   Create database `verobox_rewards` (`utf8mb4_unicode_ci`), then import in order:
   1. `sql/schema.sql` (11 core tables)
   2. `sql/migrations/002_add_notifications_table.sql`
   3. `sql/migrations/003_add_support_tickets_tables.sql`
   4. `sql/migrations/004_add_email_deliveries_table.sql`
   5. *(Optional local dev data)* `sql/seed.sql` (or `php sql/seed.php`)
5. **Run Application:**
   Start Apache and MariaDB in XAMPP and open `http://localhost/customer-loyalty-rewards/login.php`.
6. **Run Automated Tests:**
   ```bash
   php tests/task2_foundation_test.php
   php tests/task18_ui_ux_test.php
   # Live MariaDB suites: tests/task3_database_test.php through tests/task20_production_readiness_test.php
   ```
   See [docs/INSTALLATION.md](docs/INSTALLATION.md) for full details.

---

## Test & QA Results

- **PHP Syntax Lint:** `64` PHP files checked with `php -l` — `0` failures.
- **Automated Test Suites:** `19` test suites (`tests/task2_foundation_test.php` through `tests/task20_production_readiness_test.php`) executed against PHP `8.2.12` and MariaDB `10.4.32` — **480 passed, 0 failed**.
- **QA & Security Documentation:** Real-browser responsive QA (`375px`, `430px`, `768px`, `1366px`, `1920px`) and security hardening details are documented in [docs/QA_REPORT.md](docs/QA_REPORT.md) and [docs/SECURITY_AUDIT.md](docs/SECURITY_AUDIT.md).

---

## GitHub & Deployment Links

- **GitHub Repository:** Not yet pushed to a remote (`git remote` is currently unconfigured locally; add your repository URL when publishing).
- **Live Deployment:** Not deployed publicly. The application is verified locally on XAMPP / MariaDB `10.4.32`; production deployment steps and checklist are provided in [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) and [docs/PRODUCTION_CHECKLIST.md](docs/PRODUCTION_CHECKLIST.md).

---

## Documentation Index

- [ARCHITECTURE.md](ARCHITECTURE.md) — Technology stack, security flows, 15-table data model, and Mermaid ER diagram
- [ASSUMPTIONS.md](ASSUMPTIONS.md) — Design, operational, security, and schema assumptions with rationale
- [AI_LOG.md](AI_LOG.md) — Genuine AI prompts, architectural decisions, and corrected AI mistakes
- [docs/INSTALLATION.md](docs/INSTALLATION.md) — Local & production installation, migrations, and account setup
- [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) — Hosting, server configuration, SSL/HTTPS, SMTP, and rollback
- [docs/DATABASE_BACKUP.md](docs/DATABASE_BACKUP.md) — Backup and restoration procedures
- [docs/USER_GUIDE.md](docs/USER_GUIDE.md) — Customer and administrator workflows
- [docs/PRODUCTION_CHECKLIST.md](docs/PRODUCTION_CHECKLIST.md) — Launch readiness checklist
- [docs/EMAIL_SETUP.md](docs/EMAIL_SETUP.md) — SMTP and transactional outbox configuration
- [docs/SECURITY_AUDIT.md](docs/SECURITY_AUDIT.md) — Security controls, fixes, and recommendations
- [docs/QA_REPORT.md](docs/QA_REPORT.md) — Browser and automated QA summary
