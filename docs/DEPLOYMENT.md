# VeroBox Rewards — Production Deployment Guide

## 1. Hosting & Environment Requirements

- **Server:** Linux VPS (Ubuntu/Debian/RHEL) or cPanel/Apache shared hosting
- **PHP:** `8.2+` with `pdo_mysql`, `openssl`, `fileinfo`, `mbstring`, `json`
- **Database:** MariaDB `10.4.32+` or MySQL `8.0.16+`
- **Web Server:** Apache `2.4+` with `mod_rewrite` and `AllowOverride All` (required for `.htaccess` protection of `.env`, `config/`, `includes/`, `logs/`, `sql/`, `tests/`, `docs/`, and `uploads/`)

---

## 2. Production Configuration (`.env`)

1. Copy `.env.production.example` to `.env` on the server (never commit `.env` to Git).
2. Set:
   - `APP_ENV=production`
   - `APP_DEBUG=false` (suppresses public PHP errors via `config/config.php`)
   - `APP_URL=https://your-domain.example`
   - `SESSION_FORCE_SECURE=true` (enforces `Secure` session cookies even behind a TLS reverse proxy)
   - Strong, unique `DB_*` credentials and 64-hex `APP_CODE_HMAC_KEY` / `APP_CODE_ENC_KEY`
   - `MAIL_MODE=smtp` with valid `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD`, `SMTP_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`

---

## 3. Document Root & File Permissions

- Point the Apache VirtualHost `DocumentRoot` to the project root (or a dedicated deployment directory where `.htaccess` is active with `AllowOverride All`).
- Recommended Linux permissions (assuming web user `www-data`):
  - Application files: `0644`, directories: `0755`
  - `.env`: `0600` owned by the web/app user
  - Writable runtime directories only: `logs/`, `uploads/receipts/`, `uploads/rewards/` (`0750`, owned by `www-data`)
- Verify via HTTP that `/config/database.php`, `/.env`, `/logs/mail.log`, `/uploads/receipts/`, and `/sql/schema.sql` all return **403 Forbidden**.

---

## 4. Domain, DNS & SSL/HTTPS Setup

1. Point your domain's `A` (and optional `AAAA`) DNS records to the server's public IP address.
2. Provision a TLS certificate (e.g. Let's Encrypt via Certbot for Apache: `certbot --apache -d rewards.example.com`).
3. Enable HTTP-to-HTTPS permanent redirection (`301`) in Apache VirtualHost and enable HSTS (`Strict-Transport-Security: max-age=31536000; includeSubDomains`) at the TLS virtual host.

---

## 5. Production Email (SMTP) Verification

1. Confirm `MAIL_MODE=smtp` and valid SMTP credentials in `.env`.
2. Trigger a test registration or support ticket on a staging/admin-monitored account and verify `email_deliveries` transitions to `status = 'sent'`.
3. If an SMTP outage occurs, transactions still commit safely and failed deliveries can be retried via `email_retry_failed()` once SMTP connectivity is restored.

---

## 6. Safe Deployment & Rollback Procedure

1. **Before deploying:** Back up the production database (see [docs/DATABASE_BACKUP.md](DATABASE_BACKUP.md)) and `uploads/` directory.
2. **Deploy:** Pull the verified release tag/commit (`git checkout <tag>` or deploy archive excluding `.git` and tests), apply only new unapplied `sql/migrations/*.sql` files (never run `seed.sql` or `DROP TABLE`), and verify file permissions.
3. **Smoke check:** Test login, customer dashboard, claim view, reward catalog, and admin reports.
4. **Rollback:** If an application defect occurs, switch back to the previous release commit/directory and restore the pre-deployment database backup only if a schema migration must be reverted.
