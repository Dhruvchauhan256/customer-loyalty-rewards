# Database Setup Guide — VeroBox Rewards

This guide explains how to configure, import, and verify the **VeroBox Rewards** MySQL database in local **XAMPP** development.

---

## 1. Database Specifications
- **Database Name:** `verobox_rewards`
- **Storage Engine:** `InnoDB` (required for ACID transactions and `SELECT ... FOR UPDATE` row locking)
- **Character Set / Collation:** `utf8mb4` / `utf8mb4_unicode_ci`
- **Minimum Supported Versions:**
  - **MySQL 8.0.16+** *(or)*
  - **MariaDB 10.4+** *(default database bundled with modern XAMPP)*

> Both MySQL 8.0.16+ and MariaDB 10.4+ support all `CHECK` constraints, `FOREIGN KEY` constraints, and `utf8mb4` indexes used in [schema.sql](../sql/schema.sql).

---

## 2. Configure Your Local `.env` File
1. Copy `.env.example` to `.env` in the project root:
   ```powershell
   Copy-Item .env.example .env
   ```
2. **Never commit `.env` to Git** (it is ignored by `.gitignore`).
3. Update your database values (standard XAMPP defaults shown below):
   ```dotenv
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_NAME=verobox_rewards
   DB_USER=root
   DB_PASS=
   DB_CHARSET=utf8mb4
   ```
4. Generate two distinct 64-hex-character (256-bit) keys for `APP_CODE_HMAC_KEY` and `APP_CODE_ENC_KEY`:
   ```powershell
   C:\xampp\php\php.exe -r "echo 'APP_CODE_HMAC_KEY=' . bin2hex(random_bytes(32)) . PHP_EOL . 'APP_CODE_ENC_KEY=' . bin2hex(random_bytes(32)) . PHP_EOL;"
   ```
   Paste the output into your local `.env`.

---

## 3. Importing Schema and Seed Data

### Option A: Using XAMPP phpMyAdmin (GUI)
1. Open **XAMPP Control Panel** and start **Apache** and **MySQL**.
2. Visit `http://localhost/phpmyadmin`.
3. Click the **Import** tab at the top level.
4. Select `sql/schema.sql` and click **Go** (`schema.sql` automatically creates the `verobox_rewards` database and all 11 tables).
5. Select `verobox_rewards` in the left sidebar, click **Import**, choose `sql/seed.sql`, and click **Go**.

### Option B: Using XAMPP MySQL CLI (PowerShell / Terminal)
```powershell
C:\xampp\mysql\bin\mysql.exe -u root < sql\schema.sql
C:\xampp\mysql\bin\mysql.exe -u root verobox_rewards < sql\seed.sql
```

*(If your local MySQL root account has a password, add `-p` to the command above.)*

---

## 4. Development-Only Seed Credentials
> **WARNING:** These credentials and records exist **exclusively for local development and evaluation**. Never deploy seeded accounts or passwords to a live server.

| Role | Name | Email | Password (Dev-Only) | Account State |
| :--- | :--- | :--- | :--- | :--- |
| **Admin (Factory Owner)** | Rajesh Patel | `admin@verobox-dev.local` | `AdminDev!2026` | `active` |
| **Customer (Silver Tier)** | Ananya Sharma | `ananya.sharma@verobox-dev.local` | `CustomerDev!2026` | `active` (`250` pts balance, `500` lifetime) |
| **Customer (Bronze Tier)** | Rohan Verma | `rohan.verma@verobox-dev.local` | `CustomerDev!2026` | `active` (`100` pts balance, `250` lifetime) |
| **Customer (Pending Receipt)** | Meera Nair | `meera.nair@verobox-dev.local` | `CustomerDev!2026` | `active` (`0` pts balance; 1 claim `pending_review`) |
| **Customer (Suspended)** | Vikram Rao | `vikram.flagged@verobox-dev.local` | `CustomerDev!2026` | `suspended` (flagged by brute-force alert #1) |

- **Sample Product Codes:** `seed.sql` does **not** include usable raw production claim codes. All 8 seeded `product_codes` rows represent historical `claimed` or `voided` development entries generated via `includes/code_helper.php` (`HMAC-SHA256` + `AES-256-GCM`). Live unclaimed codes are generated using your own `.env` keys via the Admin Batch Code Generator (Task 5).

---

## 5. Verifying Successful Setup
Run the following SQL checks in phpMyAdmin or MySQL CLI:

```sql
USE verobox_rewards;
SHOW TABLES; -- Expected: 11 tables
SELECT role, email, points_balance, lifetime_points, status FROM users;

-- Verify ledger balance reconciliation (expected: 0 mismatched users)
SELECT u.id, u.email, u.points_balance, COALESCE(SUM(l.points_delta), 0) AS ledger_sum
FROM users u
LEFT JOIN points_ledger l ON l.user_id = u.id
GROUP BY u.id, u.email, u.points_balance
HAVING u.points_balance <> ledger_sum;
```

You can also run the automated database compatibility verification script once your `.env` is configured and MySQL is running:
```powershell
C:\xampp\php\php.exe tests\task3_database_test.php
```

---

## 6. Authentication Setup & Testing (Task 4)
1. Ensure Apache and MySQL are running in **XAMPP Control Panel** and `.env` is configured.
2. Open `http://localhost/customer-loyalty-rewards/login.php` or `register.php`.
3. Test Customer Registration at `register.php` (role is always assigned `customer` server-side).
4. Test Admin Login at `login.php` using the seeded dev account `admin@verobox-dev.local` / `AdminDev!2026` (redirects to `admin/dashboard.php`).
5. Run the automated authentication & RBAC CLI suite against a test database:
   ```powershell
   C:\xampp\php\php.exe tests\task4_auth_test.php
   ```
