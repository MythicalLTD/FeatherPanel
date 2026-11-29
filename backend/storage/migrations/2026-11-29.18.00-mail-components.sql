-- Reusable mail components referenced from templates with {component:slug}.
CREATE TABLE IF NOT EXISTS `featherpanel_mail_components` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`name` VARCHAR(255) NOT NULL,
	`slug` VARCHAR(64) NOT NULL,
	`description` VARCHAR(500) DEFAULT NULL,
	`body` MEDIUMTEXT NOT NULL,
	`blocks` MEDIUMTEXT NOT NULL,
	`locked` ENUM('false', 'true') NOT NULL DEFAULT 'false',
	`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `mail_components_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
