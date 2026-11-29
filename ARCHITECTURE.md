# System Architecture — VeroBox Rewards

## 1. Technology Stack & Justification

| Layer | Selected Technology | Rationale |
| :--- | :--- | :--- |
| **Frontend UI** | HTML5, CSS3, Vanilla JS, **Bootstrap 5**, **Font Awesome** | Responsive commercial SaaS layout, Bento cards, zero Node.js/SPA build pipeline required. |
| **Analytics & Charts** | **Chart.js 4** | Interactive trend, fraud-ratio, and redemption charts powered by JSON endpoints. |
| **Backend Runtime** | **Core PHP 8+** (`declare(strict_types=1);`) | Strict assignment requirement; modular helper architecture stays clear and explainable for viva defense. |
| **Database & Driver** | **MySQL / MariaDB (InnoDB)** via **PHP PDO** | ACID transactions, `FOR UPDATE` row locking, `UNIQUE` constraints, native prepared statements (`ATTR_EMULATE_PREPARES = false`), `utf8mb4` encoding. |
| **Authentication** | **PHP Sessions** (`use_strict_mode`, `HttpOnly`, `SameSite=Lax`) | Stateful session authentication with `session_regenerate_id(true)` and server-side RBAC guards. |
| **Email Transport** | **PHPMailer** (via Composer) + `email_deliveries` outbox | Reliable SMTP delivery with `MAIL_MODE=log` fallback, credential redaction, and `dedup_key` idempotency. |
| **Local Environment** | **XAMPP (Apache + MySQL + PHP 8)** | Zero-friction local setup with `.htaccess` directory protection. |

---

## 2. Layered Application Architecture

```text
+-----------------------------------------------------------------------------+
|                         BROWSER / PRESENTATION LAYER                        |
|   Bootstrap 5 SaaS UI  |  Font Awesome Icons  |  Chart.js 4 Visualizations  |
|   Customer Portal (customer/*.php)     |     Admin Command (admin/*.php)    |
+--------------------+---------------------------------------+----------------+
                     | Form POST + CSRF Token                | Fetch (Session)
                     ▼                                       ▼
+-----------------------------------------------------------------------------+
|                    CORE PHP 8+ SERVICE & SECURITY LAYER                     |
|  config/config.php           : .env parser, key validation, CSP/headers     |
|  includes/auth.php & auth_service.php : Sessions, RBAC, login rate limiter  |
|  includes/csrf.php           : CSPRNG CSRF tokens (hash_equals), e() XSS    |
|  includes/code_helper.php    : random_bytes(), mod-31, HMAC-SHA256, AES-GCM |
|  includes/fraud_helper.php   : Rate limiter, telemetry, receipt review      |
|  includes/ledger_helper.php  : Atomic balance updates + unique reference_key|
|  includes/claim_service.php & reward_service.php : Claims & redemptions     |
|  includes/support_service.php & admin_reports_service.php : Support & CSV   |
|  includes/notification_service.php & email_service.php : Alerts & PHPMailer |
+----------------------------------------+------------------------------------+
                                         | PHP PDO (Native Prepared + Tx)
                                         ▼
+-----------------------------------------------------------------------------+
|                  MYSQL / MARIADB (InnoDB ENGINE — 15 TABLES)                |
|  users | products | batches | product_codes | purchase_claims | rewards     |
|  redemptions | points_ledger | claim_attempts | fraud_alerts | audit_logs   |
|  notifications | support_tickets | support_ticket_messages | email_deliveries|
+-----------------------------------------------------------------------------+
```

### Key Directory Boundaries
- **Publicly Routed Entry Points:** `index.php`, `login.php`, `register.php`, `logout.php`, `reward_image.php`, `customer/*.php`, `admin/*.php`, `api/*.php`, `assets/*`.
- **Server-Only Protected Directories (Blocked via `.htaccess`):** `config/`, `includes/`, `sql/`, `logs/`, `tests/`, `docs/`, `uploads/`, `uploads/receipts/`, `vendor/`, and `.env` / `.gitignore` / `.git/`.

---

## 3. Security & Cryptographic Architecture

### A. Box Verification Code Lifecycle (`includes/code_helper.php`)
- **Format:** `VBX-XXXX-XXXX-XXXX` (`VBX` prefix + 10 CSPRNG payload chars + 2 checksum chars = 15 normalized chars).
- **Generation:** Uses `random_bytes()` with unbiased rejection sampling (`byte < 248`) over a 31-character unambiguous alphabet (`23456789ABCDEFGHJKMNPQRSTUVWXYZ`, omitting `0, O, 1, I, L`).
- **Error Detection:** Weighted modulo-31 dual checksum detects 100% of single-character typos and adjacent character transpositions before hitting database locks.
- **Storage Security (Env-Only Keys):**
  - `code_hash` (`CHAR(64)` `UNIQUE`): `HMAC-SHA256` keyed with `APP_CODE_HMAC_KEY` from `.env` for constant-format indexed lookup.
  - `code_encrypted` (`TEXT`): **Authenticated `AES-256-GCM`** encryption (`12-byte random IV` + `16-byte authentication tag` + AAD context binding) keyed with `APP_CODE_ENC_KEY` from `.env`. Payload format: `v1:<base64_iv>:<base64_tag>:<base64_ciphertext>`.
  - No encryption or HMAC keys are ever stored in source code; missing or placeholder keys fail closed with `RuntimeException`.

