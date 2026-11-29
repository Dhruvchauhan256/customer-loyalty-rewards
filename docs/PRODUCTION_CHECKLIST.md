# VeroBox Rewards — Production Readiness Checklist

Complete every section before pointing production traffic to the application.

---

## 1. Environment & Secrets
- [ ] Copy `.env.production.example` to `.env` on the production server (never commit `.env` to Git).
- [ ] Set `APP_ENV=production` and `APP_DEBUG=false`.
- [ ] Set `APP_URL` to the exact `https://` production origin (no trailing slash).
- [ ] Generate unique, high-entropy 64-hex-character (32-byte) keys for `APP_CODE_HMAC_KEY` and `APP_CODE_ENC_KEY`.
- [ ] Set `SESSION_FORCE_SECURE=true` when serving over HTTPS (including behind a reverse proxy/load balancer).
- [ ] Verify `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` use a dedicated least-privilege database user (not `root` with an empty password).

## 2. PHP & Web Server Security
- [ ] PHP `8.1+` (`8.2+` recommended) with `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `json`, `curl` enabled.
- [ ] Apache `mod_rewrite` and `mod_headers` enabled, with `AllowOverride All` (or equivalent virtual-host rules) so `.htaccess` protections apply.
- [ ] Verify PHP `display_errors` is `Off` in production (`APP_DEBUG=false` also enforces `ini_set('display_errors', '0')`).
- [ ] Verify sensitive directories return `403 Forbidden` over HTTP:
  - `/config/`, `/includes/`, `/logs/`, `/sql/`, `/tests/`, `/docs/`, `/uploads/`, `/uploads/receipts/`, `/vendor/`
  - `/.env`, `/.env.example`, `/.env.production.example`, `/composer.json`, `/composer.lock`
- [ ] Confirm HTTPS is enforced (valid TLS certificate + HTTP-to-HTTPS redirect).
- [ ] Confirm `uploads/receipts/` and `logs/` are writable by the PHP/web user and non-executable.

## 3. Database & Migrations
- [ ] Create the production MariaDB/MySQL database with `utf8mb4` / `utf8mb4_unicode_ci`.
- [ ] Run `sql/schema.sql` once on a fresh database.
- [ ] Run migrations in exact order:
  1. `sql/migrations/002_add_notifications_table.sql`
  2. `sql/migrations/003_add_support_tickets_tables.sql`
  3. `sql/migrations/004_add_email_deliveries_table.sql`
- [ ] Verify all 15 tables exist and foreign keys are intact.
- [ ] Create the initial production admin account and rotate/remove any temporary or demo accounts.
- [ ] Schedule automated `mysqldump --single-transaction` backups and test a restore to a staging database.

## 4. Email (SMTP) & Outbox
- [ ] Configure `MAIL_MODE=smtp`, `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION` (`tls` or `ssl`), `SMTP_USERNAME`, `SMTP_PASSWORD`, `MAIL_FROM_ADDRESS`, and `MAIL_FROM_NAME` in `.env`.
- [ ] Confirm `vendor/autoload.php` (PHPMailer) is installed (`composer install --no-dev --optimize-autoloader`).
- [ ] Trigger a test event (e.g., support ticket or registration) and verify delivery in `email_deliveries` and the recipient inbox.

## 5. Post-Deploy Smoke Verification
- [ ] Visit `/login.php` and `/register.php` over HTTPS; verify security headers (`X-Frame-Options`, `X-Content-Type-Options`, `Content-Security-Policy`, `Referrer-Policy`) are present.
- [ ] Verify unauthenticated access to `/customer/dashboard.php` and `/admin/dashboard.php` redirects to `/login.php`.
- [ ] Verify a customer account cannot access `/admin/*` pages (`403 Forbidden`).
- [ ] Verify a test claim + receipt upload works and the receipt loads only via authenticated download/view endpoints (never direct `/uploads/receipts/...` URL).
- [ ] Verify `/admin/reports.php` CSV export downloads cleanly and neutralizes formula prefixes (`=`, `+`, `-`, `@`).
- [ ] Confirm `logs/` is clean of PHP fatal errors or uncaught exceptions.
