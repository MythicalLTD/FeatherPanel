-- Remember which user last set up a schedule task, so the cron run can check that a subuser
-- still holds the permission the task needs. NULL means unknown (existing tasks) and is not checked.
SET @cnt := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'featherpanel_server_schedules_tasks'
      AND COLUMN_NAME = 'created_by'
);
SET @sql := IF(@cnt = 0,
    'ALTER TABLE `featherpanel_server_schedules_tasks`
        ADD COLUMN `created_by` INT(11) NULL DEFAULT NULL AFTER `continue_on_failure`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
