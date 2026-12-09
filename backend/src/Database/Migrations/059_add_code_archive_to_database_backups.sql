-- Migration 059: A backup now has two parts stored in one folder, the database
-- dump (database/) and an archive of the deployed code incl. .env (code/).
ALTER TABLE `database_backups` ADD COLUMN `folder` VARCHAR(255) NULL DEFAULT NULL AFTER `id`;
ALTER TABLE `database_backups` ADD COLUMN `code_storage_key` VARCHAR(500) NULL DEFAULT NULL AFTER `storage_key`;
ALTER TABLE `database_backups` ADD COLUMN `code_file_name` VARCHAR(255) NULL DEFAULT NULL AFTER `file_name`;
ALTER TABLE `database_backups` ADD COLUMN `code_size_bytes` BIGINT NULL DEFAULT NULL AFTER `size_bytes`;
ALTER TABLE `database_backups` ADD COLUMN `code_file_count` INT NULL DEFAULT NULL AFTER `code_size_bytes`;
