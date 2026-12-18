-- Spell configurations: admin-defined overrides that apply on top of a spell for the servers
-- they match (by realm, spell, location and node). Nothing changes for any server until a
-- configuration is created, so existing spells and servers behave exactly as before.
CREATE TABLE IF NOT EXISTS `featherpanel_spell_configurations` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `uuid` CHAR(36) NOT NULL,
    `name` VARCHAR(191) NOT NULL,
    `description` TEXT DEFAULT NULL,
    `priority` INT(11) NOT NULL DEFAULT 0,
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `realm_ids` TEXT DEFAULT NULL,
    `spell_ids` TEXT DEFAULT NULL,
    `location_ids` TEXT DEFAULT NULL,
    `node_ids` TEXT DEFAULT NULL,
    `config_files` LONGTEXT DEFAULT NULL,
    `config_startup` LONGTEXT DEFAULT NULL,
    `config_logs` LONGTEXT DEFAULT NULL,
    `config_stop` VARCHAR(191) DEFAULT NULL,
    `startup_override` TEXT DEFAULT NULL,
    `docker_image_override` VARCHAR(191) DEFAULT NULL,
    `environment_overrides` LONGTEXT DEFAULT NULL,
    `features_override` LONGTEXT DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `spell_configurations_uuid_unique` (`uuid`),
    KEY `spell_configurations_enabled_priority` (`enabled`, `priority`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;
