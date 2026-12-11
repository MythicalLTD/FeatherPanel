-- Custom Git repositories that hold egg/spell files. Credentials are stored encrypted with the
-- panel database key and are never returned by the API.
CREATE TABLE IF NOT EXISTS `featherpanel_spell_git_repositories` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `uuid` CHAR(36) NOT NULL,
    `name` VARCHAR(191) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `git_url` VARCHAR(2048) NOT NULL,
    `branch` VARCHAR(191) NOT NULL DEFAULT 'main',
    `auth_type` VARCHAR(16) NOT NULL DEFAULT 'none',
    `auth_username` TEXT DEFAULT NULL,
    `auth_secret_encrypted` TEXT DEFAULT NULL,
    `ssh_host_key` TEXT DEFAULT NULL,
    `auto_sync` TINYINT(1) NOT NULL DEFAULT 0,
    `sync_interval_minutes` INT(11) NOT NULL DEFAULT 60,
    `last_synced_at` TIMESTAMP NULL DEFAULT NULL,
    `last_commit_sha` VARCHAR(64) DEFAULT NULL,
    `last_sync_status` VARCHAR(16) NOT NULL DEFAULT 'never',
    `last_sync_error` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `spell_git_repositories_uuid_unique` (`uuid`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- Egg files found in a repository during its last sync.
CREATE TABLE IF NOT EXISTS `featherpanel_spell_git_entries` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `repository_id` INT(11) NOT NULL,
    `path` VARCHAR(512) NOT NULL,
    `name` VARCHAR(191) NOT NULL,
    `author` VARCHAR(191) DEFAULT NULL,
    `description` TEXT DEFAULT NULL,
    `format` VARCHAR(32) DEFAULT NULL,
    `egg_uuid` VARCHAR(64) DEFAULT NULL,
    `content` LONGTEXT NOT NULL,
    `content_hash` CHAR(64) NOT NULL,
    `spell_id` INT(11) DEFAULT NULL,
    `imported_hash` CHAR(64) DEFAULT NULL,
    `commit_sha` VARCHAR(64) DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `spell_git_entries_repository_path_unique` (`repository_id`, `path`),
    KEY `spell_git_entries_spell_id` (`spell_id`),
    CONSTRAINT `spell_git_entries_repository_id_foreign` FOREIGN KEY (`repository_id`) REFERENCES `featherpanel_spell_git_repositories` (`id`) ON DELETE CASCADE,
    CONSTRAINT `spell_git_entries_spell_id_foreign` FOREIGN KEY (`spell_id`) REFERENCES `featherpanel_spells` (`id`) ON DELETE SET NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;
