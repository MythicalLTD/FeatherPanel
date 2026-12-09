<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

/**
 * Permission Nodes Constants
 * Auto-generated from permission_nodes.fpperm.
 */

/**
 * ⚠️  WARNING: Do not modify this file manually!
 * This file is auto-generated from permission_nodes.fpperm
 * Use 'php App permissionExport' to regenerate this file
 * Manual modifications will be overwritten on next generation.
 */

namespace App;

class Permissions
{
    // Admin Root Permissions
    /** Full access to everything */
    public const ADMIN_ROOT = 'admin.root';

    // Admin Dashboard View Permissions
    /** Access to view the admin dashboard */
    public const ADMIN_DASHBOARD_VIEW = 'admin.dashboard.view';

    // Admin Users Permissions
    /** View the users */
    public const ADMIN_USERS_VIEW = 'admin.users.list';
    /** Create new users */
    public const ADMIN_USERS_CREATE = 'admin.users.create';
    /** Edit existing users */
    public const ADMIN_USERS_EDIT = 'admin.users.edit';
    /** Delete users */
    public const ADMIN_USERS_DELETE = 'admin.users.delete';
    /** Impersonate another user and act as them (full audit log) */
    public const ADMIN_USERS_IMPERSONATE = 'admin.users.impersonate';

    // Admin Banned IPs Permissions
    /** View banned panel IPs */
    public const ADMIN_BLOCKED_IPS_VIEW = 'admin.blocked_ips.view';
    /** Ban IPs from panel registration */
    public const ADMIN_BLOCKED_IPS_CREATE = 'admin.blocked_ips.create';
    /** Remove panel IP bans */
    public const ADMIN_BLOCKED_IPS_DELETE = 'admin.blocked_ips.delete';

    // Admin Locations Permissions
    /** View locations */
    public const ADMIN_LOCATIONS_VIEW = 'admin.locations.view';
    /** Create new locations */
    public const ADMIN_LOCATIONS_CREATE = 'admin.locations.create';
    /** Edit existing locations */
    public const ADMIN_LOCATIONS_EDIT = 'admin.locations.edit';
    /** Delete locations */
    public const ADMIN_LOCATIONS_DELETE = 'admin.locations.delete';

    // Admin Realms Permissions
    /** View realms */
    public const ADMIN_REALMS_VIEW = 'admin.realms.view';
    /** Create new realms */
    public const ADMIN_REALMS_CREATE = 'admin.realms.create';
    /** Edit existing realms */
    public const ADMIN_REALMS_EDIT = 'admin.realms.edit';
    /** Delete realms */
    public const ADMIN_REALMS_DELETE = 'admin.realms.delete';

    // Admin Spells Permissions
    /** View spells */
    public const ADMIN_SPELLS_VIEW = 'admin.spells.view';
    /** Create new spells */
    public const ADMIN_SPELLS_CREATE = 'admin.spells.create';
    /** Edit existing spells */
    public const ADMIN_SPELLS_EDIT = 'admin.spells.edit';
    /** Delete spells */
    public const ADMIN_SPELLS_DELETE = 'admin.spells.delete';

    // Admin Nodes Permissions
    /** View Wings/game nodes */
    public const ADMIN_NODES_VIEW = 'admin.nodes.view';
    /** Create new Wings/game nodes */
    public const ADMIN_NODES_CREATE = 'admin.nodes.create';
    /** Edit existing Wings/game nodes */
    public const ADMIN_NODES_EDIT = 'admin.nodes.edit';
    /** Delete Wings/game nodes */
    public const ADMIN_NODES_DELETE = 'admin.nodes.delete';
    /** Configure Wings/game node visibility restrictions for users and roles */
    public const ADMIN_NODES_RESTRICT = 'admin.nodes.restrict';

    // Admin Web Nodes Permissions
    /** View web hosting nodes */
    public const ADMIN_WEB_NODES_VIEW = 'admin.web_nodes.view';
    /** Create web hosting nodes */
    public const ADMIN_WEB_NODES_CREATE = 'admin.web_nodes.create';
    /** Edit web hosting nodes (token, packages, self-update) */
    public const ADMIN_WEB_NODES_EDIT = 'admin.web_nodes.edit';
    /** Delete web hosting nodes */
    public const ADMIN_WEB_NODES_DELETE = 'admin.web_nodes.delete';
    /** Configure web hosting node visibility restrictions for users and roles */
    public const ADMIN_WEB_NODES_RESTRICT = 'admin.web_nodes.restrict';

    // Admin Roles Permissions
    /** View roles */
    public const ADMIN_ROLES_VIEW = 'admin.roles.view';
    /** Create new roles */
    public const ADMIN_ROLES_CREATE = 'admin.roles.create';
    /** Edit existing roles */
    public const ADMIN_ROLES_EDIT = 'admin.roles.edit';
    /** Delete roles */
    public const ADMIN_ROLES_DELETE = 'admin.roles.delete';

    // Admin Databases Permissions
    /** View databases */
    public const ADMIN_DATABASES_VIEW = 'admin.databases.view';
    /** Create new databases */
    public const ADMIN_DATABASES_CREATE = 'admin.databases.create';
    /** Edit existing databases */
    public const ADMIN_DATABASES_EDIT = 'admin.databases.edit';
    /** Delete databases */
    public const ADMIN_DATABASES_DELETE = 'admin.databases.delete';
    /** Manage database */
    public const ADMIN_DATABASES_MANAGE = 'admin.databases.manage';

    // Admin Role Permissions Permissions
    /** View role permissions */
    public const ADMIN_ROLES_PERMISSIONS_VIEW = 'admin.roles.permissions.view';
    /** Create new role permissions */
    public const ADMIN_ROLES_PERMISSIONS_CREATE = 'admin.roles.permissions.create';
    /** Edit existing role permissions */
    public const ADMIN_ROLES_PERMISSIONS_EDIT = 'admin.roles.permissions.edit';
    /** Delete role permissions */
    public const ADMIN_ROLES_PERMISSIONS_DELETE = 'admin.roles.permissions.delete';

    // Admin Settings Permissions
    /** View settings */
    public const ADMIN_SETTINGS_VIEW = 'admin.settings.view';
    /** Edit and manage settings */
    public const ADMIN_SETTINGS_EDIT = 'admin.settings.edit';

    // Admin Storage Sense Permissions
    /** View Storage Sense insights and cleanup candidates */
    public const ADMIN_STORAGE_SENSE_VIEW = 'admin.storage_sense.view';
    /** Run Storage Sense cleanup actions */
    public const ADMIN_STORAGE_SENSE_MANAGE = 'admin.storage_sense.manage';

    // Admin Allocations Permissions
    /** View allocations */
    public const ADMIN_ALLOCATIONS_VIEW = 'admin.allocations.view';
    /** Create new allocations */
    public const ADMIN_ALLOCATIONS_CREATE = 'admin.allocations.create';
    /** Edit existing allocations */
    public const ADMIN_ALLOCATIONS_EDIT = 'admin.allocations.edit';
    /** Delete allocations */
    public const ADMIN_ALLOCATIONS_DELETE = 'admin.allocations.delete';

    // Admin Servers Permissions
    /** View all servers */
    public const ADMIN_SERVERS_VIEW = 'admin.servers.view';
    /** Create new servers */
    public const ADMIN_SERVERS_CREATE = 'admin.servers.create';
    /** Edit existing servers */
    public const ADMIN_SERVERS_EDIT = 'admin.servers.edit';
    /** Delete servers */
    public const ADMIN_SERVERS_DELETE = 'admin.servers.delete';
    /** Install servers */
    public const ADMIN_SERVERS_INSTALL = 'admin.servers.install';
    /** Reinstall servers */
    public const ADMIN_SERVERS_REINSTALL = 'admin.servers.reinstall';
    /** Suspend servers */
    public const ADMIN_SERVERS_SUSPEND = 'admin.servers.suspend';
    /** Unsuspend servers */
    public const ADMIN_SERVERS_UNSUSPEND = 'admin.servers.unsuspend';

