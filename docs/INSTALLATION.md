# VeroBox Rewards — Installation Guide

## 1. Prerequisites

- **PHP 8.2+** with extensions: `pdo_mysql`, `openssl`, `fileinfo`, `mbstring`, `json`
- **MariaDB 10.4+** or **MySQL 8.0.16+** (`InnoDB`, `utf8mb4_unicode_ci`)
- **Apache 2.4+** with `mod_rewrite` enabled and `AllowOverride All` configured for `.htaccess` enforcement

---

## 2. Local Development Setup (XAMPP)

1. Place the project folder in your web root (e.g. `C:\xampp\htdocs\customer-loyalty-rewards`).
2. Copy `.env.example` to `.env`:
   ```powershell
   copy .env.example .env
   ```
3. Generate two unique 64-hex-character cryptographic keys and paste them into `.env` (`APP_CODE_HMAC_KEY` and `APP_CODE_ENC_KEY`):
   ```powershell
   php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
   php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
   ```
4. Keep `APP_DEBUG=false` and `MAIL_MODE=log` for local testing without sending real emails.
5. Import the database schema, development seed data (optional, **local dev only**), and migrations in order:
   ```sql
   SOURCE sql/schema.sql;
   -- Optional local development seed data (DO NOT import seed.sql in production):
   SOURCE sql/seed.sql;
   USE verobox_rewards;
   SOURCE sql/migrations/002_add_notifications_table.sql;
   SOURCE sql/migrations/003_add_support_tickets_tables.sql;
   SOURCE sql/migrations/004_add_email_deliveries_table.sql;
   ```
   *(Note: `sql/migrations/001_add_claim_points_processing.sql` is only needed when upgrading a pre-Task-9 database; `sql/schema.sql` already includes Task 9 columns.)*

---

## 3. Production Database Setup (Fresh Install)

1. Create a dedicated least-privilege database user in MariaDB/MySQL (never use `root` in production):
   ```sql
   CREATE DATABASE verobox_rewards_prod CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'verobox_app'@'127.0.0.1' IDENTIFIED BY 'STRONG_RANDOM_PASSWORD';
   GRANT SELECT, INSERT, UPDATE, DELETE ON verobox_rewards_prod.* TO 'verobox_app'@'127.0.0.1';
   FLUSH PRIVILEGES;
   ```
2. Import `sql/schema.sql` (updating `USE` if using a custom DB name) and apply migrations `002`, `003`, `004` in order. **Never import `sql/seed.sql` into a production database.**

---

## 4. Creating Initial Production Admin & Demo Accounts

Do not reuse development seed accounts or passwords in production. Create your initial production administrator via PHP CLI using `password_hash(..., PASSWORD_DEFAULT)`:

```bash
php -r "echo password_hash('CHANGE_THIS_ADMIN_PASSWORD', PASSWORD_DEFAULT) . PHP_EOL;"
```

Insert the admin record into `users` with `role = 'admin'`, `status = 'active'`, and the generated bcrypt/Argon2 hash. Customer accounts can then register normally via `/register.php` (or be created in test environments with your own chosen credentials).

---

## 5. Automated Verification

Run PHP lint and the automated test suite (requires a local MariaDB/MySQL instance with `DB_*` env variables):

```powershell
php tests/task2_foundation_test.php
php tests/task3_database_test.php
```
