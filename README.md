# VeroBox Rewards — Customer Loyalty Rewards System

VeroBox Rewards is a Core PHP 8+ and MariaDB/MySQL loyalty platform for factory-packaged products. Customers verify inside-box security codes and purchase receipts to earn loyalty points, redeem catalog rewards, manage their profile, receive in-app & SMTP email updates, and contact support. Administrators manage SKUs, encrypted box-code batches, purchase claim verification, customer accounts, rewards, analytics, and support tickets.

---

## Key Features

- **Authentication & RBAC:** Session-hardened login/registration, CSRF tokens on all state-changing forms, login brute-force rate limiting, and strict customer/admin role separation.
- **Box-Code Security:** CSPRNG-generated `VBX-XXXX-XXXX-XXXX` codes with mod-31 checksums, HMAC-SHA256 lookup hashes, and AES-256-GCM encrypted storage.
- **Purchase Verification & Loyalty Ledger:** Fail-safe `pending_review` claim intake, receipt upload validation, atomic InnoDB `points_ledger` transactions (`FOR UPDATE` + `UNIQUE` idempotency keys), and tier tracking.
- **Reward Catalog & Redemptions:** Stock reservation on submission, spendable-points checks, approval-time atomic points deduction, and fulfillment tracking (`approved` -> `dispatched` -> `completed`).
- **Notifications & Email Outbox:** In-app notification center (`notifications`) plus transactional `email_deliveries` outbox supporting SMTP and local `log` mode.
- **Admin Operations:** Dashboard analytics, product/batch/CSV management, customer activation/suspension, date/product/status reports with formula-safe CSV exports, and support ticket desk.

---

## System Requirements

- **PHP:** `8.2+` (with `pdo_mysql`, `openssl`, `fileinfo`, `mbstring`, `json`)
- **Database:** MariaDB `10.4.32+` or MySQL `8.0.16+` (InnoDB, `utf8mb4_unicode_ci`)
- **Web Server:** Apache `2.4+` with `mod_rewrite` and `AllowOverride All` (to enforce `.htaccess` rules)

---

## Quick Start

1. Follow [docs/INSTALLATION.md](docs/INSTALLATION.md) for local XAMPP or production setup.
2. Review [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) for hosting, domain, DNS, SSL/HTTPS, and rollback instructions.
3. Follow [docs/PRODUCTION_CHECKLIST.md](docs/PRODUCTION_CHECKLIST.md) before going live.

---

## Documentation Index

- [docs/INSTALLATION.md](docs/INSTALLATION.md) — Local & production installation, migrations, and account setup
- [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) — Hosting, server configuration, SSL/HTTPS, SMTP, and rollback
- [docs/DATABASE_BACKUP.md](docs/DATABASE_BACKUP.md) — Backup and restoration procedures
- [docs/USER_GUIDE.md](docs/USER_GUIDE.md) — Customer and administrator workflows
- [docs/PRODUCTION_CHECKLIST.md](docs/PRODUCTION_CHECKLIST.md) — Launch readiness checklist
- [docs/EMAIL_SETUP.md](docs/EMAIL_SETUP.md) — SMTP and transactional outbox configuration
- [docs/SECURITY_AUDIT.md](docs/SECURITY_AUDIT.md) — Security controls, fixes, and recommendations
- [docs/QA_REPORT.md](docs/QA_REPORT.md) — Browser and automated QA summary
