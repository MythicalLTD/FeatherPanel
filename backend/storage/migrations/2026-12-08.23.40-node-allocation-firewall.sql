-- Per-node toggle for firewall rules derived from server allocations (FeatherWings
-- system.allocation_firewall). Off by default; backend auto lets Wings pick.
-- Guarded with information_schema checks so it is safe to re-run and also works on MySQL 8.
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_nodes' AND COLUMN_NAME = 'allocation_firewall_enabled') = 0,
	'ALTER TABLE `featherpanel_nodes` ADD COLUMN `allocation_firewall_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `wings_cpu_shares`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_nodes' AND COLUMN_NAME = 'allocation_firewall_backend') = 0,
	'ALTER TABLE `featherpanel_nodes` ADD COLUMN `allocation_firewall_backend` VARCHAR(16) NOT NULL DEFAULT ''auto'' AFTER `allocation_firewall_enabled`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