    // Admin Email Templates Permissions
    /** View email templates */
    public const ADMIN_TEMPLATE_EMAIL_VIEW = 'admin.email.templates.view';
    /** Create new email templates */
    public const ADMIN_TEMPLATE_EMAIL_CREATE = 'admin.email.templates.create';
    /** Edit existing email templates */
    public const ADMIN_TEMPLATE_EMAIL_EDIT = 'admin.email.templates.edit';
    /** Delete email templates */
    public const ADMIN_TEMPLATE_EMAIL_DELETE = 'admin.email.templates.delete';

    // Admin Images Permissions
    /** View images */
    public const ADMIN_IMAGES_VIEW = 'admin.images.view';
    /** Create new images */
    public const ADMIN_IMAGES_CREATE = 'admin.images.create';
    /** Edit existing images */
    public const ADMIN_IMAGES_EDIT = 'admin.images.edit';
    /** Delete images */
    public const ADMIN_IMAGES_DELETE = 'admin.images.delete';

    // Admin Redirect Links Permissions
    /** View redirect links */
    public const ADMIN_REDIRECT_LINKS_VIEW = 'admin.redirect_links.view';
    /** Create new redirect links */
    public const ADMIN_REDIRECT_LINKS_CREATE = 'admin.redirect_links.create';
    /** Edit existing redirect links */
    public const ADMIN_REDIRECT_LINKS_EDIT = 'admin.redirect_links.edit';
    /** Delete redirect links */
    public const ADMIN_REDIRECT_LINKS_DELETE = 'admin.redirect_links.delete';

    // Admin Plugins Permissions
    /** View plugins */
    public const ADMIN_PLUGINS_VIEW = 'admin.plugins.view';
    /** Install plugins */
    public const ADMIN_PLUGINS_INSTALL = 'admin.plugins.install';
    /** Uninstall plugins */
    public const ADMIN_PLUGINS_UNINSTALL = 'admin.plugins.uninstall';
    /** Manage plugins */
    public const ADMIN_PLUGINS_MANAGE = 'admin.plugins.manage';

    // Admin Statistics Permissions
    /** View statistics */
    public const ADMIN_STATISTICS_VIEW = 'admin.statistics.view';

    // Admin Subdomains Permissions
    /** View subdomains */
    public const ADMIN_SUBDOMAINS_VIEW = 'admin.subdomains.view';
    /** Create new subdomains */
    public const ADMIN_SUBDOMAINS_CREATE = 'admin.subdomains.create';
    /** Edit subdomains */
    public const ADMIN_SUBDOMAINS_EDIT = 'admin.subdomains.edit';
    /** Delete subdomains */
    public const ADMIN_SUBDOMAINS_DELETE = 'admin.subdomains.delete';

    // Admin FeatherZeroTrust Permissions
    /** View FeatherZeroTrust scanner */
    public const ADMIN_FEATHERZEROTRUST_VIEW = 'admin.featherzerotrust.view';
    /** Run scans with FeatherZeroTrust */
    public const ADMIN_FEATHERZEROTRUST_SCAN = 'admin.featherzerotrust.scan';
    /** Configure FeatherZeroTrust settings */
    public const ADMIN_FEATHERZEROTRUST_CONFIGURE = 'admin.featherzerotrust.configure';
    /** Manage FeatherZeroTrust */
    public const ADMIN_FEATHERZEROTRUST_MANAGE = 'admin.featherzerotrust.manage';

    // Admin Notifications Permissions
    /** View notifications */
    public const ADMIN_NOTIFICATIONS_VIEW = 'admin.notifications.view';
    /** Create new notifications */
    public const ADMIN_NOTIFICATIONS_CREATE = 'admin.notifications.create';
    /** Edit existing notifications */
    public const ADMIN_NOTIFICATIONS_EDIT = 'admin.notifications.edit';
    /** Delete notifications */
    public const ADMIN_NOTIFICATIONS_DELETE = 'admin.notifications.delete';

    // Admin Database Snapshots Permissions
    /** View database snapshots */
    public const ADMIN_BACKUPS_VIEW = 'admin.backups.view';
    /** Create database snapshots */
    public const ADMIN_BACKUPS_CREATE = 'admin.backups.create';
    /** Delete database snapshots */
    public const ADMIN_BACKUPS_DELETE = 'admin.backups.delete';
    /** Restore database from snapshot */
    public const ADMIN_BACKUPS_RESTORE = 'admin.backups.restore';
    /** Download database snapshots */
    public const ADMIN_BACKUPS_DOWNLOAD = 'admin.backups.download';

    // Admin Backup Schedules Permissions
    /** View server backup schedules */
    public const ADMIN_BACKUP_SCHEDULES_VIEW = 'admin.backup_schedules.view';
    /** Create server backup schedules */
    public const ADMIN_BACKUP_SCHEDULES_CREATE = 'admin.backup_schedules.create';
    /** Edit server backup schedules */
    public const ADMIN_BACKUP_SCHEDULES_EDIT = 'admin.backup_schedules.edit';
    /** Delete server backup schedules */
    public const ADMIN_BACKUP_SCHEDULES_DELETE = 'admin.backup_schedules.delete';
    /** Manually run server backup schedules */
    public const ADMIN_BACKUP_SCHEDULES_RUN = 'admin.backup_schedules.run';

    // Admin Knowledgebase Categories Permissions
    /** View knowledgebase categories */
    public const ADMIN_KNOWLEDGEBASE_CATEGORIES_VIEW = 'admin.knowledgebase.categories.view';
    /** Create new knowledgebase categories */
    public const ADMIN_KNOWLEDGEBASE_CATEGORIES_CREATE = 'admin.knowledgebase.categories.create';
    /** Edit existing knowledgebase categories */
    public const ADMIN_KNOWLEDGEBASE_CATEGORIES_EDIT = 'admin.knowledgebase.categories.edit';
    /** Delete knowledgebase categories */
    public const ADMIN_KNOWLEDGEBASE_CATEGORIES_DELETE = 'admin.knowledgebase.categories.delete';

    // Admin Knowledgebase Articles Permissions
    /** View knowledgebase articles */
    public const ADMIN_KNOWLEDGEBASE_ARTICLES_VIEW = 'admin.knowledgebase.articles.view';
    /** Create new knowledgebase articles */
    public const ADMIN_KNOWLEDGEBASE_ARTICLES_CREATE = 'admin.knowledgebase.articles.create';
    /** Edit existing knowledgebase articles */
    public const ADMIN_KNOWLEDGEBASE_ARTICLES_EDIT = 'admin.knowledgebase.articles.edit';
    /** Delete knowledgebase articles */
    public const ADMIN_KNOWLEDGEBASE_ARTICLES_DELETE = 'admin.knowledgebase.articles.delete';

    // Admin API Permissions
    /** Bypass API rate limits and restrictions */
    public const ADMIN_API_BYPASS_RESTRICTIONS = 'admin.api.bypass_restrictions';

    // User API Permissions
    /** Create personal API keys even when user API key creation is disabled panel-wide */
    public const USER_API_KEYS_CREATE = 'user.api_keys.create';

    // User Servers Permissions
    /** Use servers without a panel subdomain when subdomain is required panel-wide */
    public const USER_SERVERS_BYPASS_SUBDOMAIN_REQUIREMENT = 'user.servers.bypass_subdomain_requirement';

    // Admin Tickets Permissions
    /** View support tickets */
    public const ADMIN_TICKETS_VIEW = 'admin.tickets.view';
    /** Create support tickets */
    public const ADMIN_TICKETS_CREATE = 'admin.tickets.create';
    /** Edit support tickets */
    public const ADMIN_TICKETS_EDIT = 'admin.tickets.edit';
    /** Delete support tickets */
    public const ADMIN_TICKETS_DELETE = 'admin.tickets.delete';
    /** Manage all aspects of support tickets */
    public const ADMIN_TICKETS_MANAGE = 'admin.tickets.manage';

    // Admin Ticket Categories Permissions
    /** View ticket categories */
    public const ADMIN_TICKET_CATEGORIES_VIEW = 'admin.ticket_categories.view';
    /** Create ticket categories */
    public const ADMIN_TICKET_CATEGORIES_CREATE = 'admin.ticket_categories.create';
    /** Edit ticket categories */
    public const ADMIN_TICKET_CATEGORIES_EDIT = 'admin.ticket_categories.edit';
    /** Delete ticket categories */
    public const ADMIN_TICKET_CATEGORIES_DELETE = 'admin.ticket_categories.delete';

