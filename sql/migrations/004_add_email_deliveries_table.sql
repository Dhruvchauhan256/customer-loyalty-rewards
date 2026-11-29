-- VeroBox Rewards — Migration 004
-- Adds `email_deliveries` transactional outbox & deduplication table for Task 16.
-- Compatible with MySQL 8.0+ and MariaDB 10.4+ (InnoDB / utf8mb4_unicode_ci).

CREATE TABLE IF NOT EXISTS `email_deliveries` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NULL DEFAULT NULL,
    `recipient_email` VARCHAR(190) NOT NULL,
    `recipient_name` VARCHAR(120) NOT NULL,
    `event_type` VARCHAR(60) NOT NULL,
    `dedup_key` VARCHAR(150) NOT NULL,
    `subject` VARCHAR(200) NOT NULL,
    `html_body` MEDIUMTEXT NOT NULL,
    `text_body` MEDIUMTEXT NOT NULL,
    `status` ENUM('pending', 'sent', 'logged', 'failed') NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `last_error` VARCHAR(255) NULL DEFAULT NULL,
    `sent_at` DATETIME NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_email_deliveries_dedup_key` (`dedup_key`),
    KEY `idx_email_status_attempts` (`status`, `attempts`, `created_at`),
    KEY `idx_email_user_created` (`user_id`, `created_at`),
    CONSTRAINT `fk_email_deliveries_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
