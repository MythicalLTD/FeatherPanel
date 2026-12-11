-- Crash history per server and a crash policy on spells that servers can override.
-- Guarded with information_schema checks so it is safe to re-run and also works on MySQL 8.
CREATE TABLE IF NOT EXISTS `featherpanel_server_crash_history` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`server_id` INT(11) NOT NULL,
	`crashed_at` DATETIME NOT NULL,
	`exit_code` INT(11) NULL DEFAULT NULL,
	`oom_killed` TINYINT(1) NOT NULL DEFAULT 0,
	`signal` VARCHAR(16) NULL DEFAULT NULL,
	`log_tail` MEDIUMTEXT NULL DEFAULT NULL,
	`auto_restarted` TINYINT(1) NOT NULL DEFAULT 0,
	`reason` VARCHAR(255) NULL DEFAULT NULL,
	`metadata` JSON NULL DEFAULT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `server_crash_history_server_crashed_index` (`server_id`, `crashed_at`),
	CONSTRAINT `server_crash_history_server_id_foreign`
		FOREIGN KEY (`server_id`)
		REFERENCES `featherpanel_servers` (`id`)
		ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_spells' AND COLUMN_NAME = 'crash_auto_restart') = 0,
	'ALTER TABLE `featherpanel_spells` ADD COLUMN `crash_auto_restart` TINYINT(1) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_spells' AND COLUMN_NAME = 'crash_max_restarts') = 0,
	'ALTER TABLE `featherpanel_spells` ADD COLUMN `crash_max_restarts` INT(11) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_spells' AND COLUMN_NAME = 'crash_window_seconds') = 0,
	'ALTER TABLE `featherpanel_spells` ADD COLUMN `crash_window_seconds` INT(11) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_spells' AND COLUMN_NAME = 'crash_cooldown_seconds') = 0,
	'ALTER TABLE `featherpanel_spells` ADD COLUMN `crash_cooldown_seconds` INT(11) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_spells' AND COLUMN_NAME = 'crash_alert_enabled') = 0,
	'ALTER TABLE `featherpanel_spells` ADD COLUMN `crash_alert_enabled` TINYINT(1) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'crash_max_restarts') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `crash_max_restarts` INT(11) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'crash_window_seconds') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `crash_window_seconds` INT(11) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'crash_cooldown_seconds') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `crash_cooldown_seconds` INT(11) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'crash_alert_enabled') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `crash_alert_enabled` TINYINT(1) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
-- Servers inherit the automatic restart setting from their spell: the old default (on)
-- becomes "inherit", an explicit off stays an override. Only runs while the column is
-- still NOT NULL, so a re-run never touches overrides saved later.
SET @fp_convert = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'crash_auto_restart' AND IS_NULLABLE = 'NO');
SET @fp_sql = IF(@fp_convert > 0, 'ALTER TABLE `featherpanel_servers` MODIFY COLUMN `crash_auto_restart` TINYINT(1) NULL DEFAULT NULL', 'SELECT 1');
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(@fp_convert > 0, 'UPDATE `featherpanel_servers` SET `crash_auto_restart` = NULL WHERE `crash_auto_restart` = 1', 'SELECT 1');
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
