-- Schedules 2.0: programmable steps.
-- conditions:  optional JSON rule group checked before a run starts (server state and CPU / memory / disk %).
-- chain_state: runtime variables, if/else nesting and the run log id of the run in progress, kept between cron ticks.
-- Existing schedules keep both columns NULL and run exactly as before.
SET @cnt := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'featherpanel_server_schedules'
      AND COLUMN_NAME = 'conditions'
);
SET @sql := IF(@cnt = 0,
    'ALTER TABLE `featherpanel_server_schedules` ADD COLUMN `conditions` TEXT NULL DEFAULT NULL AFTER `only_when_online`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @cnt := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'featherpanel_server_schedules'
      AND COLUMN_NAME = 'chain_state'
);
SET @sql := IF(@cnt = 0,
    'ALTER TABLE `featherpanel_server_schedules` ADD COLUMN `chain_state` MEDIUMTEXT NULL DEFAULT NULL AFTER `chain_claim`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `featherpanel_server_schedule_runs` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `schedule_id` int(11) NOT NULL,
    `server_id` int(11) NOT NULL,
    `status` varchar(32) NOT NULL DEFAULT 'running',
    `reason` varchar(191) NULL DEFAULT NULL,
    `steps_total` int(11) UNSIGNED NOT NULL DEFAULT 0,
    `steps_ok` int(11) UNSIGNED NOT NULL DEFAULT 0,
    `steps_failed` int(11) UNSIGNED NOT NULL DEFAULT 0,
    `steps_skipped` int(11) UNSIGNED NOT NULL DEFAULT 0,
    `trace` MEDIUMTEXT NULL DEFAULT NULL,
    `variables` TEXT NULL DEFAULT NULL,
    `started_at` timestamp NULL DEFAULT NULL,
    `finished_at` timestamp NULL DEFAULT NULL,
    `duration_ms` int(11) UNSIGNED NULL DEFAULT NULL,
    `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `schedule_runs_schedule_id_index` (`schedule_id`, `id`),
    CONSTRAINT `schedule_runs_schedule_id_foreign` FOREIGN KEY (`schedule_id`) REFERENCES `featherpanel_server_schedules` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

-- File write / HTTP steps can carry larger payloads than TEXT holds.
ALTER TABLE `featherpanel_server_schedules_tasks` MODIFY `payload` MEDIUMTEXT NOT NULL;
