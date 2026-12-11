-- "System" servers and VDS: infrastructure that belongs to the panel instead of a user account.
-- A system server has is_system = 1 and no owner (owner_id NULL); a system VDS has is_system = 1
-- and no user (user_uuid NULL). Existing rows keep is_system = 0 and their owner.
-- Guarded with information_schema checks so it is safe to re-run and also works on MySQL 8.

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'is_system') = 0,
	'ALTER TABLE `featherpanel_servers` ADD COLUMN `is_system` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = infrastructure server owned by the panel (owner_id is NULL)'' AFTER `owner_id`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND INDEX_NAME = 'servers_is_system_index') = 0,
	'ALTER TABLE `featherpanel_servers` ADD INDEX `servers_is_system_index` (`is_system`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

-- owner_id becomes nullable so a system server needs no account. The foreign key to
-- featherpanel_users stays in place for every server that has an owner.
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'owner_id' AND IS_NULLABLE = 'NO') = 1,
	'ALTER TABLE `featherpanel_servers` MODIFY COLUMN `owner_id` INT(11) NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_vm_instances' AND COLUMN_NAME = 'is_system') = 0,
	'ALTER TABLE `featherpanel_vm_instances` ADD COLUMN `is_system` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = infrastructure VDS owned by the panel (user_uuid is NULL)'' AFTER `user_uuid`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_vm_instances' AND INDEX_NAME = 'featherpanel_vm_instances_is_system_idx') = 0,
	'ALTER TABLE `featherpanel_vm_instances` ADD INDEX `featherpanel_vm_instances_is_system_idx` (`is_system`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
