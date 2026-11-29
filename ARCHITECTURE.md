# System Architecture — VeroBox Rewards

## 1. Technology Stack & Justification

| Layer | Selected Technology | Rationale |
| :--- | :--- | :--- |
| **Frontend UI** | HTML5, CSS3, Vanilla JS, **Bootstrap 5**, **Font Awesome** | Responsive commercial SaaS layout, Bento cards, zero Node.js/SPA build pipeline required. |
| **Analytics & Charts** | **Chart.js 4** | Interactive trend, fraud-ratio, and redemption charts powered by JSON endpoints. |
| **Backend Runtime** | **Core PHP 8+** (`declare(strict_types=1);`) | Strict assignment requirement; modular helper architecture stays clear and explainable for viva defense. |
| **Database & Driver** | **MySQL / MariaDB (InnoDB)** via **PHP PDO** | ACID transactions, `FOR UPDATE` row locking, `UNIQUE` constraints, native prepared statements (`ATTR_EMULATE_PREPARES = false`), `utf8mb4` encoding. |
| **Authentication** | **PHP Sessions** (`use_strict_mode`, `HttpOnly`, `SameSite=Lax`) | Stateful session authentication with `session_regenerate_id(true)` and server-side RBAC guards. |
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
|  config/config.php   : .env parser, key validation, security headers        |
|  includes/auth.php   : Hardened PHP Sessions, RBAC role guards, Argon/Bcrypt|
|  includes/csrf.php   : CSPRNG CSRF tokens (hash_equals), e() XSS escaping   |
|  includes/code_helper.php  : random_bytes(), mod-31 checksum, HMAC, AES-GCM |
|  includes/fraud_helper.php : Rate limiter, telemetry, receipt review policy |
|  includes/ledger_helper.php: Atomic balance updates + unique reference keys |
+----------------------------------------+------------------------------------+
                                         | PHP PDO (Native Prepared + Tx)
                                         ▼
+-----------------------------------------------------------------------------+
|                       MYSQL / MARIADB (InnoDB ENGINE)                       |
|  users | products | batches | product_codes | purchase_claims | rewards     |
|  redemptions | points_ledger | claim_attempts | fraud_alerts | audit_logs   |
+-----------------------------------------------------------------------------+
```

### Key Directory Boundaries
- **Publicly Routed Entry Points (Planned Tasks 4–9):** `index.php`, `login.php`, `register.php`, `logout.php`, `customer/*.php`, `admin/*.php`, `api/*.php`, `assets/*`.
- **Server-Only Protected Directories (Blocked via `.htaccess`):** `config/`, `includes/`, `sql/`, `logs/`, `tests/`, `uploads/receipts/`, and `.env` / `.gitignore` / `.git/`.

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

## 4. Planned MySQL Data Model (11 InnoDB Entities — To Be Created in Task 3)

| Entity | Core Purpose | Key Integrity & Security Fields |
| :--- | :--- | :--- |
| `users` | Customer & Admin accounts | `email UNIQUE`, `password_hash`, `role`, `points_balance CHECK (>= 0)`, `lifetime_points`, `status` |
| `products` | Factory boxed SKUs | `sku UNIQUE`, `points_value`, `requires_receipt`, `is_active` |
| `batches` | Manufacturing print runs | `batch_code UNIQUE`, `product_id` FK, `points_per_code`, `expires_at`, `status` (`active`/`paused`/`recalled`) |
| `product_codes` | Individual box verification codes | `code_hash CHAR(64) UNIQUE`, `code_encrypted` (AES-256-GCM), `code_last4`, `status`, `claimed_by` FK |
| `purchase_claims` | Verified & pending claims | `code_id UNIQUE` FK, `user_id` FK, `verification_status` (`approved`/`pending_review`/`rejected`), `receipt_path`, `reviewed_by`, `reviewed_at`, `review_notes` |
| `claim_attempts` | Rate limiting & telemetry log | `(user_id, created_at)` index, `(ip_address, created_at)` index, `submitted_code_masked`, `outcome` |
| `fraud_alerts` | Automated security flags | `alert_type`, `severity`, `status` (`open`/`investigating`/`resolved`/`dismissed`), `resolved_by` |
| `rewards` | Redeemable catalog items | `points_cost CHECK (> 0)`, `stock_quantity CHECK (>= 0)`, `category`, `is_active` |
| `redemptions` | Reward orders & fulfillment | `redemption_ref UNIQUE`, `user_id` FK, `reward_id` FK, `points_spent`, `status`, `processed_by` |
| `points_ledger` | Immutable financial-style ledger | `reference_key UNIQUE`, `entry_type`, `balance_before`, `points_delta`, `balance_after`, `created_by` |
| `audit_logs` | Admin accountability log | `admin_id` FK, `action`, `target_type`, `target_id`, `details`, `ip_address` |
