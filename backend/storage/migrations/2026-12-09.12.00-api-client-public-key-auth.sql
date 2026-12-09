-- API clients: keep public-key Bearer sign-in only for keys that existed before this change.
-- Until now every API client could also sign in with its public_key as a Bearer token.
-- New keys only accept the private key. Keys created before this migration are marked
-- with public_key_auth = 1, so integrations that send the public_key keep working while
-- their owners rotate to the private key. Regenerating the keys or turning the option off
-- on the key clears the mark; the panel-wide switch api_clients_allow_public_key_auth=false
-- turns it off for every key.
-- Guarded with information_schema checks so it is safe to re-run and also works on MySQL 8.
-- The backfill has its own phase marker (a row in featherpanel_migrations). The key that
-- existed last when the columns are added is remembered, and only keys up to that id are
-- marked. If the run stops between adding the columns and the backfill, the next run
-- finishes the backfill from that boundary, and keys created in between stay unmarked.
-- First touch: neither column exists yet and no phase was recorded. Remember the last
-- existing key before anything changes, so a later retry still knows the boundary.
SET @fp_untouched = (
	SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
	WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_apikeys_client' AND COLUMN_NAME IN ('public_key_auth', 'public_key_auth_last_used_at')
) AND (
	SELECT COUNT(*) = 0 FROM `featherpanel_migrations` WHERE `script` LIKE 'phase:api-client-public-key-auth:%'
);
SET @fp_boundary = IF(@fp_untouched, (SELECT COALESCE(MAX(`id`), 0) FROM `featherpanel_apikeys_client`), NULL);

INSERT INTO `featherpanel_migrations` (`script`, `migrated`)
SELECT CONCAT('phase:api-client-public-key-auth:boundary:', @fp_boundary), 'true'
WHERE @fp_untouched;

SET @fp_add_public_key_auth = (
	SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
	WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_apikeys_client' AND COLUMN_NAME = 'public_key_auth'
);
SET @fp_sql = IF(
	@fp_add_public_key_auth,
	'ALTER TABLE `featherpanel_apikeys_client` ADD COLUMN `public_key_auth` TINYINT(1) NOT NULL DEFAULT 0 AFTER `private_key_hash`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_apikeys_client' AND COLUMN_NAME = 'public_key_auth_last_used_at') = 0,
	'ALTER TABLE `featherpanel_apikeys_client` ADD COLUMN `public_key_auth_last_used_at` DATETIME NULL DEFAULT NULL AFTER `public_key_auth`',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

-- Columns already there but no phase at all: the earlier version of this file stopped
-- after adding them. Use the keys that exist now as the boundary.
INSERT INTO `featherpanel_migrations` (`script`, `migrated`)
SELECT CONCAT('phase:api-client-public-key-auth:boundary:', (SELECT COALESCE(MAX(`id`), 0) FROM `featherpanel_apikeys_client`)), 'true'
WHERE NOT EXISTS (
	SELECT 1 FROM `featherpanel_migrations` WHERE `script` LIKE 'phase:api-client-public-key-auth:%'
);

SET @fp_phase = (
	SELECT `script` FROM `featherpanel_migrations`
	WHERE `script` LIKE 'phase:api-client-public-key-auth:%'
	ORDER BY `id` ASC LIMIT 1
);

UPDATE `featherpanel_apikeys_client`
SET `public_key_auth` = 1
WHERE @fp_phase LIKE 'phase:api-client-public-key-auth:boundary:%'
	AND `id` <= CAST(SUBSTRING_INDEX(@fp_phase, ':', -1) AS UNSIGNED);

UPDATE `featherpanel_migrations`
SET `script` = 'phase:api-client-public-key-auth:done'
WHERE `script` LIKE 'phase:api-client-public-key-auth:boundary:%';
