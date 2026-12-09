-- Migration 061: Mobile app version control, set by Super Admin.
-- Every change inserts a new row, and the newest row per platform is the live
-- setting, so the table doubles as the change history.
-- The app compares its own version and build with the live row and asks the
-- user to update (or blocks it, when force_update = 1).
CREATE TABLE IF NOT EXISTS `app_versions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `platform` VARCHAR(20) NOT NULL DEFAULT 'android',
    `version_name` VARCHAR(20) NOT NULL,
    `build_number` INT NOT NULL,
    `force_update` TINYINT(1) NOT NULL DEFAULT 0,
    `update_url` VARCHAR(500) NOT NULL,
    `release_notes` TEXT NULL,
    `created_by_user_id` INT NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_app_versions_platform` (`platform`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Start from the build currently on Play (1.0.0, build 8) so no one is prompted yet.
INSERT INTO `app_versions` (`platform`, `version_name`, `build_number`, `force_update`, `update_url`, `release_notes`)
SELECT 'android', '1.0.0', 8, 0, 'https://play.google.com/store/apps/details?id=com.shikshapilot.app', NULL
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `app_versions` WHERE `platform` = 'android');
