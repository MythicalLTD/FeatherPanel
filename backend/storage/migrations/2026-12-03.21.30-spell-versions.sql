-- Spell version history: every create, import, edit, update and rollback keeps a snapshot
-- of the spell and its variables, so an admin can compare and go back.
CREATE TABLE IF NOT EXISTS `featherpanel_spell_revisions` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `spell_id` INT(11) NOT NULL,
    `revision` INT(11) NOT NULL,
    `source` VARCHAR(32) NOT NULL DEFAULT 'edit',
    `version_label` VARCHAR(191) DEFAULT NULL,
    `changelog` TEXT DEFAULT NULL,
    `snapshot` LONGTEXT NOT NULL,
    `snapshot_hash` CHAR(64) NOT NULL,
    `metadata` LONGTEXT DEFAULT NULL,
    `created_by` CHAR(36) DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `spell_revisions_spell_revision_unique` (`spell_id`, `revision`),
    CONSTRAINT `spell_revisions_spell_id_foreign` FOREIGN KEY (`spell_id`) REFERENCES `featherpanel_spells` (`id`) ON DELETE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- Where updates for a spell come from and what was last applied or seen there.
SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_spells' AND COLUMN_NAME = 'upstream_identifier');
SET @sql := IF(@cnt = 0,
    'ALTER TABLE `featherpanel_spells`
        ADD COLUMN `upstream_identifier` VARCHAR(191) DEFAULT NULL AFTER `update_url`,
        ADD COLUMN `upstream_hash` CHAR(64) DEFAULT NULL AFTER `upstream_identifier`,
        ADD COLUMN `upstream_version` VARCHAR(191) DEFAULT NULL AFTER `upstream_hash`,
        ADD COLUMN `upstream_latest_hash` CHAR(64) DEFAULT NULL AFTER `upstream_version`,
        ADD COLUMN `upstream_latest_version` VARCHAR(191) DEFAULT NULL AFTER `upstream_latest_hash`,
        ADD COLUMN `upstream_checked_at` TIMESTAMP NULL DEFAULT NULL AFTER `upstream_latest_version`,
        ADD COLUMN `update_pinned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `upstream_checked_at`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Optional notice shown on a server after an admin updates or rolls back its spell.
SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_servers' AND COLUMN_NAME = 'spell_change_notice');
SET @sql := IF(@cnt = 0,
    'ALTER TABLE `featherpanel_servers` ADD COLUMN `spell_change_notice` TEXT DEFAULT NULL',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Remembers whether the last update check found the spell's content equal to its update source,
-- for spells without a known upstream version (for example after a rollback).
SET @cnt := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'featherpanel_spells' AND COLUMN_NAME = 'upstream_content_match');
SET @sql := IF(@cnt = 0,
    'ALTER TABLE `featherpanel_spells` ADD COLUMN `upstream_content_match` TINYINT(1) DEFAULT NULL AFTER `update_pinned`',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
