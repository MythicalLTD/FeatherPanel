-- API keys v2: optional per-key panel permissions, expiry and last-use tracking.
-- Every column is nullable and defaults to NULL, so existing keys keep working exactly
-- as before: panel_permissions NULL = full access of the owner (legacy behaviour),
-- expires_at NULL = never expires. Nothing is backfilled or changed on existing rows.
-- Guarded with information_schema checks so it is safe to re-run and also works on MySQL 8.
SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_apikeys_client' AND COLUMN_NAME = 'panel_permissions') = 0,
	'ALTER TABLE `featherpanel_apikeys_client` ADD COLUMN `panel_permissions` JSON NULL DEFAULT NULL AFTER `permissions`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_apikeys_client' AND COLUMN_NAME = 'expires_at') = 0,
	'ALTER TABLE `featherpanel_apikeys_client` ADD COLUMN `expires_at` DATETIME NULL DEFAULT NULL AFTER `panel_permissions`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_apikeys_client' AND COLUMN_NAME = 'last_used_at') = 0,
	'ALTER TABLE `featherpanel_apikeys_client` ADD COLUMN `last_used_at` DATETIME NULL DEFAULT NULL AFTER `expires_at`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_apikeys_client' AND COLUMN_NAME = 'last_used_ip') = 0,
	'ALTER TABLE `featherpanel_apikeys_client` ADD COLUMN `last_used_ip` VARCHAR(45) NULL DEFAULT NULL AFTER `last_used_at`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
