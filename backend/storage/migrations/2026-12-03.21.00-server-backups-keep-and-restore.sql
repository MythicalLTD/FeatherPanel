-- Backups can be kept when their server is deleted and used to create a new server.
-- A kept backup has server_id NULL and remembers its owner, node and source server. The
-- foreign key still cascades, so backups that are not kept are deleted with their server.
-- Guarded with information_schema checks so it is safe to re-run.

SET @fk := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'featherpanel_server_backups'
      AND CONSTRAINT_NAME = 'backups_server_id_foreign'
);
SET @nullable := (
    SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'featherpanel_server_backups'
      AND COLUMN_NAME = 'server_id'
);
SET @sql := IF(@fk > 0 AND @nullable = 'NO',
    'ALTER TABLE `featherpanel_server_backups` DROP FOREIGN KEY `backups_server_id_foreign`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@nullable = 'NO',
    'ALTER TABLE `featherpanel_server_backups` MODIFY COLUMN `server_id` INT(11) NULL DEFAULT NULL',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'featherpanel_server_backups'
      AND CONSTRAINT_NAME = 'backups_server_id_foreign'
);
SET @sql := IF(@fk = 0,
    'ALTER TABLE `featherpanel_server_backups` ADD CONSTRAINT `backups_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_server_backups' AND COLUMN_NAME = 'owner_id');
SET @sql := IF(@cnt = 0, 'ALTER TABLE `featherpanel_server_backups` ADD COLUMN `owner_id` INT(11) NULL DEFAULT NULL AFTER `server_id`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_server_backups' AND COLUMN_NAME = 'node_id');
SET @sql := IF(@cnt = 0, 'ALTER TABLE `featherpanel_server_backups` ADD COLUMN `node_id` INT(11) NULL DEFAULT NULL AFTER `owner_id`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_server_backups' AND COLUMN_NAME = 'source_server_uuid');
SET @sql := IF(@cnt = 0, 'ALTER TABLE `featherpanel_server_backups` ADD COLUMN `source_server_uuid` CHAR(36) NULL DEFAULT NULL AFTER `node_id`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_server_backups' AND COLUMN_NAME = 'source_server_name');
SET @sql := IF(@cnt = 0, 'ALTER TABLE `featherpanel_server_backups` ADD COLUMN `source_server_name` VARCHAR(191) NULL DEFAULT NULL AFTER `source_server_uuid`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_server_backups' AND COLUMN_NAME = 'server_snapshot');
SET @sql := IF(@cnt = 0, 'ALTER TABLE `featherpanel_server_backups` ADD COLUMN `server_snapshot` MEDIUMTEXT NULL DEFAULT NULL AFTER `source_server_name`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_server_backups' AND COLUMN_NAME = 'kept_at');
SET @sql := IF(@cnt = 0, 'ALTER TABLE `featherpanel_server_backups` ADD COLUMN `kept_at` TIMESTAMP NULL DEFAULT NULL AFTER `server_snapshot`', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_server_backups' AND INDEX_NAME = 'server_backups_kept_owner_index');
SET @sql := IF(@cnt = 0, 'ALTER TABLE `featherpanel_server_backups` ADD INDEX `server_backups_kept_owner_index` (`kept_at`, `owner_id`)', 'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Restores queued for servers created from a backup. The restore starts once Wings reports
-- the (skipped) install as finished and is completed by the restore status callback.
CREATE TABLE IF NOT EXISTS `featherpanel_server_backup_restores` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `server_id` INT(11) NOT NULL,
    `backup_id` INT(11) NOT NULL,
    `backup_uuid` CHAR(36) NOT NULL,
    `status` ENUM('pending', 'running', 'completed', 'failed') NOT NULL DEFAULT 'pending',
    `start_on_completion` TINYINT(1) NOT NULL DEFAULT 0,
    `error` TEXT NULL DEFAULT NULL,
    `created_by` INT(11) NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `server_backup_restores_server_status_index` (`server_id`, `status`),
    KEY `server_backup_restores_backup_index` (`backup_uuid`),
    CONSTRAINT `server_backup_restores_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;
