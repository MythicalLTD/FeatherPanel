-- Per-server plugin settings (conf.yml fields with scope: server).
CREATE TABLE IF NOT EXISTS `featherpanel_addons_server_settings` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `identifier` VARCHAR(64) NOT NULL,
    `server_uuid` VARCHAR(36) NOT NULL,
    `key` VARCHAR(191) NOT NULL,
    `value` LONGTEXT NOT NULL,
    `deleted` ENUM('false','true') NOT NULL DEFAULT 'false',
    `date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_plugin_server_key` (`identifier`, `server_uuid`, `key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
