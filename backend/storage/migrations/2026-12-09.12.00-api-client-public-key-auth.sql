-- API clients: keep public-key Bearer sign-in only for keys that existed before this change.
-- Until now every API client could also sign in with its public_key as a Bearer token.
-- New keys only accept the private key. Keys created before this migration are marked
-- with public_key_auth = 1, so integrations that send the public_key keep working while
-- their owners rotate to the private key. Regenerating the keys or turning the option off
-- on the key clears the mark; the panel-wide switch api_clients_allow_public_key_auth=false
-- turns it off for every key.
-- Guarded with information_schema checks so it is safe to re-run and also works on MySQL 8.
-- The backfill only runs in the same execution that adds the column, so re-running it
-- never marks keys created later.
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

UPDATE `featherpanel_apikeys_client`
SET `public_key_auth` = 1
WHERE @fp_add_public_key_auth = 1;
