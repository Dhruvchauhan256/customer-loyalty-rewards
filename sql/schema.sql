-- =============================================================================
-- VeroBox Rewards - Customer Loyalty Rewards System
-- MySQL / MariaDB Relational Database Schema (InnoDB, utf8mb4)
-- Compatible with MySQL 8.0.16+ and MariaDB 10.4+ (required for CHECK constraints)
-- =============================================================================

CREATE DATABASE IF NOT EXISTS `verobox_rewards`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `verobox_rewards`;

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- -----------------------------------------------------------------------------
-- 1. users: Customer and Factory Owner (Admin) accounts
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `full_name`       VARCHAR(120) NOT NULL,
    `email`           VARCHAR(190) NOT NULL,
    `phone`           VARCHAR(25)  NULL,
    `password_hash`   VARCHAR(255) NOT NULL,
    `role`            ENUM('customer', 'admin') NOT NULL DEFAULT 'customer',
    `points_balance`  INT          NOT NULL DEFAULT 0,
    `lifetime_points` INT          NOT NULL DEFAULT 0,
    `status`          ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    `last_login_at`   DATETIME     NULL,
    `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_email` (`email`),
    KEY `idx_users_role_status` (`role`, `status`),
    KEY `idx_users_created_at` (`created_at`),
    CONSTRAINT `chk_users_points_balance` CHECK (`points_balance` >= 0),
    CONSTRAINT `chk_users_lifetime_points` CHECK (`lifetime_points` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. products: Physical boxed products manufactured by the factory
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `products` (
    `id`               INT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `sku`              VARCHAR(50)    NOT NULL,
    `name`             VARCHAR(150)   NOT NULL,
    `category`         VARCHAR(80)    NOT NULL,
    `description`      TEXT           NULL,
    `unit_mrp`         DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `points_value`     INT UNSIGNED   NOT NULL,
    `box_spec`         VARCHAR(100)   NULL,
    `requires_receipt` TINYINT(1)     NOT NULL DEFAULT 0,
    `is_active`        TINYINT(1)     NOT NULL DEFAULT 1,
    `created_at`       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_products_sku` (`sku`),
    KEY `idx_products_category_active` (`category`, `is_active`),
    CONSTRAINT `chk_products_unit_mrp` CHECK (`unit_mrp` >= 0.00),
    CONSTRAINT `chk_products_points_value` CHECK (`points_value` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 3. batches: Manufacturing runs for printed box verification codes
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `batches` (
    `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `batch_code`        VARCHAR(50)  NOT NULL,
    `product_id`        INT UNSIGNED NOT NULL,
    `total_codes`       INT UNSIGNED NOT NULL,
    `points_per_code`   INT UNSIGNED NOT NULL,
    `manufactured_date` DATE         NOT NULL,
    `expires_at`        DATE         NULL,
    `status`            ENUM('active', 'paused', 'recalled') NOT NULL DEFAULT 'active',
    `notes`             VARCHAR(255) NULL,
    `created_by`        INT UNSIGNED NOT NULL,
    `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_batches_batch_code` (`batch_code`),
    KEY `idx_batches_product_status` (`product_id`, `status`),
    KEY `idx_batches_expires_at` (`expires_at`),
    KEY `idx_batches_created_by` (`created_by`),
    CONSTRAINT `fk_batches_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_batches_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `chk_batches_total_codes` CHECK (`total_codes` > 0),
    CONSTRAINT `chk_batches_points_per_code` CHECK (`points_per_code` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 4. product_codes: Unique single-use codes placed inside sealed boxes
--    Stores HMAC-SHA256 lookup hash (UNIQUE) and AES-256-GCM encrypted payload.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `product_codes` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `batch_id`       INT UNSIGNED    NOT NULL,
    `code_hash`      CHAR(64)        NOT NULL,
    `code_encrypted` TEXT            NOT NULL,
    `code_last4`     CHAR(4)         NOT NULL,
    `status`         ENUM('unclaimed', 'claimed', 'voided') NOT NULL DEFAULT 'unclaimed',
    `claimed_by`     INT UNSIGNED    NULL,
    `claimed_at`     DATETIME        NULL,
    `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_product_codes_code_hash` (`code_hash`),
    KEY `idx_product_codes_batch_status` (`batch_id`, `status`),
    KEY `idx_product_codes_claimed_by` (`claimed_by`),
    CONSTRAINT `fk_product_codes_batch` FOREIGN KEY (`batch_id`) REFERENCES `batches` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_product_codes_claimed_by` FOREIGN KEY (`claimed_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. purchase_claims: Verified or admin-review-pending purchase claims
--    UNIQUE(code_id) prevents code reuse at database constraint level.
--    Fail-safe default is pending_review; eligible instant claims must
--    explicitly set 'approved' only after full server-side validation.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `purchase_claims` (
    `id`                       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `code_id`                  BIGINT UNSIGNED NOT NULL,
    `user_id`                  INT UNSIGNED    NOT NULL,
    `product_id`               INT UNSIGNED    NOT NULL,
    `batch_id`                 INT UNSIGNED    NOT NULL,
    `points_awarded`           INT UNSIGNED    NOT NULL,
    `points_credited`          INT UNSIGNED    NOT NULL DEFAULT 0,
    `points_status`            ENUM('unprocessed', 'credited', 'not_eligible') NOT NULL DEFAULT 'unprocessed',
    `points_credited_at`       DATETIME        NULL,
    `points_ledger_id`         BIGINT UNSIGNED NULL,
    `verification_status`      ENUM('approved', 'pending_review', 'rejected') NOT NULL DEFAULT 'pending_review',
    `retailer_name`            VARCHAR(120)    NULL,
    `purchase_date`            DATE            NULL,
    `declared_purchase_amount` DECIMAL(10, 2)  NULL,
    `receipt_path`             VARCHAR(255)    NULL,
    `claim_source`             ENUM('web_manual', 'qr_link') NOT NULL DEFAULT 'web_manual',
    `ip_address`               VARCHAR(45)     NOT NULL,
    `reviewed_by`              INT UNSIGNED    NULL,
    `reviewed_at`              DATETIME        NULL,
    `review_notes`             VARCHAR(255)    NULL,
    `created_at`               DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`               DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_purchase_claims_code_id` (`code_id`),
    UNIQUE KEY `uq_claims_points_ledger_id` (`points_ledger_id`),
    KEY `idx_claims_user_created` (`user_id`, `created_at`),
    KEY `idx_claims_product_id` (`product_id`),
    KEY `idx_claims_batch_id` (`batch_id`),
    KEY `idx_claims_status_created` (`verification_status`, `created_at`),
    KEY `idx_claims_points_status` (`points_status`),
    KEY `idx_claims_reviewed_by` (`reviewed_by`),
    CONSTRAINT `fk_claims_code` FOREIGN KEY (`code_id`) REFERENCES `product_codes` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_claims_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_claims_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_claims_batch` FOREIGN KEY (`batch_id`) REFERENCES `batches` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_claims_reviewed_by` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `chk_claims_points_awarded` CHECK (`points_awarded` > 0),
    CONSTRAINT `chk_claims_declared_amount` CHECK (`declared_purchase_amount` IS NULL OR `declared_purchase_amount` >= 0.00)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 6. claim_attempts: Security telemetry & sliding-window rate-limiting log
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `claim_attempts` (
    `id`                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`               INT UNSIGNED    NULL,
    `ip_address`            VARCHAR(45)     NOT NULL,
    `submitted_code_masked` VARCHAR(32)     NOT NULL,
    `outcome`               ENUM(
        'success',
        'invalid_format',
        'not_found',
        'already_claimed',
        'batch_inactive',
        'code_voided',
        'rate_limited',
        'account_suspended',
        'receipt_required'
    ) NOT NULL,
    `details`               VARCHAR(255)    NULL,
    `created_at`            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_attempts_user_created` (`user_id`, `created_at`),
    KEY `idx_attempts_ip_created` (`ip_address`, `created_at`),
    KEY `idx_attempts_outcome_created` (`outcome`, `created_at`),
    CONSTRAINT `fk_attempts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 7. fraud_alerts: Automated and flagged suspicious activity queue
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `fraud_alerts` (
    `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `user_id`          INT UNSIGNED    NULL,
    `code_id`          BIGINT UNSIGNED NULL,
    `alert_type`       ENUM('brute_force', 'duplicate_collision', 'high_velocity', 'suspicious_receipt', 'multi_account_ip') NOT NULL,
    `severity`         ENUM('low', 'medium', 'high') NOT NULL DEFAULT 'medium',
    `description`      VARCHAR(500)    NOT NULL,
    `ip_address`       VARCHAR(45)     NOT NULL,
    `status`           ENUM('open', 'investigating', 'resolved', 'dismissed') NOT NULL DEFAULT 'open',
    `resolved_by`      INT UNSIGNED    NULL,
    `resolved_at`      DATETIME        NULL,
    `resolution_notes` VARCHAR(255)    NULL,
    `created_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_alerts_status_severity` (`status`, `severity`),
    KEY `idx_alerts_user_id` (`user_id`),
    KEY `idx_alerts_code_id` (`code_id`),
    KEY `idx_alerts_created_at` (`created_at`),
    CONSTRAINT `fk_alerts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_alerts_code` FOREIGN KEY (`code_id`) REFERENCES `product_codes` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_alerts_resolved_by` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 8. rewards: Redeemable catalog items managed by the factory owner
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rewards` (
    `id`             INT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `title`          VARCHAR(150)   NOT NULL,
    `category`       ENUM('merchandise', 'voucher', 'cashback', 'product_bundle') NOT NULL,
    `description`    TEXT           NULL,
    `monetary_value` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `points_cost`    INT UNSIGNED   NOT NULL,
    `stock_quantity` INT UNSIGNED   NOT NULL DEFAULT 0,
    `image_url`      VARCHAR(255)   NULL,
    `is_active`      TINYINT(1)     NOT NULL DEFAULT 1,
    `created_at`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rewards_active_cost` (`is_active`, `points_cost`),
    KEY `idx_rewards_category` (`category`),
    CONSTRAINT `chk_rewards_monetary_value` CHECK (`monetary_value` >= 0.00),
    CONSTRAINT `chk_rewards_points_cost` CHECK (`points_cost` > 0),
    CONSTRAINT `chk_rewards_stock_quantity` CHECK (`stock_quantity` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 9. redemptions: Customer reward redemption orders & fulfillment lifecycle
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `redemptions` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `redemption_ref` VARCHAR(40)     NOT NULL,
    `user_id`        INT UNSIGNED    NOT NULL,
    `reward_id`      INT UNSIGNED    NOT NULL,
    `quantity`       INT UNSIGNED    NOT NULL DEFAULT 1,
    `points_spent`   INT UNSIGNED    NOT NULL,
    `delivery_info`  VARCHAR(500)    NOT NULL,
    `status`         ENUM('pending', 'approved', 'dispatched', 'completed', 'rejected') NOT NULL DEFAULT 'pending',
    `admin_notes`    VARCHAR(255)    NULL,
    `processed_by`   INT UNSIGNED    NULL,
    `processed_at`   DATETIME        NULL,
    `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_redemptions_ref` (`redemption_ref`),
    KEY `idx_redemptions_user_created` (`user_id`, `created_at`),
    KEY `idx_redemptions_reward_id` (`reward_id`),
    KEY `idx_redemptions_status_created` (`status`, `created_at`),
    KEY `idx_redemptions_processed_by` (`processed_by`),
    CONSTRAINT `fk_redemptions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_redemptions_reward` FOREIGN KEY (`reward_id`) REFERENCES `rewards` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_redemptions_processed_by` FOREIGN KEY (`processed_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `chk_redemptions_quantity` CHECK (`quantity` > 0),
    CONSTRAINT `chk_redemptions_points_spent` CHECK (`points_spent` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 10. points_ledger: Immutable append-only audit trail for all point mutations
--     Protected by unique reference_key and arithmetic CHECK constraint.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `points_ledger` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`        INT UNSIGNED    NOT NULL,
    `entry_type`     ENUM('earn_purchase', 'redeem_reward', 'refund_redemption', 'admin_credit', 'admin_debit') NOT NULL,
    `points_delta`   INT             NOT NULL,
    `balance_before` INT             NOT NULL,
    `balance_after`  INT             NOT NULL,
    `reference_type` VARCHAR(40)     NOT NULL,
    `reference_id`   VARCHAR(64)     NOT NULL,
    `reference_key`  VARCHAR(120)    NOT NULL,
    `note`           VARCHAR(255)    NOT NULL,
    `created_by`     INT UNSIGNED    NOT NULL,
    `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_points_ledger_reference_key` (`reference_key`),
    KEY `idx_ledger_user_created` (`user_id`, `created_at`),
    KEY `idx_ledger_entry_type` (`entry_type`),
    KEY `idx_ledger_reference` (`reference_type`, `reference_id`),
    KEY `idx_ledger_created_by` (`created_by`),
    CONSTRAINT `fk_ledger_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_ledger_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `chk_ledger_delta_nonzero` CHECK (`points_delta` <> 0),
    CONSTRAINT `chk_ledger_balance_before` CHECK (`balance_before` >= 0),
    CONSTRAINT `chk_ledger_balance_math` CHECK (`balance_after` >= 0 AND `balance_after` = `balance_before` + `points_delta`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Link purchase_claims.points_ledger_id to points_ledger(id) after both tables exist.
ALTER TABLE `purchase_claims`
    ADD CONSTRAINT `fk_claims_points_ledger`
        FOREIGN KEY (`points_ledger_id`) REFERENCES `points_ledger` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE;

-- -----------------------------------------------------------------------------
-- 11. audit_logs: Immutable accountability log of administrative actions
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `admin_id`    INT UNSIGNED    NOT NULL,
    `action`      VARCHAR(80)     NOT NULL,
    `target_type` VARCHAR(50)     NOT NULL,
    `target_id`   VARCHAR(64)     NOT NULL,
    `details`     TEXT            NULL,
    `ip_address`  VARCHAR(45)     NOT NULL,
    `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_admin_created` (`admin_id`, `created_at`),
    KEY `idx_audit_action` (`action`),
    KEY `idx_audit_target` (`target_type`, `target_id`),
    CONSTRAINT `fk_audit_admin` FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
