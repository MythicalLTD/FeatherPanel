-- Authenticated requests carrying a legacy remember token look the user up by
-- remember_token (User::getUserByRememberToken). Without an index that is a full scan
-- of featherpanel_users on every request. Guarded so it is safe to re-run.

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_users' AND INDEX_NAME = 'users_remember_token_index') = 0,
	'ALTER TABLE `featherpanel_users` ADD INDEX `users_remember_token_index` (`remember_token`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
