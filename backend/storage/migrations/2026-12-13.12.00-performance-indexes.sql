-- Indexes for lookups that scanned whole tables:
--   webspaces.owner_id        user webspace list and per-user webspace counts
--   node_alerts(status, ...)  status page and admin alert lists filter on status, newest first
--   mail_queue(status, ...)   mail sender picks pending mail by age; cleanup deletes old sent/failed mail
--   notifications.created_at  storage cleanup by age
--   vm_logs.created_at        storage cleanup by age
--   users.first_seen          admin analytics (new users per day / month)
--   users.last_seen           admin analytics (active users)
--   servers.created_at        admin analytics (servers created per day)
-- Each index is guarded so the migration is safe to re-run.

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_webspaces' AND INDEX_NAME = 'featherpanel_webspaces_owner_id_index') = 0,
	'ALTER TABLE `featherpanel_webspaces` ADD INDEX `featherpanel_webspaces_owner_id_index` (`owner_id`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_node_alerts' AND INDEX_NAME = 'node_alerts_status_created_at') = 0,
	'ALTER TABLE `featherpanel_node_alerts` ADD INDEX `node_alerts_status_created_at` (`status`, `created_at`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_mail_queue' AND INDEX_NAME = 'mail_queue_status_created_at_index') = 0,
	'ALTER TABLE `featherpanel_mail_queue` ADD INDEX `mail_queue_status_created_at_index` (`status`, `created_at`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_notifications' AND INDEX_NAME = 'featherpanel_notifications_created_at_index') = 0,
	'ALTER TABLE `featherpanel_notifications` ADD INDEX `featherpanel_notifications_created_at_index` (`created_at`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_vm_logs' AND INDEX_NAME = 'featherpanel_vm_logs_created_at_idx') = 0,
	'ALTER TABLE `featherpanel_vm_logs` ADD INDEX `featherpanel_vm_logs_created_at_idx` (`created_at`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_users' AND INDEX_NAME = 'users_first_seen_index') = 0,
	'ALTER TABLE `featherpanel_users` ADD INDEX `users_first_seen_index` (`first_seen`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_users' AND INDEX_NAME = 'users_last_seen_index') = 0,
	'ALTER TABLE `featherpanel_users` ADD INDEX `users_last_seen_index` (`last_seen`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;

SET @fp_sql = IF(
	(SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND INDEX_NAME = 'servers_created_at_index') = 0,
	'ALTER TABLE `featherpanel_servers` ADD INDEX `servers_created_at_index` (`created_at`)',
	'SELECT 1'
);
PREPARE fp_stmt FROM @fp_sql;
EXECUTE fp_stmt;
DEALLOCATE PREPARE fp_stmt;
