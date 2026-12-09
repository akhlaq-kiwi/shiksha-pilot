-- Migration 058: History of full database backups taken from Super Admin or cron.
-- The dump itself lives in object storage (S3) under <root>/db-backups/, and this
-- table only records where it is and how the run went.
CREATE TABLE IF NOT EXISTS `database_backups` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `storage_key` VARCHAR(500) NULL DEFAULT NULL,
    `file_name` VARCHAR(255) NOT NULL,
    `storage_driver` VARCHAR(20) NOT NULL DEFAULT 's3',
    `size_bytes` BIGINT NULL DEFAULT NULL,
    `table_count` INT NULL DEFAULT NULL,
    `row_count` BIGINT NULL DEFAULT NULL,
    `status` ENUM('RUNNING', 'COMPLETED', 'FAILED') NOT NULL DEFAULT 'RUNNING',
    `error_message` TEXT NULL,
    `trigger_source` ENUM('MANUAL', 'CRON') NOT NULL DEFAULT 'MANUAL',
    `triggered_by_user_id` INT NULL DEFAULT NULL,
    `started_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_at` TIMESTAMP NULL DEFAULT NULL,
    INDEX `idx_db_backups_status` (`status`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
