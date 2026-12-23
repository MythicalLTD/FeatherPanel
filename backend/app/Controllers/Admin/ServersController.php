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

namespace App\Controllers\Admin;

use App\App;
use App\Chat\Node;
use App\Chat\User;
use App\Chat\Mount;
use App\Chat\Realm;
use App\Chat\Spell;
use App\Chat\Server;
use App\Chat\Activity;
use App\Chat\Database;
use App\Chat\Allocation;
use App\Helpers\UUIDUtils;
use App\Chat\SpellVariable;
use App\Helpers\TeamAccess;
use App\Helpers\TimeHelper;
use App\Chat\ServerActivity;
use App\Chat\ServerDatabase;
use App\Chat\ServerTransfer;
use App\Chat\ServerVariable;
use App\Helpers\ApiResponse;
use App\Services\Wings\Wings;
use OpenApi\Attributes as OA;
use App\Chat\DatabaseInstance;
use App\Config\ConfigInterface;
use App\Helpers\WingsUrlHelper;
use App\Helpers\ServerBandwidth;
use App\Mail\MailTemplateSupport;
use App\Services\Quota\DiskQuota;
use App\Chat\ServerCustomVariable;
use App\Helpers\DaemonCapabilities;
use App\CloudFlare\CloudFlareRealIP;
use App\Mail\templates\ServerBanned;
use App\Mail\templates\ServerCreated;
use App\Mail\templates\ServerDeleted;
use App\Mail\templates\ServerUnbanned;
use App\Helpers\ModerationReasonHelper;
use App\Services\NodeVisibilityService;
use App\Plugins\Events\Events\ServerEvent;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Backup\BackupFifoEviction;
use App\Services\Server\WingsSuspensionSync;
use App\Services\Webhooks\WebhookDispatcher;
use Symfony\Component\HttpFoundation\Request;
use App\Services\Notifications\WarningService;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Placement\NodePlacementService;
use App\Services\FeatherNest\FeatherNestInstances;
use App\Services\Subdomain\SubdomainCleanupService;

