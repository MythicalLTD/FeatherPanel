-- OAuth / OIDC claim to panel role mapping rules. A rule matches when the claim at claim_key
-- (dot paths and array claims supported) equals claim_value; the highest priority enabled rule wins.
-- Users that log in without a matching rule keep their current role, so nothing changes until an
-- admin adds a rule. Safe to re-run.
CREATE TABLE IF NOT EXISTS `featherpanel_oauth_role_mappings` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`provider` VARCHAR(191) NOT NULL DEFAULT '*' COMMENT '* = any provider, oidc:<uuid>, google or github',
	`claim_key` VARCHAR(191) NOT NULL,
	`claim_value` VARCHAR(255) NOT NULL,
	`role_id` INT(11) NOT NULL,
	`priority` INT(11) NOT NULL DEFAULT 0 COMMENT 'Higher number wins when several rules match',
	`sync_on_login` TINYINT(1) NOT NULL DEFAULT 0,
	`enabled` TINYINT(1) NOT NULL DEFAULT 1,
	`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `oauth_role_mappings_provider_index` (`provider`, `enabled`, `priority`),
	KEY `oauth_role_mappings_role_id_index` (`role_id`),
	CONSTRAINT `oauth_role_mappings_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `featherpanel_roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
