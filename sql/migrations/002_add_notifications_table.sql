-- VeroBox Rewards — Migration 002
-- Adds the `notifications` table for the in-app customer & admin notification system.
-- Compatible with MySQL 8.0+ and MariaDB 10.4+ (InnoDB / utf8mb4_unicode_ci).

CREATE TABLE IF NOT EXISTS `notifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `notification_type` VARCHAR(50) NOT NULL,
    `title` VARCHAR(150) NOT NULL,
    `message` VARCHAR(500) NOT NULL,
    `link_url` VARCHAR(255) NULL DEFAULT NULL,
    `reference_type` VARCHAR(50) NULL DEFAULT NULL,
    `reference_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `dedup_key` VARCHAR(120) NOT NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `read_at` DATETIME NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_notifications_dedup_key` (`dedup_key`),
    KEY `idx_notifications_user_read_created` (`user_id`, `is_read`, `created_at`),
    KEY `idx_notifications_ref` (`reference_type`, `reference_id`),
    CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