#[OA\Schema(
    schema: 'Server',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Server ID'),
        new OA\Property(property: 'uuid', type: 'string', description: 'Server UUID'),
        new OA\Property(property: 'uuidShort', type: 'string', description: 'Short server UUID'),
        new OA\Property(property: 'name', type: 'string', description: 'Server name'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Server description'),
        new OA\Property(property: 'startup', type: 'string', description: 'Server startup command'),
        new OA\Property(property: 'image', type: 'string', description: 'Server Docker image'),
        new OA\Property(property: 'status', type: 'string', description: 'Server status', enum: ['installing', 'install_failed', 'suspended', 'running', 'stopping', 'stopped', 'starting', 'restarting', 'backuping', 'restoring_backup', 'deleting_backup', 'transferring', 'offline', 'error']),
        new OA\Property(property: 'node_id', type: 'integer', description: 'Node ID'),
        new OA\Property(property: 'owner_id', type: 'integer', nullable: true, description: 'Owner user ID (null for system servers)'),
        new OA\Property(property: 'is_system', type: 'boolean', description: 'System server: owned by the panel instead of a user account'),
        new OA\Property(property: 'memory', type: 'integer', description: 'Memory limit in MB'),
        new OA\Property(property: 'swap', type: 'integer', description: 'Swap limit in MB'),
        new OA\Property(property: 'disk', type: 'integer', description: 'Disk limit in MB'),
        new OA\Property(property: 'io', type: 'integer', description: 'IO limit'),
        new OA\Property(property: 'cpu', type: 'integer', description: 'CPU limit percentage'),
        new OA\Property(property: 'allocation_id', type: 'integer', description: 'Allocation ID'),
        new OA\Property(property: 'realms_id', type: 'integer', description: 'Realm ID'),
        new OA\Property(property: 'spell_id', type: 'integer', description: 'Spell ID'),
        new OA\Property(property: 'allocation_limit', type: 'integer', nullable: true, description: 'Allocation limit'),
        new OA\Property(property: 'database_limit', type: 'integer', description: 'Database limit'),
        new OA\Property(property: 'backup_limit', type: 'integer', description: 'Backup limit'),
        new OA\Property(property: 'external_id', type: 'string', nullable: true, description: 'External ID'),
        new OA\Property(property: 'threads', type: 'string', nullable: true, description: 'Specific CPU threads this process can run on. Single number, comma list, or ranges like 0,1,3 or 0-1,3'),
        new OA\Property(property: 'skip_scripts', type: 'boolean', description: 'Skip scripts flag'),
        new OA\Property(property: 'show_on_status', type: 'boolean', description: 'Whether this server appears on the public status page'),
        new OA\Property(property: 'auto_start', type: 'boolean', description: 'Automatically start this server after the node reconnects (default off)'),
        new OA\Property(property: 'auto_start_delay', type: 'integer', description: 'Extra seconds to wait before auto-starting this server after reconnect'),
        new OA\Property(property: 'manually_stopped', type: 'boolean', description: 'Whether the server was intentionally stopped (auto-start skips these)'),
        new OA\Property(property: 'oom_killer', type: 'boolean', description: 'Whether the OOM killer is enabled (true) or disabled (false)'),
        new OA\Property(property: 'suspended', type: 'boolean', description: 'Suspended flag'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'ServerPagination',
    type: 'object',
    properties: [
        new OA\Property(property: 'current_page', type: 'integer', description: 'Current page number'),
        new OA\Property(property: 'per_page', type: 'integer', description: 'Records per page'),
        new OA\Property(property: 'total_records', type: 'integer', description: 'Total number of records'),
        new OA\Property(property: 'total_pages', type: 'integer', description: 'Total number of pages'),
        new OA\Property(property: 'has_next', type: 'boolean', description: 'Whether there is a next page'),
        new OA\Property(property: 'has_prev', type: 'boolean', description: 'Whether there is a previous page'),
        new OA\Property(property: 'from', type: 'integer', description: 'Starting record number'),
        new OA\Property(property: 'to', type: 'integer', description: 'Ending record number'),
    ]
)]
#[OA\Schema(
    schema: 'ServerCreate',
    type: 'object',
    required: ['name', 'memory', 'swap', 'disk', 'io', 'cpu', 'realms_id', 'spell_id', 'startup', 'image'],
    properties: [
        new OA\Property(property: 'node_id', description: 'Node ID, or "auto" to let the panel pick the least loaded node that has room and a free allocation (when enabled in settings). Required unless auto is the panel default, in which case it may be omitted.', oneOf: [new OA\Schema(type: 'integer', minimum: 1), new OA\Schema(type: 'string', enum: ['auto'])]),
        new OA\Property(property: 'location_id', type: 'integer', description: 'With node_id "auto": only consider nodes in this location', minimum: 1),
        new OA\Property(property: 'node_ids', type: 'array', items: new OA\Items(type: 'integer'), description: 'With node_id "auto": only consider these nodes'),
        new OA\Property(property: 'name', type: 'string', description: 'Server name', minLength: 1, maxLength: 191),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Server description (optional)', maxLength: 65535),
        new OA\Property(property: 'owner_id', type: 'integer', description: 'Owner user ID. Required unless is_system is true (system servers have no owner)', minimum: 1),
        new OA\Property(property: 'is_system', type: 'boolean', description: 'System server: owned by the panel instead of a user account. Only staff can see and manage it'),
        new OA\Property(property: 'memory', type: 'integer', description: 'Memory limit in MB', minimum: 128),
        new OA\Property(property: 'swap', type: 'integer', description: 'Swap limit in MB (-1 = unlimited, 0 = disabled)', minimum: -1),
        new OA\Property(property: 'disk', type: 'integer', description: 'Disk limit in MB', minimum: 1024),
        new OA\Property(property: 'io', type: 'integer', description: 'IO limit', minimum: 10),
        new OA\Property(property: 'cpu', type: 'integer', description: 'CPU limit percentage', minimum: 10),
        new OA\Property(property: 'allocation_id', description: 'Allocation ID, or "auto" for the first free allocation on the node (also used when the node is "auto"). Required unless the node is "auto" or auto is the panel default.', oneOf: [new OA\Schema(type: 'integer', minimum: 1), new OA\Schema(type: 'string', enum: ['auto'])]),
        new OA\Property(property: 'realms_id', type: 'integer', description: 'Realm ID', minimum: 1),
        new OA\Property(property: 'spell_id', type: 'integer', description: 'Spell ID', minimum: 1),
        new OA\Property(property: 'startup', type: 'string', description: 'Server startup command', minLength: 1, maxLength: 65535),
        new OA\Property(property: 'image', type: 'string', description: 'Server Docker image', minLength: 1, maxLength: 191),
        new OA\Property(property: 'status', type: 'string', description: 'Server status', enum: ['installing', 'install_failed', 'suspended', 'running', 'stopping', 'stopped', 'starting', 'restarting', 'backuping', 'restoring_backup', 'deleting_backup', 'transferring', 'offline']),
        new OA\Property(property: 'allocation_limit', type: 'integer', nullable: true, description: 'Allocation limit'),
        new OA\Property(property: 'database_limit', type: 'integer', description: 'Database limit', minimum: 0),
        new OA\Property(property: 'backup_limit', type: 'integer', description: 'Backup limit', minimum: 0),
        new OA\Property(property: 'external_id', type: 'string', nullable: true, description: 'External ID', maxLength: 191),
        new OA\Property(property: 'threads', type: 'string', nullable: true, description: 'Specific CPU threads this process can run on. Single number, comma list, or ranges like 0,1,3 or 0-1,3'),
        new OA\Property(property: 'skip_scripts', type: 'boolean', description: 'Skip scripts flag'),
        new OA\Property(property: 'show_on_status', type: 'boolean', description: 'Whether this server appears on the public status page'),
        new OA\Property(property: 'auto_start', type: 'boolean', description: 'Automatically start this server after the node reconnects (default off)'),
        new OA\Property(property: 'auto_start_delay', type: 'integer', description: 'Extra seconds to wait before auto-starting this server after reconnect', minimum: 0),
        new OA\Property(property: 'oom_disabled', type: 'boolean', description: 'OOM disabled flag'),
        new OA\Property(property: 'variables', type: 'object', description: 'Server variables as key-value pairs'),
        new OA\Property(property: 'mount_ids', type: 'array', items: new OA\Items(type: 'integer'), description: 'Optional: Wings bind mounts to attach (validated against node/spell rules)'),
    ]
)]
#[OA\Schema(
    schema: 'ServerUpdate',
    type: 'object',
    properties: [
        new OA\Property(property: 'node_id', type: 'integer', description: 'Node ID', minimum: 1),
        new OA\Property(property: 'name', type: 'string', description: 'Server name', minLength: 1, maxLength: 191),
        new OA\Property(property: 'description', type: 'string', description: 'Server description', maxLength: 65535),
        new OA\Property(property: 'owner_id', type: 'integer', description: 'Owner user ID. Required unless is_system is true (system servers have no owner)', minimum: 1),
        new OA\Property(property: 'is_system', type: 'boolean', description: 'System server: owned by the panel instead of a user account. Only staff can see and manage it'),
        new OA\Property(property: 'memory', type: 'integer', description: 'Memory limit in MB', minimum: 128),
        new OA\Property(property: 'swap', type: 'integer', description: 'Swap limit in MB (-1 = unlimited, 0 = disabled)', minimum: -1),
        new OA\Property(property: 'disk', type: 'integer', description: 'Disk limit in MB', minimum: 1024),
        new OA\Property(property: 'io', type: 'integer', description: 'IO limit', minimum: 10),
        new OA\Property(property: 'cpu', type: 'integer', description: 'CPU limit percentage', minimum: 10),
        new OA\Property(property: 'allocation_id', type: 'integer', description: 'Allocation ID', minimum: 1),
        new OA\Property(property: 'realms_id', type: 'integer', description: 'Realm ID', minimum: 1),
        new OA\Property(property: 'spell_id', type: 'integer', description: 'Spell ID', minimum: 1),
        new OA\Property(property: 'startup', type: 'string', description: 'Server startup command', minLength: 1, maxLength: 65535),
        new OA\Property(property: 'image', type: 'string', description: 'Server Docker image', minLength: 1, maxLength: 191),
        new OA\Property(property: 'status', type: 'string', description: 'Server status', enum: ['installing', 'install_failed', 'suspended', 'running', 'stopping', 'stopped', 'starting', 'restarting', 'backuping', 'restoring_backup', 'deleting_backup', 'transferring', 'offline']),
        new OA\Property(property: 'allocation_limit', type: 'integer', nullable: true, description: 'Allocation limit'),
        new OA\Property(property: 'database_limit', type: 'integer', description: 'Database limit', minimum: 0),
        new OA\Property(property: 'backup_limit', type: 'integer', description: 'Backup limit', minimum: 0),
        new OA\Property(property: 'external_id', type: 'string', nullable: true, description: 'External ID', maxLength: 191),
        new OA\Property(property: 'threads', type: 'string', nullable: true, description: 'Specific CPU threads this process can run on. Single number, comma list, or ranges like 0,1,3 or 0-1,3'),
        new OA\Property(property: 'skip_scripts', type: 'boolean', description: 'Skip scripts flag'),
        new OA\Property(property: 'show_on_status', type: 'boolean', description: 'Whether this server appears on the public status page'),
        new OA\Property(property: 'auto_start', type: 'boolean', description: 'Automatically start this server after the node reconnects (default off)'),
        new OA\Property(property: 'auto_start_delay', type: 'integer', description: 'Extra seconds to wait before auto-starting this server after reconnect', minimum: 0),
        new OA\Property(property: 'oom_disabled', type: 'boolean', description: 'OOM disabled flag'),
        new OA\Property(property: 'variables', type: 'object', description: 'Server variables as key-value pairs'),
        new OA\Property(property: 'mount_ids', type: 'array', items: new OA\Items(type: 'integer'), description: 'Optional: replace Wings bind mounts for this server'),
    ]
)]
#[OA\Schema(
    schema: 'ServerVariable',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Variable ID'),
        new OA\Property(property: 'server_id', type: 'integer', description: 'Server ID'),
        new OA\Property(property: 'variable_id', type: 'integer', description: 'Spell variable ID'),
        new OA\Property(property: 'variable_value', type: 'string', description: 'Variable value'),
        new OA\Property(property: 'name', type: 'string', description: 'Variable name'),
        new OA\Property(property: 'description', type: 'string', description: 'Variable description'),
        new OA\Property(property: 'env_variable', type: 'string', description: 'Environment variable name'),
        new OA\Property(property: 'default_value', type: 'string', description: 'Default value'),
        new OA\Property(property: 'user_viewable', type: 'boolean', description: 'User viewable flag'),
        new OA\Property(property: 'user_editable', type: 'boolean', description: 'User editable flag'),
        new OA\Property(property: 'rules', type: 'string', description: 'Validation rules'),
        new OA\Property(property: 'field_type', type: 'string', description: 'Field type'),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time', description: 'Creation timestamp'),
        new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
    ]
)]
#[OA\Schema(
    schema: 'ServerSFTP',
    type: 'object',
    properties: [
        new OA\Property(property: 'host', type: 'string', description: 'SFTP host'),
        new OA\Property(property: 'port', type: 'integer', description: 'SFTP port'),
        new OA\Property(property: 'username', type: 'string', description: 'SFTP username'),
        new OA\Property(property: 'password', type: 'string', description: 'SFTP password placeholder'),
        new OA\Property(property: 'url', type: 'string', description: 'SFTP connection URL'),
    ]
)]
class ServersController
{
    #[OA\Get(
        path: '/api/admin/servers',
        summary: 'Get all servers',
        description: 'Retrieve a paginated list of all servers with optional filtering by owner, node, realm, spell, and search functionality.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'page',
                in: 'query',
                description: 'Page number for pagination',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)
            ),
            new OA\Parameter(
                name: 'limit',
                in: 'query',
                description: 'Number of records per page',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 10)
            ),
            new OA\Parameter(
                name: 'search',
                in: 'query',
                description: 'Search term to filter servers by name or description',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'owner_id',
                in: 'query',
                description: 'Filter servers by owner ID',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'is_system',
                in: 'query',
                description: 'true = only system servers, false = only user servers, empty = all',
                required: false,
                schema: new OA\Schema(type: 'boolean')
            ),
            new OA\Parameter(
                name: 'node_id',
                in: 'query',
                description: 'Filter servers by node ID',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'realm_id',
                in: 'query',
                description: 'Filter servers by realm ID',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'spell_id',
                in: 'query',
                description: 'Filter servers by spell ID',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'location_id',
                in: 'query',
                description: 'Filter servers by location ID (through their node)',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'server_id',
                in: 'query',
                description: 'Filter servers by server ID',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'uuid',
                in: 'query',
                description: 'Filter servers by UUID',
                required: false,
                schema: new OA\Schema(type: 'string', format: 'uuid')
            ),
            new OA\Parameter(
                name: 'uuid_short',
                in: 'query',
                description: 'Filter servers by short UUID',
                required: false,
                schema: new OA\Schema(type: 'string', maxLength: 8)
            ),
            new OA\Parameter(
                name: 'external_id',
                in: 'query',
                description: 'Filter servers by external ID',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'status_filter',
                in: 'query',
                description: 'Filter by last reported server status. Needs reconciliation shows non-suspended servers with a recorded runtime error or crash.',
                required: false,
                schema: new OA\Schema(type: 'string', default: 'all', enum: ['all', 'online', 'offline', 'suspended', 'needs_reconciliation', 'active'])
            ),
            new OA\Parameter(
                name: 'sort_by',
                in: 'query',
                description: 'Field to sort servers by (id, name, created_at, updated_at)',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'sort_order',
                in: 'query',
                description: 'Sort order (ASC or DESC)',
                required: false,
                schema: new OA\Schema(type: 'string', enum: ['ASC', 'DESC'])
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Servers retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'servers', type: 'array', items: new OA\Items(ref: '#/components/schemas/Server')),
                        new OA\Property(property: 'status_counts', description: 'Counts per status category after search and other filters, before pagination', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'integer')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/ServerPagination'),
                        new OA\Property(property: 'search', type: 'object', properties: [
                            new OA\Property(property: 'query', type: 'string'),
                            new OA\Property(property: 'has_results', type: 'boolean'),
                        ]),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Invalid status filter'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
        ]
    )]
    public function index(Request $request): Response
    {
        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);
        $search = $request->query->get('search', '');
        $statusFilter = $request->query->get('status_filter', 'all');
        if (!in_array($statusFilter, Server::statusFilters(), true)) {
            return ApiResponse::error('Invalid server status filter', 'INVALID_STATUS_FILTER', 400);
        }

        $ownerId = $request->query->get('owner_id');
        $isSystemRaw = $request->query->get('is_system');
        $isSystem = null;
        if ($isSystemRaw !== null && $isSystemRaw !== '' && $isSystemRaw !== 'all') {
            $isSystem = filter_var($isSystemRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isSystem === null) {
                return ApiResponse::error('is_system must be true or false', 'INVALID_SYSTEM_FILTER', 400);
            }
        }
        $nodeId = $request->query->get('node_id');
        $realmId = $request->query->get('realm_id');
        $spellId = $request->query->get('spell_id');
        $locationId = $request->query->get('location_id');
        $serverId = $request->query->get('server_id');
        $uuid = $request->query->get('uuid');
        $uuidShort = $request->query->get('uuid_short');
        $externalId = $request->query->get('external_id');
        $sortBy = $request->query->get('sort_by', 'id');
        $sortOrder = strtoupper((string) $request->query->get('sort_order', 'DESC'));

        $ownerId = $ownerId ? (int) $ownerId : null;
        $nodeId = $nodeId ? (int) $nodeId : null;
        $realmId = $realmId ? (int) $realmId : null;
        $spellId = $spellId ? (int) $spellId : null;
        $locationId = $locationId ? (int) $locationId : null;
        $serverId = $serverId ? (int) $serverId : null;

        $allowedSortFields = ['id', 'name', 'created_at', 'updated_at'];
        if (!in_array($sortBy, $allowedSortFields, true)) {
            $sortBy = 'id';
        }

        if (!in_array($sortOrder, ['ASC', 'DESC'], true)) {
            $sortOrder = 'DESC';
        }

        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        $filters = [
            'search' => $search,
            'ownerId' => $ownerId,
            'nodeId' => $nodeId,
            'realmId' => $realmId,
            'spellId' => $spellId,
            'locationId' => $locationId,
            'serverId' => $serverId,
            'uuid' => $uuid ?: null,
            'uuidShort' => $uuidShort ?: null,
            'externalId' => $externalId ?: null,
            'allowedNodeIds' => NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings'),
            'isSystem' => $isSystem,
        ];
        $statusCounts = Server::getStatusCounts(...$filters);
        $total = $statusCounts[$statusFilter];
        $servers = Server::searchServers(
            ...$filters,
            page: $page,
            limit: $limit,
            sortBy: $sortBy,
            sortOrder: $sortOrder,
            statusFilter: $statusFilter,
        );

        // Add related data to each server (one query per relation, not per row)
        $owners = User::getUsersByIds(array_column($servers, 'owner_id'));
        $nodes = Node::getNodesByIds(array_column($servers, 'node_id'));
        $realms = Realm::getByIds(array_column($servers, 'realms_id'));
        $spells = Spell::getSpellsByIds(array_column($servers, 'spell_id'));
        $allocations = Allocation::getAllocationsByIds(array_column($servers, 'allocation_id'));
        foreach ($servers as &$server) {
            $server['owner'] = $owners[(int) $server['owner_id']] ?? null;
            $server['node'] = $nodes[(int) $server['node_id']] ?? null;
            $server['realm'] = $realms[(int) $server['realms_id']] ?? null;
            $server['spell'] = $spells[(int) $server['spell_id']] ?? null;
            $server['allocation'] = $allocations[(int) $server['allocation_id']] ?? null;

            // Remove sensitive data from owner
            if ($server['owner']) {
                $server['owner'] = User::stripSensitiveFields($server['owner']);
                $server['owner'] = TimeHelper::normaliseRow($server['owner'], ['last_seen', 'first_seen']);
            }

            // Remove sensitive node data
            if ($server['node']) {
                unset(
                    $server['node']['memory'],
                    $server['node']['memory_overallocate'],
                    $server['node']['disk'],
                    $server['node']['disk_overallocate'],
                    $server['node']['upload_size'],
                    $server['node']['daemon_token_id'],
                    $server['node']['daemon_token'],
                    $server['node']['daemonListen'],
                    $server['node']['daemonSFTP'],
                    $server['node']['daemonBase']
                );
            }

            $server = TimeHelper::normaliseRow($server, ['installed_at']);
        }

        $totalPages = ceil($total / $limit);
        $from = $servers === [] ? 0 : ($page - 1) * $limit + 1;
        $to = $servers === [] ? 0 : $from + count($servers) - 1;

        return ApiResponse::success([
            'servers' => $servers,
            'status_counts' => $statusCounts,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
                'from' => $from,
                'to' => $to,
            ],
            'search' => [
                'query' => $search,
                'has_results' => count($servers) > 0,
            ],
        ], 'Servers fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/{id}',
        summary: 'Get server by ID',
        description: 'Retrieve a specific server by its ID with complete details including related data, variables, SFTP information, and recent activity.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', description: 'Server ID'),
                        new OA\Property(property: 'uuid', type: 'string', description: 'Server UUID'),
                        new OA\Property(property: 'uuidShort', type: 'string', description: 'Short server UUID'),
                        new OA\Property(property: 'name', type: 'string', description: 'Server name'),
                        new OA\Property(property: 'description', type: 'string', description: 'Server description'),
                        new OA\Property(property: 'startup', type: 'string', description: 'Server startup command'),
                        new OA\Property(property: 'image', type: 'string', description: 'Server Docker image'),
                        new OA\Property(property: 'status', type: 'string', description: 'Server status'),
                        new OA\Property(property: 'owner', type: 'object', description: 'Server owner information'),
                        new OA\Property(property: 'node', type: 'object', description: 'Node information'),
                        new OA\Property(property: 'realm', type: 'object', description: 'Realm information'),
                        new OA\Property(property: 'spell', type: 'object', description: 'Spell information'),
                        new OA\Property(property: 'allocation', type: 'object', description: 'Allocation information'),
                        new OA\Property(property: 'variables', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerVariable'), description: 'Server variables'),
                        new OA\Property(property: 'mounts', type: 'array', items: new OA\Items(type: 'object'), description: 'Full mount rows attached to this server'),
                        new OA\Property(property: 'mount_ids', type: 'array', items: new OA\Items(type: 'integer'), description: 'IDs of mounts attached to this server'),
                        new OA\Property(property: 'sftp', ref: '#/components/schemas/ServerSFTP', description: 'SFTP connection information'),
                        new OA\Property(property: 'activity', type: 'array', items: new OA\Items(type: 'object'), description: 'Recent server activity'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid server ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
        ]
    )]
    public function show(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($server['node_id'] ?? 0))) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Get related data
        $server['owner'] = User::getUserById($server['owner_id']);
        $server['node'] = Node::getNodeById($server['node_id']);
        $server['realm'] = Realm::getById($server['realms_id']);
        $server['spell'] = Spell::getSpellById($server['spell_id']);
        $server['allocation'] = Allocation::getAllocationById($server['allocation_id']);
        $server['activity'] = ServerActivity::getActivitiesByServerId($server['id']);
        $server['activity'] = array_reverse(array_slice($server['activity'], 0, 50));

        // Get server variables and spell variables
        $serverVariables = ServerVariable::getServerVariablesByServerId($server['id']);
        $spellVariables = SpellVariable::getVariablesBySpellId($server['spell_id']);

        // Create a map of spell variables by their ID for easy lookup
        $spellVariableMap = [];
        foreach ($spellVariables as $spellVar) {
            $spellVariableMap[$spellVar['id']] = $spellVar;
        }

        // Merge server variables with their corresponding spell variable definitions
        $mergedVariables = [];
        foreach ($serverVariables as $serverVar) {
            $variableId = $serverVar['variable_id'];
            if (isset($spellVariableMap[$variableId])) {
                $spellVar = $spellVariableMap[$variableId];
                $mergedVariables[] = [
                    'id' => $serverVar['id'],
                    'server_id' => $serverVar['server_id'],
                    'variable_id' => $variableId,
                    'variable_value' => $serverVar['variable_value'],
                    'name' => $spellVar['name'],
                    'description' => $spellVar['description'],
                    'env_variable' => $spellVar['env_variable'],
                    'default_value' => $spellVar['default_value'],
                    'user_viewable' => $spellVar['user_viewable'],
                    'user_editable' => $spellVar['user_editable'],
                    'rules' => $spellVar['rules'],
                    'field_type' => $spellVar['field_type'],
                    'created_at' => $serverVar['created_at'],
                    'updated_at' => $serverVar['updated_at'],
                ];
            }
        }

        $server['variables'] = $mergedVariables;
        $server['custom_variables'] = ServerCustomVariable::getCustomVariablesByServerId((int) $server['id']);

        $attachedMounts = Mount::getMountsAttachedToServer((int) $server['id']);
        $server['mounts'] = $attachedMounts;
        $server['mount_ids'] = array_map(static fn (array $m): int => (int) $m['id'], $attachedMounts);
        // Bonus traffic still valid in the current quota period (an older bonus has ended).
        $server['bandwidth_bonus_current_gb'] = ServerBandwidth::bonusGb($server) ?: null;

        // Add SFTP information (similar to user controller)
        $sftpHost = Node::getSftpHostname($server['node']);
        // System servers have no owner: staff sign in to SFTP with their own account.
        $sftpUsername = strtolower((string) ($server['owner']['username'] ?? ($request->attributes->get('user')['username'] ?? ''))) . '.' . $server['uuidShort'];
        $sftp = [
            'host' => $sftpHost,
            'port' => $server['node']['daemonSFTP'] ?? 2022,
            'username' => $sftpUsername,
            'password' => '#AUTH_PASSWORD#',
            'url' => 'sftp://' . $sftpHost . ':' . ($server['node']['daemonSFTP'] ?? 2022) . '/' . $sftpUsername,
        ];
        $server['sftp'] = $sftp;

        // Remove sensitive data from related objects
        if ($server['owner']) {
            $server['owner'] = User::stripSensitiveFields($server['owner']);
            $server['owner'] = TimeHelper::normaliseRow($server['owner'], ['last_seen', 'first_seen']);
        }

        // Remove sensitive node data
        unset(
            $server['node']['memory'],
            $server['node']['memory_overallocate'],
            $server['node']['disk'],
            $server['node']['disk_overallocate'],
            $server['node']['upload_size'],
            $server['node']['daemon_token_id'],
            $server['node']['daemon_token'],
            $server['node']['daemonListen'],
            $server['node']['daemonSFTP'],
            $server['node']['daemonBase']
        );

        if (is_array($server['node'])) {
            $caps = DaemonCapabilities::fromNode($server['node']);
            $server['node']['daemon_type'] = $caps->getType();
            $server['node']['capabilities'] = $caps->toArray();
        }

        $server = ModerationReasonHelper::enrichServerSuspensionMetadata($server);
        $server = TimeHelper::normaliseRow($server, ['installed_at', 'suspended_at', 'suspension_expires_at']);

        return ApiResponse::success($server, 'Server fetched successfully', 200);
    }

    public function createCustomVariable(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return ApiResponse::error('Invalid request data', 'INVALID_REQUEST', 400);
        }

        foreach (['name', 'env_variable', 'variable_value'] as $field) {
            if (isset($data[$field]) && !is_scalar($data[$field])) {
                return ApiResponse::error("Field {$field} must be a string", 'INVALID_DATA_TYPE', 400);
            }
        }

        $name = trim((string) ($data['name'] ?? ''));
        $envVariable = strtoupper(trim((string) ($data['env_variable'] ?? '')));
        $value = (string) ($data['variable_value'] ?? '');
        $isEncrypted = isset($data['is_encrypted']) && filter_var($data['is_encrypted'], FILTER_VALIDATE_BOOLEAN);

        if ($name === '' || strlen($name) > 191) {
            return ApiResponse::error('Variable name is required and must be less than 191 characters', 'INVALID_NAME', 400);
        }

        if (!ServerCustomVariable::isValidEnvVariable($envVariable) || strlen($envVariable) > 191) {
            return ApiResponse::error('Environment variable must use only uppercase letters, numbers, and underscores, and cannot start with a number', 'INVALID_ENV_VARIABLE', 400);
        }

        $reservedVariables = [
            'P_SERVER_LOCATION',
            'P_SERVER_UUID',
            'P_SERVER_UUID_SHORT',
            'P_SERVER_ID',
            'P_SERVER_ALLOCATION_LIMIT',
            'SERVER_MEMORY',
            'SERVER_IP',
            'SERVER_PORT',
        ];
        if (in_array($envVariable, $reservedVariables, true) || str_starts_with($envVariable, 'P_SERVER_')) {
            return ApiResponse::error('This environment variable name is reserved', 'RESERVED_ENV_VARIABLE', 400);
        }

        if (ServerCustomVariable::clashesWithSpellVariable((int) $server['spell_id'], $envVariable)) {
            return ApiResponse::error('This environment variable name is used by the server spell', 'RESERVED_ENV_VARIABLE', 400);
        }

        if (ServerCustomVariable::envVariableExists((int) $server['id'], $envVariable)) {
            return ApiResponse::error('An environment variable with this name already exists', 'ENV_VARIABLE_EXISTS', 409);
        }

        $user = $request->attributes->get('user');
        $variableId = ServerCustomVariable::createCustomVariable([
            'server_id' => (int) $server['id'],
            'user_id' => (int) ($user['id'] ?? $server['owner_id']),
            'name' => $name,
            'env_variable' => $envVariable,
            'variable_value' => $value,
            'is_encrypted' => $isEncrypted ? 1 : 0,
        ]);

        if (!$variableId) {
            return ApiResponse::error('Failed to create custom variable', 'CUSTOM_VARIABLE_CREATE_FAILED', 500);
        }

        $syncError = $this->syncServerConfiguration($server);
        if ($syncError !== null) {
            return $syncError;
        }

        Activity::createActivity([
            'user_uuid' => $user['uuid'] ?? null,
            'name' => 'create_server_custom_variable',
            'context' => 'Created custom variable ' . $envVariable . ' for server ' . $server['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([
            'custom_variable' => ServerCustomVariable::getCustomVariableById((int) $variableId),
        ], 'Custom variable created successfully', 201);
    }

    public function deleteCustomVariable(Request $request, int $id, int $variableId): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $customVariable = ServerCustomVariable::getCustomVariableById($variableId);
        if (!$customVariable || (int) $customVariable['server_id'] !== (int) $server['id']) {
            return ApiResponse::error('Custom variable not found', 'CUSTOM_VARIABLE_NOT_FOUND', 404);
        }

        if (!ServerCustomVariable::deleteCustomVariableForServer($variableId, (int) $server['id'])) {
            return ApiResponse::error('Failed to delete custom variable', 'CUSTOM_VARIABLE_DELETE_FAILED', 500);
        }

        $syncError = $this->syncServerConfiguration($server);
        if ($syncError !== null) {
            return $syncError;
        }

        $user = $request->attributes->get('user');
        Activity::createActivity([
            'user_uuid' => $user['uuid'] ?? null,
            'name' => 'delete_server_custom_variable',
            'context' => 'Deleted custom variable ' . $customVariable['env_variable'] . ' from server ' . $server['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([], 'Custom variable deleted successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/external/{externalId}',
        summary: 'Get server by external ID',
        description: 'Retrieve a specific server by its external ID with complete details including related data, variables, SFTP information, and recent activity.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'externalId',
                in: 'path',
                description: 'Server external ID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'id', type: 'integer', description: 'Server ID'),
                        new OA\Property(property: 'uuid', type: 'string', description: 'Server UUID'),
                        new OA\Property(property: 'uuidShort', type: 'string', description: 'Short server UUID'),
                        new OA\Property(property: 'name', type: 'string', description: 'Server name'),
                        new OA\Property(property: 'description', type: 'string', description: 'Server description'),
                        new OA\Property(property: 'startup', type: 'string', description: 'Server startup command'),
                        new OA\Property(property: 'image', type: 'string', description: 'Server Docker image'),
                        new OA\Property(property: 'status', type: 'string', description: 'Server status'),
                        new OA\Property(property: 'owner', type: 'object', description: 'Server owner information'),
                        new OA\Property(property: 'node', type: 'object', description: 'Node information'),
                        new OA\Property(property: 'realm', type: 'object', description: 'Realm information'),
                        new OA\Property(property: 'spell', type: 'object', description: 'Spell information'),
                        new OA\Property(property: 'allocation', type: 'object', description: 'Allocation information'),
                        new OA\Property(property: 'variables', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerVariable'), description: 'Server variables'),
                        new OA\Property(property: 'mounts', type: 'array', items: new OA\Items(type: 'object'), description: 'Full mount rows attached to this server'),
                        new OA\Property(property: 'mount_ids', type: 'array', items: new OA\Items(type: 'integer'), description: 'IDs of mounts attached to this server'),
                        new OA\Property(property: 'sftp', ref: '#/components/schemas/ServerSFTP', description: 'SFTP connection information'),
                        new OA\Property(property: 'activity', type: 'array', items: new OA\Items(type: 'object'), description: 'Recent server activity'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid external ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
        ]
    )]
    public function showByExternalId(Request $request, string $externalId): Response
    {
        if (empty($externalId)) {
            return ApiResponse::error('External ID is required', 'INVALID_EXTERNAL_ID', 400);
        }

        $server = Server::getServerByExternalId($externalId);
        if (!$server || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($server['node_id'] ?? 0))) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Get related data
        $server['owner'] = User::getUserById($server['owner_id']);
        $server['node'] = Node::getNodeById($server['node_id']);
        $server['realm'] = Realm::getById($server['realms_id']);
        $server['spell'] = Spell::getSpellById($server['spell_id']);
        $server['allocation'] = Allocation::getAllocationById($server['allocation_id']);
        $server['activity'] = ServerActivity::getActivitiesByServerId($server['id']);
        $server['activity'] = array_reverse(array_slice($server['activity'], 0, 50));

        // Get server variables and spell variables
        $serverVariables = ServerVariable::getServerVariablesByServerId($server['id']);
        $spellVariables = SpellVariable::getVariablesBySpellId($server['spell_id']);

        // Create a map of spell variables by their ID for easy lookup
        $spellVariableMap = [];
        foreach ($spellVariables as $spellVar) {
            $spellVariableMap[$spellVar['id']] = $spellVar;
        }

        // Merge server variables with their corresponding spell variable definitions
        $mergedVariables = [];
        foreach ($serverVariables as $serverVar) {
            $variableId = $serverVar['variable_id'];
            if (isset($spellVariableMap[$variableId])) {
                $spellVar = $spellVariableMap[$variableId];
                $mergedVariables[] = [
                    'id' => $serverVar['id'],
                    'server_id' => $serverVar['server_id'],
                    'variable_id' => $variableId,
                    'variable_value' => $serverVar['variable_value'],
                    'name' => $spellVar['name'],
                    'description' => $spellVar['description'],
                    'env_variable' => $spellVar['env_variable'],
                    'default_value' => $spellVar['default_value'],
                    'user_viewable' => $spellVar['user_viewable'],
                    'user_editable' => $spellVar['user_editable'],
                    'rules' => $spellVar['rules'],
                    'field_type' => $spellVar['field_type'],
                    'created_at' => $serverVar['created_at'],
                    'updated_at' => $serverVar['updated_at'],
                ];
            }
        }

        $server['variables'] = $mergedVariables;

        $attachedMounts = Mount::getMountsAttachedToServer((int) $server['id']);
        $server['mounts'] = $attachedMounts;
        $server['mount_ids'] = array_map(static fn (array $m): int => (int) $m['id'], $attachedMounts);

        // Add SFTP information (similar to user controller)
        $sftpHost = Node::getSftpHostname($server['node']);
        // System servers have no owner: staff sign in to SFTP with their own account.
        $sftpUsername = strtolower((string) ($server['owner']['username'] ?? ($request->attributes->get('user')['username'] ?? ''))) . '.' . $server['uuidShort'];
        $sftp = [
            'host' => $sftpHost,
            'port' => $server['node']['daemonSFTP'] ?? 2022,
            'username' => $sftpUsername,
            'password' => '#AUTH_PASSWORD#',
            'url' => 'sftp://' . $sftpHost . ':' . ($server['node']['daemonSFTP'] ?? 2022) . '/' . $sftpUsername,
        ];
        $server['sftp'] = $sftp;

        // Remove sensitive data from related objects
        if ($server['owner']) {
            $server['owner'] = User::stripSensitiveFields($server['owner']);
        }

        // Remove sensitive node data
        unset(
            $server['node']['memory'],
            $server['node']['memory_overallocate'],
            $server['node']['disk'],
            $server['node']['disk_overallocate'],
            $server['node']['upload_size'],
            $server['node']['daemon_token_id'],
            $server['node']['daemon_token'],
            $server['node']['daemonListen'],
            $server['node']['daemonSFTP'],
            $server['node']['daemonBase']
        );

        $server = ModerationReasonHelper::enrichServerSuspensionMetadata($server);
        $server = TimeHelper::normaliseRow($server, ['installed_at', 'suspended_at', 'suspension_expires_at']);

        return ApiResponse::success($server, 'Server fetched successfully', 200);
    }

    #[OA\Put(
        path: '/api/admin/servers',
        summary: 'Create new server',
        description: 'Create a new server with comprehensive validation, Wings integration, variable handling, and email notifications.',
        tags: ['Admin - Servers'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ServerCreate')
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Server created successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'server_id', type: 'integer', description: 'ID of the created server'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, missing required fields, invalid data types, validation errors, invalid foreign keys, or allocation in use'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'User, node, allocation, realm, or spell not found'),
            new OA\Response(response: 422, description: 'Unprocessable Entity - Missing required spell variables or Wings validation failed'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to create server, Wings error, or email sending failed'),
        ]
    )]
    public function create(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        // A system server belongs to the panel itself: no owner account, no owner quota and no owner email.
        $isSystemServer = false;
        if (array_key_exists('is_system', $data) && $data['is_system'] !== null) {
            $parsedSystem = filter_var($data['is_system'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsedSystem === null) {
                return ApiResponse::error('is_system must be true or false', 'INVALID_DATA_TYPE', 400);
            }
            $isSystemServer = $parsedSystem;
        }

        $user = null;
        if ($isSystemServer) {
            $data['owner_id'] = null;
            $data['is_system'] = 1;
        } else {
            unset($data['is_system']);
            if (!isset($data['owner_id']) || !is_numeric($data['owner_id'])) {
                return ApiResponse::error('Missing required field: owner_id', 'MISSING_REQUIRED_FIELDS', 400);
            }

            $user = User::getUserById((int) $data['owner_id']);
            if (!$user) {
                return ApiResponse::error('User not found', 'USER_NOT_FOUND', 404);
            }
        }

        $config = App::getInstance(true)->getConfig();

        // "auto" node and/or allocation: the panel picks the least loaded node that fits. Callers that
        // send a node ID and an allocation ID are not affected.
        $nodeInput = $data['node_id'] ?? null;
        $allocationInput = $data['allocation_id'] ?? null;
        $nodeIsAuto = (is_string($nodeInput) && strtolower(trim($nodeInput)) === NodePlacementService::MODE_AUTO)
            || (($nodeInput === null || $nodeInput === '') && NodePlacementService::isDefault());
        $allocationIsAuto = (is_string($allocationInput) && strtolower(trim($allocationInput)) === NodePlacementService::MODE_AUTO)
            || (($allocationInput === null || $allocationInput === '') && $nodeIsAuto);
        $placement = null;
        $placementLock = null;
        // A local or PBS backup can only be restored on the node that holds it: limit the automatic choice to it.
        if ($nodeIsAuto && isset($data['restore_backup_uuid']) && is_string($data['restore_backup_uuid']) && $data['restore_backup_uuid'] !== '') {
            $restoreSource = \App\Chat\Backup::getBackupByUuid(strtolower(trim($data['restore_backup_uuid'])));
            $allowedNodes = $restoreSource ? \App\Services\Backup\ServerFromBackupService::allowedNodeIds($restoreSource) : null;
            if ($allowedNodes !== null && $allowedNodes !== []) {
                $requested = isset($data['node_ids']) && is_array($data['node_ids']) ? array_map('intval', $data['node_ids']) : [];
                $data['node_ids'] = $requested === [] ? $allowedNodes : array_values(array_intersect($allowedNodes, $requested));
                if ($data['node_ids'] === []) {
                    return ApiResponse::error('This backup is stored on its node, so the new server has to be created on the same node', 'BACKUP_NODE_MISMATCH', 422);
                }
            }
        }
        $visibleNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        if ($nodeIsAuto && $visibleNodeIds !== null) {
            $requestedNodeIds = self::parseIdList($data['node_ids'] ?? null);
            if ($requestedNodeIds === null) {
                return ApiResponse::error('node_ids must contain only positive integers', 'INVALID_DATA_TYPE', 400);
            }
            $nodePool = $requestedNodeIds === []
                ? $visibleNodeIds
                : array_values(array_intersect($requestedNodeIds, $visibleNodeIds));
            if ($nodePool === []) {
                return ApiResponse::error('No eligible nodes are available in your visibility scope', 'NO_VISIBLE_NODES', 422);
            }
            $data['node_ids'] = $nodePool;
        }

        if ($nodeIsAuto || $allocationIsAuto) {
            if ($nodeIsAuto && !NodePlacementService::isEnabled()) {
                return ApiResponse::error('Automatic node selection is turned off in the panel settings', 'AUTO_NODE_DISABLED', 400);
            }
            $autoError = $this->resolveAutoPlacement($request, $data, $nodeIsAuto, $allocationIsAuto, $placement, $placementLock);
            if ($autoError instanceof Response) {
                return $autoError;
            }
        }

        if (
            isset($data['node_id']) && is_numeric($data['node_id'])
            && !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) $data['node_id'])
        ) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        // Required fields for server creation
        $requiredFields = [
            'node_id',
            'name',
            'owner_id',
            'memory',
            'swap',
            'disk',
            'io',
            'cpu',
            'allocation_id',
            'realms_id',
            'spell_id',
            'startup',
            'image',
        ];
        if ($isSystemServer) {
            $requiredFields = array_values(array_diff($requiredFields, ['owner_id']));
        }

        $missingFields = [];
        foreach ($requiredFields as $field) {
            if (!isset($data[$field]) || (is_string($data[$field]) && trim($data[$field]) === '')) {
                $missingFields[] = $field;
            }
        }

        if (!empty($missingFields)) {
            return ApiResponse::error('Missing required fields: ' . implode(', ', $missingFields), 'MISSING_REQUIRED_FIELDS', 400);
        }

        $mountIdsForCreate = null;
        if (array_key_exists('mount_ids', $data)) {
            if (!is_array($data['mount_ids'])) {
                return ApiResponse::error('mount_ids must contain only positive integers', 'INVALID_MOUNTS', 400);
            }
            $parsedMount = self::parseStrictPositiveIntegerIds($data['mount_ids'], 'mount_ids');
            if ($parsedMount instanceof Response) {
                return $parsedMount;
            }
            $mountIdsForCreate = $parsedMount;
            $mErr = Mount::validateMountIdsForContext((int) $data['node_id'], (int) $data['spell_id'], $mountIdsForCreate);
            if ($mErr !== null) {
                return ApiResponse::error($mErr, 'INVALID_MOUNTS', 422);
            }
        }

        // Validate data types
        // Fields that must be positive integers (> 0)
        $strictPositiveFields = $isSystemServer
            ? ['node_id', 'allocation_id', 'realms_id', 'spell_id', 'io']
            : ['node_id', 'owner_id', 'allocation_id', 'realms_id', 'spell_id', 'io'];
        foreach ($strictPositiveFields as $field) {
            if (!is_numeric($data[$field]) || (int) $data[$field] <= 0) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a positive integer', 'INVALID_DATA_TYPE', 400);
            }
        }

        // Fields that can be 0 (for unlimited) or positive integers
        // Numeric validations per field
        // memory, disk, cpu must be >= 0 (0 = unlimited), swap may be -1 (unlimited) or 0 (disabled) or >0 (limited)
        $nonNegativeFields = ['memory', 'disk', 'cpu'];
        foreach ($nonNegativeFields as $field) {
            if (!is_numeric($data[$field]) || (int) $data[$field] < 0) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a non-negative integer (0 for unlimited)', 'INVALID_DATA_TYPE', 400);
            }
        }
        if (!is_numeric($data['swap']) || (int) $data['swap'] < -1) {
            return ApiResponse::error('Swap must be -1 (unlimited), 0 (disabled), or a positive integer', 'INVALID_DATA_TYPE', 400);
        }

        $quotaError = $isSystemServer ? null : DiskQuota::check((int) $data['owner_id'], (int) $data['disk']);
        if ($quotaError !== null) {
            return ApiResponse::error($quotaError['message'], $quotaError['code'], 422);
        }

        // Validate string fields (description is optional)
        $requiredStringFields = ['name', 'startup', 'image'];
        foreach ($requiredStringFields as $field) {
            if (!is_string($data[$field]) || trim($data[$field]) === '') {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a non-empty string', 'INVALID_DATA_TYPE', 400);
            }
        }

        // Description is optional, but if provided must be a string
        if (isset($data['description']) && !is_string($data['description'])) {
            return ApiResponse::error('Description must be a string', 'INVALID_DATA_TYPE', 400);
        }

        // Validate field lengths
        $lengthRules = [
            'name' => [1, 191],
            'startup' => [1, 65535],
            'image' => [1, 191],
        ];

        foreach ($lengthRules as $field => [$min, $max]) {
            $len = strlen($data[$field]);
            if ($len < $min) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be at least $min characters long", 'INVALID_DATA_LENGTH', 400);
            }
            if ($len > $max) {
                return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be less than $max characters long", 'INVALID_DATA_LENGTH', 400);
            }
        }

        // Description is optional, but if provided validate length
        if (isset($data['description']) && $data['description'] !== null && $data['description'] !== '') {
            $descLen = strlen($data['description']);
            if ($descLen > 65535) {
                return ApiResponse::error('Description must be less than 65535 characters long', 'INVALID_DATA_LENGTH', 400);
            }
        }

        // Validate resource limits - also allow 0 since its unlimited
        if ($data['memory'] !== 0 && ($data['memory'] < 128 || $data['memory'] > 1048576)) {
            return ApiResponse::error('Memory must be between 128 MB and 1TB', 'INVALID_MEMORY_LIMIT', 400);
        }
        if ($data['swap'] !== 0 && $data['swap'] !== -1 && ($data['swap'] < 1 || $data['swap'] > 1048576)) {
            return ApiResponse::error('Swap must be -1 (unlimited), 0 (disabled), or between 1 MB and 1TB', 'INVALID_SWAP_LIMIT', 400);
        }
        if ($data['disk'] !== 0 && ($data['disk'] < 128 || $data['disk'] > 10485760)) {
            return ApiResponse::error('Disk must be between 128 MB and 10TB', 'INVALID_DISK_LIMIT', 400);
        }
        if ($data['io'] < 10 || $data['io'] > 1000) {
            return ApiResponse::error('IO must be between 10 and 1000', 'INVALID_IO_LIMIT', 400);
        }
        if ($data['cpu'] !== 0 && $data['cpu'] > 1000000) {
            return ApiResponse::error('CPU must be between 0 and 1,000,000', 'INVALID_CPU_LIMIT', 400);
        }

        // Validate foreign key relationships
        if (!$isSystemServer && !User::getUserById((int) $data['owner_id'])) {
            return ApiResponse::error('Invalid owner_id: User not found', 'INVALID_OWNER_ID', 400);
        }
        $nodeInfo = Node::getNodeById($data['node_id']);
        if (!$nodeInfo) {
            return ApiResponse::error('Invalid node_id: Node not found', 'INVALID_NODE_ID', 400);
        }
        if (!Allocation::getAllocationById($data['allocation_id'])) {
            return ApiResponse::error('Invalid allocation_id: Allocation not found', 'INVALID_ALLOCATION_ID', 400);
        }
        if (!Realm::getById($data['realms_id'])) {
            return ApiResponse::error('Invalid realms_id: Realm not found', 'INVALID_REALM_ID', 400);
        }
        if (!Spell::getSpellById($data['spell_id'])) {
            return ApiResponse::error('Invalid spell_id: Spell not found', 'INVALID_SPELL_ID', 400);
        }

        // Check if allocation is already in use
        $existingServer = Server::getServerByAllocationId($data['allocation_id']);
        if ($existingServer) {
            return ApiResponse::error('Allocation is already in use by another server', 'ALLOCATION_IN_USE', 400);
        }

        // Creating the server from a backup: the backup has to be restorable on the chosen node,
        // the install script is skipped and the files are restored once Wings set the server up.
        $restoreBackup = null;
        $restoreStartOnCompletion = !array_key_exists('restore_start_on_completion', $data) || (bool) $data['restore_start_on_completion'];
        if (isset($data['restore_backup_uuid']) && $data['restore_backup_uuid'] !== '') {
            $actorUuid = (string) ($request->attributes->get('user')['uuid'] ?? '');
            if (!\App\Helpers\PermissionHelper::hasPermission($actorUuid, \App\Permissions::ADMIN_BACKUPS_RESTORE)) {
                return ApiResponse::error('You do not have permission to restore backups', 'PERMISSION_DENIED', 403);
            }
            if (!is_string($data['restore_backup_uuid'])) {
                return ApiResponse::error('restore_backup_uuid must be a string', 'INVALID_DATA_TYPE', 400);
            }
            try {
                $backupUuid = strtolower(trim($data['restore_backup_uuid']));
                if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $backupUuid)) {
                    return ApiResponse::error('Invalid backup identifier', 'INVALID_BACKUP_UUID', 400);
                }
                $backupRow = \App\Chat\Backup::getBackupByUuid($backupUuid);
                if (!$backupRow) {
                    return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
                }
                $sourceServer = \App\Services\Backup\ServerFromBackupService::sourceServerFor($backupRow);
                $sourceNodeId = (int) ($sourceServer['node_id'] ?? 0);
                if (
                    NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings') !== null
                    && ($sourceNodeId <= 0 || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', $sourceNodeId))
                ) {
                    return ApiResponse::error('Backup not found', 'BACKUP_NOT_FOUND', 404);
                }
                $restoreBackup = \App\Services\Backup\ServerFromBackupService::validateForNode($backupUuid, (int) $data['node_id']);
            } catch (\App\Services\Backup\ServerFromBackupException $e) {
                return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
            }
            $data['skip_scripts'] = 1;
        }
        unset($data['restore_backup_uuid'], $data['restore_start_on_completion']);

        // Generate UUIDs
        $data['uuid'] = UUIDUtils::generateV4();
        $data['uuidShort'] = substr($data['uuid'], 0, 8);

        // Set default values for optional fields
        $data['description'] = isset($data['description']) && $data['description'] !== '' ? $data['description'] : null;
        $data['status'] = $data['status'] ?? 'installing';
        $data['skip_scripts'] = isset($data['skip_scripts']) ? (int) $data['skip_scripts'] : 0;
        if (array_key_exists('show_on_status', $data)) {
            $data['show_on_status'] = (int) (bool) $data['show_on_status'];
        } else {
            $visibleByDefault = App::getInstance(true)->getConfig()->getSetting(
                ConfigInterface::STATUS_PAGE_SERVERS_VISIBLE_BY_DEFAULT,
                'true'
            ) === 'true';
            $data['show_on_status'] = $visibleByDefault ? 1 : 0;
        }
        $data['auto_start'] = isset($data['auto_start']) ? (int) (bool) $data['auto_start'] : 0;
        if (array_key_exists('auto_start_delay', $data)) {
            $data['auto_start_delay'] = max(0, min(3600, (int) $data['auto_start_delay']));
        } else {
            $data['auto_start_delay'] = 0;
        }
        // Map oom_killer -> oom_disabled for DB (oom_disabled true when killer is false)
        if (array_key_exists('oom_killer', $data)) {
            $data['oom_disabled'] = $data['oom_killer'] ? 0 : 1;
            unset($data['oom_killer']);
        } else {
            $data['oom_disabled'] = isset($data['oom_disabled']) ? (int) $data['oom_disabled'] : 0;
        }
        $data['allocation_limit'] = $data['allocation_limit'] ?? null;
        $data['database_limit'] = isset($data['database_limit']) ? (int) $data['database_limit'] : 0;
        $data['backup_limit'] = isset($data['backup_limit']) ? (int) $data['backup_limit'] : 0;
        if (array_key_exists('backup_retention_mode', $data)) {
            $rawBr = $data['backup_retention_mode'];
            if ($rawBr === null || $rawBr === '') {
                $data['backup_retention_mode'] = null;
            } elseif (is_string($rawBr)) {
                $t = strtolower(trim($rawBr));
                if (in_array($t, ['inherit', 'panel', 'default'], true)) {
                    $data['backup_retention_mode'] = null;
                } elseif ($t === BackupFifoEviction::MODE_FIFO_ROLLING || $t === BackupFifoEviction::MODE_HARD_LIMIT) {
                    $data['backup_retention_mode'] = $t;
                } else {
                    return ApiResponse::error(
                        'Invalid backup_retention_mode. Use hard_limit, fifo_rolling, inherit, or null.',
                        'INVALID_BACKUP_RETENTION',
                        400
                    );
                }
            } else {
                return ApiResponse::error('backup_retention_mode must be a string or null', 'INVALID_DATA_TYPE', 400);
            }
        }
        $data['external_id'] = $data['external_id'] ?? null;
        if (is_int($data['external_id'])) {
            $data['external_id'] = (string) $data['external_id'];
        }
        if ($data['external_id'] !== null && !is_string($data['external_id'])) {
            return ApiResponse::error('external_id must be a string or null', 'INVALID_DATA_TYPE', 400);
        }
        if (is_string($data['external_id'])) {
            $data['external_id'] = trim($data['external_id']);
            if ($data['external_id'] === '') {
                $data['external_id'] = null;
            } elseif (strlen($data['external_id']) > 191) {
                return ApiResponse::error('External id must be less than 191 characters long', 'INVALID_DATA_LENGTH', 400);
            } else {
                // Billing systems retry orders; answer with the server that already has this ID
                // instead of a database error.
                $existingServer = Server::getServerByExternalId($data['external_id']);
                if ($existingServer) {
                    $details = NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($existingServer['node_id'] ?? 0))
                        ? ['server_id' => (int) $existingServer['id']]
                        : [];

                    return ApiResponse::error('A server with this external_id already exists', 'EXTERNAL_ID_IN_USE', 409, $details);
                }
            }
        }
        $data['threads'] = $data['threads'] ?? null;

        // Validate spell variables before anything is written, so an invalid request never
        // creates a server row or claims the allocation.
        $spellVariables = SpellVariable::getVariablesBySpellId($data['spell_id']);
        $requiredVariables = [];
        $providedVariables = isset($data['variables']) && is_array($data['variables']) ? array_keys($data['variables']) : [];

        foreach ($spellVariables as $spellVariable) {
            if (strpos($spellVariable['rules'], 'required') !== false) {
                $requiredVariables[] = $spellVariable['env_variable'];
            }
        }

        $missingRequiredVariables = array_diff($requiredVariables, $providedVariables);
        if (!empty($missingRequiredVariables)) {
            return ApiResponse::error('Missing required spell variables: ' . implode(', ', $missingRequiredVariables), 'MISSING_REQUIRED_VARIABLES', 400);
        }

        $variables = [];
        if (!empty($providedVariables)) {
            foreach ($data['variables'] as $envVariable => $value) {
                // Find the spell variable by env_variable
                $spellVariable = null;
                foreach ($spellVariables as $sv) {
                    if ($sv['env_variable'] === $envVariable) {
                        $spellVariable = $sv;
                        break;
                    }
                }

                if ($spellVariable) {
                    // Use the provided value or fall back to default value
                    // Note: Check for null/empty string, not empty() because "0" is a valid value
                    $effectiveValue = ($value !== null && $value !== '' && trim($value) !== '') ? $value : $spellVariable['default_value'];

                    // Validate required variables have non-empty values (allow default values)
                    if (strpos($spellVariable['rules'], 'required') !== false) {
                        // Check for null or empty string, but allow "0" as a valid value
                        if ($effectiveValue === null || $effectiveValue === '' || trim($effectiveValue) === '') {
                            return ApiResponse::error('Required variable ' . $spellVariable['name'] . ' cannot be empty', 'REQUIRED_VARIABLE_EMPTY', 400);
                        }
                    }

                    $variables[] = [
                        'variable_id' => $spellVariable['id'],
                        'variable_value' => (string) $effectiveValue,
                    ];
                    App::getInstance(true)->getLogger()->debug('Found spell variable for ' . $envVariable . ': ID=' . $spellVariable['id'] . ', value=' . $effectiveValue);
                } else {
                    App::getInstance(true)->getLogger()->warning('Spell variable not found for env_variable: ' . $envVariable);
                }
            }
        }

        // Remove variables from data before creating server (variables are handled separately)
        $serverData = $data;
        unset($serverData['variables'], $serverData['mount_ids']);

        $serverId = Server::createServer($serverData);
        if (!$serverId) {
            return ApiResponse::error('Failed to create server', 'FAILED_TO_CREATE_SERVER', 500);
        }

        // Claim the allocation for this server
        $allocationClaimed = Allocation::assignToServer($data['allocation_id'], $serverId);
        if (!$allocationClaimed) {
            App::getInstance(true)->getLogger()->error('Failed to claim allocation for server ID: ' . $serverId);
            if ($placement !== null) {
                // An allocation the panel picked itself was taken in the meantime; do not leave a server without one.
                Server::hardDeleteServer($serverId);

                return ApiResponse::error('The allocation chosen for this server was taken, please try again', 'ALLOCATION_IN_USE', 409);
            }
            // Note: We don't fail the server creation, but log the error
        }
        // The server row and its allocation are in place: the next placement sees both.
        $placementLock?->release();

        if (!empty($variables)) {
            App::getInstance(true)->getLogger()->debug('Creating ' . count($variables) . ' server variables for server ID: ' . $serverId);
            $variablesCreated = ServerVariable::createOrUpdateServerVariables($serverId, $variables);
            if (!$variablesCreated) {
                // Log the error but don't fail the server creation
                App::getInstance(true)->getLogger()->error('Failed to create server variables for server ID: ' . $serverId);
            } else {
                App::getInstance(true)->getLogger()->debug('Successfully created server variables for server ID: ' . $serverId);
            }
        } else {
            App::getInstance(true)->getLogger()->info('No server variables provided for server ID: ' . $serverId);
        }

        if ($mountIdsForCreate !== null) {
            if (!Mount::syncServerMounts((int) $serverId, $mountIdsForCreate)) {
                Server::hardDeleteServer($serverId);

                return ApiResponse::error('Failed to attach mounts to the new server', 'MOUNT_SYNC_FAILED', 500);
            }
        }

        if ($restoreBackup !== null) {
            $actorId = isset($request->attributes->get('user')['id']) ? (int) $request->attributes->get('user')['id'] : null;
            if (!\App\Services\Backup\ServerFromBackupService::queueRestore((int) $serverId, $restoreBackup, $restoreStartOnCompletion, $actorId)) {
                Server::hardDeleteServer($serverId);

                return ApiResponse::error('Failed to queue the backup restore for the new server', 'RESTORE_QUEUE_FAILED', 500);
            }
        }

        $scheme = $nodeInfo['scheme'];
        $host = $nodeInfo['fqdn'];
        $port = $nodeInfo['daemonListen'];
        $token = $nodeInfo['daemon_token'];

        $timeout = (int) 30;

        try {
            $wings = new Wings(
                $host,
                $port,
                $scheme,
                $token,
                $timeout,
                WingsUrlHelper::isBehindProxy($nodeInfo)
            );

            $wingsData = [
                'uuid' => $data['uuid'],
                // A server created from a backup starts after its files were restored instead.
                'start_on_completion' => $restoreBackup === null,
            ];

            $response = $wings->getServer()->createServer($wingsData);
            if (!$response->isSuccessful()) {
                $error = $response->getError();
                if ($response->getStatusCode() === 400) {
                    Server::hardDeleteServer($serverId);

                    return ApiResponse::error('Invalid server configuration: ' . $error, 'INVALID_SERVER_CONFIG', 400);
                } elseif ($response->getStatusCode() === 401) {
                    Server::hardDeleteServer($serverId);

                    return ApiResponse::error('Unauthorized access to Wings daemon', 'WINGS_UNAUTHORIZED', 401);
                } elseif ($response->getStatusCode() === 403) {
                    Server::hardDeleteServer($serverId);

                    return ApiResponse::error('Forbidden access to Wings daemon', 'WINGS_FORBIDDEN', 403);
                } elseif ($response->getStatusCode() === 422) {
                    Server::hardDeleteServer($serverId);

                    return ApiResponse::error('Invalid server data: ' . $error, 'INVALID_SERVER_DATA', 422);
                }
                Server::hardDeleteServer($serverId);

                return ApiResponse::error('Failed to create server in Wings: ' . $error, 'WINGS_ERROR', $response->getStatusCode());
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to create server in Wings: ' . $e->getMessage());
            Server::hardDeleteServer($serverId);

            return ApiResponse::error('Failed to create server in Wings: ' . $e->getMessage(), 'FAILED_TO_CREATE_SERVER_IN_WINGS', 500);
        }

        // The server exists in the panel and on Wings from here on. Logging, plugin events and the
        // email are best effort: a failure there must not turn a created server into an error
        // (billing systems would retry and the panel would already have the server).
        $logger = App::getInstance(true)->getLogger();
        try {
            Activity::createActivity([
                'user_uuid' => $request->attributes->get('user')['uuid'] ?? null,
                'name' => 'create_server',
                'context' => 'Created a new server ' . $data['name'],
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);
        } catch (\Throwable $e) {
            $logger->error('Server ' . $serverId . ' created, but the activity could not be recorded: ' . $e->getMessage());
        }

        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            try {
                $eventManager->emit(
                    ServerEvent::onServerCreated(),
                    [
                        'server_id' => $serverId,
                        'server_data' => $data,
                        'created_by' => $request->attributes->get('user'),
                    ]
                );
            } catch (\Throwable $e) {
                $logger->error('Server ' . $serverId . ' created, but a server-created event listener failed: ' . $e->getMessage());
            }
        }

        WebhookDispatcher::dispatch('server.created', static fn (): array => [
            'server' => WebhookPayloads::server(Server::getServerById((int) $serverId)),
            'actor' => WebhookPayloads::actor($request->attributes->get('user')),
        ]);

        try {
            $allocation = Allocation::getAllocationById($data['allocation_id']);
            $appUrl = $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems');
            $createdServer = Server::getServerById((int) $serverId);
            $uuidShort = is_array($createdServer) ? (string) ($createdServer['uuidShort'] ?? '') : '';
            if ($user !== null) {
                ServerCreated::send([
                    'email' => $user['email'],
                    'subject' => 'New server created on ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_url' => $appUrl,
                    'first_name' => $user['first_name'],
                    'last_name' => $user['last_name'],
                    'username' => $user['username'],
                    'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                    'uuid' => $user['uuid'],
                    'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                    'server_name' => $data['name'],
                    'server_ip' => is_array($allocation) ? $allocation['ip'] . ':' . $allocation['port'] : '',
                    'panel_url' => MailTemplateSupport::joinUrl($appUrl, 'dashboard'),
                    'server_url' => MailTemplateSupport::serverUrl($appUrl, $uuidShort),
                ]);
            }
        } catch (\Throwable $e) {
            $logger->error('Server ' . $serverId . ' created, but the server created email could not be sent: ' . $e->getMessage());
        }

        $created = [
            'server_id' => $serverId,
            'restore_backup_uuid' => $restoreBackup !== null ? (string) $restoreBackup['uuid'] : null,
        ];
        if ($placement !== null) {
            $created['node_id'] = (int) $data['node_id'];
            $created['allocation_id'] = (int) $data['allocation_id'];
            $created['placement'] = $placement;
        }

        return ApiResponse::success($created, $restoreBackup !== null ? 'Server created; the backup is restored once the node has set it up' : 'Server created successfully', 201);
    }

    #[OA\Get(
        path: '/api/admin/servers/placement/preview',
        summary: 'Preview automatic node selection',
        description: 'Shows which node (and allocation) a server with these limits would be placed on, with the ranking and the reason each other node was skipped. Nothing is created or reserved.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(name: 'memory', in: 'query', required: false, schema: new OA\Schema(type: 'integer'), description: 'Memory limit in MB (0 = unlimited)'),
            new OA\Parameter(name: 'disk', in: 'query', required: false, schema: new OA\Schema(type: 'integer'), description: 'Disk limit in MB (0 = unlimited)'),
            new OA\Parameter(name: 'location_id', in: 'query', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'node_ids', in: 'query', required: false, schema: new OA\Schema(type: 'string'), description: 'Comma separated node IDs to consider'),
            new OA\Parameter(name: 'mount_ids', in: 'query', required: false, schema: new OA\Schema(type: 'string'), description: 'Comma separated mount IDs the server will get'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Chosen node, allocation and ranking (node is null when nothing fits)'),
            new OA\Response(response: 400, description: 'Automatic node selection is turned off or a parameter is invalid'),
        ]
    )]
    public function placementPreview(Request $request): Response
    {
        if (!NodePlacementService::isEnabled()) {
            return ApiResponse::error('Automatic node selection is turned off in the panel settings', 'AUTO_NODE_DISABLED', 400);
        }
        $memory = $request->query->get('memory', 0);
        $disk = $request->query->get('disk', 0);
        if (!is_numeric($memory) || (int) $memory < 0 || !is_numeric($disk) || (int) $disk < 0) {
            return ApiResponse::error('memory and disk must be non-negative integers', 'INVALID_DATA_TYPE', 400);
        }
        $locationId = $request->query->get('location_id');
        if ($locationId !== null && $locationId !== '' && (!is_numeric($locationId) || (int) $locationId < 1)) {
            return ApiResponse::error('location_id must be a positive integer', 'INVALID_DATA_TYPE', 400);
        }
        $nodeIds = self::parseIdList($request->query->get('node_ids'));
        $mountIds = self::parseIdList($request->query->get('mount_ids'));
        if ($nodeIds === null || $mountIds === null) {
            return ApiResponse::error('node_ids and mount_ids must be comma separated positive integers', 'INVALID_DATA_TYPE', 400);
        }

        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        if ($allowedNodeIds !== null) {
            $nodeIds = $nodeIds === [] ? $allowedNodeIds : array_values(array_intersect($nodeIds, $allowedNodeIds));
            if ($nodeIds === []) {
                return ApiResponse::error('No eligible nodes are available in your visibility scope', 'NO_VISIBLE_NODES', 422);
            }
        }

        $result = NodePlacementService::place(
            (int) $memory,
            (int) $disk,
            is_numeric($locationId) ? (int) $locationId : null,
            $nodeIds === [] ? null : $nodeIds,
            $mountIds
        );
        if ($allowedNodeIds !== null) {
            $allowedLookup = array_fill_keys($allowedNodeIds, true);
            $result['ranked'] = array_values(array_filter($result['ranked'], static fn (array $row): bool => isset($allowedLookup[(int) $row['node_id']])));
            $result['excluded'] = array_values(array_filter($result['excluded'], static fn (array $row): bool => isset($allowedLookup[(int) $row['node_id']])));
        }

        $allocation = null;
        if ($result['node'] !== null) {
            $picked = NodePlacementService::pickAllocation((int) $result['node']['node_id']);
            $allocation = $picked === null ? null : ['id' => (int) $picked['id'], 'ip' => $picked['ip'], 'port' => (int) $picked['port']];
        }

        return ApiResponse::success([
            'node' => $result['node'],
            'allocation' => $allocation,
            'ranked' => $result['ranked'],
            'excluded' => $result['excluded'],
        ], 'Placement preview');
    }

    #[OA\Patch(
        path: '/api/admin/servers/{id}',
        summary: 'Update server',
        description: 'Update an existing server with comprehensive validation, Wings synchronization, variable handling, and allocation management.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ServerUpdate')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server updated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'server', type: 'object', properties: [
                            new OA\Property(property: 'id', type: 'integer', description: 'Server ID'),
                            new OA\Property(property: 'uuid', type: 'string', description: 'Server UUID'),
                            new OA\Property(property: 'uuidShort', type: 'string', description: 'Short server UUID'),
                            new OA\Property(property: 'name', type: 'string', description: 'Server name'),
                            new OA\Property(property: 'description', type: 'string', description: 'Server description'),
                            new OA\Property(property: 'startup', type: 'string', description: 'Server startup command'),
                            new OA\Property(property: 'image', type: 'string', description: 'Server Docker image'),
                            new OA\Property(property: 'status', type: 'string', description: 'Server status'),
                            new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', description: 'Last update timestamp'),
                        ]),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid JSON, invalid data types, validation errors, invalid foreign keys, or allocation in use'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update server, Wings sync error, or variables update failed'),
        ]
    )]
    public function update(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        if (empty($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        // Prevent updating primary keys
        unset($data['id'], $data['uuid'], $data['uuidShort']);

        // System servers have no owner. Turning one into a user server needs an owner; turning a user
        // server into a system server drops the owner and its subusers once the update is saved.
        $wasSystemServer = Server::isSystem($server);
        $willBeSystemServer = $wasSystemServer;
        if (array_key_exists('is_system', $data)) {
            $parsedSystem = filter_var($data['is_system'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsedSystem === null) {
                return ApiResponse::error('is_system must be true or false', 'INVALID_DATA_TYPE', 400);
            }
            $willBeSystemServer = $parsedSystem;
            unset($data['is_system']);
        }
        if ($willBeSystemServer) {
            unset($data['owner_id']);
        } elseif ($wasSystemServer && (!isset($data['owner_id']) || !is_numeric($data['owner_id']) || (int) $data['owner_id'] <= 0)) {
            return ApiResponse::error('Choose an owner to turn this system server into a user server', 'OWNER_REQUIRED', 400);
        }
        if (empty($data) && $willBeSystemServer === $wasSystemServer) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        $mountIdsToSync = null;
        if (array_key_exists('mount_ids', $data)) {
            if (!is_array($data['mount_ids'])) {
                return ApiResponse::error('mount_ids must contain only positive integers', 'INVALID_MOUNTS', 400);
            }
            $parsedMount = self::parseStrictPositiveIntegerIds($data['mount_ids'], 'mount_ids');
            if ($parsedMount instanceof Response) {
                return $parsedMount;
            }
            $mountIdsToSync = $parsedMount;
        }
        unset($data['mount_ids']);

        if (array_key_exists('backup_retention_mode', $data)) {
            $rawBr = $data['backup_retention_mode'];
            if ($rawBr === null || $rawBr === '') {
                $data['backup_retention_mode'] = null;
            } elseif (!is_string($rawBr)) {
                return ApiResponse::error('backup_retention_mode must be a string or null', 'INVALID_DATA_TYPE', 400);
            } else {
                $t = strtolower(trim($rawBr));
                if (in_array($t, ['inherit', 'panel', 'default'], true)) {
                    $data['backup_retention_mode'] = null;
                } elseif ($t === BackupFifoEviction::MODE_FIFO_ROLLING || $t === BackupFifoEviction::MODE_HARD_LIMIT) {
                    $data['backup_retention_mode'] = $t;
                } else {
                    return ApiResponse::error(
                        'Invalid backup_retention_mode. Use hard_limit, fifo_rolling, inherit, or null.',
                        'INVALID_BACKUP_RETENTION',
                        400
                    );
                }
            }
        }

        // Bandwidth overrides: null or '' = panel default, 0 = unlimited / no speed limit.
        $bandwidthFields = [
            'bandwidth_limit_gb' => [ServerBandwidth::MAX_QUOTA_GB, 'INVALID_SERVER_BANDWIDTH_QUOTA', 'Traffic quota must be empty (panel default) or a whole number of GB from 0 to 10000000'],
            'bandwidth_rate_limit_mbit' => [ServerBandwidth::MAX_MBIT, 'INVALID_SERVER_BANDWIDTH_RATE', 'Speed limit must be empty (panel default) or a whole number of Mbit/s from 0 to 100000'],
            'bandwidth_rate_limit_in_mbit' => [ServerBandwidth::MAX_MBIT, 'INVALID_SERVER_BANDWIDTH_RATE', 'Download limit must be empty (same as the speed limit) or a whole number of Mbit/s from 0 to 100000'],
            'bandwidth_rate_limit_out_mbit' => [ServerBandwidth::MAX_MBIT, 'INVALID_SERVER_BANDWIDTH_RATE', 'Upload limit must be empty (same as the speed limit) or a whole number of Mbit/s from 0 to 100000'],
            'bandwidth_bonus_gb' => [ServerBandwidth::MAX_QUOTA_GB, 'INVALID_SERVER_BANDWIDTH_BONUS', 'Bonus traffic must be empty or a whole number of GB from 0 to 10000000'],
        ];
        foreach ($bandwidthFields as $bwField => [$bwMax, $bwCode, $bwMessage]) {
            if (!array_key_exists($bwField, $data)) {
                continue;
            }
            $parsedBw = ServerBandwidth::parseOverride($data[$bwField], $bwMax);
            if (!$parsedBw['ok']) {
                return ApiResponse::error($bwMessage, $bwCode, 400);
            }
            $data[$bwField] = $parsedBw['value'];
        }
        // A direction limit of 0 means the same as the shared speed limit, stored as NULL.
        foreach (['bandwidth_rate_limit_in_mbit', 'bandwidth_rate_limit_out_mbit'] as $bwField) {
            if (array_key_exists($bwField, $data) && $data[$bwField] === 0) {
                $data[$bwField] = null;
            }
        }
        // Bonus traffic is for the current quota period only and ends with it.
        unset($data['bandwidth_bonus_period']);
        if (array_key_exists('bandwidth_bonus_gb', $data)) {
            $bonusGb = (int) ($data['bandwidth_bonus_gb'] ?? 0);
            $data['bandwidth_bonus_gb'] = $bonusGb > 0 ? $bonusGb : null;
            $data['bandwidth_bonus_period'] = $bonusGb > 0 ? ServerBandwidth::periodKey((string) ServerBandwidth::settings()['period']) : null;
        }

        // Prevent direct modification of node_id - use server transfer instead
        if (isset($data['node_id'])) {
            return ApiResponse::error('Cannot change node_id directly. Use the server transfer feature to move servers between nodes.', 'NODE_CHANGE_NOT_ALLOWED', 400);
        }

        // Validate data types for numeric fields
        $numericFields = ['node_id', 'owner_id', 'memory', 'swap', 'disk', 'io', 'cpu', 'allocation_id', 'realms_id', 'spell_id', 'allocation_limit', 'database_limit', 'backup_limit'];
        // Nullable columns: servers created without these limits store NULL, and the edit form sends
        // that back unchanged. Rejecting it made every save of such a server fail.
        $nullableNumericFields = ['allocation_limit', 'database_limit'];
        foreach ($data as $field => $value) {
            if ($value === null && in_array($field, $nullableNumericFields, true)) {
                continue;
            }
            if (in_array($field, $numericFields)) {
                if ($field === 'swap') {
                    if (!is_numeric($value) || (int) $value < -1) {
                        return ApiResponse::error('Swap must be -1 (unlimited), 0 (disabled), or a positive integer', 'INVALID_DATA_TYPE', 400);
                    }
                } else {
                    if (!is_numeric($value) || (int) $value < 0) {
                        return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a non-negative integer', 'INVALID_DATA_TYPE', 400);
                    }
                }
            }
        }

        // Disk quota: only checked when the change gives the owner more disk (or moves the server to another owner),
        // so servers already above a newly lowered quota can still be edited or shrunk.
        $newOwner = isset($data['owner_id']) ? (int) $data['owner_id'] : (int) $server['owner_id'];
        $oldDisk = (int) $server['disk'];
        $newDisk = isset($data['disk']) ? (int) $data['disk'] : $oldDisk;
        $grows = $newDisk === 0 ? $oldDisk !== 0 : ($oldDisk !== 0 && $newDisk > $oldDisk);
        if (!$willBeSystemServer && ($newOwner !== (int) ($server['owner_id'] ?? 0) || $grows)) {
            $quotaError = DiskQuota::check($newOwner, $newDisk, $id);
            if ($quotaError !== null) {
                return ApiResponse::error($quotaError['message'], $quotaError['code'], 422);
            }
        }

        // Validate threads if provided
        if (array_key_exists('threads', $data)) {
            if ($data['threads'] === null || (is_string($data['threads']) && trim($data['threads']) === '')) {
                // ok - treated as null/unset later
            } elseif (!is_string($data['threads'])) {
                return ApiResponse::error('Threads must be a string (e.g. "0,1,3" or "0-1,3")', 'INVALID_DATA_TYPE', 400);
            } else {
                $t = trim((string) $data['threads']);
                if (!preg_match('/^\s*(\d+|\d+-\d+)(\s*,\s*(\d+|\d+-\d+))*\s*$/', $t)) {
                    return ApiResponse::error('Invalid threads format. Use numbers, commas, and ranges like 0,1,3 or 0-1,3.', 'INVALID_THREADS_FORMAT', 400);
                }
            }
        }

        // Validate string fields
        $stringFields = ['name', 'description', 'startup', 'image', 'external_id', 'status'];
        foreach ($data as $field => $value) {
            if (in_array($field, $stringFields) && isset($data[$field])) {
                // Description can be null or empty string (both are allowed)
                if ($field === 'description') {
                    if ($value === null) {
                        // Null is allowed, skip further validation
                        continue;
                    }
                    if (!is_string($value)) {
                        return ApiResponse::error('Description must be a string or null', 'INVALID_DATA_TYPE', 400);
                    }
                    // Convert empty string to null
                    if (trim($value) === '') {
                        $data[$field] = null;
                    }
                    continue;
                }

                // For other string fields, must be a string
                if (!is_string($value)) {
                    return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a string', 'INVALID_DATA_TYPE', 400);
                }
                if (trim($value) === '' && in_array($field, ['name', 'startup', 'image'])) {
                    return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' cannot be empty', 'INVALID_DATA_TYPE', 400);
                }
            }
        }

        // Validate expires_at field if provided
        if (array_key_exists('expires_at', $data)) {
            if ($data['expires_at'] === null || $data['expires_at'] === '') {
                $data['expires_at'] = null;
            } elseif (!is_string($data['expires_at'])) {
                return ApiResponse::error('Expires at must be a valid datetime string or null', 'INVALID_DATA_TYPE', 400);
            } else {
                // Validate datetime format
                $datetime = \DateTime::createFromFormat('Y-m-d\TH:i', $data['expires_at']);
                if (!$datetime) {
                    return ApiResponse::error('Expires at must be in format YYYY-MM-DDTHH:MM', 'INVALID_DATETIME_FORMAT', 400);
                }
                // Convert to MySQL datetime format
                $data['expires_at'] = $datetime->format('Y-m-d H:i:s');
            }
        }

        // Validate boolean fields
        $booleanFields = ['skip_scripts', 'skip_zerotrust', 'show_on_status', 'auto_start', 'oom_disabled', 'oom_killer'];
        foreach ($data as $field => $value) {
            if (in_array($field, $booleanFields) && isset($data[$field])) {
                if (!is_bool($value) && !in_array($value, [0, 1, '0', '1'], true)) {
                    return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . ' must be a boolean value', 'INVALID_DATA_TYPE', 400);
                }
            }
        }

        if (array_key_exists('auto_start_delay', $data)) {
            if (!is_numeric($data['auto_start_delay']) || (int) $data['auto_start_delay'] < 0 || (int) $data['auto_start_delay'] > 3600) {
                return ApiResponse::error('Auto start delay must be between 0 and 3600 seconds', 'INVALID_AUTO_START_DELAY', 400);
            }
            $data['auto_start_delay'] = (int) $data['auto_start_delay'];
        }

        // Validate status field if provided
        if (isset($data['status'])) {
            $validStatuses = ['installing', 'install_failed', 'suspended', 'running', 'stopping', 'stopped', 'starting', 'restarting', 'backuping', 'restoring_backup', 'deleting_backup', 'transferring', 'offline'];
            if (!in_array($data['status'], $validStatuses, true)) {
                return ApiResponse::error('Invalid status value. Must be one of: ' . implode(', ', $validStatuses), 'INVALID_STATUS', 400);
            }
        }

        // Validate field lengths
        $lengthRules = [
            'name' => [1, 191],
            'description' => [0, 65535],
            'startup' => [1, 65535],
            'image' => [1, 191],
            'external_id' => [0, 191],
        ];

        foreach ($data as $field => $value) {
            if (isset($lengthRules[$field])) {
                // Skip validation for null values (description can be null)
                if ($value === null) {
                    continue;
                }
                $len = strlen($value);
                [$min, $max] = $lengthRules[$field];
                if ($len < $min) {
                    return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be at least $min characters long", 'INVALID_DATA_LENGTH', 400);
                }
                if ($len > $max) {
                    return ApiResponse::error(ucfirst(str_replace('_', ' ', $field)) . " must be less than $max characters long", 'INVALID_DATA_LENGTH', 400);
                }
            }
        }

        if (isset($data['external_id']) && is_string($data['external_id']) && trim($data['external_id']) !== '') {
            // Store exactly what was checked, so later lookups find it.
            $data['external_id'] = trim($data['external_id']);
            $externalHolder = Server::getServerByExternalId($data['external_id']);
            if ($externalHolder && (int) $externalHolder['id'] !== $id) {
                $details = NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($externalHolder['node_id'] ?? 0))
                    ? ['server_id' => (int) $externalHolder['id']]
                    : [];

                return ApiResponse::error('Another server already uses this external_id', 'EXTERNAL_ID_IN_USE', 409, $details);
            }
        }

        // Validate resource limits (also allow 0 for unlimited)
        if (isset($data['memory']) && $data['memory'] !== 0 && ($data['memory'] < 128 || $data['memory'] > 1048576)) {
            return ApiResponse::error('Memory must be between 128 MB and 1TB', 'INVALID_MEMORY_LIMIT', 400);
        }
        if (isset($data['swap']) && $data['swap'] !== 0 && $data['swap'] !== -1 && ($data['swap'] < 1 || $data['swap'] > 1048576)) {
            return ApiResponse::error('Swap must be -1 (unlimited), 0 (disabled), or between 1 MB and 1TB', 'INVALID_SWAP_LIMIT', 400);
        }
        if (isset($data['disk']) && $data['disk'] !== 0 && ($data['disk'] < 128 || $data['disk'] > 10485760)) {
            return ApiResponse::error('Disk must be between 128 MB and 10TB', 'INVALID_DISK_LIMIT', 400);
        }
        if (isset($data['io']) && ($data['io'] < 10 || $data['io'] > 1000)) {
            return ApiResponse::error('IO must be between 10 and 1000', 'INVALID_IO_LIMIT', 400);
        }
        if (isset($data['cpu']) && $data['cpu'] !== 0 && $data['cpu'] > 1000000) {
            return ApiResponse::error('CPU must be between 0 and 1,000,000', 'INVALID_CPU_LIMIT', 400);
        }

        // Validate foreign key relationships if being updated
        if (isset($data['owner_id']) && !User::getUserById((int) $data['owner_id'])) {
            return ApiResponse::error('Invalid owner_id: User not found', 'INVALID_OWNER_ID', 400);
        }
        if (isset($data['node_id']) && !Node::getNodeById($data['node_id'])) {
            return ApiResponse::error('Invalid node_id: Node not found', 'INVALID_NODE_ID', 400);
        }
        if (isset($data['allocation_id'])) {
            if (!Allocation::getAllocationById($data['allocation_id'])) {
                return ApiResponse::error('Invalid allocation_id: Allocation not found', 'INVALID_ALLOCATION_ID', 400);
            }
            // Check if the new allocation is already in use by another server
            $existingServer = Server::getServerByAllocationId($data['allocation_id']);
            if ($existingServer && $existingServer['id'] !== $id) {
                return ApiResponse::error('Allocation is already in use by another server', 'ALLOCATION_IN_USE', 400);
            }
        }
        if (isset($data['realms_id']) && !Realm::getById($data['realms_id'])) {
            return ApiResponse::error('Invalid realms_id: Realm not found', 'INVALID_REALM_ID', 400);
        }
        if (isset($data['spell_id']) && !Spell::getSpellById($data['spell_id'])) {
            return ApiResponse::error('Invalid spell_id: Spell not found', 'INVALID_SPELL_ID', 400);
        }

        // Check if spell is changing
        $spellChanged = false;
        $oldSpellId = (int) $server['spell_id'];
        if (isset($data['spell_id'])) {
            $newSpellId = (int) $data['spell_id'];
            if ($newSpellId !== $oldSpellId && $newSpellId > 0) {
                $spellChanged = true;

                // Validate spell exists
                $newSpell = Spell::getSpellById($newSpellId);
                if (!$newSpell) {
                    return ApiResponse::error('Invalid spell_id: Spell not found', 'INVALID_SPELL_ID', 404);
                }

                // Update realm_id to match the new spell's realm (allow cross-realm spell changes)
                $newRealmId = (int) $newSpell['realm_id'];
                if ($newRealmId !== (int) $server['realms_id']) {
                    $data['realms_id'] = $newRealmId;
                }
            }
        }

        // Handle variables if provided (similar to user controller)
        $variablesPayload = null;
        if (isset($data['variables'])) {
            if (!is_array($data['variables'])) {
                return ApiResponse::error('Invalid variables payload', 'INVALID_VARIABLES', 400);
            }

            // Build a map of spell env_variable => id for the active/new spell
            $activeSpellId = isset($data['spell_id']) ? (int) $data['spell_id'] : (int) $server['spell_id'];
            $spellVars = SpellVariable::getVariablesBySpellId($activeSpellId);
            $envToId = [];
            foreach ($spellVars as $sv) {
                $envToId[$sv['env_variable']] = (int) $sv['id'];
            }

            $variablesPayload = [];

            // Two accepted formats:
            // 1) Array of { variable_id, variable_value }
            // 2) Associative map of env_variable => value
            $looksLikeArrayFormat = !empty($data['variables']) && isset($data['variables'][0]) && is_array($data['variables'][0]) && (isset($data['variables'][0]['variable_id']) || isset($data['variables'][0]['variable_value']));

            if ($looksLikeArrayFormat) {
                foreach ($data['variables'] as $item) {
                    if (is_array($item) && isset($item['variable_id']) && array_key_exists('variable_value', $item)) {
                        $varId = (int) $item['variable_id'];
                        $varVal = (string) $item['variable_value'];
                        if ($varId <= 0) {
                            return ApiResponse::error('Invalid variable_id in variables payload', 'INVALID_VARIABLE_ID', 400);
                        }
                        $variablesPayload[] = [
                            'variable_id' => $varId,
                            'variable_value' => $varVal,
                        ];
                    } else {
                        return ApiResponse::error('Invalid variables item format', 'INVALID_VARIABLE_ITEM', 400);
                    }
                }
            } else {
                // Treat as env map format
                foreach ($data['variables'] as $env => $value) {
                    if (!is_string($env)) {
                        return ApiResponse::error('Invalid variables map: env_variable keys must be strings', 'INVALID_VARIABLES_MAP', 400);
                    }
                    if (!array_key_exists($env, $envToId)) {
                        // Skip unknown env variables silently (or log) rather than failing the whole request
                        continue;
                    }
                    $variablesPayload[] = [
                        'variable_id' => $envToId[$env],
                        'variable_value' => (string) $value,
                    ];
                }
            }
        }

        // Update the server fields (exclude variables from direct update payload)
        $serverUpdateData = $data;
        unset($serverUpdateData['variables'], $serverUpdateData['mount_ids']);

        // Map oom_killer to oom_disabled for DB
        if (array_key_exists('oom_killer', $serverUpdateData)) {
            $serverUpdateData['oom_disabled'] = ($serverUpdateData['oom_killer'] ? 0 : 1);
            unset($serverUpdateData['oom_killer']);
        }

        $unknownFields = Database::unknownColumns(Server::getTableName(), $serverUpdateData);
        if ($unknownFields !== []) {
            return ApiResponse::error('Unknown field(s): ' . implode(', ', $unknownFields), 'UNKNOWN_FIELDS', 400);
        }

        // Normalize threads: empty string -> null (leave string if provided)
        if (array_key_exists('threads', $serverUpdateData)) {
            if ($serverUpdateData['threads'] === null) {
                // keep null
            } elseif (is_string($serverUpdateData['threads']) && trim($serverUpdateData['threads']) === '') {
                $serverUpdateData['threads'] = null;
            }
        }

        /** @var list<array{variable_id: int, variable_value: string}>|null Rows to insert after spell change (DB write deferred to transaction). */
        $spellChangeVariableRows = null;
        if ($spellChanged) {
            $newSpellId = (int) $data['spell_id'];
            $newSpell = Spell::getSpellById($newSpellId);

            if ($newSpell) {
                if (!isset($data['startup']) && !empty($newSpell['startup'])) {
                    $serverUpdateData['startup'] = $newSpell['startup'];
                }
                if (!isset($data['image']) && !empty($newSpell['docker_images'])) {
                    $resolvedImage = Spell::resolveDefaultDockerImage($newSpell);
                    if ($resolvedImage !== null) {
                        $serverUpdateData['image'] = $resolvedImage;
                    }
                }
            }

            $newSpellVariables = SpellVariable::getVariablesBySpellId($newSpellId);

            if ($variablesPayload !== null && $variablesPayload !== []) {
                $spellVarMap = [];
                foreach ($newSpellVariables as $sv) {
                    $spellVarMap[(int) $sv['id']] = $sv;
                }

                $validatedVariables = [];
                foreach ($variablesPayload as $item) {
                    $varId = (int) $item['variable_id'];
                    $val = (string) $item['variable_value'];

                    if (!isset($spellVarMap[$varId])) {
                        return ApiResponse::error('Variable does not belong to the selected spell: ' . $varId, 'INVALID_VARIABLE_SCOPE', 422);
                    }

                    $validatedVariables[] = [
                        'variable_id' => $varId,
                        'variable_value' => $val,
                    ];
                }

                $spellChangeVariableRows = $validatedVariables;
            } else {
                $spellChangeVariableRows = [];
                foreach ($newSpellVariables as $sv) {
                    $spellChangeVariableRows[] = [
                        'variable_id' => (int) $sv['id'],
                        'variable_value' => (string) ($sv['default_value'] ?? ''),
                    ];
                }
            }

            $byVarId = [];
            foreach ($spellChangeVariableRows as $row) {
                $byVarId[(int) $row['variable_id']] = (string) $row['variable_value'];
            }
            foreach ($newSpellVariables as $sv) {
                if (strpos((string) ($sv['rules'] ?? ''), 'required') === false) {
                    continue;
                }
                $vid = (int) $sv['id'];
                $submitted = $byVarId[$vid] ?? null;
                $effective = ($submitted !== null && $submitted !== '' && trim($submitted) !== '')
                    ? $submitted
                    : (string) ($sv['default_value'] ?? '');
                if ($effective === '' || trim($effective) === '') {
                    return ApiResponse::error(
                        'Missing required variable for new spell: ' . $vid,
                        'MISSING_REQUIRED_VARIABLE',
                        422
                    );
                }
            }
        }

        // Normalize integer/boolean fields to avoid empty-string writes
        $intFields = [
            'node_id',
            'owner_id',
            'memory',
            'swap',
            'disk',
            'io',
            'cpu',
            'allocation_id',
            'realms_id',
            'spell_id',
            'allocation_limit',
            'database_limit',
            'backup_limit',
            'skip_scripts',
            'skip_zerotrust',
            'show_on_status',
            'auto_start',
            'auto_start_delay',
            'oom_disabled',
            'suspended',
        ];
        foreach ($intFields as $f) {
            if (array_key_exists($f, $serverUpdateData)) {
                $value = $serverUpdateData[$f];
                // Treat empty string as "not provided" to avoid SQL errors
                if ($value === '' || $value === null) {
                    unset($serverUpdateData[$f]);
                } else {
                    // Coerce booleans/strings to int for DB
                    $serverUpdateData[$f] = (int) $value;
                }
            }
        }

        if ($willBeSystemServer !== $wasSystemServer) {
            $serverUpdateData['is_system'] = $willBeSystemServer ? 1 : 0;
        }
        if ($willBeSystemServer && !$wasSystemServer) {
            $serverUpdateData['owner_id'] = null;
        }

        $effectiveNodeId = (int) $server['node_id'];
        $effectiveSpellId = array_key_exists('spell_id', $serverUpdateData)
            ? (int) $serverUpdateData['spell_id']
            : (int) $server['spell_id'];
        if ($mountIdsToSync !== null) {
            $mErr = Mount::validateMountIdsForContext($effectiveNodeId, $effectiveSpellId, $mountIdsToSync);
            if ($mErr !== null) {
                return ApiResponse::error($mErr, 'INVALID_MOUNTS', 422);
            }
        }

        // Handle owner change: deauthorize old owner from Wings before updating
        // Note: server table stores owner_id (integer), not UUID, so we need to look up the User record
        $ownerChanging = (isset($data['owner_id']) && (int) $data['owner_id'] !== (int) ($server['owner_id'] ?? 0))
            || ($willBeSystemServer && !$wasSystemServer);
        if ($ownerChanging && $server['owner_id'] !== null) {
            $oldOwner = User::getUserById((int) $server['owner_id']);
            if ($oldOwner && isset($oldOwner['uuid']) && !empty($oldOwner['uuid'])) {
                $oldOwnerUuid = $oldOwner['uuid'];

                // Get node info for Wings connection
                $nodeInfo = Node::getNodeById($server['node_id']);
                if ($nodeInfo) {
                    try {
                        $wings = new Wings(
                            $nodeInfo['fqdn'],
                            $nodeInfo['daemonListen'],
                            $nodeInfo['scheme'],
                            $nodeInfo['daemon_token'],
                            30,
                            WingsUrlHelper::isBehindProxy($nodeInfo)
                        );

                        // Deauthorize old owner from Wings
                        $response = $wings->getServer()->deAuthUser($oldOwnerUuid, $server['uuid']);
                        if (!$response->isSuccessful()) {
                            App::getInstance(true)->getLogger()->warning('Failed to deauthorize old owner from Wings during server ownership change: ' . $response->getError() . ' (server_id: ' . $id . ', old_owner_id: ' . $server['owner_id'] . ')');
                            // Don't fail the update, just log the warning
                        }
                    } catch (\Exception $e) {
                        App::getInstance(true)->getLogger()->error('Exception while deauthorizing old owner from Wings: ' . $e->getMessage() . ' (server_id: ' . $id . ', old_owner_id: ' . $server['owner_id'] . ')');
                        // Don't fail the update, just log the error
                    }
                } else {
                    App::getInstance(true)->getLogger()->warning('Node not found for deauthorization during server ownership change (server_id: ' . $id . ', node_id: ' . $server['node_id'] . ')');
                }
            } else {
                App::getInstance(true)->getLogger()->warning('Old owner not found or missing UUID during server ownership change (server_id: ' . $id . ', old_owner_id: ' . $server['owner_id'] . ')');
            }
        }

        // Log the data being sent for debugging
        App::getInstance(true)->getLogger()->debug('Updating server ID ' . $id . ' with data: ' . json_encode($serverUpdateData));

        $pdo = Database::getPdoConnection();
        $pdo->beginTransaction();
        try {
            if ($spellChanged) {
                if (!ServerVariable::deleteServerVariablesByServerId((int) $id, $pdo)) {
                    $pdo->rollBack();

                    return ApiResponse::error('Failed to delete old server variables', 'VARIABLES_DELETE_FAILED', 500);
                }
                if ($spellChangeVariableRows !== []) {
                    if (!ServerVariable::createOrUpdateServerVariables((int) $id, $spellChangeVariableRows, $pdo)) {
                        $pdo->rollBack();

                        return ApiResponse::error('Failed to create new server variables', 'VARIABLES_CREATE_FAILED', 500);
                    }
                }
            }

            $updated = Server::updateServerById($id, $serverUpdateData, $pdo);
            if (!$updated) {
                $pdo->rollBack();
                App::getInstance(true)->getLogger()->error('Server update failed for ID: ' . $id);

                return ApiResponse::error('Failed to update server. Check server logs for details.', 'FAILED_TO_UPDATE_SERVER', 500);
            }

            // Changing primary only updates which allocation is primary.
            // Never unassign the previous primary here - that drops extra ports on save.
            if (isset($data['allocation_id']) && (int) $data['allocation_id'] !== (int) $server['allocation_id']) {
                $newAllocation = Allocation::getById((int) $data['allocation_id']);
                if (!$newAllocation) {
                    $pdo->rollBack();

                    return ApiResponse::error('Allocation not found', 'ALLOCATION_NOT_FOUND', 404);
                }

                $newAllocationServerId = (int) ($newAllocation['server_id'] ?? 0);
                if ($newAllocationServerId !== 0 && $newAllocationServerId !== (int) $id) {
                    $pdo->rollBack();

                    return ApiResponse::error('Allocation is already assigned to another server', 'ALLOCATION_IN_USE', 400);
                }

                if ($newAllocationServerId === 0) {
                    $newAllocationClaimed = Allocation::assignToServer((int) $data['allocation_id'], (int) $id, $pdo);
                    if (!$newAllocationClaimed) {
                        $pdo->rollBack();
                        App::getInstance(true)->getLogger()->error('Failed to claim new allocation (ID: ' . $data['allocation_id'] . ') for server ID: ' . $id);

                        return ApiResponse::error('Failed to claim new allocation', 'ALLOCATION_UPDATE_FAILED', 500);
                    }
                }
            }

            if ($variablesPayload !== null && !$spellChanged) {
                $ok = ServerVariable::createOrUpdateServerVariables((int) $id, $variablesPayload, $pdo);
                if (!$ok) {
                    $pdo->rollBack();

                    return ApiResponse::error('Failed to update server variables', 'VARIABLES_UPDATE_FAILED', 500);
                }
            }

            if ($mountIdsToSync !== null) {
                if (!Mount::syncServerMounts((int) $id, $mountIdsToSync, $pdo)) {
                    $pdo->rollBack();

                    return ApiResponse::error('Failed to sync mounts', 'MOUNT_SYNC_FAILED', 500);
                }
            } elseif ($spellChanged) {
                if (!Mount::pruneServerMountsToMatchContext((int) $id, $pdo)) {
                    $pdo->rollBack();

                    return ApiResponse::error('Failed to update mounts after spell change', 'MOUNT_SYNC_FAILED', 500);
                }
            }

            $pdo->commit();
            if ($ownerChanging) {
                // The old owner picked the teams it was shared with; the new owner starts with none.
                TeamAccess::unshareFromAllTeams('server', (int) $id, (string) ($server['name'] ?? ''), (int) ($request->attributes->get('user')['id'] ?? 0) ?: null);
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            App::getInstance(true)->getLogger()->error('Server update transaction failed for ID ' . $id . ': ' . $e->getMessage());

            return ApiResponse::error('Failed to update server', 'SERVER_UPDATE_FAILED', 500);
        }

        if ($willBeSystemServer && !$wasSystemServer) {
            $this->detachUsersFromSystemServer($server);
        }

        // Sync with Wings when build/configuration fields change (including resource limits).
        // If spell changed, trigger reinstall instead of just sync.
        $shouldSyncWithWings = isset($data['node_id'])
            || isset($data['allocation_id'])
            || isset($data['spell_id'])
            || isset($data['variables'])
            || isset($data['image'])
            || isset($data['startup'])
            || isset($data['memory'])
            || isset($data['swap'])
            || isset($data['disk'])
            || isset($data['cpu'])
            || isset($data['io'])
            || array_key_exists('threads', $data)
            || array_key_exists('oom_killer', $data)
            || isset($data['allocation_limit'])
            || isset($data['database_limit'])
            || isset($data['backup_limit'])
            || array_key_exists('backup_retention_mode', $data)
            || array_key_exists('bandwidth_limit_gb', $data)
            || array_key_exists('bandwidth_rate_limit_mbit', $data)
            || array_key_exists('bandwidth_rate_limit_in_mbit', $data)
            || array_key_exists('bandwidth_rate_limit_out_mbit', $data)
            || array_key_exists('bandwidth_bonus_gb', $data)
            || $mountIdsToSync !== null
            || $spellChanged;

        if ($shouldSyncWithWings) {
            $nodeInfo = Node::getNodeById($data['node_id'] ?? $server['node_id']);
            if ($nodeInfo) {
                $scheme = $nodeInfo['scheme'];
                $host = $nodeInfo['fqdn'];
                $port = $nodeInfo['daemonListen'];
                $token = $nodeInfo['daemon_token'];

                $timeout = (int) 30;
                try {
                    $wings = new Wings(
                        $host,
                        $port,
                        $scheme,
                        $token,
                        $timeout,
                        WingsUrlHelper::isBehindProxy($nodeInfo)
                    );

                    // If spell changed, trigger reinstall instead of just sync
                    if ($spellChanged) {
                        $reinstallRequestedAt = new \DateTimeImmutable();
                        $response = $wings->getServer()->reinstallServer($server['uuid']);
                        if ($response->isSuccessful()) {
                            Server::markInstalling((int) $server['id'], $reinstallRequestedAt);
                        }

                        // Emit reinstall event
                        global $eventManager;
                        if (isset($eventManager) && $eventManager !== null) {
                            $eventManager->emit(
                                ServerEvent::onServerReinstalled(),
                                [
                                    'server' => Server::getServerById($id),
                                    'updated_by' => $request->attributes->get('user'),
                                ]
                            );
                        }
                        WebhookDispatcher::dispatch('server.reinstalled', static fn (): array => [
                            'server' => WebhookPayloads::server(Server::getServerById((int) $id)),
                            'actor' => WebhookPayloads::actor($request->attributes->get('user')),
                        ]);
                    } else {
                        $response = $wings->getServer()->syncServer($server['uuid']);
                    }

                    if (!$response->isSuccessful()) {
                        App::getInstance(true)->getLogger()->warning('Failed to ' . ($spellChanged ? 'reinstall' : 'sync') . ' server with Wings: ' . $response->getError());
                    }
                } catch (\Exception $e) {
                    App::getInstance(true)->getLogger()->error('Failed to ' . ($spellChanged ? 'reinstall' : 'sync') . ' server with Wings: ' . $e->getMessage());
                }
            }
        }

        // Log activity
        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'],
            'name' => 'update_server',
            'context' => 'Updated server ' . $server['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Get updated server data for response
        $updatedServer = Server::getServerById($id);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerUpdated(),
                [
                    'server' => $updatedServer,
                    'updated_data' => $data,
                    'updated_by' => $request->attributes->get('user'),
                ]
            );
        }

        WebhookDispatcher::dispatch('server.updated', static fn (): array => [
            'server' => WebhookPayloads::server($updatedServer),
            'changed' => WebhookPayloads::changedKeys($data),
            'actor' => WebhookPayloads::actor($request->attributes->get('user')),
        ]);

        return ApiResponse::success([
            'server' => [
                'id' => $updatedServer['id'],
                'uuid' => $updatedServer['uuid'],
                'uuidShort' => $updatedServer['uuidShort'],
                'name' => $updatedServer['name'],
                'description' => $updatedServer['description'],
                'startup' => $updatedServer['startup'],
                'image' => $updatedServer['image'],
                'status' => $updatedServer['status'],
                'updated_at' => $updatedServer['updated_at'] ?? null,
            ],
        ], 'Server updated successfully', 200);
    }

    #[OA\Delete(
        path: '/api/admin/servers/{id}',
        summary: 'Delete server',
        description: 'Permanently delete a server from the database and Wings daemon. Unclaims allocation and sends notification email to the server owner.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'keep_backups',
                in: 'query',
                description: 'Keep the server\'s finished backups so a new server can be created from them',
                required: false,
                schema: new OA\Schema(type: 'boolean')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid server configuration'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
            new OA\Response(response: 422, description: 'Unprocessable Entity - Invalid server data'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete server or Wings error'),
        ]
    )]
    public function delete(Request $request, int $id): Response
    {
        $app = App::getInstance(true);
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // keep_backups=1 keeps the server's finished backups so a new server can be created from them.
        // Decided before anything is removed: when the node cannot be asked, nothing is deleted.
        $keepBackups = filter_var($request->query->get('keep_backups', false), FILTER_VALIDATE_BOOLEAN);
        $keepPlan = null;
        if ($keepBackups) {
            try {
                $keepPlan = \App\Services\Backup\ServerFromBackupService::planKeepOnDelete($server, Node::getNodeById((int) $server['node_id']));
            } catch (\App\Services\Backup\ServerFromBackupException $e) {
                return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
            }
        }

        (new SubdomainCleanupService())->cleanupServerSubdomains((int) $server['id']);

        // Unclaim all allocations (primary + additional) before deleting the server
        $allAllocations = Allocation::getByServerId($id);
        if (!empty($allAllocations)) {
            $allocationIds = array_column($allAllocations, 'id');
            $allocationsUnclaimed = Allocation::unassignMultiple($allocationIds);
            if (!$allocationsUnclaimed) {
                App::getInstance(true)->getLogger()->error('Failed to unclaim allocations for server ID: ' . $id);
                // Continue with deletion even if unclaiming fails
            } else {
                App::getInstance(true)->getLogger()->info('Unclaimed ' . count($allocationIds) . ' allocation(s) for server ID: ' . $id);
            }
        }

        // Clean up server databases before deleting the server
        $this->cleanupServerDatabases($id);

        $config = $app->getConfig();
        if ($app->isDemoMode()) {
            if (in_array($server['id'], range(1, 10), true)) {
                return ApiResponse::error('Unmanaged actions are not permitted in demo mode', 'UNMANAGED_ACTIONS_NOT_PERMITTED', 400);
            }
        }
        $user = User::getUserById($server['owner_id']);

        $keptBackups = 0;
        $nodeKeepsBackups = $keepPlan !== null && $keepPlan['node_keeps'];
        // The backups are kept in the same transaction that deletes the server row.
        $deleted = Server::hardDeleteServer($id, $keepPlan === null ? null : static function (\PDO $pdo) use ($server, $keepPlan, &$keptBackups): bool {
            $keptBackups = \App\Services\Backup\ServerFromBackupService::applyKeepOnDelete($server, $keepPlan, $pdo);

            return true;
        });
        if (!$deleted) {
            return ApiResponse::error('Failed to delete server', 'FAILED_TO_DELETE_SERVER', 500);
        }
        $nodeInfo = Node::getNodeById($server['node_id']);
        $scheme = $nodeInfo['scheme'];
        $host = $nodeInfo['fqdn'];
        $port = $nodeInfo['daemonListen'];
        $token = $nodeInfo['daemon_token'];

        $timeout = (int) 30;
        try {
            $wings = new Wings(
                $host,
                $port,
                $scheme,
                $token,
                $timeout,
                WingsUrlHelper::isBehindProxy($nodeInfo)
            );

            $response = $wings->getServer()->deleteServer($server['uuid'], $keepBackups && $nodeKeepsBackups);
            if (!$response->isSuccessful()) {
                $error = $response->getError();
                if ($response->getStatusCode() === 400) {
                    return ApiResponse::error('Invalid server configuration: ' . $error, 'INVALID_SERVER_CONFIG', 400);
                } elseif ($response->getStatusCode() === 401) {
                    return ApiResponse::error('Unauthorized access to Wings daemon', 'WINGS_UNAUTHORIZED', 401);
                } elseif ($response->getStatusCode() === 403) {
                    return ApiResponse::error('Forbidden access to Wings daemon', 'WINGS_FORBIDDEN', 403);
                } elseif ($response->getStatusCode() === 422) {
                    return ApiResponse::error('Invalid server data: ' . $error, 'INVALID_SERVER_DATA', 422);
                }

                return ApiResponse::error('Failed to create server in Wings: ' . $error, 'WINGS_ERROR', $response->getStatusCode());
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to create server in Wings: ' . $e->getMessage());

            return ApiResponse::error('Failed to create server in Wings: ' . $e->getMessage(), 'FAILED_TO_CREATE_SERVER_IN_WINGS', 500);
        }
        // Log activity
        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'],
            'name' => 'delete_server',
            'context' => 'Deleted server ' . $server['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerDeleted(),
                [
                    'server' => $server,
                    'deleted_by' => $request->attributes->get('user'),
                ]
            );
        }

        WebhookDispatcher::dispatch('server.deleted', static fn (): array => [
            'server' => WebhookPayloads::server($server),
            'hard_delete' => false,
            'actor' => WebhookPayloads::actor($request->attributes->get('user')),
        ]);

        try {
            if ($user !== null) {
                ServerDeleted::send([
                    'email' => $user['email'],
                    'subject' => 'Server deleted on ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
                    'first_name' => $user['first_name'],
                    'last_name' => $user['last_name'],
                    'username' => $user['username'],
                    'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                    'uuid' => $user['uuid'],
                    'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                    'server_name' => $server['name'],
                    'deletion_time' => date('Y-m-d H:i:s'),
                ]);
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to send server deleted email: ' . $e->getMessage());
        }

        return ApiResponse::success([
            'kept_backups' => $keptBackups,
        ], 'Server deleted successfully', 200);
    }

    #[OA\Delete(
        path: '/api/admin/servers/{id}/hard',
        summary: 'Hard delete server',
        description: 'Force delete a server from the database only, without contacting Wings. Use this only when Wings is unreachable or the node is dead. This will NOT remove server files from Wings.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server hard deleted successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete server from database'),
        ]
    )]
    public function hardDelete(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $app = App::getInstance(true);
        if ($app->isDemoMode()) {
            if (in_array($server['id'], range(1, 10), true)) {
                return ApiResponse::error('Unmanaged actions are not permitted in demo mode', 'UNMANAGED_ACTIONS_NOT_PERMITTED', 400);
            }
        }

        (new SubdomainCleanupService())->cleanupServerSubdomains((int) $server['id']);

        // Unclaim all allocations (primary + additional) before deleting the server
        $allAllocations = Allocation::getByServerId($id);
        if (!empty($allAllocations)) {
            $allocationIds = array_column($allAllocations, 'id');
            $allocationsUnclaimed = Allocation::unassignMultiple($allocationIds);
            if (!$allocationsUnclaimed) {
                App::getInstance(true)->getLogger()->error('Failed to unclaim allocations for server ID: ' . $id);
                // Continue with deletion even if unclaiming fails
            } else {
                App::getInstance(true)->getLogger()->info('Unclaimed ' . count($allocationIds) . ' allocation(s) for server ID: ' . $id);
            }
        }

        // Clean up server databases before deleting the server
        $this->cleanupServerDatabases($id);

        $config = $app->getConfig();
        $user = User::getUserById($server['owner_id']);

        // Hard delete - only removes from database, does NOT contact Wings
        $deleted = Server::hardDeleteServer($id);
        if (!$deleted) {
            return ApiResponse::error('Failed to hard delete server from database', 'FAILED_TO_HARD_DELETE_SERVER', 500);
        }

        // Log activity with clear indication this was a hard delete
        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'],
            'name' => 'hard_delete_server',
            'context' => 'Hard deleted server ' . $server['name'] . ' (database only, Wings not contacted)',
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Log warning about hard delete
        App::getInstance(true)->getLogger()->warning(
            'Server hard deleted (database only): ' . $server['name'] .
            ' (ID: ' . $id . ', UUID: ' . $server['uuid'] . ') by user ' .
            $request->attributes->get('user')['username'] . '. Wings was NOT contacted - server files may still exist on node.'
        );

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerDeleted(),
                [
                    'server' => $server,
                    'deleted_by' => $request->attributes->get('user'),
                    'hard_delete' => true,
                ]
            );
        }

        WebhookDispatcher::dispatch('server.deleted', static fn (): array => [
            'server' => WebhookPayloads::server($server),
            'hard_delete' => true,
            'actor' => WebhookPayloads::actor($request->attributes->get('user')),
        ]);

        try {
            if ($user !== null) {
                ServerDeleted::send([
                    'email' => $user['email'],
                    'subject' => 'Server deleted on ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
                    'first_name' => $user['first_name'],
                    'last_name' => $user['last_name'],
                    'username' => $user['username'],
                    'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                    'uuid' => $user['uuid'],
                    'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                    'server_name' => $server['name'],
                    'deletion_time' => date('Y-m-d H:i:s'),
                ]);
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to send server deleted email: ' . $e->getMessage());
        }

        return ApiResponse::success([], 'Server hard deleted successfully (database only - Wings was not contacted)', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/owner/{ownerId}',
        summary: 'Get servers by owner',
        description: 'Retrieve all servers owned by a specific user.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'ownerId',
                in: 'path',
                description: 'Owner user ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Servers retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'servers', type: 'array', items: new OA\Items(ref: '#/components/schemas/Server')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid owner ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
        ]
    )]
    public function getByOwner(Request $request, int $ownerId): Response
    {
        $servers = Server::getServersByOwnerId($ownerId);
        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        if ($allowedNodeIds !== null) {
            $allowedLookup = array_fill_keys($allowedNodeIds, true);
            $servers = array_values(array_filter($servers, static fn (array $server): bool => isset($allowedLookup[(int) ($server['node_id'] ?? 0)])));
        }

        return ApiResponse::success(['servers' => $servers], 'Servers fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/node/{nodeId}',
        summary: 'Get servers by node',
        description: 'Retrieve all servers running on a specific node.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'nodeId',
                in: 'path',
                description: 'Node ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Servers retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'servers', type: 'array', items: new OA\Items(ref: '#/components/schemas/Server')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid node ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
        ]
    )]
    public function getByNode(Request $request, int $nodeId): Response
    {
        if (!NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', $nodeId)) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }
        $servers = Server::getServersByNodeId($nodeId);

        return ApiResponse::success(['servers' => $servers], 'Servers fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/realm/{realmId}',
        summary: 'Get servers by realm',
        description: 'Retrieve all servers belonging to a specific realm.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'realmId',
                in: 'path',
                description: 'Realm ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Servers retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'servers', type: 'array', items: new OA\Items(ref: '#/components/schemas/Server')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid realm ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
        ]
    )]
    public function getByRealm(Request $request, int $realmId): Response
    {
        $servers = Server::getServersByRealmId($realmId);
        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        if ($allowedNodeIds !== null) {
            $allowedLookup = array_fill_keys($allowedNodeIds, true);
            $servers = array_values(array_filter($servers, static fn (array $server): bool => isset($allowedLookup[(int) ($server['node_id'] ?? 0)])));
        }

        return ApiResponse::success(['servers' => $servers], 'Servers fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/spell/{spellId}',
        summary: 'Get servers by spell',
        description: 'Retrieve all servers using a specific spell.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'spellId',
                in: 'path',
                description: 'Spell ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Servers retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'servers', type: 'array', items: new OA\Items(ref: '#/components/schemas/Server')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid spell ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
        ]
    )]
    public function getBySpell(Request $request, int $spellId): Response
    {
        $servers = Server::getServersBySpellId($spellId);
        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        if ($allowedNodeIds !== null) {
            $allowedLookup = array_fill_keys($allowedNodeIds, true);
            $servers = array_values(array_filter($servers, static fn (array $server): bool => isset($allowedLookup[(int) ($server['node_id'] ?? 0)])));
        }

        return ApiResponse::success(['servers' => $servers], 'Servers fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/{id}/with-relations',
        summary: 'Get server with relations',
        description: 'Retrieve a specific server with all its related data including owner, node, realm, spell, and allocation information.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server with relations retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'server', ref: '#/components/schemas/Server'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid server ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
        ]
    )]
    public function getWithRelations(Request $request, int $id): Response
    {
        $server = Server::getServerWithRelations($id);
        if (!$server || !NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($server['node_id'] ?? 0))) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        return ApiResponse::success(['server' => $server], 'Server with relations fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/with-relations',
        summary: 'Get all servers with relations',
        description: 'Retrieve all servers with their related data including owner, node, realm, spell, and allocation information.',
        tags: ['Admin - Servers'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Servers with relations retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'servers', type: 'array', items: new OA\Items(ref: '#/components/schemas/Server')),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
        ]
    )]
    public function getAllWithRelations(Request $request): Response
    {
        $servers = Server::getAllServersWithRelations();
        $allowedNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
        if ($allowedNodeIds !== null) {
            $allowedLookup = array_fill_keys($allowedNodeIds, true);
            $servers = array_values(array_filter($servers, static fn (array $server): bool => isset($allowedLookup[(int) ($server['node_id'] ?? 0)])));
        }

        return ApiResponse::success(['servers' => $servers], 'Servers with relations fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/{id}/variables',
        summary: 'Get server variables',
        description: 'Retrieve all variables for a specific server with their spell variable definitions and metadata.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server variables retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'variables', type: 'array', items: new OA\Items(ref: '#/components/schemas/ServerVariable')),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid server ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
        ]
    )]
    public function getServerVariables(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $variables = ServerVariable::getServerVariablesWithDetails($id);

        return ApiResponse::success(['variables' => $variables], 'Server variables fetched successfully', 200);
    }

    #[OA\Post(
        path: '/api/admin/servers/{id}/suspend',
        summary: 'Suspend server',
        description: 'Suspend a server by killing it in Wings and updating the suspended status. Sends notification email to the server owner.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'reason_category', type: 'string', nullable: true, description: 'Reason category, required without reason_details'),
                    new OA\Property(property: 'reason_details', type: 'string', nullable: true, description: 'Reason text, shown to the user'),
                    new OA\Property(property: 'expires_at', type: 'string', format: 'date-time', nullable: true, description: 'When the suspension ends by itself. Omit it to keep the suspension until staff lifts it.'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server suspended successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid server configuration'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
            new OA\Response(response: 422, description: 'Unprocessable Entity - Invalid server data'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to suspend server or Wings error'),
        ]
    )]
    public function suspend(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            $body = [];
        }
        $parsed = ModerationReasonHelper::parseRequestBody($body);
        $reasonError = ModerationReasonHelper::validateReason($parsed['reason']);
        if ($reasonError !== null) {
            return ApiResponse::error($reasonError, 'MODERATION_REASON_REQUIRED', 400);
        }
        try {
            $expiresAt = ModerationReasonHelper::parseExpiry($body);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 'MODERATION_INVALID_EXPIRY', 400);
        }

        $staffUser = $request->attributes->get('user');
        $ok = Server::updateServerById($id, ModerationReasonHelper::suspensionAppliedFields($parsed['reason'], $staffUser, $expiresAt));
        if (!$ok) {
            return ApiResponse::error('Failed to suspend server', 'FAILED_TO_SUSPEND', 500);
        }
        $config = App::getInstance(true)->getConfig();
        $user = User::getUserById($server['owner_id']);

        Activity::createActivity([
            'user_uuid' => $staffUser['uuid'],
            'name' => 'suspend_server',
            'context' => 'Suspended server ' . $server['name'] . ' ' . $parsed['reason'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Sync first so Wings learns the server is suspended, stops the process,
        // and closes websockets. A kill-only call left the daemon able to auto-restart.
        if (!WingsSuspensionSync::afterSuspend($server)) {
            return ApiResponse::error('Server was marked as suspended, but Wings could not be updated. Retry or sync the server.', 'WINGS_SYNC_FAILED', 502);
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerSuspended(),
                [
                    'server' => $server,
                    'suspended_by' => $request->attributes->get('user'),
                ]
            );
        }

        WebhookDispatcher::dispatch('server.suspended', static fn (): array => [
            'server' => WebhookPayloads::server(Server::getServerById((int) $server['id']) ?? $server),
            'source' => 'admin',
            'actor' => WebhookPayloads::actor($request->attributes->get('user')),
        ]);

        try {
            $appUrl = $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems');
            if ($user !== null) {
                ServerBanned::send([
                    'email' => $user['email'],
                    'subject' => 'Server suspended on ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_url' => $appUrl,
                    'first_name' => $user['first_name'],
                    'last_name' => $user['last_name'],
                    'username' => $user['username'],
                    'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                    'uuid' => $user['uuid'],
                    'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                    'server_name' => $server['name'],
                    'suspension_reason' => $parsed['reason'],
                    'suspension_expires' => ModerationReasonHelper::expiryLabel($expiresAt),
                    'server_url' => MailTemplateSupport::serverUrl($appUrl, (string) ($server['uuidShort'] ?? '')),
                ]);
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to send server suspended email: ' . $e->getMessage());
        }

        return ApiResponse::success([], 'Server suspended', 200);
    }

    #[OA\Post(
        path: '/api/admin/servers/{id}/warn',
        summary: 'Send warning to server owner',
        description: 'Create an in-panel warning for the server owner (optionally emailed), e.g. high CPU stop notices.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['title', 'message'],
                properties: [
                    new OA\Property(property: 'title', type: 'string', description: 'Warning title', minLength: 1, maxLength: 255),
                    new OA\Property(property: 'message', type: 'string', description: 'Warning message (markdown supported)', minLength: 1),
                    new OA\Property(property: 'type', type: 'string', enum: ['info', 'warning', 'danger', 'success', 'error'], description: 'Notification type (default: warning)'),
                    new OA\Property(property: 'send_email', type: 'boolean', description: 'Also email the server owner (default: true)'),
                    new OA\Property(property: 'is_dismissible', type: 'boolean', description: 'Whether the warning can be dismissed (default: true)'),
                    new OA\Property(property: 'is_sticky', type: 'boolean', description: 'Whether the warning stays until closed (default: false)'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Warning sent successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'notification_id', type: 'integer'),
                        new OA\Property(property: 'emailed', type: 'boolean'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Server not found'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function warn(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || empty($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }

        $title = isset($data['title']) ? trim((string) $data['title']) : '';
        $message = isset($data['message']) ? trim((string) $data['message']) : '';
        if ($title === '' || $message === '') {
            return ApiResponse::error('title and message are required', 'MISSING_REQUIRED_FIELDS', 400);
        }
        if (strlen($title) > 255) {
            return ApiResponse::error('title must be less than 255 characters', 'INVALID_DATA_LENGTH', 400);
        }

        $type = $data['type'] ?? 'warning';
        $validTypes = ['info', 'warning', 'danger', 'success', 'error'];
        if (!in_array($type, $validTypes, true)) {
            return ApiResponse::error('Invalid type', 'INVALID_TYPE', 400);
        }

        $sendEmail = array_key_exists('send_email', $data) ? (bool) $data['send_email'] : true;
        $isDismissible = array_key_exists('is_dismissible', $data) ? (bool) $data['is_dismissible'] : true;
        $isSticky = array_key_exists('is_sticky', $data) ? (bool) $data['is_sticky'] : false;

        if (Server::isSystem($server)) {
            return ApiResponse::error('System servers have no owner to warn', 'SYSTEM_SERVER_NO_OWNER', 422);
        }

        $currentUser = $request->attributes->get('user');
        $result = WarningService::send([
            'title' => $title,
            'message_markdown' => $message,
            'type' => $type,
            'server_id' => (int) $server['id'],
            'user_id' => (int) $server['owner_id'],
            'send_email' => $sendEmail,
            'is_dismissible' => $isDismissible,
            'is_sticky' => $isSticky,
            'actor_uuid' => $currentUser['uuid'] ?? null,
        ]);

        if ($result === false) {
            return ApiResponse::error('Failed to send warning', 'WARN_FAILED', 500);
        }

        Activity::createActivity([
            'user_uuid' => $currentUser['uuid'] ?? '',
            'name' => 'warn_server',
            'context' => 'Sent warning to server: ' . $server['name'] . ' ' . $title,
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        return ApiResponse::success([
            'notification_id' => $result['notification_id'],
            'emailed' => $result['emailed'],
        ], 'Warning sent successfully', 201);
    }

    #[OA\Post(
        path: '/api/admin/servers/{id}/unsuspend',
        summary: 'Unsuspend server',
        description: 'Unsuspend a server by updating the suspended status. Sends notification email to the server owner.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server unsuspended successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid server ID'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to unsuspend server'),
        ]
    )]
    public function unsuspend(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $ok = Server::updateServerById($id, ModerationReasonHelper::suspensionClearedFields());
        if (!$ok) {
            return ApiResponse::error('Failed to unsuspend server', 'FAILED_TO_UNSUSPEND', 500);
        }

        Activity::createActivity([
            'user_uuid' => $request->attributes->get('user')['uuid'],
            'name' => 'unsuspend_server',
            'context' => 'Unsuspended server ' . $server['name'],
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Wings has no periodic config refresh; without a sync it keeps the
        // suspended flag and consoles stay closed until something else syncs
        // (for example reassigning subusers).
        if (!WingsSuspensionSync::afterUnsuspend($server)) {
            return ApiResponse::error('Server was unsuspended in the panel, but Wings could not be updated. Retry unsuspend or sync the server.', 'WINGS_SYNC_FAILED', 502);
        }

        $config = App::getInstance(true)->getConfig();
        $user = User::getUserById($server['owner_id']);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerUnsuspended(),
                [
                    'server' => $server,
                    'unsuspended_by' => $request->attributes->get('user'),
                ]
            );
        }

        WebhookDispatcher::dispatch('server.unsuspended', static fn (): array => [
            'server' => WebhookPayloads::server(Server::getServerById((int) $server['id']) ?? $server),
            'source' => 'admin',
            'actor' => WebhookPayloads::actor($request->attributes->get('user')),
        ]);

        try {
            $appUrl = $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems');
            $restoredAt = date('Y-m-d H:i');
            if ($user !== null) {
                ServerUnbanned::send([
                    'email' => $user['email'],
                    'subject' => 'Server unsuspended on ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_url' => $appUrl,
                    'first_name' => $user['first_name'],
                    'last_name' => $user['last_name'],
                    'username' => $user['username'],
                    'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                    'uuid' => $user['uuid'],
                    'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                    'server_name' => $server['name'],
                    'unsuspend_time' => $restoredAt,
                    'unsuspension_time' => $restoredAt,
                    'server_url' => MailTemplateSupport::serverUrl($appUrl, (string) ($server['uuidShort'] ?? '')),
                    'panel_url' => MailTemplateSupport::joinUrl($appUrl, 'dashboard'),
                ]);
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to send server suspended email: ' . $e->getMessage());
        }

        return ApiResponse::success([], 'Server unsuspended', 200);
    }

    #[OA\Post(
        path: '/api/admin/servers/{id}/transfer',
        summary: 'Initiate server transfer',
        description: 'Start a transfer of a server from its current node to a destination node. Generates a transfer JWT token and instructs the source node to begin the transfer process.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['destination_node_id'],
                properties: [
                    new OA\Property(property: 'destination_node_id', type: 'integer', description: 'Destination node ID', minimum: 1),
                    new OA\Property(property: 'destination_allocation_id', type: 'integer', description: 'Destination allocation ID (optional)', minimum: 1),
                    new OA\Property(property: 'backups', type: 'array', items: new OA\Items(type: 'string', format: 'uuid'), description: 'Optional backup UUIDs to transfer (Calagopus)'),
                    new OA\Property(property: 'include_all_backups', type: 'boolean', description: 'Include all successful server backups when no explicit backups are supplied'),
                    new OA\Property(property: 'delete_backups', type: 'boolean', description: 'Delete transferred backups on the source node (Calagopus)'),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server transfer initiated successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                        new OA\Property(property: 'transfer_token', type: 'string', description: 'Transfer JWT token'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Invalid destination node, server already transferring, or same source and destination'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found or destination node not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to initiate transfer or Wings error'),
        ]
    )]
    public function initiateTransfer(Request $request, int $id): Response
    {
        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        $options = $data;
        if (!array_key_exists('auto_allocate', $options)) {
            $options['auto_allocate'] = !isset($data['destination_allocation_id']);
        }

        $result = (new \App\Services\Servers\ServerTransferInitiator())->initiate(
            $id,
            $options,
            $request->attributes->get('user')
        );

        if (!$result['success']) {
            return ApiResponse::error(
                $result['error'] ?? 'Transfer failed',
                $result['code'] ?? 'TRANSFER_FAILED',
                $result['http_status'] ?? 500
            );
        }

        return ApiResponse::success([
            'message' => 'Server transfer initiated successfully',
            'transfer_id' => $result['transfer_id'] ?? null,
            'new_allocation' => $result['new_allocation'] ?? null,
            'new_additional_allocations' => $result['new_additional_allocations'] ?? [],
        ], 'Server transfer initiated', 200);
    }

    #[OA\Get(
        path: '/api/admin/servers/{id}/transfer',
        summary: 'Get server transfer status',
        description: 'Retrieve the current status of a server transfer including progress, start time, and any error messages.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Transfer status retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'status', type: 'string', description: 'Transfer status'),
                        new OA\Property(property: 'progress', type: 'number', format: 'float', description: 'Transfer progress percentage'),
                        new OA\Property(property: 'started_at', type: 'string', description: 'Transfer start time'),
                        new OA\Property(property: 'completed_at', type: 'string', description: 'Transfer completion time'),
                        new OA\Property(property: 'error', type: 'string', description: 'Error message if transfer failed'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Server is not being transferred'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to get transfer status'),
        ]
    )]
    public function getTransferStatus(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        if ($server['status'] !== 'transferring') {
            return ApiResponse::error('Server is not being transferred', 'NOT_TRANSFERRING', 400);
        }

        // Get transfer status from database
        $transfer = ServerTransfer::getByServerId($id);
        if (!$transfer) {
            return ApiResponse::error('Transfer record not found', 'TRANSFER_NOT_FOUND', 404);
        }

        // Format response to match expected frontend structure
        $response = [
            'status' => $transfer['status'],
            'progress' => $transfer['progress'] ? (float) $transfer['progress'] : 0.0,
            'started_at' => $transfer['started_at'],
            'completed_at' => $transfer['completed_at'],
            'error' => $transfer['error'],
        ];

        return ApiResponse::success($response, 'Transfer status retrieved successfully', 200);
    }

    #[OA\Delete(
        path: '/api/admin/servers/{id}/transfer',
        summary: 'Cancel server transfer',
        description: 'Cancel an in-progress server transfer. This will revert the server to its original node and release any allocated resources on the destination node.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Server ID',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Transfer cancelled successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Server is not being transferred'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden - Insufficient permissions'),
            new OA\Response(response: 404, description: 'Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to cancel transfer'),
        ]
    )]
    public function cancelTransfer(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        // Get active transfer
        $transfer = ServerTransfer::getActiveByServerId($id);
        if (!$transfer) {
            return ApiResponse::error('Server is not being transferred', 'NOT_TRANSFERRING', 400);
        }

        $logger = App::getInstance(true)->getLogger();
        $logger->info('Cancelling transfer for server ' . $server['uuid']);

        try {
            // Get source and destination nodes
            $sourceNode = Node::getNodeById($transfer['source_node_id']);
            $destinationNode = Node::getNodeById($transfer['destination_node_id']);

            // Cancel transfer on source node (stops the archive streaming)
            if ($sourceNode) {
                try {
                    $wingsSource = new Wings(
                        $sourceNode['fqdn'],
                        $sourceNode['daemonListen'],
                        $sourceNode['scheme'],
                        $sourceNode['daemon_token'],
                        30,
                        WingsUrlHelper::isBehindProxy($sourceNode)
                    );
                    $wingsSource->getTransfer()->cancelTransfer($server['uuid']);
                    $logger->info('Cancelled transfer on source node for server ' . $server['uuid']);
                } catch (\Exception $e) {
                    $logger->warning('Failed to cancel transfer on source node: ' . $e->getMessage());
                }
            }

            // Cancel transfer on destination node (stops the incoming transfer)
            if ($destinationNode) {
                try {
                    $wingsDest = new Wings(
                        $destinationNode['fqdn'],
                        $destinationNode['daemonListen'],
                        $destinationNode['scheme'],
                        $destinationNode['daemon_token'],
                        30,
                        WingsUrlHelper::isBehindProxy($destinationNode)
                    );
                    // Destination node uses DELETE /api/transfer with server UUID in body
                    $wingsDest->getServer()->deleteServer($server['uuid']);
                    $logger->info('Deleted server on destination node for server ' . $server['uuid']);
                } catch (\Exception $e) {
                    $logger->warning('Failed to cancel transfer on destination node: ' . $e->getMessage());
                }
            }

            // Release new allocations (destination node) back to the pool
            if ($transfer['new_allocation'] || !empty($transfer['new_additional_allocations'])) {
                $newAllocations = [];
                if ($transfer['new_allocation']) {
                    $newAllocations[] = $transfer['new_allocation'];
                }
                if (!empty($transfer['new_additional_allocations'])) {
                    $newAllocations = array_merge($newAllocations, $transfer['new_additional_allocations']);
                }

                if (!empty($newAllocations)) {
                    $logger->info('Releasing ' . count($newAllocations) . ' new allocations for cancelled transfer');
                    Allocation::unassignMultiple($newAllocations);
                }
            }

            // Revert server to source node with original allocation
            $serverUpdateData = [
                'status' => 'offline',
                'node_id' => $transfer['source_node_id'],
            ];
            if ($transfer['old_allocation']) {
                $serverUpdateData['allocation_id'] = $transfer['old_allocation'];
            }
            Server::updateServerById($id, $serverUpdateData);

            // Mark transfer as cancelled (using successful = false with specific error)
            ServerTransfer::updateByServerId($id, [
                'successful' => 0,
                'status' => 'cancelled',
                'completed_at' => date('Y-m-d H:i:s'),
                'error' => 'Transfer cancelled by administrator',
            ]);

            // Log activity
            Activity::createActivity([
                'user_uuid' => $request->attributes->get('user')['uuid'],
                'name' => 'cancel_server_transfer',
                'context' => 'Cancelled transfer of server ' . $server['name'],
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            // Emit event
            global $eventManager;
            if (isset($eventManager) && $eventManager !== null) {
                $eventManager->emit(
                    ServerEvent::onServerTransferCancelled(),
                    [
                        'server' => $server,
                        'cancelled_by' => $request->attributes->get('user'),
                    ]
                );
            }

            return ApiResponse::success([], 'Transfer cancelled successfully', 200);
        } catch (\Exception $e) {
            $logger->error('Failed to cancel server transfer: ' . $e->getMessage());

            return ApiResponse::error('Failed to cancel transfer: ' . $e->getMessage(), 'CANCEL_FAILED', 500);
        }
    }

    /**
     * Force Docker runtime reconciliation via Wings (FeatherPanel#199).
     */
    #[OA\Post(
        path: '/api/admin/servers/{id}/reconcile',
        summary: 'Force runtime reconcile',
        description: 'Asks Wings to recover a server stuck in starting/stopping or desynchronized from Docker/containerd.',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Reconciliation completed'),
            new OA\Response(response: 404, description: 'Server or node not found'),
            new OA\Response(response: 409, description: 'Server is busy (install/transfer/restore)'),
            new OA\Response(response: 500, description: 'Wings reconciliation failed'),
        ]
    )]
    public function reconcile(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_RECONCILE)) {
            return DaemonCapabilities::unsupportedResponse($node, DaemonCapabilities::FEATURE_RECONCILE);
        }

        try {
            $wings = new Wings(
                $node['fqdn'],
                $node['daemonListen'],
                $node['scheme'],
                $node['daemon_token'],
                60,
                WingsUrlHelper::isBehindProxy($node)
            );
            $response = $wings->getServer()->reconcileServer($server['uuid']);
            if (!$response->isSuccessful()) {
                $status = $response->getStatusCode();
                if ($status === 409) {
                    return ApiResponse::error($response->getError() ?: 'Server is busy', 'SERVER_BUSY', 409);
                }

                return ApiResponse::error(
                    'Failed to reconcile server runtime: ' . $response->getError(),
                    'WINGS_ERROR',
                    $status >= 400 ? $status : 500
                );
            }

            $data = $response->getData();
            if (!is_array($data)) {
                $data = [];
            }

            $newState = $data['state'] ?? 'offline';
            if (is_string($newState) && $newState !== '') {
                Server::updateServerById($id, [
                    'status' => $newState,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }

            Activity::createActivity([
                'user_uuid' => $request->attributes->get('user')['uuid'],
                'name' => 'reconcile_server',
                'context' => 'Forced runtime reconcile for server ' . $server['name'] . ' (state=' . ($data['state'] ?? 'unknown') . ')',
                'ip_address' => CloudFlareRealIP::getRealIP(),
            ]);

            return ApiResponse::success([
                'action' => $data['action'] ?? 'force_recovered',
                'status' => $data['status'] ?? null,
                'message' => $data['message'] ?? null,
                'state' => $data['state'] ?? $newState,
                'runtime' => $data['runtime'] ?? null,
            ], 'Server runtime reconciled', 200);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to reconcile server runtime: ' . $e->getMessage());

            return ApiResponse::error('Failed to reconcile server runtime: ' . $e->getMessage(), 'RECONCILE_FAILED', 500);
        }
    }

    /**
     * Fetch live Wings process state and runtime health for an admin server.
     */
    #[OA\Get(
        path: '/api/admin/servers/{id}/runtime',
        summary: 'Get Wings runtime health',
        description: 'Returns the live Wings process state and runtime health (Docker desync detection).',
        tags: ['Admin - Servers'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Runtime health'),
            new OA\Response(response: 404, description: 'Server or node not found'),
            new OA\Response(response: 500, description: 'Failed to query Wings'),
        ]
    )]
    public function runtime(Request $request, int $id): Response
    {
        $server = Server::getServerById($id);
        if (!$server) {
            return ApiResponse::error('Server not found', 'SERVER_NOT_FOUND', 404);
        }

        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        try {
            $wings = new Wings(
                $node['fqdn'],
                $node['daemonListen'],
                $node['scheme'],
                $node['daemon_token'],
                15,
                WingsUrlHelper::isBehindProxy($node)
            );
            $response = $wings->getServer()->getServer($server['uuid']);
            if (!$response->isSuccessful()) {
                return ApiResponse::error(
                    'Failed to fetch Wings runtime: ' . $response->getError(),
                    'WINGS_ERROR',
                    $response->getStatusCode() >= 400 ? $response->getStatusCode() : 500
                );
            }

            $data = $response->getData();
            if (!is_array($data)) {
                $data = [];
            }

            return ApiResponse::success([
                'state' => $data['state'] ?? $server['status'] ?? 'offline',
                'is_suspended' => $data['is_suspended'] ?? (bool) ($server['suspended'] ?? false),
                'runtime' => $data['runtime'] ?? [
                    'healthy' => true,
                    'status' => 'ok',
                    'message' => '',
                ],
                'panel_status' => $server['status'] ?? null,
            ], 'Runtime health retrieved', 200);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to fetch Wings runtime: ' . $e->getMessage());

            return ApiResponse::error('Failed to fetch Wings runtime: ' . $e->getMessage(), 'RUNTIME_FETCH_FAILED', 500);
        }
    }

    /**
     * Fill in node_id and allocation_id for an "auto" request. Takes the placement lock so two creates
     * cannot pick the same slot; the lock is released after the allocation is claimed (or when the
     * request ends early, since the lock object releases itself).
     *
     * @param array<string, mixed> $data request body, updated in place
     * @param array<string, mixed>|null $placement filled with a summary of what was chosen
     */
    private function resolveAutoPlacement(Request $request, array &$data, bool $nodeIsAuto, bool $allocationIsAuto, ?array &$placement, ?\App\Services\Placement\PlacementLock &$lock): ?Response
    {
        foreach (['memory', 'disk'] as $field) {
            if (!isset($data[$field]) || !is_numeric($data[$field]) || (int) $data[$field] < 0) {
                return ApiResponse::error(ucfirst($field) . ' must be a non-negative integer (0 for unlimited)', 'INVALID_DATA_TYPE', 400);
            }
        }
        if (isset($data['external_id']) && (is_string($data['external_id']) || is_int($data['external_id'])) && trim((string) $data['external_id']) !== '') {
            // A billing system retry gets its answer before any node is probed.
            $existing = Server::getServerByExternalId(trim((string) $data['external_id']));
            if ($existing) {
                if (!NodeVisibilityService::canViewNode($request->attributes->get('user'), 'wings', (int) ($existing['node_id'] ?? 0))) {
                    return ApiResponse::error('External ID is already in use', 'EXTERNAL_ID_IN_USE', 409);
                }

                return ApiResponse::error('A server with this external_id already exists', 'EXTERNAL_ID_IN_USE', 409, [
                    'server_id' => (int) $existing['id'],
                ]);
            }
        }

        $lock = NodePlacementService::acquireLock();
        if ($lock === null) {
            return ApiResponse::error('Another server is being placed right now, please try again', 'PLACEMENT_BUSY', 503);
        }

        if ($nodeIsAuto && $allocationIsAuto) {
            $locationId = isset($data['location_id']) && is_numeric($data['location_id']) && (int) $data['location_id'] > 0 ? (int) $data['location_id'] : null;
            $nodeIds = self::parseIdList($data['node_ids'] ?? null);
            $mountIds = isset($data['mount_ids']) && is_array($data['mount_ids']) ? self::parseIdList($data['mount_ids']) : [];
            if ($nodeIds === null) {
                return ApiResponse::error('node_ids must contain only positive integers', 'INVALID_DATA_TYPE', 400);
            }
            if ($mountIds === null) {
                return ApiResponse::error('mount_ids must contain only positive integers', 'INVALID_MOUNTS', 400);
            }
            $result = NodePlacementService::place((int) $data['memory'], (int) $data['disk'], $locationId, $nodeIds === [] ? null : $nodeIds, $mountIds);
            $visibleNodeIds = NodeVisibilityService::getEffectiveAllowedNodeIds($request->attributes->get('user'), 'wings');
            if ($visibleNodeIds !== null) {
                $visibleLookup = array_fill_keys($visibleNodeIds, true);
                $result['ranked'] = array_values(array_filter($result['ranked'], static fn (array $row): bool => isset($visibleLookup[(int) $row['node_id']])));
                $result['excluded'] = array_values(array_filter($result['excluded'], static fn (array $row): bool => isset($visibleLookup[(int) $row['node_id']])));
            }
            if ($result['node'] === null) {
                return ApiResponse::error('No node can take this server right now', 'NO_NODE_AVAILABLE', 422, ['excluded' => $result['excluded']]);
            }
            $data['node_id'] = (int) $result['node']['node_id'];
            $chosen = $result['node'];
        } else {
            $chosen = null;
            if (!$nodeIsAuto && (!isset($data['node_id']) || !is_numeric($data['node_id']) || (int) $data['node_id'] <= 0)) {
                return ApiResponse::error('Node id must be a positive integer', 'INVALID_DATA_TYPE', 400);
            }
        }

        if ($allocationIsAuto) {
            $allocation = NodePlacementService::pickAllocation((int) $data['node_id']);
            if ($allocation === null) {
                return ApiResponse::error('The node has no free allocation', 'NO_FREE_ALLOCATION', 422);
            }
            $data['allocation_id'] = (int) $allocation['id'];
        } else {
            // The caller named an allocation. With an automatic node, that allocation decides the node.
            if (!is_numeric($data['allocation_id'] ?? null) || (int) $data['allocation_id'] <= 0) {
                return ApiResponse::error('Allocation id must be a positive integer', 'INVALID_DATA_TYPE', 400);
            }
            $allocation = Allocation::getAllocationById((int) $data['allocation_id']);
            if (!$allocation) {
                return ApiResponse::error('Invalid allocation_id: Allocation not found', 'INVALID_ALLOCATION_ID', 400);
            }
            if ($nodeIsAuto) {
                $data['node_id'] = (int) $allocation['node_id'];
            }
        }
        $placement = [
            'mode' => $nodeIsAuto ? 'auto' : 'allocation',
            'node' => $chosen,
            'allocation' => ['id' => (int) $allocation['id'], 'ip' => $allocation['ip'], 'port' => (int) $allocation['port']],
        ];

        return null;
    }

    /**
     * A list of positive integers, as an array or a comma separated string. Empty or null is an empty
     * list; any invalid entry makes the whole list invalid (null) so a typo never widens a node pool.
     *
     * @return int[]|null
     */
    /**
     * A server that became a system server keeps no user access: subusers and open invite links are
     * removed and their Wings sessions are revoked (the previous owner is handled by the owner change).
     */
    private function detachUsersFromSystemServer(array $server): void
    {
        $serverId = (int) $server['id'];
        $userUuids = [];
        foreach (\App\Chat\Subuser::getSubusersByServerId($serverId) as $subuser) {
            $subuserUser = User::getUserById((int) ($subuser['user_id'] ?? 0));
            if ($subuserUser !== null && !empty($subuserUser['uuid'])) {
                $userUuids[] = (string) $subuserUser['uuid'];
            }
        }
        \App\Chat\Subuser::deleteSubusersByServerId($serverId);
        \App\Chat\SubuserInvite::deleteForServer($serverId);

        if ($userUuids === []) {
            return;
        }
        $nodeInfo = Node::getNodeById((int) $server['node_id']);
        if (!$nodeInfo) {
            return;
        }
        try {
            $wings = new Wings(
                $nodeInfo['fqdn'],
                $nodeInfo['daemonListen'],
                $nodeInfo['scheme'],
                $nodeInfo['daemon_token'],
                30,
                WingsUrlHelper::isBehindProxy($nodeInfo)
            );
            foreach ($userUuids as $userUuid) {
                $response = $wings->getServer()->deAuthUser($userUuid, (string) $server['uuid']);
                if (!$response->isSuccessful()) {
                    App::getInstance(true)->getLogger()->warning('Failed to revoke Wings access of a subuser when server ' . $serverId . ' became a system server: ' . $response->getError());
                }
            }
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Could not revoke Wings access of subusers when server ' . $serverId . ' became a system server: ' . $e->getMessage());
        }
    }

    private static function parseIdList(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $parts = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : null);
        if ($parts === null) {
            return null;
        }
        $ids = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $part = trim($part);
                if ($part === '' && is_string($raw)) {
                    continue;
                }
            }
            if (is_int($part) ? $part < 1 : (!is_string($part) || !ctype_digit($part) || (int) $part < 1)) {
                return null;
            }
            $ids[] = (int) $part;
        }

        return array_values(array_unique($ids));
    }

    private function syncServerConfiguration(array $server): ?Response
    {
        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        try {
            $wings = new Wings(
                $node['fqdn'],
                $node['daemonListen'],
                $node['scheme'],
                $node['daemon_token'],
                30,
                WingsUrlHelper::isBehindProxy($node)
            );
            $response = $wings->getServer()->syncServer($server['uuid']);
            if (!$response->isSuccessful()) {
                return ApiResponse::error('Failed to sync server configuration: ' . $response->getError(), 'WINGS_ERROR', $response->getStatusCode());
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to sync server configuration: ' . $e->getMessage());

            return ApiResponse::error('Failed to sync server configuration: ' . $e->getMessage(), 'SERVER_SYNC_FAILED', 500);
        }

        return null;
    }

    /**
     * Clean up server databases when deleting a server.
     * This method handles database cleanup gracefully without breaking the deletion process.
     *
     * @param int $serverId The server ID
     */
    private function cleanupServerDatabases(int $serverId): void
    {
        try {
            // Get all databases for this server
            $databases = ServerDatabase::getServerDatabasesWithDetailsByServerId($serverId);

            if (empty($databases)) {
                App::getInstance(true)->getLogger()->info('No databases found for server ID: ' . $serverId);

                return;
            }

            App::getInstance(true)->getLogger()->info('Cleaning up ' . count($databases) . ' databases for server ID: ' . $serverId);

            // FeatherNest instances are removed on their node (with a sweep per node).
            $server = Server::getServerById($serverId);
            if ($server) {
                FeatherNestInstances::cleanupServer($server);
            }

            foreach ($databases as $database) {
                try {
                    // Get database host info
                    $databaseHost = DatabaseInstance::getDatabaseById($database['database_host_id']);
                    if (!$databaseHost) {
                        App::getInstance(true)->getLogger()->warning('Database host not found for database ID: ' . $database['id']);
                        continue;
                    }

                    // Delete database and user from the database host
                    if (!FeatherNestInstances::isNestRow($database)) {
                        $this->deleteDatabaseFromHost($databaseHost, $database['database'], $database['username']);
                    }

                    // Delete server database record
                    if (!ServerDatabase::deleteServerDatabase($database['id'])) {
                        App::getInstance(true)->getLogger()->error('Failed to delete server database record for database ID: ' . $database['id']);
                    } else {
                        App::getInstance(true)->getLogger()->info('Successfully deleted database: ' . $database['database'] . ' (ID: ' . $database['id'] . ')');
                    }
                } catch (\Exception $e) {
                    // Log the error but continue with other databases
                    App::getInstance(true)->getLogger()->error('Failed to delete database ID ' . $database['id'] . ': ' . $e->getMessage());
                }
            }
        } catch (\Exception $e) {
            // Log the error but don't break the server deletion process
            App::getInstance(true)->getLogger()->error('Failed to cleanup databases for server ID ' . $serverId . ': ' . $e->getMessage());
        }
    }

    /**
     * Delete database and user from the database host.
     * This is a copy of the method from ServerDatabaseController to avoid dependency issues.
     *
     * @param array $databaseHost Database host information
     * @param string $databaseName Database name to delete
     * @param string $username Username to delete
     *
     * @throws \Exception If deletion fails
     */
    private function deleteDatabaseFromHost(array $databaseHost, string $databaseName, string $username): void
    {
        try {
            // Connect directly to the external database host (not the panel's database)
            $options = [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 10, // 10 second timeout
            ];

            // Handle different database types
            switch ($databaseHost['database_type']) {
                case 'mysql':
                case 'mariadb':
                    $safeDbName = $this->quoteIdentifierMySQL($databaseName);
                    $safeUser = $this->quoteIdentifierMySQL($username);
                    $dsn = "mysql:host={$databaseHost['database_host']};port={$databaseHost['database_port']}";
                    $pdo = new \PDO($dsn, $databaseHost['database_username'], $databaseHost['database_password'], $options);

                    // Revoke privileges from the user
                    \App\Helpers\RemoteDatabaseProvisioner::revokeMySQLDatabaseGrants($pdo, $databaseName, $safeUser, "'%'");

                    // Drop the user
                    $pdo->exec("DROP USER IF EXISTS {$safeUser}@'%'");

                    // Drop the database
                    $pdo->exec("DROP DATABASE IF EXISTS {$safeDbName}");

                    // Flush privileges
                    $pdo->exec('FLUSH PRIVILEGES');
                    break;

                case 'postgresql':
                    $safeDbName = $this->quoteIdentifier($databaseName);
                    $safeUser = $this->quoteIdentifier($username);
                    $dsn = "pgsql:host={$databaseHost['database_host']};port={$databaseHost['database_port']}";
                    $pdo = new \PDO($dsn, $databaseHost['database_username'], $databaseHost['database_password'], $options);

                    // Revoke privileges from the user
                    $pdo->exec("REVOKE ALL PRIVILEGES ON DATABASE {$safeDbName} FROM {$safeUser}");

                    // Drop the user
                    $pdo->exec("DROP USER IF EXISTS {$safeUser}");

                    // Drop the database
                    $pdo->exec("DROP DATABASE IF EXISTS {$safeDbName}");
                    break;

                default:
                    throw new \Exception("Unsupported database type: {$databaseHost['database_type']}");
            }
        } catch (\PDOException $e) {
            throw new \Exception("Failed to delete database from host {$databaseHost['name']}: " . $e->getMessage());
        }
    }

    /**
     * Safely quote a PostgreSQL identifier by escaping double quotes.
     *
     * @param string $identifier The identifier to quote
     *
     * @return string The safely quoted identifier
     */
    private function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Safely quote a MySQL/MariaDB identifier by escaping backticks.
     *
     * @param string $identifier The identifier to quote
     *
     * @return string The safely quoted identifier
     */
    private function quoteIdentifierMySQL(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /**
     * @param array<mixed> $raw
     *
     * @return list<int>|Response
     */
    private static function parseStrictPositiveIntegerIds(array $raw, string $fieldLabel): array | Response
    {
        $ids = [];
        foreach ($raw as $idx => $item) {
            if (is_int($item)) {
                if ($item < 1) {
                    return ApiResponse::error(
                        $fieldLabel . ' must contain only positive integers',
                        'INVALID_MOUNTS',
                        400
                    );
                }
                $ids[] = $item;

                continue;
            }
            if (is_float($item)) {
                return ApiResponse::error(
                    $fieldLabel . ' must contain only whole numbers',
                    'INVALID_MOUNTS',
                    400
                );
            }
            if (is_string($item)) {
                if ($item === '' || !ctype_digit($item)) {
                    return ApiResponse::error(
                        'Invalid value in ' . $fieldLabel . ' at index ' . $idx,
                        'INVALID_MOUNTS',
                        400
                    );
                }
                $ids[] = (int) $item;

                continue;
            }

            return ApiResponse::error(
                'Invalid value in ' . $fieldLabel . ' at index ' . $idx,
                'INVALID_MOUNTS',
                400
            );
        }

        return array_values(array_unique($ids));
    }
}
