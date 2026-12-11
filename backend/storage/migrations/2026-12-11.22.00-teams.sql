-- Teams: groups of users that share servers with role based permissions.
-- Personal server ownership (featherpanel_servers.owner_id) and subusers are not changed;
-- a team only adds access on top of them. Every statement is guarded so the file is safe to re-run.

CREATE TABLE IF NOT EXISTS `featherpanel_teams` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`uuid` CHAR(36) NOT NULL,
	`name` VARCHAR(64) NOT NULL,
	`description` VARCHAR(500) NULL DEFAULT NULL,
	`owner_id` INT(11) NOT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `teams_uuid_unique` (`uuid`),
	KEY `teams_owner_id_index` (`owner_id`),
	CONSTRAINT `teams_owner_id_foreign` FOREIGN KEY (`owner_id`) REFERENCES `featherpanel_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_team_roles` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`team_id` INT(11) NOT NULL,
	`name` VARCHAR(64) NOT NULL,
	`permissions` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '[]' CHECK (json_valid(`permissions`)),
	`priority` INT(11) NOT NULL DEFAULT 0 COMMENT 'Higher number = higher rank in the team hierarchy',
	`is_default` TINYINT(1) NOT NULL DEFAULT 0,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `team_roles_team_id_index` (`team_id`),
	CONSTRAINT `team_roles_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `featherpanel_teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_team_members` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`team_id` INT(11) NOT NULL,
	`user_id` INT(11) NOT NULL,
	`role_id` INT(11) NULL DEFAULT NULL,
	`custom_permissions` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL CHECK (`custom_permissions` IS NULL OR json_valid(`custom_permissions`)),
	`status` ENUM('active','invited') NOT NULL DEFAULT 'invited',
	`invited_by` INT(11) NULL DEFAULT NULL,
	`joined_at` TIMESTAMP NULL DEFAULT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `team_members_team_user_unique` (`team_id`, `user_id`),
	KEY `team_members_user_status_index` (`user_id`, `status`),
	KEY `team_members_role_id_index` (`role_id`),
	CONSTRAINT `team_members_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `featherpanel_teams` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_members_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `featherpanel_users` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_members_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `featherpanel_team_roles` (`id`) ON DELETE SET NULL,
	CONSTRAINT `team_members_invited_by_foreign` FOREIGN KEY (`invited_by`) REFERENCES `featherpanel_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_team_servers` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`team_id` INT(11) NOT NULL,
	`server_id` INT(11) NOT NULL,
	`added_by` INT(11) NULL DEFAULT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `team_servers_team_server_unique` (`team_id`, `server_id`),
	KEY `team_servers_server_id_index` (`server_id`),
	CONSTRAINT `team_servers_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `featherpanel_teams` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_servers_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_servers_added_by_foreign` FOREIGN KEY (`added_by`) REFERENCES `featherpanel_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_team_activities` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`team_id` INT(11) NOT NULL,
	`user_id` INT(11) NULL DEFAULT NULL,
	`event` VARCHAR(64) NOT NULL,
	`metadata` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL CHECK (`metadata` IS NULL OR json_valid(`metadata`)),
	`ip_address` VARCHAR(45) NULL DEFAULT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `team_activities_team_created_index` (`team_id`, `created_at`),
	CONSTRAINT `team_activities_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `featherpanel_teams` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_activities_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `featherpanel_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
