-- =============================================================================
-- Migration 001: Add Claim Points Processing Tracking & Ledger Link
-- Target: VeroBox Rewards (MySQL 8.0.16+ / MariaDB 10.4+)
--
-- Purpose:
--   Distinguish expected batch points (purchase_claims.points_awarded) from
--   actual credited points (points_credited), processing state (points_status),
--   credit timestamp (points_credited_at), and 1-to-1 ledger link (points_ledger_id).
--
-- Rollback Considerations:
--   To roll back, drop fk_claims_points_ledger, uq_claims_points_ledger_id,
--   idx_claims_points_status, and the 4 added columns. Existing points_ledger
--   entries and users.points_balance remain preserved.
-- =============================================================================

USE `verobox_rewards`;

ALTER TABLE `purchase_claims`
    ADD COLUMN `points_credited`    INT UNSIGNED NOT NULL DEFAULT 0 AFTER `points_awarded`,
    ADD COLUMN `points_status`      ENUM('unprocessed', 'credited', 'not_eligible') NOT NULL DEFAULT 'unprocessed' AFTER `points_credited`,
    ADD COLUMN `points_credited_at` DATETIME NULL AFTER `points_status`,
    ADD COLUMN `points_ledger_id`   BIGINT UNSIGNED NULL AFTER `points_credited_at`,
    ADD UNIQUE KEY `uq_claims_points_ledger_id` (`points_ledger_id`),
    ADD KEY `idx_claims_points_status` (`points_status`),
    ADD CONSTRAINT `fk_claims_points_ledger`
        FOREIGN KEY (`points_ledger_id`) REFERENCES `points_ledger` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE;

-- Backfill existing approved claims that already have a matching earn_purchase ledger entry.
UPDATE `purchase_claims` pc
INNER JOIN `points_ledger` pl
    ON pl.`reference_type` = 'claim'
   AND pl.`entry_type` = 'earn_purchase'
   AND pl.`reference_id` = (CAST(pc.`id` AS CHAR) COLLATE utf8mb4_unicode_ci)
SET pc.`points_credited`    = pl.`points_delta`,
    pc.`points_status`      = 'credited',
    pc.`points_credited_at` = pl.`created_at`,
    pc.`points_ledger_id`   = pl.`id`
WHERE pc.`verification_status` = 'approved';

-- Mark existing rejected claims as not_eligible for points.
UPDATE `purchase_claims`
SET `points_status` = 'not_eligible',
    `points_credited` = 0
WHERE `verification_status` = 'rejected';
