-- Per-user server groups for the dashboard, stored on the panel so they follow the account
-- across devices. Groups only organise the list; they never change server access. Safe to re-run.
CREATE TABLE IF NOT EXISTS `featherpanel_user_server_groups` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`user_id` INT(11) NOT NULL,
	`name` VARCHAR(100) NOT NULL,
	`color` VARCHAR(32) NULL DEFAULT NULL,
	`sort_order` INT(11) NOT NULL DEFAULT 0,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `user_server_groups_user_sort_index` (`user_id`, `sort_order`),
	CONSTRAINT `user_server_groups_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `featherpanel_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_user_server_group_items` (
	`group_id` INT(11) NOT NULL,
	`server_id` INT(11) NOT NULL,
	`sort_order` INT(11) NOT NULL DEFAULT 0,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	UNIQUE KEY `user_server_group_items_unique` (`group_id`, `server_id`),
	KEY `user_server_group_items_server_index` (`server_id`),
	CONSTRAINT `user_server_group_items_group_id_foreign` FOREIGN KEY (`group_id`) REFERENCES `featherpanel_user_server_groups` (`id`) ON DELETE CASCADE,
	CONSTRAINT `user_server_group_items_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
