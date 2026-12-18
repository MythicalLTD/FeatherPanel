-- Per subuser file patterns hidden from that subuser.
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_server_subusers' AND COLUMN_NAME = 'ignored_files') = 0,
	'ALTER TABLE `featherpanel_server_subusers` ADD COLUMN `ignored_files` TEXT NULL DEFAULT NULL',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