    // Admin Ticket Priorities Permissions
    /** View ticket priorities */
    public const ADMIN_TICKET_PRIORITIES_VIEW = 'admin.ticket_priorities.view';
    /** Create ticket priorities */
    public const ADMIN_TICKET_PRIORITIES_CREATE = 'admin.ticket_priorities.create';
    /** Edit ticket priorities */
    public const ADMIN_TICKET_PRIORITIES_EDIT = 'admin.ticket_priorities.edit';
    /** Delete ticket priorities */
    public const ADMIN_TICKET_PRIORITIES_DELETE = 'admin.ticket_priorities.delete';

    // Admin Ticket Statuses Permissions
    /** View ticket statuses */
    public const ADMIN_TICKET_STATUSES_VIEW = 'admin.ticket_statuses.view';
    /** Create ticket statuses */
    public const ADMIN_TICKET_STATUSES_CREATE = 'admin.ticket_statuses.create';
    /** Edit ticket statuses */
    public const ADMIN_TICKET_STATUSES_EDIT = 'admin.ticket_statuses.edit';
    /** Delete ticket statuses */
    public const ADMIN_TICKET_STATUSES_DELETE = 'admin.ticket_statuses.delete';

    // Admin Ticket Attachments Permissions
    /** View ticket attachments */
    public const ADMIN_TICKET_ATTACHMENTS_VIEW = 'admin.ticket_attachments.view';
    /** Manage ticket attachments */
    public const ADMIN_TICKET_ATTACHMENTS_MANAGE = 'admin.ticket_attachments.manage';

    // Admin Ticket Messages Permissions
    /** View ticket messages */
    public const ADMIN_TICKET_MESSAGES_VIEW = 'admin.ticket_messages.view';
    /** Manage ticket messages */
    public const ADMIN_TICKET_MESSAGES_MANAGE = 'admin.ticket_messages.manage';

    // Admin VM Nodes Permissions
    /** View VDS/Proxmox nodes */
    public const ADMIN_VM_NODES_VIEW = 'admin.vm_nodes.view';
    /** Create VDS/Proxmox nodes */
    public const ADMIN_VM_NODES_CREATE = 'admin.vm_nodes.create';
    /** Edit VDS/Proxmox nodes (storage, firewall, ISOs, templates) */
    public const ADMIN_VM_NODES_EDIT = 'admin.vm_nodes.edit';
    /** Delete VDS/Proxmox nodes */
    public const ADMIN_VM_NODES_DELETE = 'admin.vm_nodes.delete';
    /** Configure VDS/Proxmox node visibility restrictions for users and roles */
    public const ADMIN_VM_NODES_RESTRICT = 'admin.vm_nodes.restrict';

    // Admin VM Instances Permissions
    /** View VM instances */
    public const ADMIN_VM_INSTANCES_VIEW = 'admin.vm_instances.view';
    /** Create VM instances */
    public const ADMIN_VM_INSTANCES_CREATE = 'admin.vm_instances.create';
    /** Edit existing VM instances */
    public const ADMIN_VM_INSTANCES_EDIT = 'admin.vm_instances.edit';
    /** Delete VM instances */
    public const ADMIN_VM_INSTANCES_DELETE = 'admin.vm_instances.delete';

    // Admin WebPlates Permissions
    /** View webplates */
    public const ADMIN_WEBPLATES_VIEW = 'admin.webplates.view';
    /** Create new webplates */
    public const ADMIN_WEBPLATES_CREATE = 'admin.webplates.create';
    /** Edit existing webplates */
    public const ADMIN_WEBPLATES_EDIT = 'admin.webplates.edit';
    /** Delete webplates */
    public const ADMIN_WEBPLATES_DELETE = 'admin.webplates.delete';

    // Admin WebSpaces Permissions
    /** View webspaces */
    public const ADMIN_WEBSPACES_VIEW = 'admin.webspaces.view';
    /** Create new webspaces */
    public const ADMIN_WEBSPACES_CREATE = 'admin.webspaces.create';
    /** Edit existing webspaces */
    public const ADMIN_WEBSPACES_EDIT = 'admin.webspaces.edit';
    /** Delete webspaces */
    public const ADMIN_WEBSPACES_DELETE = 'admin.webspaces.delete';

    // Admin Mail Hosts Permissions
    /** View mail hosts */
    public const ADMIN_MAIL_HOSTS_VIEW = 'admin.mail_hosts.view';
    /** Create mail hosts */
    public const ADMIN_MAIL_HOSTS_CREATE = 'admin.mail_hosts.create';
    /** Edit mail hosts */
    public const ADMIN_MAIL_HOSTS_EDIT = 'admin.mail_hosts.edit';
    /** Delete mail hosts */
    public const ADMIN_MAIL_HOSTS_DELETE = 'admin.mail_hosts.delete';

    // Admin DNS Hosts Permissions
    /** View DNS hosts */
    public const ADMIN_DNS_HOSTS_VIEW = 'admin.dns_hosts.view';
    /** Create DNS hosts */
    public const ADMIN_DNS_HOSTS_CREATE = 'admin.dns_hosts.create';
    /** Edit DNS hosts */
    public const ADMIN_DNS_HOSTS_EDIT = 'admin.dns_hosts.edit';
    /** Delete DNS hosts */
    public const ADMIN_DNS_HOSTS_DELETE = 'admin.dns_hosts.delete';

    // Admin Hosting Packages Permissions
    /** View hosting packages */
    public const ADMIN_HOSTING_PACKAGES_VIEW = 'admin.hosting_packages.view';
    /** Create hosting packages */
    public const ADMIN_HOSTING_PACKAGES_CREATE = 'admin.hosting_packages.create';
    /** Edit hosting packages */
    public const ADMIN_HOSTING_PACKAGES_EDIT = 'admin.hosting_packages.edit';
    /** Delete hosting packages */
    public const ADMIN_HOSTING_PACKAGES_DELETE = 'admin.hosting_packages.delete';

    // Admin AbuseIPDB Permissions
    /** View AbuseIPDB status and lookups */
    public const ADMIN_ABUSEIPDB_VIEW = 'admin.abuseipdb.view';
    /** Run AbuseIPDB scans and actions */
    public const ADMIN_ABUSEIPDB_MANAGE = 'admin.abuseipdb.manage';

    // Admin Audit Log Permissions
    /** View the admin audit log */
    public const ADMIN_AUDIT_LOG_VIEW = 'admin.audit_log.view';

    // Admin Wings Backups Permissions
    /** View Wings backups */
    public const ADMIN_WINGS_BACKUPS_VIEW = 'admin.wings_backups.view';
    /** Manage Wings backup settings */
    public const ADMIN_WINGS_BACKUPS_MANAGE = 'admin.wings_backups.manage';
    /** Run or trigger Wings backups */
    public const ADMIN_WINGS_BACKUPS_RUN = 'admin.wings_backups.run';

    // Admin Webhooks Permissions
    /** View admin webhooks and their delivery log */
    public const ADMIN_WEBHOOKS_VIEW = 'admin.webhooks.view';
    /** Create, edit, delete, test and redeliver admin webhooks */
    public const ADMIN_WEBHOOKS_MANAGE = 'admin.webhooks.manage';

