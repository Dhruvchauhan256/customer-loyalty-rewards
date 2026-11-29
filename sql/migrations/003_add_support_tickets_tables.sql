-- VeroBox Rewards — Migration 003
-- Adds `support_tickets` and `support_ticket_messages` tables for Task 15.
-- Compatible with MySQL 8.0+ and MariaDB 10.4+ (InnoDB / utf8mb4_unicode_ci).

CREATE TABLE IF NOT EXISTS `support_tickets` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ticket_number` VARCHAR(32) NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `category` ENUM('Account', 'Purchase Claim', 'Points', 'Rewards', 'Technical Issue', 'Other') NOT NULL,
    `priority` ENUM('Low', 'Medium', 'High') NOT NULL DEFAULT 'Medium',
    `status` ENUM('Open', 'In Progress', 'Resolved', 'Closed') NOT NULL DEFAULT 'Open',
    `subject` VARCHAR(160) NOT NULL,
    `assigned_admin_id` INT UNSIGNED NULL DEFAULT NULL,
    `last_reply_at` DATETIME NULL DEFAULT NULL,
    `resolved_at` DATETIME NULL DEFAULT NULL,
    `closed_at` DATETIME NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_support_tickets_number` (`ticket_number`),
    KEY `idx_support_user_status_created` (`user_id`, `status`, `created_at`),
    KEY `idx_support_status_priority_created` (`status`, `priority`, `created_at`),
    KEY `idx_support_assigned_admin` (`assigned_admin_id`),
    CONSTRAINT `fk_support_tickets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_support_tickets_admin` FOREIGN KEY (`assigned_admin_id`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `support_ticket_messages` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ticket_id` BIGINT UNSIGNED NOT NULL,
    `sender_user_id` INT UNSIGNED NOT NULL,
    `sender_role` ENUM('customer', 'admin') NOT NULL,
    `message` TEXT NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ticket_messages_ticket_created` (`ticket_id`, `created_at`),
    KEY `idx_ticket_messages_sender` (`sender_user_id`),
    CONSTRAINT `fk_support_messages_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `support_tickets` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_support_messages_sender` FOREIGN KEY (`sender_user_id`) REFERENCES `users` (`id`)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
