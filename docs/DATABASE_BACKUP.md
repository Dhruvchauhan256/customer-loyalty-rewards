# VeroBox Rewards — Database Backup & Restoration Guide

## 1. Automated / Manual Logical Backup (`mysqldump`)

Run consistent InnoDB backups using `--single-transaction` so live reads/writes are not blocked:

```bash
mkdir -p /var/backups/verobox
mysqldump \
  --host=127.0.0.1 \
  --user=verobox_backup \
  --password \
  --single-transaction \
  --routines \
  --triggers \
  --hex-blob \
  verobox_rewards_prod | gzip > /var/backups/verobox/verobox_$(date +%F_%H%M%S).sql.gz
```

Also back up uploaded binary attachments (`uploads/receipts/` and `uploads/rewards/`):

```bash
tar -czf /var/backups/verobox/verobox_uploads_$(date +%F_%H%M%S).tar.gz uploads/receipts uploads/rewards
```

> **Security:** Store backups outside the web root with `0600` permissions, encrypted at rest, and never inside the Git repository.

---

## 2. Restoration Procedure

1. **Put the application in maintenance mode** (or stop PHP/Apache traffic temporarily) to prevent partial writes during restore.
2. **Restore into a target database** (test in a staging database first before touching production):
   ```bash
   gunzip -c /var/backups/verobox/verobox_YYYY-MM-DD_HHMMSS.sql.gz | mysql -h 127.0.0.1 -u verobox_admin -p verobox_rewards_prod
   ```
3. **Restore uploaded files** if needed:
   ```bash
   tar -xzf /var/backups/verobox/verobox_uploads_YYYY-MM-DD_HHMMSS.tar.gz -C /path/to/customer-loyalty-rewards/
   ```
4. **Verify integrity after restore:**
   - Confirm all 15 tables exist (`users`, `products`, `batches`, `product_codes`, `purchase_claims`, `claim_attempts`, `fraud_alerts`, `rewards`, `redemptions`, `points_ledger`, `audit_logs`, `notifications`, `support_tickets`, `support_ticket_messages`, `email_deliveries`).
   - Confirm `users.points_balance` reconciles with `SUM(points_ledger.points_delta)`.

---

## 3. Safe Production Migration Rules

- Always take a full backup before running any `sql/migrations/*.sql` script.
- Apply migrations in strict numerical order (`002`, `003`, `004`).
- Never run `sql/seed.sql` or `DROP DATABASE` / `TRUNCATE` on production.