### B. Purchase Verification & Receipt Review Flow
```text
Customer submits Box Code (+ optional Receipt if SKU requires_receipt = 1)
        │
        ▼
[1] CSRF + Active Session + Account Status + Sliding-Window Rate Limit Check
        │
        ▼
[2] Normalize & Verify Mod-31 Checksum  ──(Invalid)──► Log claim_attempts & reject
        │
        ▼
[3] BEGIN TRANSACTION → Lock product_codes row (SELECT ... FOR UPDATE)
        │
        ├──► Code missing / voided / batch inactive / already claimed
        │         └──► Log claim_attempts (+ fraud_alert if threshold hit) → ROLLBACK
        │
        └──► Code valid & unclaimed
                  │
                  ├──► requires_receipt == 0 (Standard Box)
                  │       ├─ Mark product_codes = 'claimed'
                  │       ├─ Insert purchase_claims (verification_status = 'approved')
                  │       ├─ Call ledger_apply_entry() (+points, unique reference_key)
                  │       └─ COMMIT → Instant Points Credited!
                  │
                  └──► requires_receipt == 1 (Receipt-Required / Flagged Claim)
                          ├─ Validate image via finfo MIME + getimagesize(), save in uploads/receipts/
                          ├─ Mark product_codes = 'claimed' (prevents another buyer reusing code)
                          ├─ Insert purchase_claims (verification_status = 'pending_review', 0 pts yet)
                          └─ COMMIT → Queued for Mandatory Admin Receipt Inspection
                                   │
                                   ├──► Admin Approves → Atomic ledger_apply_entry() credits points
                                   └──► Admin Rejects  → Mark 'rejected' + optional fraud_alert (0 pts)
```

### C. Atomic Points Ledger Invariants (`includes/ledger_helper.php`)
- Every point credit, debit, refund, or manual adjustment must execute inside an InnoDB transaction locking `users` (`FOR UPDATE`).
- Every row in `points_ledger` enforces:
  1. **`reference_key` (`UNIQUE`):** e.g., `earn_purchase:claim:42` or `refund_redemption:redemption:17` — prevents duplicate credits or double refunds at the MySQL constraint level.
  2. **Auditable Transitions:** Stores `balance_before`, `points_delta`, and `balance_after` (`balance_before + points_delta === balance_after`, and `balance_after >= 0`).
  3. **Actor Attribution:** Stores `created_by` and a mandatory `note`.

---

## 4. Implemented MySQL Data Model (15 InnoDB Entities)

All core tables are defined in [sql/schema.sql](sql/schema.sql) and extended via ordered migrations (`sql/migrations/002_add_notifications_table.sql`, `003_add_support_tickets_tables.sql`, `004_add_email_deliveries_table.sql`) using `InnoDB` and `utf8mb4_unicode_ci` (targeting **MySQL 8.0.16+** or **MariaDB 10.4+** for full `CHECK` constraint enforcement).

### Table Responsibilities & Constraints

