-- FeatherNest nodes: database hosts that provision one isolated container per
-- server database instead of a schema on a shared server.
-- For these hosts database_host/database_port point at the agent API and
-- database_username/database_password hold the agent token id and token.
ALTER TABLE `featherpanel_databases`
    MODIFY COLUMN `database_type` ENUM ('mysql', 'postgresql', 'mariadb', 'mongodb', 'redis', 'clickhouse', 'feathernest') NOT NULL DEFAULT 'mysql',
    ADD COLUMN `feathernest_settings` TEXT NULL DEFAULT NULL AFTER `database_subdomain`;

-- Per-database connection details for instances on a FeatherNest node. When
-- nest_instance_id is NULL the row is a classic database on a shared host.
ALTER TABLE `featherpanel_server_databases`
    ADD COLUMN `nest_instance_id` VARCHAR(64) NULL DEFAULT NULL AFTER `max_connections`,
    ADD COLUMN `nest_engine` VARCHAR(16) NULL DEFAULT NULL AFTER `nest_instance_id`,
    ADD COLUMN `nest_host` VARCHAR(255) NULL DEFAULT NULL AFTER `nest_engine`,
    ADD COLUMN `nest_port` INT (11) NULL DEFAULT NULL AFTER `nest_host`,
    ADD COLUMN `nest_exposure` VARCHAR(16) NULL DEFAULT NULL AFTER `nest_port`,
    ADD COLUMN `nest_limits` TEXT NULL DEFAULT NULL AFTER `nest_exposure`,
    ADD UNIQUE KEY `server_databases_nest_instance_id_unique` (`nest_instance_id`);
