-- Temporary bans and suspensions: NULL means it lasts until staff lifts it. Safe to re-run.
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_users' AND COLUMN_NAME = 'ban_expires_at') = 0,
	'ALTER TABLE `featherpanel_users` ADD COLUMN `ban_expires_at` DATETIME NULL DEFAULT NULL AFTER `banned_at`, ADD INDEX `users_ban_expires_at` (`ban_expires_at`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'suspension_expires_at') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `suspension_expires_at` DATETIME NULL DEFAULT NULL AFTER `suspended_at`, ADD INDEX `servers_suspension_expires_at` (`suspension_expires_at`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_vm_instances' AND COLUMN_NAME = 'suspension_expires_at') = 0,
	'ALTER TABLE `featherpanel_vm_instances` ADD COLUMN `suspension_expires_at` DATETIME NULL DEFAULT NULL AFTER `suspended_at`, ADD INDEX `vm_instances_suspension_expires_at` (`suspension_expires_at`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
