-- Private networks (FeatherProxy): an encrypted WireGuard mesh between game nodes, with private
-- Docker networks, internal DNS and L4 proxies on top. The panel is the source of truth and
-- pushes the resulting topology to every node's FeatherProxy agent (through FeatherWings).
-- Nothing changes for any server until an admin enables FeatherProxy on a node.
-- Every statement is guarded so the file is safe to re-run.

CREATE TABLE IF NOT EXISTS `featherpanel_node_mesh_keys` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`node_id` INT(11) NOT NULL,
	`enabled` TINYINT(1) NOT NULL DEFAULT 1,
	`public_key` VARCHAR(64) NULL DEFAULT NULL COMMENT 'WireGuard public key reported by the agent',
	`endpoint` VARCHAR(255) NULL DEFAULT NULL COMMENT 'host:port of the WireGuard listener; empty when behind NAT',
	`mesh_ip` VARCHAR(45) NOT NULL,
	`relay` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Willing to forward traffic for peers that cannot connect directly',
	`via_node_id` INT(11) NULL DEFAULT NULL COMMENT 'Relay node used to reach this node',
	`keepalive` INT(11) NOT NULL DEFAULT 0,
	`agent_version` VARCHAR(64) NULL DEFAULT NULL,
	`applied_revision` BIGINT NOT NULL DEFAULT 0,
	`last_seen_at` TIMESTAMP NULL DEFAULT NULL,
	`last_error` VARCHAR(500) NULL DEFAULT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `node_mesh_keys_node_unique` (`node_id`),
	UNIQUE KEY `node_mesh_keys_mesh_ip_unique` (`mesh_ip`),
	KEY `node_mesh_keys_via_index` (`via_node_id`),
	CONSTRAINT `node_mesh_keys_node_id_foreign` FOREIGN KEY (`node_id`) REFERENCES `featherpanel_nodes` (`id`) ON DELETE CASCADE,
	CONSTRAINT `node_mesh_keys_via_node_id_foreign` FOREIGN KEY (`via_node_id`) REFERENCES `featherpanel_nodes` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_private_networks` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`uuid` CHAR(36) NOT NULL,
	`slug` VARCHAR(63) NOT NULL COMMENT 'DNS label: <alias>.<slug>.internal',
	`name` VARCHAR(100) NOT NULL,
	`description` VARCHAR(500) NULL DEFAULT NULL,
	`subnet` VARCHAR(43) NOT NULL,
	`slice_prefix` TINYINT(3) UNSIGNED NOT NULL DEFAULT 24 COMMENT 'Prefix length of the part of the subnet each node hands out',
	`policy` ENUM('allow','deny') NOT NULL DEFAULT 'allow',
	`rules` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '[]' CHECK (json_valid(`rules`)),
	`owner_id` INT(11) NULL DEFAULT NULL COMMENT 'NULL = managed by admins',
	`team_id` INT(11) NULL DEFAULT NULL,
	`user_joinable` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Admin networks: server owners may attach their servers',
	`spell_configuration_ids` TEXT NULL DEFAULT NULL COMMENT 'Servers matching these spell configurations join automatically',
	`auto_alias` VARCHAR(63) NULL DEFAULT NULL COMMENT 'Alias template for automatic members: {short}, {spell}, {name}',
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `private_networks_uuid_unique` (`uuid`),
	UNIQUE KEY `private_networks_slug_unique` (`slug`),
	UNIQUE KEY `private_networks_subnet_unique` (`subnet`),
	KEY `private_networks_owner_index` (`owner_id`),
	KEY `private_networks_team_index` (`team_id`),
	CONSTRAINT `private_networks_owner_id_foreign` FOREIGN KEY (`owner_id`) REFERENCES `featherpanel_users` (`id`) ON DELETE CASCADE,
	CONSTRAINT `private_networks_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `featherpanel_teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_private_network_slices` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`network_id` INT(11) NOT NULL,
	`node_id` INT(11) NOT NULL,
	`slice` VARCHAR(43) NOT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `private_network_slices_network_node_unique` (`network_id`, `node_id`),
	UNIQUE KEY `private_network_slices_network_slice_unique` (`network_id`, `slice`),
	KEY `private_network_slices_node_index` (`node_id`),
	CONSTRAINT `private_network_slices_network_id_foreign` FOREIGN KEY (`network_id`) REFERENCES `featherpanel_private_networks` (`id`) ON DELETE CASCADE,
	CONSTRAINT `private_network_slices_node_id_foreign` FOREIGN KEY (`node_id`) REFERENCES `featherpanel_nodes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_private_network_servers` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`network_id` INT(11) NOT NULL,
	`server_id` INT(11) NOT NULL,
	`alias` VARCHAR(63) NULL DEFAULT NULL,
	`ip` VARCHAR(45) NOT NULL,
	`automatic` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Joined through a spell configuration',
	`added_by` INT(11) NULL DEFAULT NULL,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `private_network_servers_unique` (`network_id`, `server_id`),
	UNIQUE KEY `private_network_servers_ip_unique` (`network_id`, `ip`),
	UNIQUE KEY `private_network_servers_alias_unique` (`network_id`, `alias`),
	KEY `private_network_servers_server_index` (`server_id`),
	CONSTRAINT `private_network_servers_network_id_foreign` FOREIGN KEY (`network_id`) REFERENCES `featherpanel_private_networks` (`id`) ON DELETE CASCADE,
	CONSTRAINT `private_network_servers_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE,
	CONSTRAINT `private_network_servers_added_by_foreign` FOREIGN KEY (`added_by`) REFERENCES `featherpanel_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `featherpanel_private_network_proxies` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`uuid` CHAR(36) NOT NULL,
	`node_id` INT(11) NOT NULL,
	`protocol` ENUM('tcp','udp') NOT NULL DEFAULT 'tcp',
	`listen_ip` VARCHAR(45) NOT NULL DEFAULT '0.0.0.0',
	`listen_port` INT(11) NOT NULL,
	`network_id` INT(11) NOT NULL,
	`server_id` INT(11) NOT NULL,
	`target_port` INT(11) NOT NULL,
	`proxy_protocol` TINYINT(1) NOT NULL DEFAULT 0,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `private_network_proxies_uuid_unique` (`uuid`),
	UNIQUE KEY `private_network_proxies_listen_unique` (`node_id`, `protocol`, `listen_ip`, `listen_port`),
	KEY `private_network_proxies_target_index` (`network_id`, `server_id`),
	CONSTRAINT `private_network_proxies_node_id_foreign` FOREIGN KEY (`node_id`) REFERENCES `featherpanel_nodes` (`id`) ON DELETE CASCADE,
	CONSTRAINT `private_network_proxies_network_id_foreign` FOREIGN KEY (`network_id`) REFERENCES `featherpanel_private_networks` (`id`) ON DELETE CASCADE,
	CONSTRAINT `private_network_proxies_server_id_foreign` FOREIGN KEY (`server_id`) REFERENCES `featherpanel_servers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- One row: the revision of the topology document. Agents refuse anything older than what they
-- applied, so it only ever goes up.
CREATE TABLE IF NOT EXISTS `featherpanel_featherproxy_state` (
	`id` TINYINT(1) NOT NULL,
	`revision` BIGINT NOT NULL DEFAULT 0,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `featherpanel_featherproxy_state` (`id`, `revision`) VALUES (1, 0);
