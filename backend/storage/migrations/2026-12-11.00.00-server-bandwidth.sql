-- Daily network traffic per game server (collected from FeatherWings by the
-- BServerBandwidthCollector cron) and per-server bandwidth limit overrides.
-- Guarded with information_schema checks so it is safe to re-run and also works on MySQL 8.
-- Rows are kept after a server is deleted (no foreign key) so node and panel
-- totals stay correct; the cron prunes rows older than 400 days.
CREATE TABLE IF NOT EXISTS `featherpanel_server_bandwidth` (
    `server_id` INT NOT NULL,
    `node_id` INT NOT NULL COMMENT 'node that reported the traffic (a transferred server has rows on both nodes)',
    `day` DATE NOT NULL COMMENT 'UTC day',
    `rx_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'received by the server',
    `tx_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'sent by the server',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`server_id`, `day`, `node_id`),
    KEY `featherpanel_server_bandwidth_day` (`day`),
    KEY `featherpanel_server_bandwidth_node_day` (`node_id`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per alert delivered to a user, so each recipient is told once per quota
-- period and level, and a failed delivery is tried again only for that recipient.
CREATE TABLE IF NOT EXISTS `featherpanel_server_bandwidth_alerts` (
    `server_id` INT NOT NULL,
    `period` VARCHAR(10) NOT NULL COMMENT 'YYYY-MM or YYYY-MM-DD',
    `level` ENUM('warn', 'exceeded') NOT NULL,
    `user_id` INT NOT NULL COMMENT 'recipient the alert was delivered to',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`server_id`, `period`, `level`, `user_id`),
    CONSTRAINT `featherpanel_server_bandwidth_alerts_server_fk` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'bandwidth_limit_gb') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `bandwidth_limit_gb` INT NULL DEFAULT NULL COMMENT ''Transfer quota per period in GB. NULL = panel default, 0 = unlimited''',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'bandwidth_rate_limit_mbit') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `bandwidth_rate_limit_mbit` INT NULL DEFAULT NULL COMMENT ''Speed limit in Mbit/s. NULL = panel default, 0 = none''',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'bandwidth_rate_limit_in_mbit') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `bandwidth_rate_limit_in_mbit` INT NULL DEFAULT NULL COMMENT ''Download speed limit in Mbit/s. NULL = same as bandwidth_rate_limit_mbit''',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'bandwidth_rate_limit_out_mbit') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `bandwidth_rate_limit_out_mbit` INT NULL DEFAULT NULL COMMENT ''Upload speed limit in Mbit/s. NULL = same as bandwidth_rate_limit_mbit''',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'bandwidth_bonus_gb') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `bandwidth_bonus_gb` INT NULL DEFAULT NULL COMMENT ''Extra traffic in GB for the period in bandwidth_bonus_period''',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'bandwidth_bonus_period') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `bandwidth_bonus_period` VARCHAR(10) NULL DEFAULT NULL COMMENT ''Quota period of the bonus: YYYY-MM or YYYY-MM-DD (UTC)''',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