    /**
     * Returns all permission nodes with metadata.
     */
    public static function getAll(): array
    {
        return [
            [
                'constant' => 'ADMIN_ROOT',
                'value' => self::ADMIN_ROOT,
                'category' => 'Admin Root',
                'description' => 'Full access to everything',
            ],
            [
                'constant' => 'ADMIN_DASHBOARD_VIEW',
                'value' => self::ADMIN_DASHBOARD_VIEW,
                'category' => 'Admin Dashboard View',
                'description' => 'Access to view the admin dashboard',
            ],
            [
                'constant' => 'ADMIN_USERS_VIEW',
                'value' => self::ADMIN_USERS_VIEW,
                'category' => 'Admin Users',
                'description' => 'View the users',
            ],
            [
                'constant' => 'ADMIN_USERS_CREATE',
                'value' => self::ADMIN_USERS_CREATE,
                'category' => 'Admin Users',
                'description' => 'Create new users',
            ],
            [
                'constant' => 'ADMIN_USERS_EDIT',
                'value' => self::ADMIN_USERS_EDIT,
                'category' => 'Admin Users',
                'description' => 'Edit existing users',
            ],
            [
                'constant' => 'ADMIN_USERS_DELETE',
                'value' => self::ADMIN_USERS_DELETE,
                'category' => 'Admin Users',
                'description' => 'Delete users',
            ],
            [
                'constant' => 'ADMIN_USERS_IMPERSONATE',
                'value' => self::ADMIN_USERS_IMPERSONATE,
                'category' => 'Admin Users',
                'description' => 'Impersonate another user and act as them (full audit log)',
            ],
            [
                'constant' => 'ADMIN_BLOCKED_IPS_VIEW',
                'value' => self::ADMIN_BLOCKED_IPS_VIEW,
                'category' => 'Admin Banned IPs',
                'description' => 'View banned panel IPs',
            ],
            [
                'constant' => 'ADMIN_BLOCKED_IPS_CREATE',
                'value' => self::ADMIN_BLOCKED_IPS_CREATE,
                'category' => 'Admin Banned IPs',
                'description' => 'Ban IPs from panel registration',
            ],
            [
                'constant' => 'ADMIN_BLOCKED_IPS_DELETE',
                'value' => self::ADMIN_BLOCKED_IPS_DELETE,
                'category' => 'Admin Banned IPs',
                'description' => 'Remove panel IP bans',
            ],
            [
                'constant' => 'ADMIN_LOCATIONS_VIEW',
                'value' => self::ADMIN_LOCATIONS_VIEW,
                'category' => 'Admin Locations',
                'description' => 'View locations',
            ],
            [
                'constant' => 'ADMIN_LOCATIONS_CREATE',
                'value' => self::ADMIN_LOCATIONS_CREATE,
                'category' => 'Admin Locations',
                'description' => 'Create new locations',
            ],
            [
                'constant' => 'ADMIN_LOCATIONS_EDIT',
                'value' => self::ADMIN_LOCATIONS_EDIT,
                'category' => 'Admin Locations',
                'description' => 'Edit existing locations',
            ],
            [
                'constant' => 'ADMIN_LOCATIONS_DELETE',
                'value' => self::ADMIN_LOCATIONS_DELETE,
                'category' => 'Admin Locations',
                'description' => 'Delete locations',
            ],
            [
                'constant' => 'ADMIN_REALMS_VIEW',
                'value' => self::ADMIN_REALMS_VIEW,
                'category' => 'Admin Realms',
                'description' => 'View realms',
            ],
            [
                'constant' => 'ADMIN_REALMS_CREATE',
                'value' => self::ADMIN_REALMS_CREATE,
                'category' => 'Admin Realms',
                'description' => 'Create new realms',
            ],
            [
                'constant' => 'ADMIN_REALMS_EDIT',
                'value' => self::ADMIN_REALMS_EDIT,
                'category' => 'Admin Realms',
                'description' => 'Edit existing realms',
            ],
            [
                'constant' => 'ADMIN_REALMS_DELETE',
                'value' => self::ADMIN_REALMS_DELETE,
                'category' => 'Admin Realms',
                'description' => 'Delete realms',
            ],
            [
                'constant' => 'ADMIN_SPELLS_VIEW',
                'value' => self::ADMIN_SPELLS_VIEW,
                'category' => 'Admin Spells',
                'description' => 'View spells',
            ],
            [
                'constant' => 'ADMIN_SPELLS_CREATE',
                'value' => self::ADMIN_SPELLS_CREATE,
                'category' => 'Admin Spells',
                'description' => 'Create new spells',
            ],
            [
                'constant' => 'ADMIN_SPELLS_EDIT',
                'value' => self::ADMIN_SPELLS_EDIT,
                'category' => 'Admin Spells',
                'description' => 'Edit existing spells',
            ],
            [
                'constant' => 'ADMIN_SPELLS_DELETE',
                'value' => self::ADMIN_SPELLS_DELETE,
                'category' => 'Admin Spells',
                'description' => 'Delete spells',
            ],
            [
                'constant' => 'ADMIN_NODES_VIEW',
                'value' => self::ADMIN_NODES_VIEW,
                'category' => 'Admin Nodes',
                'description' => 'View Wings/game nodes',
            ],
            [
                'constant' => 'ADMIN_NODES_CREATE',
                'value' => self::ADMIN_NODES_CREATE,
                'category' => 'Admin Nodes',
                'description' => 'Create new Wings/game nodes',
            ],
            [
                'constant' => 'ADMIN_NODES_EDIT',
                'value' => self::ADMIN_NODES_EDIT,
                'category' => 'Admin Nodes',
                'description' => 'Edit existing Wings/game nodes',
            ],
            [
                'constant' => 'ADMIN_NODES_DELETE',
                'value' => self::ADMIN_NODES_DELETE,
                'category' => 'Admin Nodes',
                'description' => 'Delete Wings/game nodes',
            ],
            [
                'constant' => 'ADMIN_WEB_NODES_VIEW',
                'value' => self::ADMIN_WEB_NODES_VIEW,
                'category' => 'Admin Web Nodes',
                'description' => 'View web hosting nodes',
            ],
            [
                'constant' => 'ADMIN_WEB_NODES_CREATE',
                'value' => self::ADMIN_WEB_NODES_CREATE,
                'category' => 'Admin Web Nodes',
                'description' => 'Create web hosting nodes',
            ],
            [
                'constant' => 'ADMIN_WEB_NODES_EDIT',
                'value' => self::ADMIN_WEB_NODES_EDIT,
                'category' => 'Admin Web Nodes',
                'description' => 'Edit web hosting nodes (token, packages, self-update)',
            ],
            [
                'constant' => 'ADMIN_WEB_NODES_DELETE',
                'value' => self::ADMIN_WEB_NODES_DELETE,
                'category' => 'Admin Web Nodes',
                'description' => 'Delete web hosting nodes',
            ],
            [
                'constant' => 'ADMIN_NODES_RESTRICT',
                'value' => self::ADMIN_NODES_RESTRICT,
                'category' => 'Admin Nodes',
                'description' => 'Configure Wings/game node visibility restrictions for users and roles',
            ],
            [
                'constant' => 'ADMIN_WEB_NODES_RESTRICT',
                'value' => self::ADMIN_WEB_NODES_RESTRICT,
                'category' => 'Admin Web Nodes',
                'description' => 'Configure web hosting node visibility restrictions for users and roles',
            ],
            [
                'constant' => 'ADMIN_VM_NODES_RESTRICT',
                'value' => self::ADMIN_VM_NODES_RESTRICT,
                'category' => 'Admin VM Nodes',
                'description' => 'Configure VDS/Proxmox node visibility restrictions for users and roles',
            ],
            [
                'constant' => 'ADMIN_ROLES_VIEW',
                'value' => self::ADMIN_ROLES_VIEW,
                'category' => 'Admin Roles',
                'description' => 'View roles',
            ],
            [
                'constant' => 'ADMIN_ROLES_CREATE',
                'value' => self::ADMIN_ROLES_CREATE,
                'category' => 'Admin Roles',
                'description' => 'Create new roles',
            ],
            [
                'constant' => 'ADMIN_ROLES_EDIT',
                'value' => self::ADMIN_ROLES_EDIT,
                'category' => 'Admin Roles',
                'description' => 'Edit existing roles',
            ],
            [
                'constant' => 'ADMIN_ROLES_DELETE',
                'value' => self::ADMIN_ROLES_DELETE,
                'category' => 'Admin Roles',
                'description' => 'Delete roles',
            ],
            [
                'constant' => 'ADMIN_DATABASES_VIEW',
                'value' => self::ADMIN_DATABASES_VIEW,
                'category' => 'Admin Databases',
                'description' => 'View databases',
            ],
            [
                'constant' => 'ADMIN_DATABASES_CREATE',
                'value' => self::ADMIN_DATABASES_CREATE,
                'category' => 'Admin Databases',
                'description' => 'Create new databases',
            ],
            [
                'constant' => 'ADMIN_DATABASES_EDIT',
                'value' => self::ADMIN_DATABASES_EDIT,
                'category' => 'Admin Databases',
                'description' => 'Edit existing databases',
            ],
            [
                'constant' => 'ADMIN_DATABASES_DELETE',
                'value' => self::ADMIN_DATABASES_DELETE,
                'category' => 'Admin Databases',
                'description' => 'Delete databases',
            ],
            [
                'constant' => 'ADMIN_ROLES_PERMISSIONS_VIEW',
                'value' => self::ADMIN_ROLES_PERMISSIONS_VIEW,
                'category' => 'Admin Role Permissions',
                'description' => 'View role permissions',
            ],
            [
                'constant' => 'ADMIN_ROLES_PERMISSIONS_CREATE',
                'value' => self::ADMIN_ROLES_PERMISSIONS_CREATE,
                'category' => 'Admin Role Permissions',
                'description' => 'Create new role permissions',
            ],
            [
                'constant' => 'ADMIN_ROLES_PERMISSIONS_EDIT',
                'value' => self::ADMIN_ROLES_PERMISSIONS_EDIT,
                'category' => 'Admin Role Permissions',
                'description' => 'Edit existing role permissions',
            ],
            [
                'constant' => 'ADMIN_ROLES_PERMISSIONS_DELETE',
                'value' => self::ADMIN_ROLES_PERMISSIONS_DELETE,
                'category' => 'Admin Role Permissions',
                'description' => 'Delete role permissions',
            ],
            [
                'constant' => 'ADMIN_SETTINGS_VIEW',
                'value' => self::ADMIN_SETTINGS_VIEW,
                'category' => 'Admin Settings',
                'description' => 'View settings',
            ],
            [
                'constant' => 'ADMIN_SETTINGS_EDIT',
                'value' => self::ADMIN_SETTINGS_EDIT,
                'category' => 'Admin Settings',
                'description' => 'Edit and manage settings',
            ],
            [
                'constant' => 'ADMIN_STORAGE_SENSE_VIEW',
                'value' => self::ADMIN_STORAGE_SENSE_VIEW,
                'category' => 'Admin Storage Sense',
                'description' => 'View Storage Sense insights and cleanup candidates',
            ],
            [
                'constant' => 'ADMIN_STORAGE_SENSE_MANAGE',
                'value' => self::ADMIN_STORAGE_SENSE_MANAGE,
                'category' => 'Admin Storage Sense',
                'description' => 'Run Storage Sense cleanup actions',
            ],
            [
                'constant' => 'ADMIN_ALLOCATIONS_VIEW',
                'value' => self::ADMIN_ALLOCATIONS_VIEW,
                'category' => 'Admin Allocations',
                'description' => 'View allocations',
            ],
            [
                'constant' => 'ADMIN_ALLOCATIONS_CREATE',
                'value' => self::ADMIN_ALLOCATIONS_CREATE,
                'category' => 'Admin Allocations',
                'description' => 'Create new allocations',
            ],
            [
                'constant' => 'ADMIN_ALLOCATIONS_EDIT',
                'value' => self::ADMIN_ALLOCATIONS_EDIT,
                'category' => 'Admin Allocations',
                'description' => 'Edit existing allocations',
            ],
            [
                'constant' => 'ADMIN_ALLOCATIONS_DELETE',
                'value' => self::ADMIN_ALLOCATIONS_DELETE,
                'category' => 'Admin Allocations',
                'description' => 'Delete allocations',
            ],
            [
                'constant' => 'ADMIN_SERVERS_VIEW',
                'value' => self::ADMIN_SERVERS_VIEW,
                'category' => 'Admin Servers',
                'description' => 'View all servers',
            ],
            [
                'constant' => 'ADMIN_SERVERS_CREATE',
                'value' => self::ADMIN_SERVERS_CREATE,
                'category' => 'Admin Servers',
                'description' => 'Create new servers',
            ],
            [
                'constant' => 'ADMIN_SERVERS_EDIT',
                'value' => self::ADMIN_SERVERS_EDIT,
                'category' => 'Admin Servers',
                'description' => 'Edit existing servers',
            ],
            [
                'constant' => 'ADMIN_SERVERS_DELETE',
                'value' => self::ADMIN_SERVERS_DELETE,
                'category' => 'Admin Servers',
                'description' => 'Delete servers',
            ],
            [
                'constant' => 'ADMIN_SERVERS_INSTALL',
                'value' => self::ADMIN_SERVERS_INSTALL,
                'category' => 'Admin Servers',
                'description' => 'Install servers',
            ],
            [
                'constant' => 'ADMIN_SERVERS_REINSTALL',
                'value' => self::ADMIN_SERVERS_REINSTALL,
                'category' => 'Admin Servers',
                'description' => 'Reinstall servers',
            ],
            [
                'constant' => 'ADMIN_SERVERS_SUSPEND',
                'value' => self::ADMIN_SERVERS_SUSPEND,
                'category' => 'Admin Servers',
                'description' => 'Suspend servers',
            ],
            [
                'constant' => 'ADMIN_SERVERS_UNSUSPEND',
                'value' => self::ADMIN_SERVERS_UNSUSPEND,
                'category' => 'Admin Servers',
                'description' => 'Unsuspend servers',
            ],
            [
                'constant' => 'ADMIN_TEMPLATE_EMAIL_VIEW',
                'value' => self::ADMIN_TEMPLATE_EMAIL_VIEW,
                'category' => 'Admin Email Templates',
                'description' => 'View email templates',
            ],
            [
                'constant' => 'ADMIN_TEMPLATE_EMAIL_CREATE',
                'value' => self::ADMIN_TEMPLATE_EMAIL_CREATE,
                'category' => 'Admin Email Templates',
                'description' => 'Create new email templates',
            ],
            [
                'constant' => 'ADMIN_TEMPLATE_EMAIL_EDIT',
                'value' => self::ADMIN_TEMPLATE_EMAIL_EDIT,
                'category' => 'Admin Email Templates',
                'description' => 'Edit existing email templates',
            ],
            [
                'constant' => 'ADMIN_TEMPLATE_EMAIL_DELETE',
                'value' => self::ADMIN_TEMPLATE_EMAIL_DELETE,
                'category' => 'Admin Email Templates',
                'description' => 'Delete email templates',
            ],
            [
                'constant' => 'ADMIN_IMAGES_VIEW',
                'value' => self::ADMIN_IMAGES_VIEW,
                'category' => 'Admin Images',
                'description' => 'View images',
            ],
            [
                'constant' => 'ADMIN_IMAGES_CREATE',
                'value' => self::ADMIN_IMAGES_CREATE,
                'category' => 'Admin Images',
                'description' => 'Create new images',
            ],
            [
                'constant' => 'ADMIN_IMAGES_EDIT',
                'value' => self::ADMIN_IMAGES_EDIT,
                'category' => 'Admin Images',
                'description' => 'Edit existing images',
            ],
            [
                'constant' => 'ADMIN_IMAGES_DELETE',
                'value' => self::ADMIN_IMAGES_DELETE,
                'category' => 'Admin Images',
                'description' => 'Delete images',
            ],
            [
                'constant' => 'ADMIN_REDIRECT_LINKS_VIEW',
                'value' => self::ADMIN_REDIRECT_LINKS_VIEW,
                'category' => 'Admin Redirect Links',
                'description' => 'View redirect links',
            ],
            [
                'constant' => 'ADMIN_REDIRECT_LINKS_CREATE',
                'value' => self::ADMIN_REDIRECT_LINKS_CREATE,
                'category' => 'Admin Redirect Links',
                'description' => 'Create new redirect links',
            ],
            [
                'constant' => 'ADMIN_REDIRECT_LINKS_EDIT',
                'value' => self::ADMIN_REDIRECT_LINKS_EDIT,
                'category' => 'Admin Redirect Links',
                'description' => 'Edit existing redirect links',
            ],
            [
                'constant' => 'ADMIN_REDIRECT_LINKS_DELETE',
                'value' => self::ADMIN_REDIRECT_LINKS_DELETE,
                'category' => 'Admin Redirect Links',
                'description' => 'Delete redirect links',
            ],
            [
                'constant' => 'ADMIN_PLUGINS_VIEW',
                'value' => self::ADMIN_PLUGINS_VIEW,
                'category' => 'Admin Plugins',
                'description' => 'View plugins',
            ],
            [
                'constant' => 'ADMIN_PLUGINS_INSTALL',
                'value' => self::ADMIN_PLUGINS_INSTALL,
                'category' => 'Admin Plugins',
                'description' => 'Install plugins',
            ],
            [
                'constant' => 'ADMIN_PLUGINS_UNINSTALL',
                'value' => self::ADMIN_PLUGINS_UNINSTALL,
                'category' => 'Admin Plugins',
                'description' => 'Uninstall plugins',
            ],
            [
                'constant' => 'ADMIN_PLUGINS_MANAGE',
                'value' => self::ADMIN_PLUGINS_MANAGE,
                'category' => 'Admin Plugins',
                'description' => 'Manage plugins',
            ],
            [
                'constant' => 'ADMIN_DATABASES_MANAGE',
                'value' => self::ADMIN_DATABASES_MANAGE,
                'category' => 'Admin Databases',
                'description' => 'Manage database',
            ],
            [
                'constant' => 'ADMIN_STATISTICS_VIEW',
                'value' => self::ADMIN_STATISTICS_VIEW,
                'category' => 'Admin Statistics',
                'description' => 'View statistics',
            ],
            [
                'constant' => 'ADMIN_SUBDOMAINS_VIEW',
                'value' => self::ADMIN_SUBDOMAINS_VIEW,
                'category' => 'Admin Subdomains',
                'description' => 'View subdomains',
            ],
            [
                'constant' => 'ADMIN_SUBDOMAINS_CREATE',
                'value' => self::ADMIN_SUBDOMAINS_CREATE,
                'category' => 'Admin Subdomains',
                'description' => 'Create new subdomains',
            ],
            [
                'constant' => 'ADMIN_SUBDOMAINS_EDIT',
                'value' => self::ADMIN_SUBDOMAINS_EDIT,
                'category' => 'Admin Subdomains',
                'description' => 'Edit subdomains',
            ],
            [
                'constant' => 'ADMIN_SUBDOMAINS_DELETE',
                'value' => self::ADMIN_SUBDOMAINS_DELETE,
                'category' => 'Admin Subdomains',
                'description' => 'Delete subdomains',
            ],
            [
                'constant' => 'ADMIN_FEATHERZEROTRUST_VIEW',
                'value' => self::ADMIN_FEATHERZEROTRUST_VIEW,
                'category' => 'Admin FeatherZeroTrust',
                'description' => 'View FeatherZeroTrust scanner',
            ],
            [
                'constant' => 'ADMIN_FEATHERZEROTRUST_SCAN',
                'value' => self::ADMIN_FEATHERZEROTRUST_SCAN,
                'category' => 'Admin FeatherZeroTrust',
                'description' => 'Run scans with FeatherZeroTrust',
            ],
            [
                'constant' => 'ADMIN_FEATHERZEROTRUST_CONFIGURE',
                'value' => self::ADMIN_FEATHERZEROTRUST_CONFIGURE,
                'category' => 'Admin FeatherZeroTrust',
                'description' => 'Configure FeatherZeroTrust settings',
            ],
            [
                'constant' => 'ADMIN_FEATHERZEROTRUST_MANAGE',
                'value' => self::ADMIN_FEATHERZEROTRUST_MANAGE,
                'category' => 'Admin FeatherZeroTrust',
                'description' => 'Manage FeatherZeroTrust',
            ],
            [
                'constant' => 'ADMIN_NOTIFICATIONS_VIEW',
                'value' => self::ADMIN_NOTIFICATIONS_VIEW,
                'category' => 'Admin Notifications',
                'description' => 'View notifications',
            ],
            [
                'constant' => 'ADMIN_NOTIFICATIONS_CREATE',
                'value' => self::ADMIN_NOTIFICATIONS_CREATE,
                'category' => 'Admin Notifications',
                'description' => 'Create new notifications',
            ],
            [
                'constant' => 'ADMIN_NOTIFICATIONS_EDIT',
                'value' => self::ADMIN_NOTIFICATIONS_EDIT,
                'category' => 'Admin Notifications',
                'description' => 'Edit existing notifications',
            ],
            [
                'constant' => 'ADMIN_NOTIFICATIONS_DELETE',
                'value' => self::ADMIN_NOTIFICATIONS_DELETE,
                'category' => 'Admin Notifications',
                'description' => 'Delete notifications',
            ],
            [
                'constant' => 'ADMIN_BACKUPS_VIEW',
                'value' => self::ADMIN_BACKUPS_VIEW,
                'category' => 'Admin Database Snapshots',
                'description' => 'View database snapshots',
            ],
            [
                'constant' => 'ADMIN_BACKUPS_CREATE',
                'value' => self::ADMIN_BACKUPS_CREATE,
                'category' => 'Admin Database Snapshots',
                'description' => 'Create database snapshots',
            ],
            [
                'constant' => 'ADMIN_BACKUPS_DELETE',
                'value' => self::ADMIN_BACKUPS_DELETE,
                'category' => 'Admin Database Snapshots',
                'description' => 'Delete database snapshots',
            ],
            [
                'constant' => 'ADMIN_BACKUPS_RESTORE',
                'value' => self::ADMIN_BACKUPS_RESTORE,
                'category' => 'Admin Database Snapshots',
                'description' => 'Restore database from snapshot',
            ],
            [
                'constant' => 'ADMIN_BACKUPS_DOWNLOAD',
                'value' => self::ADMIN_BACKUPS_DOWNLOAD,
                'category' => 'Admin Database Snapshots',
                'description' => 'Download database snapshots',
            ],
            [
                'constant' => 'ADMIN_BACKUP_SCHEDULES_VIEW',
                'value' => self::ADMIN_BACKUP_SCHEDULES_VIEW,
                'category' => 'Admin Backup Schedules',
                'description' => 'View server backup schedules',
            ],
            [
                'constant' => 'ADMIN_BACKUP_SCHEDULES_CREATE',
                'value' => self::ADMIN_BACKUP_SCHEDULES_CREATE,
                'category' => 'Admin Backup Schedules',
                'description' => 'Create server backup schedules',
            ],
            [
                'constant' => 'ADMIN_BACKUP_SCHEDULES_EDIT',
                'value' => self::ADMIN_BACKUP_SCHEDULES_EDIT,
                'category' => 'Admin Backup Schedules',
                'description' => 'Edit server backup schedules',
            ],
            [
                'constant' => 'ADMIN_BACKUP_SCHEDULES_DELETE',
                'value' => self::ADMIN_BACKUP_SCHEDULES_DELETE,
                'category' => 'Admin Backup Schedules',
                'description' => 'Delete server backup schedules',
            ],
            [
                'constant' => 'ADMIN_BACKUP_SCHEDULES_RUN',
                'value' => self::ADMIN_BACKUP_SCHEDULES_RUN,
                'category' => 'Admin Backup Schedules',
                'description' => 'Manually run server backup schedules',
            ],
            [
                'constant' => 'ADMIN_KNOWLEDGEBASE_CATEGORIES_VIEW',
                'value' => self::ADMIN_KNOWLEDGEBASE_CATEGORIES_VIEW,
                'category' => 'Admin Knowledgebase Categories',
                'description' => 'View knowledgebase categories',
            ],
            [
                'constant' => 'ADMIN_KNOWLEDGEBASE_CATEGORIES_CREATE',
                'value' => self::ADMIN_KNOWLEDGEBASE_CATEGORIES_CREATE,
                'category' => 'Admin Knowledgebase Categories',
                'description' => 'Create new knowledgebase categories',
            ],
            [
                'constant' => 'ADMIN_KNOWLEDGEBASE_CATEGORIES_EDIT',
                'value' => self::ADMIN_KNOWLEDGEBASE_CATEGORIES_EDIT,
                'category' => 'Admin Knowledgebase Categories',
                'description' => 'Edit existing knowledgebase categories',
            ],
            [
                'constant' => 'ADMIN_KNOWLEDGEBASE_CATEGORIES_DELETE',
                'value' => self::ADMIN_KNOWLEDGEBASE_CATEGORIES_DELETE,
                'category' => 'Admin Knowledgebase Categories',
                'description' => 'Delete knowledgebase categories',
            ],
            [
                'constant' => 'ADMIN_KNOWLEDGEBASE_ARTICLES_VIEW',
                'value' => self::ADMIN_KNOWLEDGEBASE_ARTICLES_VIEW,
                'category' => 'Admin Knowledgebase Articles',
                'description' => 'View knowledgebase articles',
            ],
            [
                'constant' => 'ADMIN_KNOWLEDGEBASE_ARTICLES_CREATE',
                'value' => self::ADMIN_KNOWLEDGEBASE_ARTICLES_CREATE,
                'category' => 'Admin Knowledgebase Articles',
                'description' => 'Create new knowledgebase articles',
            ],
            [
                'constant' => 'ADMIN_KNOWLEDGEBASE_ARTICLES_EDIT',
                'value' => self::ADMIN_KNOWLEDGEBASE_ARTICLES_EDIT,
                'category' => 'Admin Knowledgebase Articles',
                'description' => 'Edit existing knowledgebase articles',
            ],
            [
                'constant' => 'ADMIN_KNOWLEDGEBASE_ARTICLES_DELETE',
                'value' => self::ADMIN_KNOWLEDGEBASE_ARTICLES_DELETE,
                'category' => 'Admin Knowledgebase Articles',
                'description' => 'Delete knowledgebase articles',
            ],
            [
                'constant' => 'ADMIN_API_BYPASS_RESTRICTIONS',
                'value' => self::ADMIN_API_BYPASS_RESTRICTIONS,
                'category' => 'Admin API',
                'description' => 'Bypass API rate limits and restrictions',
            ],
            [
                'constant' => 'USER_API_KEYS_CREATE',
                'value' => self::USER_API_KEYS_CREATE,
                'category' => 'User API',
                'description' => 'Create personal API keys even when user API key creation is disabled panel-wide',
            ],
            [
                'constant' => 'USER_SERVERS_BYPASS_SUBDOMAIN_REQUIREMENT',
                'value' => self::USER_SERVERS_BYPASS_SUBDOMAIN_REQUIREMENT,
                'category' => 'User Servers',
                'description' => 'Use servers without a panel subdomain when subdomain is required panel-wide',
            ],
            [
                'constant' => 'ADMIN_TICKETS_VIEW',
                'value' => self::ADMIN_TICKETS_VIEW,
                'category' => 'Admin Tickets',
                'description' => 'View support tickets',
            ],
            [
                'constant' => 'ADMIN_TICKETS_CREATE',
                'value' => self::ADMIN_TICKETS_CREATE,
                'category' => 'Admin Tickets',
                'description' => 'Create support tickets',
            ],
            [
                'constant' => 'ADMIN_TICKETS_EDIT',
                'value' => self::ADMIN_TICKETS_EDIT,
                'category' => 'Admin Tickets',
                'description' => 'Edit support tickets',
            ],
            [
                'constant' => 'ADMIN_TICKETS_DELETE',
                'value' => self::ADMIN_TICKETS_DELETE,
                'category' => 'Admin Tickets',
                'description' => 'Delete support tickets',
            ],
            [
                'constant' => 'ADMIN_TICKETS_MANAGE',
                'value' => self::ADMIN_TICKETS_MANAGE,
                'category' => 'Admin Tickets',
                'description' => 'Manage all aspects of support tickets',
            ],
            [
                'constant' => 'ADMIN_TICKET_CATEGORIES_VIEW',
                'value' => self::ADMIN_TICKET_CATEGORIES_VIEW,
                'category' => 'Admin Ticket Categories',
                'description' => 'View ticket categories',
            ],
            [
                'constant' => 'ADMIN_TICKET_CATEGORIES_CREATE',
                'value' => self::ADMIN_TICKET_CATEGORIES_CREATE,
                'category' => 'Admin Ticket Categories',
                'description' => 'Create ticket categories',
            ],
            [
                'constant' => 'ADMIN_TICKET_CATEGORIES_EDIT',
                'value' => self::ADMIN_TICKET_CATEGORIES_EDIT,
                'category' => 'Admin Ticket Categories',
                'description' => 'Edit ticket categories',
            ],
            [
                'constant' => 'ADMIN_TICKET_CATEGORIES_DELETE',
                'value' => self::ADMIN_TICKET_CATEGORIES_DELETE,
                'category' => 'Admin Ticket Categories',
                'description' => 'Delete ticket categories',
            ],
            [
                'constant' => 'ADMIN_TICKET_PRIORITIES_VIEW',
                'value' => self::ADMIN_TICKET_PRIORITIES_VIEW,
                'category' => 'Admin Ticket Priorities',
                'description' => 'View ticket priorities',
            ],
            [
                'constant' => 'ADMIN_TICKET_PRIORITIES_CREATE',
                'value' => self::ADMIN_TICKET_PRIORITIES_CREATE,
                'category' => 'Admin Ticket Priorities',
                'description' => 'Create ticket priorities',
            ],
            [
                'constant' => 'ADMIN_TICKET_PRIORITIES_EDIT',
                'value' => self::ADMIN_TICKET_PRIORITIES_EDIT,
                'category' => 'Admin Ticket Priorities',
                'description' => 'Edit ticket priorities',
            ],
            [
                'constant' => 'ADMIN_TICKET_PRIORITIES_DELETE',
                'value' => self::ADMIN_TICKET_PRIORITIES_DELETE,
                'category' => 'Admin Ticket Priorities',
                'description' => 'Delete ticket priorities',
            ],
            [
                'constant' => 'ADMIN_TICKET_STATUSES_VIEW',
                'value' => self::ADMIN_TICKET_STATUSES_VIEW,
                'category' => 'Admin Ticket Statuses',
                'description' => 'View ticket statuses',
            ],
            [
                'constant' => 'ADMIN_TICKET_STATUSES_CREATE',
                'value' => self::ADMIN_TICKET_STATUSES_CREATE,
                'category' => 'Admin Ticket Statuses',
                'description' => 'Create ticket statuses',
            ],
            [
                'constant' => 'ADMIN_TICKET_STATUSES_EDIT',
                'value' => self::ADMIN_TICKET_STATUSES_EDIT,
                'category' => 'Admin Ticket Statuses',
                'description' => 'Edit ticket statuses',
            ],
            [
                'constant' => 'ADMIN_TICKET_STATUSES_DELETE',
                'value' => self::ADMIN_TICKET_STATUSES_DELETE,
                'category' => 'Admin Ticket Statuses',
                'description' => 'Delete ticket statuses',
            ],
            [
                'constant' => 'ADMIN_TICKET_ATTACHMENTS_VIEW',
                'value' => self::ADMIN_TICKET_ATTACHMENTS_VIEW,
                'category' => 'Admin Ticket Attachments',
                'description' => 'View ticket attachments',
            ],
            [
                'constant' => 'ADMIN_TICKET_ATTACHMENTS_MANAGE',
                'value' => self::ADMIN_TICKET_ATTACHMENTS_MANAGE,
                'category' => 'Admin Ticket Attachments',
                'description' => 'Manage ticket attachments',
            ],
            [
                'constant' => 'ADMIN_TICKET_MESSAGES_VIEW',
                'value' => self::ADMIN_TICKET_MESSAGES_VIEW,
                'category' => 'Admin Ticket Messages',
                'description' => 'View ticket messages',
            ],
            [
                'constant' => 'ADMIN_TICKET_MESSAGES_MANAGE',
                'value' => self::ADMIN_TICKET_MESSAGES_MANAGE,
                'category' => 'Admin Ticket Messages',
                'description' => 'Manage ticket messages',
            ],
            [
                'constant' => 'ADMIN_VM_NODES_VIEW',
                'value' => self::ADMIN_VM_NODES_VIEW,
                'category' => 'Admin VM Nodes',
                'description' => 'View VDS/Proxmox nodes',
            ],
            [
                'constant' => 'ADMIN_VM_NODES_CREATE',
                'value' => self::ADMIN_VM_NODES_CREATE,
                'category' => 'Admin VM Nodes',
                'description' => 'Create VDS/Proxmox nodes',
            ],
            [
                'constant' => 'ADMIN_VM_NODES_EDIT',
                'value' => self::ADMIN_VM_NODES_EDIT,
                'category' => 'Admin VM Nodes',
                'description' => 'Edit VDS/Proxmox nodes (storage, firewall, ISOs, templates)',
            ],
            [
                'constant' => 'ADMIN_VM_NODES_DELETE',
                'value' => self::ADMIN_VM_NODES_DELETE,
                'category' => 'Admin VM Nodes',
                'description' => 'Delete VDS/Proxmox nodes',
            ],
            [
                'constant' => 'ADMIN_VM_INSTANCES_VIEW',
                'value' => self::ADMIN_VM_INSTANCES_VIEW,
                'category' => 'Admin VM Instances',
                'description' => 'View VM instances',
            ],
            [
                'constant' => 'ADMIN_VM_INSTANCES_CREATE',
                'value' => self::ADMIN_VM_INSTANCES_CREATE,
                'category' => 'Admin VM Instances',
                'description' => 'Create VM instances',
            ],
            [
                'constant' => 'ADMIN_VM_INSTANCES_EDIT',
                'value' => self::ADMIN_VM_INSTANCES_EDIT,
                'category' => 'Admin VM Instances',
                'description' => 'Edit existing VM instances',
            ],
            [
                'constant' => 'ADMIN_VM_INSTANCES_DELETE',
                'value' => self::ADMIN_VM_INSTANCES_DELETE,
                'category' => 'Admin VM Instances',
                'description' => 'Delete VM instances',
            ],
            [
                'constant' => 'ADMIN_WEBPLATES_VIEW',
                'value' => self::ADMIN_WEBPLATES_VIEW,
                'category' => 'Admin WebPlates',
                'description' => 'View webplates',
            ],
            [
                'constant' => 'ADMIN_WEBPLATES_CREATE',
                'value' => self::ADMIN_WEBPLATES_CREATE,
                'category' => 'Admin WebPlates',
                'description' => 'Create new webplates',
            ],
            [
                'constant' => 'ADMIN_WEBPLATES_EDIT',
                'value' => self::ADMIN_WEBPLATES_EDIT,
                'category' => 'Admin WebPlates',
                'description' => 'Edit existing webplates',
            ],
            [
                'constant' => 'ADMIN_WEBPLATES_DELETE',
                'value' => self::ADMIN_WEBPLATES_DELETE,
                'category' => 'Admin WebPlates',
                'description' => 'Delete webplates',
            ],
            [
                'constant' => 'ADMIN_WEBSPACES_VIEW',
                'value' => self::ADMIN_WEBSPACES_VIEW,
                'category' => 'Admin WebSpaces',
                'description' => 'View webspaces',
            ],
            [
                'constant' => 'ADMIN_WEBSPACES_CREATE',
                'value' => self::ADMIN_WEBSPACES_CREATE,
                'category' => 'Admin WebSpaces',
                'description' => 'Create new webspaces',
            ],
            [
                'constant' => 'ADMIN_WEBSPACES_EDIT',
                'value' => self::ADMIN_WEBSPACES_EDIT,
                'category' => 'Admin WebSpaces',
                'description' => 'Edit existing webspaces',
            ],
            [
                'constant' => 'ADMIN_WEBSPACES_DELETE',
                'value' => self::ADMIN_WEBSPACES_DELETE,
                'category' => 'Admin WebSpaces',
                'description' => 'Delete webspaces',
            ],
            [
                'constant' => 'ADMIN_MAIL_HOSTS_VIEW',
                'value' => self::ADMIN_MAIL_HOSTS_VIEW,
                'category' => 'Admin Mail Hosts',
                'description' => 'View mail hosts',
            ],
            [
                'constant' => 'ADMIN_MAIL_HOSTS_CREATE',
                'value' => self::ADMIN_MAIL_HOSTS_CREATE,
                'category' => 'Admin Mail Hosts',
                'description' => 'Create mail hosts',
            ],
            [
                'constant' => 'ADMIN_MAIL_HOSTS_EDIT',
                'value' => self::ADMIN_MAIL_HOSTS_EDIT,
                'category' => 'Admin Mail Hosts',
                'description' => 'Edit mail hosts',
            ],
            [
                'constant' => 'ADMIN_MAIL_HOSTS_DELETE',
                'value' => self::ADMIN_MAIL_HOSTS_DELETE,
                'category' => 'Admin Mail Hosts',
                'description' => 'Delete mail hosts',
            ],
            [
                'constant' => 'ADMIN_DNS_HOSTS_VIEW',
                'value' => self::ADMIN_DNS_HOSTS_VIEW,
                'category' => 'Admin DNS Hosts',
                'description' => 'View DNS hosts',
            ],
            [
                'constant' => 'ADMIN_DNS_HOSTS_CREATE',
                'value' => self::ADMIN_DNS_HOSTS_CREATE,
                'category' => 'Admin DNS Hosts',
                'description' => 'Create DNS hosts',
            ],
            [
                'constant' => 'ADMIN_DNS_HOSTS_EDIT',
                'value' => self::ADMIN_DNS_HOSTS_EDIT,
                'category' => 'Admin DNS Hosts',
                'description' => 'Edit DNS hosts',
            ],
            [
                'constant' => 'ADMIN_DNS_HOSTS_DELETE',
                'value' => self::ADMIN_DNS_HOSTS_DELETE,
                'category' => 'Admin DNS Hosts',
                'description' => 'Delete DNS hosts',
            ],
            [
                'constant' => 'ADMIN_HOSTING_PACKAGES_VIEW',
                'value' => self::ADMIN_HOSTING_PACKAGES_VIEW,
                'category' => 'Admin Hosting Packages',
                'description' => 'View hosting packages',
            ],
            [
                'constant' => 'ADMIN_HOSTING_PACKAGES_CREATE',
                'value' => self::ADMIN_HOSTING_PACKAGES_CREATE,
                'category' => 'Admin Hosting Packages',
                'description' => 'Create hosting packages',
            ],
            [
                'constant' => 'ADMIN_HOSTING_PACKAGES_EDIT',
                'value' => self::ADMIN_HOSTING_PACKAGES_EDIT,
                'category' => 'Admin Hosting Packages',
                'description' => 'Edit hosting packages',
            ],
            [
                'constant' => 'ADMIN_HOSTING_PACKAGES_DELETE',
                'value' => self::ADMIN_HOSTING_PACKAGES_DELETE,
                'category' => 'Admin Hosting Packages',
                'description' => 'Delete hosting packages',
            ],
            [
                'constant' => 'ADMIN_ABUSEIPDB_VIEW',
                'value' => self::ADMIN_ABUSEIPDB_VIEW,
                'category' => 'Admin AbuseIPDB',
                'description' => 'View AbuseIPDB status and lookups',
            ],
            [
                'constant' => 'ADMIN_ABUSEIPDB_MANAGE',
                'value' => self::ADMIN_ABUSEIPDB_MANAGE,
                'category' => 'Admin AbuseIPDB',
                'description' => 'Run AbuseIPDB scans and actions',
            ],
            [
                'constant' => 'ADMIN_AUDIT_LOG_VIEW',
                'value' => self::ADMIN_AUDIT_LOG_VIEW,
                'category' => 'Admin Audit Log',
                'description' => 'View the admin audit log',
            ],
            [
                'constant' => 'ADMIN_WINGS_BACKUPS_VIEW',
                'value' => self::ADMIN_WINGS_BACKUPS_VIEW,
                'category' => 'Admin Wings Backups',
                'description' => 'View Wings backups',
            ],
            [
                'constant' => 'ADMIN_WINGS_BACKUPS_MANAGE',
                'value' => self::ADMIN_WINGS_BACKUPS_MANAGE,
                'category' => 'Admin Wings Backups',
                'description' => 'Manage Wings backup settings',
            ],
            [
                'constant' => 'ADMIN_WINGS_BACKUPS_RUN',
                'value' => self::ADMIN_WINGS_BACKUPS_RUN,
                'category' => 'Admin Wings Backups',
                'description' => 'Run or trigger Wings backups',
            ],
            [
                'constant' => 'ADMIN_WEBHOOKS_VIEW',
                'value' => self::ADMIN_WEBHOOKS_VIEW,
                'category' => 'Admin Webhooks',
                'description' => 'View admin webhooks and their delivery log',
            ],
            [
                'constant' => 'ADMIN_WEBHOOKS_MANAGE',
                'value' => self::ADMIN_WEBHOOKS_MANAGE,
                'category' => 'Admin Webhooks',
                'description' => 'Create, edit, delete, test and redeliver admin webhooks',
            ],
        ];
    }
}
