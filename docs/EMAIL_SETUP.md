# VeroBox Rewards — Email & SMTP Setup Guide (Task 16)

## 1. Overview

VeroBox Rewards uses `includes/email_service.php` and `includes/email_templates.php` backed by the `email_deliveries` transactional outbox table (`sql/migrations/004_add_email_deliveries_table.sql`).

## 2. Environment Variables (`.env`)

Copy `.env.example` to `.env` and configure:

| Variable | Default / Example | Description |
| --- | --- | --- |
| `MAIL_MODE` | `log` | `log` for local dev (no external emails sent), `smtp` for live SMTP delivery |
| `SMTP_HOST` | `smtp.example.local` | SMTP server hostname |
| `SMTP_PORT` | `587` | SMTP port (`587` for STARTTLS, `465` for SSL) |
| `SMTP_USERNAME` | — | SMTP authentication username |
| `SMTP_PASSWORD` | — | SMTP authentication password (never commit to Git) |
| `SMTP_ENCRYPTION` | `tls` | `tls`, `ssl`, or `none` |
| `MAIL_FROM_ADDRESS` | `noreply@verobox-dev.local` | Sender email address |
| `MAIL_FROM_NAME` | `"VeroBox Rewards"` | Sender display name |

## 3. Development / Testing Mode (`MAIL_MODE=log`)

- In local development, keep `MAIL_MODE=log`.
- Queued emails are recorded in `email_deliveries` (`status = 'logged'`) and appended as sanitized summaries to `logs/mail.log` (protected by `logs/.htaccess` and ignored by `.gitignore`).
- Automated tests inject a mock SMTP transport callable so no external SMTP connections are attempted.

## 4. Transactional Outbox & Retry Behavior

- Business transactions (`auth_register_customer`, `claim_process_admin_decision`, `points_award_for_approved_claim`, `redemption_process_decision`, `redemption_advance_fulfillment`, `support_create_ticket`, `support_admin_reply_and_update`) queue emails inside `email_deliveries` with a `UNIQUE dedup_key` and dispatch **after** the database transaction commits.
- If an SMTP server fails or times out, the business transaction remains committed and unaffected, the failure is recorded safely in `email_deliveries.last_error` (with credentials redacted), and `email_retry_failed()` can retry up to `max_attempts` (default `3`).