| # | Entity | Core Responsibility | Key Constraints, Foreign Keys & Indexes |
| :- | :--- | :--- | :--- |
| 1 | `users` | Customer & Admin authentication, tier points, account state | `PK(id)`, `UNIQUE(email)`, `CHECK(points_balance >= 0)`, `CHECK(lifetime_points >= 0)`, `IDX(role, status)`, `IDX(created_at)` |
| 2 | `products` | Physical boxed factory SKUs & per-box point values | `PK(id)`, `UNIQUE(sku)`, `DECIMAL(10,2) unit_mrp CHECK (>= 0)`, `CHECK(points_value > 0)`, `IDX(category, is_active)` |
| 3 | `batches` | Manufacturing print runs & batch-wide recall control | `PK(id)`, `UNIQUE(batch_code)`, `FK(product_id) RESTRICT`, `FK(created_by) RESTRICT`, `IDX(product_id, status)`, `IDX(expires_at)` |
| 4 | `product_codes` | Single-use inside-box unit tokens (`HMAC` + `AES-256-GCM`) | `PK(id)`, `UNIQUE(code_hash)`, `FK(batch_id) RESTRICT`, `FK(claimed_by) SET NULL`, `IDX(batch_id, status)`, `IDX(claimed_by)` |
| 5 | `purchase_claims` | Purchase proof records & Admin receipt-review workflow | `PK(id)`, `UNIQUE(code_id)`, `FK(code_id/user_id/product_id/batch_id) RESTRICT`, `FK(reviewed_by) SET NULL`, `DECIMAL(10,2) declared_purchase_amount`, `IDX(user_id, created_at)`, `IDX(verification_status, created_at)` |
| 6 | `claim_attempts` | Every valid/invalid attempt for rate limiting & forensics | `PK(id)`, `FK(user_id) SET NULL`, `IDX(user_id, created_at)`, `IDX(ip_address, created_at)`, `IDX(outcome, created_at)` |
| 7 | `fraud_alerts` | Automated & manual suspicious-activity moderation queue | `PK(id)`, `FK(user_id/code_id/resolved_by) SET NULL`, `IDX(status, severity)`, `IDX(user_id)`, `IDX(created_at)` |
| 8 | `rewards` | Redeemable catalog items & stock tracking | `PK(id)`, `DECIMAL(10,2) monetary_value CHECK (>= 0)`, `CHECK(points_cost > 0)`, `CHECK(stock_quantity >= 0)`, `IDX(is_active, points_cost)`, `IDX(category)` |
| 9 | `redemptions` | Customer reward orders & delivery fulfillment lifecycle | `PK(id)`, `UNIQUE(redemption_ref)`, `FK(user_id/reward_id) RESTRICT`, `FK(processed_by) SET NULL`, `IDX(user_id, created_at)`, `IDX(status, created_at)` |
| 10 | `points_ledger` | Immutable append-only audit ledger for point changes | `PK(id)`, `UNIQUE(reference_key)`, `FK(user_id/created_by) RESTRICT`, `CHECK(points_delta <> 0)`, `CHECK(balance_after >= 0 AND balance_after = balance_before + points_delta)`, `IDX(user_id, created_at)`, `IDX(reference_type, reference_id)` |
| 11 | `audit_logs` | Immutable record of sensitive admin actions | `PK(id)`, `FK(admin_id) RESTRICT`, `IDX(admin_id, created_at)`, `IDX(action)`, `IDX(target_type, target_id)` |
| 12 | `notifications` | In-app customer & admin notifications (`002`) | `PK(id)`, `FK(user_id) CASCADE`, `IDX(user_id, is_read, created_at)` |
| 13 | `support_tickets` | Customer support tickets & status workflow (`003`) | `PK(id)`, `UNIQUE(ticket_number)`, `FK(user_id) RESTRICT`, `FK(assigned_admin_id) SET NULL`, `IDX(status, priority)` |
| 14 | `support_ticket_messages` | Ticket conversation history (`003`) | `PK(id)`, `FK(ticket_id) CASCADE`, `FK(sender_id) RESTRICT`, `IDX(ticket_id, created_at)` |
| 15 | `email_deliveries` | Transactional SMTP/log email outbox (`004`) | `PK(id)`, `UNIQUE(dedup_key)`, `FK(user_id) SET NULL`, `IDX(status, created_at)` |

### Deletion & Referential Integrity Rules
- **Financial & Historical Records (`ON DELETE RESTRICT`):** Accounts, products, batches, codes, claims, redemptions, ledger rows, and audit logs cannot be hard-deleted when referenced—preserving complete accounting integrity and auditability. Accounts are deactivated via `status = 'suspended'`, products/rewards via `is_active = 0`, and batches via `status = 'recalled'`.
- **Optional Attribution References (`ON DELETE SET NULL`):** Reviewer/actor/telemetry references (`claimed_by`, `reviewed_by`, `processed_by`, `resolved_by`, `claim_attempts.user_id`) allow graceful nullification without breaking historical logs.

### Entity Relationship Diagram (Mermaid)

```mermaid
erDiagram
    users ||--o{ batches : "creates"
    products ||--o{ batches : "produced_in"
    batches ||--o{ product_codes : "contains"
    users ||--o{ product_codes : "claims"
    product_codes ||--o| purchase_claims : "redeemed_by"
    users ||--o{ purchase_claims : "submits"
    products ||--o{ purchase_claims : "for_product"
    batches ||--o{ purchase_claims : "from_batch"
    users ||--o{ purchase_claims : "reviews"
    users ||--o{ claim_attempts : "attempts"
    users ||--o{ fraud_alerts : "flagged_in"
    product_codes ||--o{ fraud_alerts : "referenced_in"
    users ||--o{ fraud_alerts : "resolves"
    users ||--o{ redemptions : "places"
    rewards ||--o{ redemptions : "fulfilled_for"
    users ||--o{ redemptions : "processes"
    users ||--o{ points_ledger : "owns_balance"
    users ||--o{ points_ledger : "authored_by"
    users ||--o{ audit_logs : "performs"
    users ||--o{ notifications : "receives"
    users ||--o{ support_tickets : "opens"
    users ||--o{ support_tickets : "assigned_to"
    support_tickets ||--o{ support_ticket_messages : "contains"
    users ||--o{ support_ticket_messages : "sends"
    users ||--o{ email_deliveries : "addressed_to"
```
