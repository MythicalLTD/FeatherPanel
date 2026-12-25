-- Website uptime monitoring: the current state per webspace, daily check counts for the
-- uptime percentage, and the last known state per web node. Safe to re-run.
CREATE TABLE IF NOT EXISTS `featherpanel_webspace_uptime` (
	`webspace_id` int (11) NOT NULL,
	`state` varchar(16) NOT NULL DEFAULT 'unknown',
	`consecutive_failures` int (11) NOT NULL DEFAULT 0,
	`http_code` smallint (5) UNSIGNED DEFAULT NULL,
	`response_time_ms` int (10) UNSIGNED DEFAULT NULL,
	`error` varchar(64) DEFAULT NULL,
	`down_since` timestamp NULL DEFAULT NULL,
	`daemon_checked_at` varchar(40) DEFAULT NULL,
	`last_checked_at` timestamp NULL DEFAULT NULL,
	PRIMARY KEY (`webspace_id`),
	KEY `webspace_uptime_state` (`state`),
	CONSTRAINT `webspace_uptime_webspace_id_foreign` FOREIGN KEY (`webspace_id`) REFERENCES `featherpanel_webspaces` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_webspace_uptime_daily` (
	`webspace_id` int (11) NOT NULL,
	`day` date NOT NULL,
	`up_checks` int (10) UNSIGNED NOT NULL DEFAULT 0,
	`down_checks` int (10) UNSIGNED NOT NULL DEFAULT 0,
	PRIMARY KEY (`webspace_id`, `day`),
	KEY `webspace_uptime_daily_day` (`day`),
	CONSTRAINT `webspace_uptime_daily_webspace_id_foreign` FOREIGN KEY (`webspace_id`) REFERENCES `featherpanel_webspaces` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_web_node_health` (
	`web_node_id` int (11) NOT NULL,
	`online` tinyint (1) NOT NULL DEFAULT 0,
	`uptime_supported` tinyint (1) NOT NULL DEFAULT 1,
	`consecutive_failures` int (11) NOT NULL DEFAULT 0,
	`last_checked_at` timestamp NULL DEFAULT NULL,
	`last_error` varchar(500) DEFAULT NULL,
	PRIMARY KEY (`web_node_id`),
	CONSTRAINT `web_node_health_web_node_id_foreign` FOREIGN KEY (`web_node_id`) REFERENCES `featherpanel_web_nodes` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

-- `node_id` points at game nodes; alerts about web nodes and their sites use this column.
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_node_alerts' AND COLUMN_NAME = 'web_node_id') = 0,
	'ALTER TABLE `featherpanel_node_alerts` ADD COLUMN `web_node_id` int (11) DEFAULT NULL AFTER `node_id`, ADD INDEX `node_alerts_web_node_id` (`web_node_id`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
