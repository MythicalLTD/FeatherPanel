-- Host devices that can be passed through to server containers.
CREATE TABLE IF NOT EXISTS `featherpanel_devices` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`uuid` CHAR(36) NOT NULL,
	`name` VARCHAR(191) NOT NULL,
	`description` TEXT NULL DEFAULT NULL,
	`host_path` VARCHAR(255) NOT NULL,
	`container_path` VARCHAR(255) NOT NULL,
	`permissions` VARCHAR(3) NOT NULL DEFAULT 'rwm',
	`user_attachable` TINYINT(1) NOT NULL DEFAULT 0,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `devices_uuid_unique` (`uuid`),
	UNIQUE KEY `devices_name_unique` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_device_nodes` (
	`device_id` INT(11) NOT NULL,
	`node_id` INT(11) NOT NULL,
	PRIMARY KEY (`device_id`, `node_id`),
	KEY `device_nodes_node_index` (`node_id`),
	CONSTRAINT `device_nodes_device_id_foreign` FOREIGN KEY (`device_id`) REFERENCES `featherpanel_devices` (`id`) ON DELETE CASCADE,
	CONSTRAINT `device_nodes_node_id_foreign` FOREIGN KEY (`node_id`) REFERENCES `featherpanel_nodes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_server_devices` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`server_id` INT(11) NOT NULL,
	`device_id` INT(11) NOT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `server_devices_server_device_unique` (`server_id`, `device_id`),
	KEY `server_devices_device_index` (`device_id`),
	CONSTRAINT `server_devices_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE,
	CONSTRAINT `server_devices_device_id_foreign` FOREIGN KEY (`device_id`) REFERENCES `featherpanel_devices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
