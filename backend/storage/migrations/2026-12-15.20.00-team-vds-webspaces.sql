-- Teams share VDS and WebSpaces too, next to game servers (featherpanel_team_servers).
-- Ownership and the VDS / WebSpace subusers are not changed; a team only adds access on top of them.
-- Every statement is guarded so the file is safe to re-run.

CREATE TABLE IF NOT EXISTS `featherpanel_team_vm_instances` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`team_id` INT(11) NOT NULL,
	`vm_instance_id` INT(11) NOT NULL,
	`added_by` INT(11) NULL DEFAULT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `team_vm_instances_team_vm_unique` (`team_id`, `vm_instance_id`),
	KEY `team_vm_instances_vm_instance_id_index` (`vm_instance_id`),
	CONSTRAINT `team_vm_instances_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `featherpanel_teams` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_vm_instances_vm_instance_id_foreign` FOREIGN KEY (`vm_instance_id`) REFERENCES `featherpanel_vm_instances` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_vm_instances_added_by_foreign` FOREIGN KEY (`added_by`) REFERENCES `featherpanel_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_team_webspaces` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`team_id` INT(11) NOT NULL,
	`webspace_id` INT(11) NOT NULL,
	`added_by` INT(11) NULL DEFAULT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `team_webspaces_team_webspace_unique` (`team_id`, `webspace_id`),
	KEY `team_webspaces_webspace_id_index` (`webspace_id`),
	CONSTRAINT `team_webspaces_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `featherpanel_teams` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_webspaces_webspace_id_foreign` FOREIGN KEY (`webspace_id`) REFERENCES `featherpanel_webspaces` (`id`) ON DELETE CASCADE,
	CONSTRAINT `team_webspaces_added_by_foreign` FOREIGN KEY (`added_by`) REFERENCES `featherpanel_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
