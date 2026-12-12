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

namespace App\Controllers\User\Server;

use App\App;
use App\Chat\Node;
use App\Chat\Spell;
use App\Chat\Server;
use App\Permissions;
use App\Chat\Subuser;
use App\Chat\Activity;
use App\Chat\Location;
use App\Chat\Subdomain;
use App\Chat\Allocation;
use App\Chat\SpellVariable;
use App\Helpers\TeamAccess;
use App\SubuserPermissions;
use App\Chat\ServerActivity;
use App\Chat\ServerDatabase;
use App\Chat\ServerVariable;
use App\Helpers\ApiResponse;
use App\Chat\SubdomainDomain;
use App\Helpers\AppUrlHelper;
use App\Helpers\FeatureFlags;
use App\Services\Wings\Wings;
use OpenApi\Attributes as OA;
use App\Chat\DatabaseInstance;
use App\Config\ConfigInterface;
use App\Helpers\WingsUrlHelper;
use App\Helpers\PermissionHelper;
use App\Helpers\UserIgnoredFiles;
use App\Chat\ServerCustomVariable;
use App\Helpers\DaemonCapabilities;
use App\Helpers\DaemonFeatureProbe;
use App\CloudFlare\CloudFlareRealIP;
use App\Mail\templates\ServerDeleted;
use App\Plugins\Events\Events\ServerEvent;
use App\Services\Webhooks\WebhookPayloads;
use App\Services\Backup\BackupFifoEviction;
use App\Services\Wings\Services\JwtService;
use App\Services\Webhooks\WebhookDispatcher;
use Symfony\Component\HttpFoundation\Request;
use App\Plugins\Events\Events\ServerUserEvent;
use Symfony\Component\HttpFoundation\Response;
use App\Helpers\ServerSubdomainRequirementHelper;
use App\Services\FeatherNest\FeatherNestInstances;
use App\Services\Subdomain\SubdomainCleanupService;

#[OA\Schema(
    schema: 'UserServer',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Server ID'),
        new OA\Property(property: 'uuid', type: 'string', description: 'Server UUID'),
        new OA\Property(property: 'uuidShort', type: 'string', description: 'Server short UUID'),
        new OA\Property(property: 'name', type: 'string', description: 'Server name'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Server description'),
        new OA\Property(property: 'status', type: 'string', description: 'Server status'),
        new OA\Property(property: 'memory', type: 'integer', description: 'Memory limit in MB'),
        new OA\Property(property: 'disk', type: 'integer', description: 'Disk limit in MB'),
        new OA\Property(property: 'cpu', type: 'integer', description: 'CPU limit percentage'),
        new OA\Property(property: 'swap', type: 'integer', description: 'Swap limit in MB'),
        new OA\Property(property: 'io', type: 'integer', description: 'IO limit'),
        new OA\Property(property: 'is_subuser', type: 'boolean', description: 'Whether user is a subuser'),
        new OA\Property(property: 'subuser_permissions', type: 'array', items: new OA\Items(type: 'string'), description: 'Subuser permissions'),
        new OA\Property(property: 'subuser_id', type: 'integer', nullable: true, description: 'Subuser ID if applicable'),
        new OA\Property(property: 'node', type: 'object', properties: [
            new OA\Property(property: 'name', type: 'string', nullable: true),
            new OA\Property(property: 'maintenance_mode', type: 'boolean', nullable: true),
            new OA\Property(property: 'fqdn', type: 'string', nullable: true),
            new OA\Property(property: 'behind_proxy', type: 'boolean', nullable: true),
            new OA\Property(property: 'daemon_type', type: 'string', nullable: true),
            new OA\Property(property: 'capabilities', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'boolean'), nullable: true),
        ]),
        new OA\Property(property: 'location', type: 'object', properties: [
            new OA\Property(property: 'id', type: 'integer', nullable: true),
            new OA\Property(property: 'name', type: 'string', nullable: true),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'flag_code', type: 'string', nullable: true, description: 'ISO 3166-1 alpha-2 country code for flag display'),
        ]),
        new OA\Property(property: 'realm', type: 'object', properties: [
            new OA\Property(property: 'name', type: 'string', nullable: true),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'logo', type: 'string', nullable: true),
        ]),
        new OA\Property(property: 'spell', type: 'object', properties: [
            new OA\Property(property: 'name', type: 'string', nullable: true),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'banner', type: 'string', nullable: true),
        ]),
        new OA\Property(property: 'allocation', type: 'object', properties: [
            new OA\Property(property: 'ip', type: 'string', nullable: true),
            new OA\Property(property: 'port', type: 'integer', nullable: true),
            new OA\Property(property: 'ip_alias', type: 'string', nullable: true),
        ]),
    ]
)]
#[OA\Schema(
    schema: 'UserServerPagination',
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
    schema: 'ServerSearch',
    type: 'object',
    properties: [
        new OA\Property(property: 'query', type: 'string', description: 'Search query'),
        new OA\Property(property: 'has_results', type: 'boolean', description: 'Whether search returned results'),
    ]
)]
#[OA\Schema(
    schema: 'ServerDetail',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', description: 'Server ID'),
        new OA\Property(property: 'uuid', type: 'string', description: 'Server UUID'),
        new OA\Property(property: 'uuidShort', type: 'string', description: 'Server short UUID'),
        new OA\Property(property: 'name', type: 'string', description: 'Server name'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Server description'),
        new OA\Property(property: 'status', type: 'string', description: 'Server status'),
        new OA\Property(property: 'memory', type: 'integer', description: 'Memory limit in MB'),
        new OA\Property(property: 'disk', type: 'integer', description: 'Disk limit in MB'),
        new OA\Property(property: 'cpu', type: 'integer', description: 'CPU limit percentage'),
        new OA\Property(property: 'swap', type: 'integer', description: 'Swap limit in MB'),
        new OA\Property(property: 'io', type: 'integer', description: 'IO limit'),
        new OA\Property(property: 'node', type: 'object', description: 'Node information'),
        new OA\Property(property: 'realm', type: 'object', description: 'Realm information'),
        new OA\Property(property: 'spell', type: 'object', description: 'Spell information'),
        new OA\Property(property: 'allocation', type: 'object', description: 'Allocation information'),
        new OA\Property(property: 'location', type: 'object', properties: [
            new OA\Property(property: 'id', type: 'integer', nullable: true),
            new OA\Property(property: 'name', type: 'string', nullable: true),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'flag_code', type: 'string', nullable: true, description: 'ISO 3166-1 alpha-2 country code for flag display'),
        ], description: 'Location information'),
        new OA\Property(property: 'sftp', type: 'object', properties: [
            new OA\Property(property: 'host', type: 'string'),
            new OA\Property(property: 'port', type: 'integer'),
            new OA\Property(property: 'username', type: 'string'),
            new OA\Property(property: 'password', type: 'string'),
            new OA\Property(property: 'url', type: 'string'),
        ]),
        new OA\Property(property: 'variables', type: 'array', items: new OA\Items(type: 'object'), description: 'Server variables'),
    ]
)]
#[OA\Schema(
    schema: 'JwtResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'token', type: 'string', description: 'JWT token'),
        new OA\Property(property: 'expires_at', type: 'integer', description: 'Token expiration timestamp'),
        new OA\Property(property: 'server_uuid', type: 'string', description: 'Server UUID'),
        new OA\Property(property: 'user_uuid', type: 'string', description: 'User UUID'),
        new OA\Property(property: 'permissions', type: 'array', items: new OA\Items(type: 'string'), description: 'User permissions'),
        new OA\Property(property: 'connection_string', type: 'string', description: 'WebSocket connection string'),
    ]
)]
#[OA\Schema(
    schema: 'ServerUpdateRequest',
    type: 'object',
    properties: [
        new OA\Property(property: 'name', type: 'string', nullable: true, description: 'Server name'),
        new OA\Property(property: 'description', type: 'string', nullable: true, description: 'Server description'),
        new OA\Property(property: 'startup', type: 'string', nullable: true, description: 'Startup command'),
        new OA\Property(property: 'image', type: 'string', nullable: true, description: 'Docker image'),
        new OA\Property(property: 'spell_id', type: 'integer', nullable: true, description: 'Spell ID to change server spell'),
        new OA\Property(property: 'wipe_files', type: 'boolean', nullable: true, description: 'Whether to delete all server files before reinstalling (only applies when changing spell_id)', default: false),
        new OA\Property(property: 'auto_start', type: 'boolean', nullable: true, description: 'Start automatically after node reboot/reconnect'),
        new OA\Property(property: 'auto_start_delay', type: 'integer', nullable: true, description: 'Extra delay in seconds before auto-start'),
        new OA\Property(property: 'variables', type: 'array', items: new OA\Items(type: 'object', properties: [
            new OA\Property(property: 'variable_id', type: 'integer'),
            new OA\Property(property: 'variable_value', type: 'string'),
        ]), nullable: true, description: 'Server variables'),
    ]
)]
#[OA\Schema(
    schema: 'ServerUpdateResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'server', type: 'object', properties: [
            new OA\Property(property: 'id', type: 'integer'),
            new OA\Property(property: 'uuid', type: 'string'),
            new OA\Property(property: 'uuidShort', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'startup', type: 'string', nullable: true),
            new OA\Property(property: 'image', type: 'string', nullable: true),
            new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', nullable: true),
        ]),
    ]
)]
class ServerUserController
{
    use CheckSubuserPermissionsTrait;

    #[OA\Get(
        path: '/api/user/servers',
        summary: 'Get user servers',
        description: 'Retrieve all servers owned by the user or where the user is a subuser, with pagination and search functionality.',
        tags: ['User - Server Management'],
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
                name: 'view_all',
                in: 'query',
                description: 'View all servers (admin only - requires ADMIN_SERVERS_VIEW permission)',
                required: false,
                schema: new OA\Schema(type: 'boolean', default: false)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'User servers retrieved successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'servers', type: 'array', items: new OA\Items(ref: '#/components/schemas/UserServer')),
                        new OA\Property(property: 'pagination', ref: '#/components/schemas/UserServerPagination'),
                        new OA\Property(property: 'search', ref: '#/components/schemas/ServerSearch'),
                    ]
                )
            ),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve servers'),
        ]
    )]
    public function getUserServers(Request $request): Response
    {
        // Get authenticated user
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);
        $search = $request->query->get('search', '');
        $statusFilter = self::parseStatusFilter($request);
        // Explicitly check for 'true' string - dashboard should never pass this, only admin area
        $viewAllParam = $request->query->get('view_all', 'false');
        $viewAll = ($viewAllParam === 'true' || $viewAllParam === true || $viewAllParam === '1' || $viewAllParam === 1);

        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        // IMPORTANT: Only show all servers if explicitly requested via view_all=true AND user has admin permission
        // Dashboard should always pass view_all=false to only show user's own servers and subuser servers
        if ($viewAll) {
            // Check if user has admin permission
            if (!PermissionHelper::hasPermission($user['uuid'], Permissions::ADMIN_SERVERS_VIEW)) {
                return ApiResponse::error('You do not have permission to view all servers', 'PERMISSION_DENIED', 403);
            }

            // Use admin search to get all servers (fetch all then paginate)
            // First get total count for pagination
            $total = Server::getCount($search, status: $statusFilter);

            // Get all servers matching the search (we'll paginate in memory)
            // Fetch a large batch to handle all cases
            $allServers = Server::searchServers(
                page: 1,
                limit: 10000, // Get all servers (high limit to bypass pagination)
                search: $search,
                fields: [],
                sortBy: 'id',
                sortOrder: 'DESC',
                status: $statusFilter,
            );

            // Apply pagination to all servers
            $offset = ($page - 1) * $limit;
            $servers = array_slice($allServers, $offset, $limit);

            // No subuser map for admin view (all servers are shown as owned by their actual owners)
            $subuserMap = [];
            $teamGrants = [];
        } else {
            // Dashboard mode: Only return servers owned by this user OR where user is a subuser
            // This applies to ALL users including admins - admins should use Admin Area to see all servers
            // Get ALL servers the user owns (without pagination)
            $ownedServers = Server::getServersByOwnerId((int) $user['id']);

            // Apply search filter to owned servers
            if (!empty($search)) {
                $ownedServers = array_filter($ownedServers, static function ($server) use ($search) {
                    return stripos($server['name'], $search) !== false
                        || stripos($server['description'] ?? '', $search) !== false;
                });
                // Re-index array after filtering
                $ownedServers = array_values($ownedServers);
            }

            // Get servers where user is a subuser
            $subusers = Subuser::getSubusersByUserId((int) $user['id']);
            $subuserServerIds = array_map(static fn ($subuser) => (int) $subuser['server_id'], $subusers);

            // Create a map of subuser data by server ID for easy lookup
            $subuserMap = [];
            foreach ($subusers as $subuser) {
                $subuserMap[(int) $subuser['server_id']] = $subuser;
            }

            // Get subuser servers in one query instead of N getServerById calls
            $subuserServers = [];
            if ($subuserServerIds !== []) {
                $serversById = Server::getServersByIds($subuserServerIds);
                foreach ($subuserServerIds as $serverId) {
                    $server = $serversById[$serverId] ?? null;
                    // A stale subuser row on a server the user now owns (e.g. after an ownership
                    // transfer) must not list the server twice.
                    if ($server && (int) ($server['owner_id'] ?? 0) !== (int) $user['id']) {
                        if (
                            empty($search)
                            || stripos($server['name'], $search) !== false
                            || stripos($server['description'] ?? '', $search) !== false
                        ) {
                            $subuserServers[] = $server;
                        }
                    }
                }
            }

            // Servers shared with a team the user belongs to (owned and subuser servers are already listed)
            $teamGrants = TeamAccess::serverGrantsForUser((int) $user['id']);
            $listedIds = [];
            foreach (array_merge($ownedServers, $subuserServers) as $listed) {
                $listedIds[(int) $listed['id']] = true;
            }
            foreach ($subuserServerIds as $subuserServerId) {
                $listedIds[$subuserServerId] = true;
            }
            $teamOnlyIds = array_values(array_filter(
                array_keys($teamGrants),
                static fn (int $id): bool => !isset($listedIds[$id])
            ));
            $teamServers = [];
            if ($teamOnlyIds !== []) {
                foreach (Server::getServersByIds($teamOnlyIds) as $teamServer) {
                    if (Server::isSystem($teamServer) || (int) ($teamServer['owner_id'] ?? 0) === (int) $user['id']) {
                        continue;
                    }
                    if (
                        empty($search)
                        || stripos($teamServer['name'], $search) !== false
                        || stripos($teamServer['description'] ?? '', $search) !== false
                    ) {
                        $teamServers[] = $teamServer;
                    }
                }
            }

            // Combine owned, subuser and team servers
            $allServers = array_merge($ownedServers, $subuserServers, $teamServers);

            if ($statusFilter !== null) {
                $allServers = array_values(array_filter(
                    $allServers,
                    static fn (array $server): bool => ($server['status'] ?? null) === $statusFilter
                ));
            }

            // Get total count before pagination
            $totalServers = count($allServers);

            // Apply pagination to combined results
            $offset = ($page - 1) * $limit;
            $servers = array_slice($allServers, $offset, $limit);

            // Use the total count from our combined results
            $total = $totalServers;
        }

        // Prefetch related data for the current page (avoids N+1 queries)
        $nodeIds = [];
        $realmIds = [];
        $spellIds = [];
        $allocationIds = [];
        $ownerIds = [];
        foreach ($servers as $s) {
            if (!empty($s['node_id'])) {
                $nodeIds[(int) $s['node_id']] = true;
            }
            if (!empty($s['realms_id'])) {
                $realmIds[(int) $s['realms_id']] = true;
            }
            if (!empty($s['spell_id'])) {
                $spellIds[(int) $s['spell_id']] = true;
            }
            if (!empty($s['allocation_id'])) {
                $allocationIds[(int) $s['allocation_id']] = true;
            }
            if ($viewAll && !empty($s['owner_id'])) {
                $ownerIds[(int) $s['owner_id']] = true;
            }
        }
        $nodesById = Node::getNodesByIds(array_keys($nodeIds));
        $locationIds = [];
        foreach ($nodesById as $n) {
            if (!empty($n['location_id'])) {
                $locationIds[(int) $n['location_id']] = true;
            }
        }
        $locationsById = Location::getByIds(array_keys($locationIds));
        $realmsById = \App\Chat\Realm::getByIds(array_keys($realmIds));
        $spellsById = Spell::getSpellsByIds(array_keys($spellIds));
        $allocationsById = Allocation::getAllocationsByIds(array_keys($allocationIds));
        $ownersById = $ownerIds !== [] ? \App\Chat\User::getUsersByIds(array_keys($ownerIds)) : [];

        $subdomainRequired = ServerSubdomainRequirementHelper::isRequired();
        $subdomainBypass = $subdomainRequired && ServerSubdomainRequirementHelper::userBypasses($user);
        $compliantServerIds = [];
        if ($subdomainRequired) {
            $pageServerIds = array_map(static fn ($s) => (int) ($s['id'] ?? 0), $servers);
            $compliantServerIds = array_flip(Subdomain::getServerIdsHavingSubdomains($pageServerIds));
        }

        // Add related data to each server.
        foreach ($servers as &$server) {
            // Check if user is a subuser of this server (only when not viewing all)
            if ($viewAll) {
                // When viewing all servers as admin, check if current user is owner
                $server['is_subuser'] = false;
                $server['subuser_permissions'] = [];
                $server['subuser_id'] = null;
                // Add owner information for admin view
                $owner = $ownersById[(int) $server['owner_id']] ?? null;
                $server['owner'] = $owner ? [
                    'id' => $owner['id'],
                    'username' => $owner['username'],
                    'email' => $owner['email'],
                    'avatar' => $owner['avatar'] ?? null,
                ] : null;
            } else {
                // Check if user is a subuser of this server (or reaches it through a team)
                $serverIdKey = (int) $server['id'];
                $isOwnerRow = (int) ($server['owner_id'] ?? 0) === (int) $user['id'];
                $teamGrant = $isOwnerRow ? null : ($teamGrants[$serverIdKey] ?? null);
                $isSubuser = !$isOwnerRow && (isset($subuserMap[$serverIdKey]) || $teamGrant !== null);
                $server['is_subuser'] = $isSubuser;
                $server['team_access'] = $teamGrant['teams'] ?? [];

                // Add subuser permissions if applicable
                if ($isSubuser) {
                    $subuserData = $subuserMap[$serverIdKey] ?? null;
                    $merged = TeamAccess::merge($subuserData, $teamGrant, (int) $user['id'], $serverIdKey);
                    $server['subuser_permissions'] = json_decode((string) ($merged['permissions'] ?? '[]'), true) ?: [];
                    $server['subuser_id'] = $subuserData !== null ? (int) $subuserData['id'] : null;
                } else {
                    $server['subuser_permissions'] = [];
                    $server['subuser_id'] = null;
                }
            }

            $node = $nodesById[(int) $server['node_id']] ?? null;
            $caps = DaemonCapabilities::fromNode($node ?? []);
            $server['node'] = [
                'name' => $node['name'] ?? null,
                'maintenance_mode' => $node['maintenance_mode'] ?? null,
                'fqdn' => $node['fqdn'] ?? null,
                'behind_proxy' => $node['behind_proxy'] ?? null,
                'daemon_type' => $caps->getType(),
                'capabilities' => $caps->toArray(),
            ];

            // Get location information from node
            $location = null;
            if ($node && isset($node['location_id']) && $node['location_id'] > 0) {
                $locationData = $locationsById[(int) $node['location_id']] ?? null;
                if ($locationData) {
                    $location = [
                        'id' => $locationData['id'] ?? null,
                        'name' => $locationData['name'] ?? null,
                        'description' => $locationData['description'] ?? null,
                        'flag_code' => $locationData['flag_code'] ?? null,
                    ];
                }
            }
            $server['location'] = $location;

            $realm = $realmsById[(int) $server['realms_id']] ?? null;
            $server['realm'] = [
                'name' => $realm['name'] ?? null,
                'description' => $realm['description'] ?? null,
                'logo' => $realm['logo'] ?? null,
            ];
            $spell = $spellsById[(int) $server['spell_id']] ?? null;
            $server['spell'] = [
                'name' => $spell['name'] ?? null,
                'description' => $spell['description'] ?? null,
                'banner' => $spell['banner'] ?? null,
            ];
            $allocation = $allocationsById[(int) $server['allocation_id']] ?? null;
            $server['allocation'] = [
                'ip' => $allocation['ip'] ?? null,
                'port' => $allocation['port'] ?? null,
                'ip_alias' => $allocation['ip_alias'] ?? null,
            ];

            $serverId = (int) $server['id'];
            $compliant = isset($compliantServerIds[$serverId]);
            $enforced = $subdomainRequired && !$subdomainBypass && !$compliant;
            $server['subdomain_requirement'] = [
                'required' => $subdomainRequired,
                'compliant' => $compliant,
                'bypassed' => $subdomainBypass,
                'enforced' => $enforced,
            ];
            if ($enforced) {
                $server['allocation'] = ServerSubdomainRequirementHelper::redactAllocation($server['allocation']);
            }

            unset(
                $server['external_id'],
                $server['node_id'],
                $server['skip_scripts'],
                $server['allocation_id'],
                $server['realms_id'],
                $server['spell_id'],
                $server['startup'],
                $server['image'],
                $server['last_error'],
                $server['installed_at'],
                $server['updated_at'],
                $server['created_at']
            );
        }

        // Calculate pagination (total already set above)
        $totalPages = ceil($total / $limit);
        $from = ($page - 1) * $limit + 1;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'servers' => $servers,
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
        ], 'User servers fetched successfully', 200);
    }

    /**
     * Get all servers excluding those owned by the current user (admin only).
     * Used on the user dashboard "All Servers" tab for admins.
     */
    public function getAdminAllOtherServers(Request $request): Response
    {
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        if (!PermissionHelper::hasPermission($user['uuid'], Permissions::ADMIN_SERVERS_VIEW)) {
            return ApiResponse::error('You do not have permission to view other users\' servers', 'PERMISSION_DENIED', 403);
        }

        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);
        $search = $request->query->get('search', '');
        $statusFilter = self::parseStatusFilter($request);

        if ($page < 1) {
            $page = 1;
        }
        if ($limit < 1) {
            $limit = 10;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        $total = Server::getCount($search, null, null, null, null, (int) $user['id'], status: $statusFilter);
        $servers = Server::searchServers(
            page: $page,
            limit: $limit,
            search: $search,
            fields: [],
            sortBy: 'id',
            sortOrder: 'DESC',
            ownerId: null,
            excludeOwnerId: (int) $user['id'],
            status: $statusFilter,
        );

        $owners = \App\Chat\User::getUsersByIds(array_column($servers, 'owner_id'));
        $nodes = Node::getNodesByIds(array_column($servers, 'node_id'));
        $locations = Location::getByIds(array_column($nodes, 'location_id'));
        $realms = \App\Chat\Realm::getByIds(array_column($servers, 'realms_id'));
        $spells = Spell::getSpellsByIds(array_column($servers, 'spell_id'));
        $allocations = Allocation::getAllocationsByIds(array_column($servers, 'allocation_id'));
        foreach ($servers as &$server) {
            $server['is_subuser'] = false;
            $server['subuser_permissions'] = [];
            $server['subuser_id'] = null;
            $owner = $owners[(int) $server['owner_id']] ?? null;
            $server['owner'] = $owner ? [
                'id' => $owner['id'],
                'username' => $owner['username'],
                'email' => $owner['email'],
                'avatar' => $owner['avatar'] ?? null,
            ] : null;

            $node = $nodes[(int) $server['node_id']] ?? null;
            $caps = DaemonCapabilities::fromNode($node ?? []);
            $server['node'] = [
                'name' => $node['name'] ?? null,
                'maintenance_mode' => $node['maintenance_mode'] ?? null,
                'fqdn' => $node['fqdn'] ?? null,
                'behind_proxy' => $node['behind_proxy'] ?? null,
                'daemon_type' => $caps->getType(),
                'capabilities' => $caps->toArray(),
            ];

            $location = null;
            if (isset($node['location_id']) && $node['location_id'] > 0) {
                $locationData = $locations[(int) $node['location_id']] ?? null;
                if ($locationData) {
                    $location = [
                        'id' => $locationData['id'] ?? null,
                        'name' => $locationData['name'] ?? null,
                        'description' => $locationData['description'] ?? null,
                        'flag_code' => $locationData['flag_code'] ?? null,
                    ];
                }
            }
            $server['location'] = $location;

            $server['realm'] = $realms[(int) $server['realms_id']] ?? null;
            $server['realm'] = [
                'name' => $server['realm']['name'] ?? null,
                'description' => $server['realm']['description'] ?? null,
                'logo' => $server['realm']['logo'] ?? null,
            ];
            $server['spell'] = $spells[(int) $server['spell_id']] ?? null;
            $server['spell'] = [
                'name' => $server['spell']['name'] ?? null,
                'description' => $server['spell']['description'] ?? null,
                'banner' => $server['spell']['banner'] ?? null,
            ];
            $server['allocation'] = $allocations[(int) $server['allocation_id']] ?? null;
            $server['allocation'] = [
                'ip' => $server['allocation']['ip'] ?? null,
                'port' => $server['allocation']['port'] ?? null,
                'ip_alias' => $server['allocation']['ip_alias'] ?? null,
            ];

            unset(
                $server['external_id'],
                $server['node_id'],
                $server['skip_scripts'],
                $server['allocation_id'],
                $server['realms_id'],
                $server['spell_id'],
                $server['startup'],
                $server['image'],
                $server['last_error'],
                $server['installed_at'],
                $server['updated_at'],
                $server['created_at']
            );
        }

        $totalPages = (int) ceil($total / $limit);
        $from = ($page - 1) * $limit + 1;
        $to = min($from + $limit - 1, $total);

        return ApiResponse::success([
            'servers' => $servers,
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
        ], 'All other servers fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}/resources',
        summary: 'Get current resource usage',
        description: 'Returns the daemon-reported utilization (disk, memory, CPU) for a server, including while it is offline, together with the configured limits from the panel.',
        tags: ['User - Servers'],
        parameters: [
            new OA\Parameter(name: 'uuidShort', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Resource usage'),
            new OA\Response(response: 404, description: 'Server or node not found'),
            new OA\Response(response: 502, description: 'Daemon unreachable'),
        ]
    )]
    public function getServerResources(Request $request, string $uuidShort): Response
    {
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        // Limits always come from the panel database (MiB); the daemon only reports usage.
        $limits = [
            'memory_mb' => (int) ($server['memory'] ?? 0),
            'disk_mb' => (int) ($server['disk'] ?? 0),
            'cpu' => (int) ($server['cpu'] ?? 0),
        ];

        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        try {
            $response = Wings::fromNode($node, 10)->getServer()->getServer($server['uuid']);
        } catch (\Throwable $e) {
            App::getInstance(true)->getLogger()->warning('Failed to fetch server resources from daemon: ' . $e->getMessage());

            return ApiResponse::error('Failed to reach the node', 'DAEMON_UNREACHABLE', 502);
        }

        if (!$response->isSuccessful()) {
            return ApiResponse::error('Failed to fetch resources from the node', 'DAEMON_ERROR', 502);
        }

        $data = $response->getData();
        $utilization = is_array($data) && is_array($data['utilization'] ?? null) ? $data['utilization'] : [];

        return ApiResponse::success([
            'state' => is_array($data) ? ($data['state'] ?? $utilization['state'] ?? null) : null,
            'disk_bytes' => isset($utilization['disk_bytes']) ? (int) $utilization['disk_bytes'] : null,
            'memory_bytes' => isset($utilization['memory_bytes']) ? (int) $utilization['memory_bytes'] : null,
            'cpu_absolute' => isset($utilization['cpu_absolute']) ? (float) $utilization['cpu_absolute'] : null,
            'limits' => $limits,
        ], 'Server resources fetched successfully', 200);
    }

    #[OA\Get(
        path: '/api/user/servers/{uuidShort}',
        summary: 'Get server details',
        description: 'Retrieve detailed information about a specific server including node, realm, spell, allocation, location, SFTP details, and variables.',
        tags: ['User - Server Management'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server details retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ServerDetail')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to retrieve server'),
        ]
    )]
    public function getServer(Request $request, string $uuidShort): Response
    {
        // Get authenticated user
        $user = $request->attributes->get('user');
        $config = App::getInstance(true)->getConfig();

        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        // Check if user is subuser (a team the server is shared with counts as a subuser entry)
        $subuser = (int) ($server['owner_id'] ?? 0) === (int) $user['id']
            ? null
            : TeamAccess::effectiveSubuserRow((int) $user['id'], (int) $server['id']);
        if ($subuser) {
            $server['is_subuser'] = true;
            $server['subuser_permissions'] = json_decode($subuser['permissions'], true) ?: [];
            $server['subuser_id'] = $subuser['id'] !== null ? (int) $subuser['id'] : null;
        } else {
            $server['is_subuser'] = false;
            $server['subuser_permissions'] = [];
            $server['subuser_id'] = null;
        }
        $server['team_access'] = $subuser['teams'] ?? [];

        $server['node'] = Node::getNodeById($server['node_id']);
        if (is_array($server['node'])) {
            // Learn what the daemon reports on /api/system (cached; short timeout on a cold cache).
            DaemonFeatureProbe::ensureFresh($server['node'], 2);
            $caps = DaemonCapabilities::fromNode($server['node']);
            $server['node']['daemon_type'] = $caps->getType();
            $server['node']['capabilities'] = $caps->toArray();
        }

        // Get location information from node
        $location = null;
        if (isset($server['node']['location_id']) && $server['node']['location_id'] > 0) {
            $locationData = Location::getById((int) $server['node']['location_id']);
            if ($locationData) {
                $location = [
                    'id' => $locationData['id'] ?? null,
                    'name' => $locationData['name'] ?? null,
                    'description' => $locationData['description'] ?? null,
                    'flag_code' => $locationData['flag_code'] ?? null,
                ];
            }
        }
        $server['location'] = $location;

        $realmData = \App\Chat\Realm::getById($server['realms_id']);
        $server['realm'] = $realmData ? [
            'id' => $realmData['id'] ?? null,
            'name' => $realmData['name'] ?? null,
            'description' => $realmData['description'] ?? null,
            'logo' => $realmData['logo'] ?? null,
        ] : null;

        // Include all spell fields required by the frontend, especially "features"
        // which are used for console feature detection (EULA, java_version, pid_limit, etc.)
        $spellData = Spell::getSpellById($server['spell_id']);
        if ($spellData) {
            $spellData = Spell::resolveConfiguration($spellData);
        }
        $server['spell'] = $spellData ? [
            'id' => $spellData['id'] ?? null,
            // Command snippets in the console are scoped to spells by uuid.
            'uuid' => $spellData['uuid'] ?? null,
            'name' => $spellData['name'] ?? null,
            'description' => $spellData['description'] ?? null,
            'banner' => $spellData['banner'] ?? null,
            'startup' => $spellData['startup'] ?? null,
            'docker_images' => $spellData['docker_images'] ?? null,
            'default_docker_image' => $spellData['default_docker_image'] ?? null,
            // Features & additional JSON-config fields (decoded further down if JSON)
            'features' => $spellData['features'] ?? null,
            'file_denylist' => $spellData['file_denylist'] ?? null,
            'update_url' => $spellData['update_url'] ?? null,
            'config_files' => $spellData['config_files'] ?? null,
            'config_startup' => $spellData['config_startup'] ?? null,
            'config_logs' => $spellData['config_logs'] ?? null,
        ] : null;

        $server['allocation'] = Allocation::getAllocationById($server['allocation_id']);
        $sftpHost = Node::getSftpHostname($server['node']);
        $sftp = [
            'host' => $sftpHost,
            'port' => $server['node']['daemonSFTP'] ?? 2022,
            'username' => strtolower($user['username']) . '.' . $server['uuidShort'],
            'password' => '#AUTH_PASSWORD#',
            'url' => 'sftp://' . $sftpHost . ':' . ($server['node']['daemonSFTP'] ?? 2022) . '/',
        ];

        $server['sftp'] = $sftp;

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

        $server['variables'] = SpellVariable::filterUserViewable($mergedVariables);
        $server['custom_variables'] = ServerCustomVariable::getCustomVariablesByServerId((int) $server['id']);

        // Server details are also used by pages unrelated to startup. Keep the general
        // response available, but never disclose startup configuration to subusers
        // who do not have the dedicated startup.read permission.
        $permissionNodes = PermissionHelper::effectiveNodesForUser($user);
        $isServerAdmin = in_array('admin.root', $permissionNodes, true)
            || in_array(Permissions::ADMIN_SERVERS_VIEW, $permissionNodes, true)
            || in_array(Permissions::ADMIN_SERVERS_EDIT, $permissionNodes, true)
            || in_array(Permissions::ADMIN_SERVERS_DELETE, $permissionNodes, true);
        // Ownership takes precedence over a stale subuser membership left behind
        // by a server transfer. The new owner must never inherit the old subuser ACL.
        $isServerOwner = (int) ($server['owner_id'] ?? 0) === (int) $user['id'];
        $canReadStartup = self::canReadStartupConfiguration(
            $isServerOwner,
            (bool) $subuser,
            $isServerAdmin,
            $server['subuser_permissions']
        );

        if (!$canReadStartup) {
            if (is_array($server['spell'])) {
                $server['spell']['startup'] = null;
                $server['spell']['docker_images'] = null;
                $server['spell']['default_docker_image'] = null;
                $server['spell']['config_startup'] = null;
            }
            $server['variables'] = [];
            $server['custom_variables'] = [];
            // The server row itself carries the startup command and Docker image in use.
            foreach (['startup', 'image'] as $field) {
                if (array_key_exists($field, $server)) {
                    $server[$field] = null;
                }
            }
        }

        // Start flatten specific fields if they are valid JSON, else leave as is (do not json_decode, just keep string if not)
        $spell = &$server['spell'];
        $fieldsToMaybeJsonDecode = [
            'features',
            'docker_images',
            'file_denylist',
            'update_url',
            'config_files',
            'config_startup',
            'config_logs',
        ];
        foreach ($fieldsToMaybeJsonDecode as $field) {
            if (isset($spell[$field]) && is_string($spell[$field])) {
                // Only decode if it starts with [ or {, otherwise leave as-is
                $trimmed = ltrim($spell[$field]);
                if (
                    ($trimmed[0] ?? '') === '{'
                    || ($trimmed[0] ?? '') === '['
                ) {
                    $decoded = json_decode($spell[$field], true);
                    // If it's valid JSON (returns array), use decoded. Else leave as-is
                    if (is_array($decoded)) {
                        $spell[$field] = $decoded;
                    }
                }
            }
        }
        // End flatten
        $domain = Subdomain::existsByServerId($server['id']);
        if ($domain) {
            $subdomains = Subdomain::getByServerId($server['id'], 1);
            if (!empty($subdomains) && isset($subdomains[0]['domain_id'])) {
                $subdomain = $subdomains[0];
                $domain = SubdomainDomain::getDomainById((int) $subdomain['domain_id']);

                $server['subdomain'] = [
                    'domain' => $domain['domain'] ?? null,
                    'subdomain' => $subdomain['subdomain'] ?? null,
                ];
            } else {
                $server['subdomain'] = [
                    'domain' => null,
                    'subdomain' => null,
                ];
            }
        } else {
            $server['subdomain'] = [
                'domain' => null,
                'subdomain' => null,
            ];
        }

        $server['subdomain_requirement'] = ServerSubdomainRequirementHelper::requirementMeta($user, (int) $server['id']);
        if ($server['subdomain_requirement']['enforced']) {
            $server['allocation'] = ServerSubdomainRequirementHelper::redactAllocation(
                is_array($server['allocation'] ?? null) ? $server['allocation'] : null
            );
        }

        unset(
            $server['node']['memory'],
            $server['node']['memory_overallocate'],
            $server['node']['disk'],
            $server['node']['disk_overallocate'],
            $server['node']['upload_size'],
            $server['node']['daemon_token_id'],
            $server['node']['daemon_token'],
            $server['node']['daemonBase'],
            $server['node']['public_ip_v4'],
            $server['node']['public_ip_v6']
        );

        $retention = BackupFifoEviction::retentionMetaForServer($server);
        $server['panel_backup_retention_mode'] = $retention['panel_backup_retention_mode'];
        $server['backup_retention_mode_override'] = $retention['backup_retention_mode_override'];
        $server['effective_backup_retention_mode'] = $retention['effective_backup_retention_mode'];
        $server['fifo_rolling_enabled'] = $retention['fifo_rolling_enabled'];

        return ApiResponse::success($server, 'Server fetched successfully', 200);
    }

    /**
     * Generate a JWT token for Wings API access.
     *
     * @param Request $request The HTTP request
     * @param string $uuidShort The server's short UUID
     *
     * @return Response The API response
     */
    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/jwt',
        summary: 'Generate server JWT token',
        description: 'Generate a JWT token for Wings API access with user permissions and WebSocket connection details.',
        tags: ['User - Server Management'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'JWT token generated successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/JwtResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or node not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to generate JWT token'),
        ]
    )]
    public function generateServerJwt(Request $request, string $uuidShort): Response
    {
        // Get authenticated user
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        // Get server details
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        // Check if user is owner (full access)
        $isOwner = (int) $server['owner_id'] === (int) $user['id'];

        // Check permissions for non-owners (websocket.connect is required for JWT generation)
        if (!$isOwner) {
            $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::WEBSOCKET_CONNECT);
            if ($permissionCheck !== null) {
                return $permissionCheck;
            }
        }

        // Get node information
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        try {
            $token = $node['daemon_token'];
            $wingsBaseUrl = WingsUrlHelper::buildFromNode($node);

            // Create JWT service instance
            $jwtService = new JwtService(
                $token, // Node secret
                AppUrlHelper::wingsRemoteUrl(), // Must match Wings `remote:` (issuer)
                $wingsBaseUrl // Wings URL
            );

            // Get user permissions
            $permissions = $this->getUserServerPermissions($user['id'], $server['id'], $user['uuid']);

            // Generate JWT token for WebSocket authentication
            // ignored_files of a subuser travel with the token for the console file features.
            $ignoredFiles = UserIgnoredFiles::forUser((int) $user['id'], (int) $server['id']);
            $token = $jwtService->generateWebSocketToken(
                $server['uuid'],
                $user['uuid'],
                $permissions,
                // The display name and avatar are only sent while live collaborative editing is switched on.
                (FeatureFlags::isEnabled(FeatureFlags::FILE_COLLABORATION) ? [
                    // Shown to other editors in collaborative file editing.
                    'user_name' => (string) ($user['username'] ?? $user['uuid'] ?? ''),
                    'user_avatar' => $user['avatar'] ?? null,
                ] : []) + ($ignoredFiles !== [] ? ['ignored_files' => $ignoredFiles] : [])
            );

            return ApiResponse::success([
                'token' => $token,
                'expires_at' => time() + 600, // 10 minutes from now
                'server_uuid' => $server['uuid'],
                'user_uuid' => $user['uuid'],
                'permissions' => $permissions,
                'connection_string' => WingsUrlHelper::toWebSocketBaseUrl($wingsBaseUrl) . '/api/servers/' . $server['uuid'] . '/ws',
            ], 'JWT token generated successfully', 200);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to generate JWT token: ' . $e->getMessage(), 'JWT_GENERATION_FAILED', 500);
        }
    }

    /**
     * Update server information (name and description only).
     *
     * @param Request $request The HTTP request
     * @param string $uuidShort The server's short UUID
     *
     * @return Response The update response
     */
    #[OA\Put(
        path: '/api/user/servers/{uuidShort}',
        summary: 'Update server',
        description: 'Update server information including name, description, startup command, Docker image, and variables. Syncs changes with Wings daemon.',
        tags: ['User - Server Management'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/ServerUpdateRequest')
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server updated successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ServerUpdateResponse')
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing UUID, invalid data, or validation errors'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server or variable not editable'),
            new OA\Response(response: 404, description: 'Not found - Server or node not found'),
            new OA\Response(response: 422, description: 'Unprocessable entity - Invalid variable values or unknown variables'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to update server'),
        ]
    )]
    public function updateServer(Request $request, string $uuidShort): Response
    {
        // Get authenticated user
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        // Get server details
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        // Check if user is owner (full access)
        $isOwner = (int) $server['owner_id'] === (int) $user['id'];

        // Get request data
        $data = json_decode($request->getContent(), true);
        if (!$data || !is_array($data)) {
            return ApiResponse::error('Invalid request data', 'INVALID_REQUEST', 400);
        }

        if (array_key_exists('backup_limit', $data)) {
            return ApiResponse::error(
                'The backup limit can only be changed by an administrator.',
                'BACKUP_LIMIT_ADMIN_ONLY',
                403
            );
        }

        // Save wipe_files flag early (before any processing that might modify $data)
        $wipeFilesRequested = isset($data['wipe_files']) && ($data['wipe_files'] === true || $data['wipe_files'] === 'true' || $data['wipe_files'] === 1 || $data['wipe_files'] === '1');

        // Check permissions for non-owners
        if (!$isOwner) {
            // Check for settings.rename permission if updating name or description
            if (isset($data['name']) || isset($data['description'])) {
                $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_RENAME);
                if ($permissionCheck !== null) {
                    return $permissionCheck;
                }
            }

            // Check for startup.update permission if updating startup
            if (isset($data['startup'])) {
                $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::STARTUP_UPDATE);
                if ($permissionCheck !== null) {
                    return $permissionCheck;
                }
            }

            // Check for startup.docker-image permission if updating image
            if (isset($data['image'])) {
                $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::STARTUP_DOCKER_IMAGE);
                if ($permissionCheck !== null) {
                    return $permissionCheck;
                }
            }

            $requestedSpellId = isset($data['spell_id']) ? (int) $data['spell_id'] : 0;
            $spellChangeRequested = $requestedSpellId > 0 && $requestedSpellId !== (int) $server['spell_id'];

            // Spell/egg change requires settings.change-egg; the forced reinstall also needs settings.reinstall
            if ($spellChangeRequested) {
                $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_CHANGE_EGG);
                if ($permissionCheck !== null) {
                    return $permissionCheck;
                }

                $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL);
                if ($permissionCheck !== null) {
                    return $permissionCheck;
                }
            }

            // wipe_files forces a destructive delete; require the same gate as reinstallServer()
            if ($wipeFilesRequested) {
                $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL);
                if ($permissionCheck !== null) {
                    return $permissionCheck;
                }
            }

            // Standalone variable edits use the same gate as other startup mutations
            if (isset($data['variables']) && !$spellChangeRequested) {
                $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::STARTUP_UPDATE);
                if ($permissionCheck !== null) {
                    return $permissionCheck;
                }
            }
        }

        // Validate and sanitize input
        foreach (['name', 'description', 'startup', 'image'] as $field) {
            if (isset($data[$field]) && !is_scalar($data[$field])) {
                return ApiResponse::error("Field {$field} must be a string", 'INVALID_DATA_TYPE', 400);
            }
        }

        $updateData = [];
        $spellChanged = false;
        $oldSpellId = (int) $server['spell_id'];
        $newRealmId = null;

        // Check early if spell is changing (needed for startup check below)
        $isSpellChanging = false;
        if (isset($data['spell_id'])) {
            $newSpellId = (int) $data['spell_id'];
            $isSpellChanging = ($newSpellId !== $oldSpellId && $newSpellId > 0);
        }

        // Check if egg/spell changes are allowed globally
        if (isset($data['spell_id'])) {
            $app = App::getInstance(true);
            $allowEggChange = $app->getConfig()->getSetting(ConfigInterface::SERVER_ALLOW_EGG_CHANGE, 'false');
            if ($allowEggChange !== 'true' && $allowEggChange !== true && $allowEggChange !== '1' && $allowEggChange !== 1) {
                return ApiResponse::error('Egg/spell changes are currently disabled by the administrator', 'EGG_CHANGE_DISABLED', 403);
            }

            // Validate spell exists
            $newSpell = Spell::getSpellById((int) $data['spell_id']);
            if (!$newSpell) {
                return ApiResponse::error('Invalid spell_id: Spell not found', 'INVALID_SPELL_ID', 404);
            }

            // Get the new spell's realm_id
            $newRealmId = (int) $newSpell['realm_id'];
            $currentRealmId = (int) $server['realms_id'];

            // Check if cross-realm spell changes are allowed
            $app = App::getInstance(true);
            $allowCrossRealm = $app->getConfig()->getSetting(ConfigInterface::SERVER_ALLOW_CROSS_REALM_SPELL_CHANGE, 'false');
            $allowCrossRealm = ($allowCrossRealm === 'true' || $allowCrossRealm === true || $allowCrossRealm === '1' || $allowCrossRealm === 1);

            // If cross-realm is not allowed, enforce same-realm restriction
            if (!$allowCrossRealm && $newRealmId !== $currentRealmId) {
                $currentRealm = \App\Chat\Realm::getById($currentRealmId);
                $currentRealmName = $currentRealm['name'] ?? 'current realm';

                return ApiResponse::error(
                    'Spell must be from the same realm as the server (' . $currentRealmName . '). Cross-realm spell changes are disabled.',
                    'CROSS_REALM_SPELL_CHANGE_DISABLED',
                    403
                );
            }

            // Verify the new realm exists (for realm verification)
            $newRealm = \App\Chat\Realm::getById($newRealmId);
            if (!$newRealm) {
                return ApiResponse::error('Invalid realm_id: Realm not found for the selected spell', 'INVALID_REALM_ID', 404);
            }

            // Update realm_id to match the new spell's realm (only if cross-realm is allowed or realm actually changed)
            if ($newRealmId !== $currentRealmId) {
                $updateData['realms_id'] = $newRealmId;
            }
        }

        // Allow updating name, description, startup, image, spell_id
        if (isset($data['name'])) {
            $name = trim($data['name']);
            if (empty($name)) {
                return ApiResponse::error('Server name cannot be empty', 'INVALID_NAME', 400);
            }
            if (strlen($name) > 255) {
                return ApiResponse::error('Server name is too long (max 255 characters)', 'NAME_TOO_LONG', 400);
            }
            $updateData['name'] = $name;
        }

        if (isset($data['description'])) {
            $description = trim($data['description']);
            if (strlen($description) > 1000) {
                return ApiResponse::error('Server description is too long (max 1000 characters)', 'DESCRIPTION_TOO_LONG', 400);
            }
            $updateData['description'] = $description;
        }

        // A changed startup command is only accepted when custom startup commands are allowed; otherwise
        // the only change allowed is back to the spell's own startup command (the new spell's on a spell change).
        if (isset($data['startup'])) {
            $newStartup = trim((string) $data['startup']);
            $currentStartup = trim((string) ($server['startup'] ?? ''));

            if ($newStartup !== $currentStartup || $isSpellChanging) {
                $app = App::getInstance(true);
                $allowStartupChange = $app->getConfig()->getSetting(ConfigInterface::SERVER_ALLOW_STARTUP_CHANGE, 'false');
                if (!self::isStartupChangeAllowed($allowStartupChange)) {
                    $spellForStartup = Spell::getSpellById($isSpellChanging ? (int) $data['spell_id'] : (int) $server['spell_id']);
                    $spellStartup = trim((string) ($spellForStartup['startup'] ?? ''));
                    if ($spellStartup === '' || $newStartup !== $spellStartup) {
                        return ApiResponse::error('Startup changes are currently disabled by the administrator', 'STARTUP_CHANGE_DISABLED', 403);
                    }
                }
            }
        }

        if (isset($data['startup'])) {
            $startup = (string) $data['startup'];
            $startup = trim($startup);
            if ($startup === '') {
                return ApiResponse::error('Startup command cannot be empty', 'INVALID_STARTUP', 400);
            }
            if (strlen($startup) > 65535) {
                return ApiResponse::error('Startup command is too long (max 65535 characters)', 'STARTUP_TOO_LONG', 400);
            }
            $updateData['startup'] = $startup;
        }

        if (isset($data['image'])) {
            $image = (string) $data['image'];
            $image = trim($image);
            if ($image === '') {
                return ApiResponse::error('Docker image cannot be empty', 'INVALID_IMAGE', 400);
            }
            if (strlen($image) > 191) {
                return ApiResponse::error('Docker image is too long (max 191 characters)', 'IMAGE_TOO_LONG', 400);
            }

            $app = App::getInstance(true);
            $allowCustomDockerImage = $app->getConfig()->getSetting(ConfigInterface::SERVER_ALLOW_CUSTOM_DOCKER_IMAGE, 'false');
            $allowCustomDockerImage = ($allowCustomDockerImage === 'true' || $allowCustomDockerImage === true || $allowCustomDockerImage === '1' || $allowCustomDockerImage === 1);

            if (!$allowCustomDockerImage) {
                $spellIdForImage = isset($data['spell_id']) ? (int) $data['spell_id'] : (int) $server['spell_id'];
                $spellForImage = Spell::getSpellById($spellIdForImage);
                if (!$spellForImage) {
                    return ApiResponse::error('Spell not found for Docker image validation', 'SPELL_NOT_FOUND', 404);
                }

                $allowedImages = Spell::parseDockerImages($spellForImage['docker_images'] ?? null);
                $currentServerImage = trim((string) ($server['image'] ?? ''));
                if ($currentServerImage !== '' && !in_array($currentServerImage, $allowedImages, true)) {
                    $allowedImages[] = $currentServerImage;
                }
                $spellDefaultImage = Spell::resolveDefaultDockerImage($spellForImage);
                if ($spellDefaultImage !== '' && !in_array($spellDefaultImage, $allowedImages, true)) {
                    $allowedImages[] = $spellDefaultImage;
                }
                if ($allowedImages === [] || !in_array($image, $allowedImages, true)) {
                    return ApiResponse::error(
                        'Docker image must be one of the images configured for this spell',
                        'INVALID_DOCKER_IMAGE',
                        400
                    );
                }
            }

            $updateData['image'] = $image;
        }

        if (isset($data['spell_id'])) {
            $spellId = (int) $data['spell_id'];
            if ($spellId <= 0) {
                return ApiResponse::error('Invalid spell_id', 'INVALID_SPELL_ID', 400);
            }
            if ($spellId !== $oldSpellId) {
                $spellChanged = true;
            }
            $updateData['spell_id'] = $spellId;
        }

        if (array_key_exists('backup_retention_mode', $data)) {
            if (!$isOwner) {
                return ApiResponse::error('Only the server owner can change backup retention policy', 'FORBIDDEN', 403);
            }
            $appCfg = App::getInstance(true)->getConfig();
            $allowPolicy = $appCfg->getSetting(ConfigInterface::SERVER_ALLOW_USER_BACKUP_POLICY_EDIT, 'true');
            $allowPolicy = ($allowPolicy === 'true' || $allowPolicy === true || $allowPolicy === '1' || $allowPolicy === 1);
            if (!$allowPolicy) {
                return ApiResponse::error('Backup policy changes are disabled by the administrator', 'BACKUP_POLICY_EDIT_DISABLED', 403);
            }
            $rawBr = $data['backup_retention_mode'];
            if ($rawBr === null || $rawBr === '') {
                $updateData['backup_retention_mode'] = null;
            } elseif (!is_string($rawBr)) {
                return ApiResponse::error('backup_retention_mode must be a string or null', 'INVALID_DATA_TYPE', 400);
            } else {
                $t = strtolower(trim($rawBr));
                if (in_array($t, ['inherit', 'panel', 'default'], true)) {
                    $updateData['backup_retention_mode'] = null;
                } elseif ($t === BackupFifoEviction::MODE_FIFO_ROLLING || $t === BackupFifoEviction::MODE_HARD_LIMIT) {
                    $updateData['backup_retention_mode'] = $t;
                } else {
                    return ApiResponse::error(
                        'Invalid backup_retention_mode. Use hard_limit, fifo_rolling, inherit, or null.',
                        'INVALID_BACKUP_RETENTION',
                        400
                    );
                }
            }
        }

        if (array_key_exists('auto_start', $data) || array_key_exists('auto_start_delay', $data)) {
            $appCfg = App::getInstance(true)->getConfig();
            $allowAutoStart = $appCfg->getSetting(ConfigInterface::SERVER_ALLOW_USER_AUTO_START, 'false');
            $allowAutoStart = ($allowAutoStart === 'true' || $allowAutoStart === true || $allowAutoStart === '1' || $allowAutoStart === 1);
            if (!$allowAutoStart) {
                return ApiResponse::error('Auto start settings are disabled by the administrator', 'AUTO_START_EDIT_DISABLED', 403);
            }

            if (array_key_exists('auto_start', $data)) {
                $updateData['auto_start'] = (int) (bool) $data['auto_start'];
            }
            if (array_key_exists('auto_start_delay', $data)) {
                if (!is_numeric($data['auto_start_delay']) || (int) $data['auto_start_delay'] < 0 || (int) $data['auto_start_delay'] > 3600) {
                    return ApiResponse::error('Auto start delay must be between 0 and 3600 seconds', 'INVALID_AUTO_START_DELAY', 400);
                }
                $updateData['auto_start_delay'] = (int) $data['auto_start_delay'];
            }
        }

        // Normalize variables payload if provided
        $variablesPayload = null;
        if (isset($data['variables'])) {
            if (!is_array($data['variables'])) {
                return ApiResponse::error('Invalid variables payload', 'INVALID_VARIABLES', 400);
            }
            $variablesPayload = [];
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
        }

        // Check if there are any allowed fields to update
        if (empty($updateData) && $variablesPayload === null) {
            return ApiResponse::error('No valid fields to update', 'NO_UPDATES', 400);
        }

        // Additional security check: only allow specific fields
        $allowedFields = ['name', 'description', 'startup', 'image', 'spell_id', 'realms_id', 'backup_retention_mode', 'auto_start', 'auto_start_delay'];
        $updateData = array_intersect_key($updateData, array_flip($allowedFields));

        // Double check that we only have allowed fields
        foreach ($updateData as $field => $value) {
            if (!in_array($field, $allowedFields)) {
                return ApiResponse::error('Invalid field: ' . $field, 'INVALID_FIELD', 400);
            }
        }

        // Handle spell change: delete old variables and create new ones with user-provided values
        if ($variablesPayload !== null) {
            $targetSpellId = (int) ($updateData['spell_id'] ?? $server['spell_id']);
            $error = \App\Services\Spells\VariableValidator::validatePayload(
                $variablesPayload,
                SpellVariable::getVariablesBySpellId($targetSpellId)
            );
            if ($error !== null) {
                return ApiResponse::error($error['message'], $error['code'], $error['status']);
            }
        }

        if ($spellChanged) {
            // Delete all old server variables
            $deleted = ServerVariable::deleteServerVariablesByServerId((int) $server['id']);
            if (!$deleted) {
                // Log but don't fail - variables might not exist
                App::getInstance(true)->getLogger()->warning('Failed to delete old variables for server ID: ' . $server['id']);
            }

            // Get new spell variables
            $newSpellId = (int) $updateData['spell_id'];
            $newSpellVariables = SpellVariable::getVariablesBySpellId($newSpellId);

            // Create new server variables with values from variables payload (user-provided)
            // The variables payload should contain all variables for the new spell
            if ($variablesPayload !== null && !empty($variablesPayload)) {
                // Validate that all variables belong to the new spell
                $spellVarMap = [];
                foreach ($newSpellVariables as $sv) {
                    $spellVarMap[(int) $sv['id']] = $sv;
                }

                $providedValues = [];
                foreach ($variablesPayload as $item) {
                    $varId = (int) $item['variable_id'];
                    $val = (string) $item['variable_value'];

                    if (!isset($spellVarMap[$varId])) {
                        return ApiResponse::error('Variable does not belong to the selected spell: ' . $varId, 'INVALID_VARIABLE_SCOPE', 422);
                    }

                    $sv = $spellVarMap[$varId];

                    // Same editability gate as non-spell variable updates
                    if ((int) $sv['user_editable'] !== 1 || (int) $sv['user_viewable'] !== 1) {
                        return ApiResponse::error('Variable is not editable: ' . $sv['env_variable'], 'VARIABLE_NOT_EDITABLE', 403);
                    }

                    $providedValues[$varId] = $val;
                }

                // Full variable set for the new spell: user-provided editable values + defaults for the rest
                $validatedVariables = [];
                foreach ($newSpellVariables as $sv) {
                    $varId = (int) $sv['id'];
                    $validatedVariables[] = [
                        'variable_id' => $varId,
                        'variable_value' => array_key_exists($varId, $providedValues)
                            ? $providedValues[$varId]
                            : (string) ($sv['default_value'] ?? ''),
                    ];
                }

                if (!empty($validatedVariables)) {
                    $created = ServerVariable::createOrUpdateServerVariables((int) $server['id'], $validatedVariables);
                    if (!$created) {
                        return ApiResponse::error('Failed to create new server variables', 'VARIABLES_CREATE_FAILED', 500);
                    }
                }
            } else {
                // No variables provided - create with default values (fallback)
                $newVariables = [];
                foreach ($newSpellVariables as $sv) {
                    $newVariables[] = [
                        'variable_id' => (int) $sv['id'],
                        'variable_value' => (string) ($sv['default_value'] ?? ''),
                    ];
                }

                if (!empty($newVariables)) {
                    $created = ServerVariable::createOrUpdateServerVariables((int) $server['id'], $newVariables);
                    if (!$created) {
                        return ApiResponse::error('Failed to create new server variables', 'VARIABLES_CREATE_FAILED', 500);
                    }
                }
            }

            // Update startup command from new spell if not explicitly provided
            $newSpell = Spell::getSpellById($newSpellId);
            if ($newSpell) {
                if (!isset($data['startup']) && !empty($newSpell['startup'])) {
                    $updateData['startup'] = $newSpell['startup'];
                }
                // Don't auto-update image - let user choose or keep existing
            }
        }

        // Update the server fields, if any
        if (!empty($updateData)) {
            $updated = Server::updateServerById($server['id'], $updateData);
            if (!$updated) {
                return ApiResponse::error('Failed to update server', 'UPDATE_FAILED', 500);
            }
        }

        // Update variables if provided (only if spell hasn't changed)
        if ($variablesPayload !== null && !$spellChanged) {
            // Fetch spell variables for this server's spell
            $activeSpellId = isset($updateData['spell_id']) ? (int) $updateData['spell_id'] : (int) $server['spell_id'];
            $spellVariables = SpellVariable::getVariablesBySpellId($activeSpellId);
            $spellVarMap = [];
            foreach ($spellVariables as $sv) {
                $spellVarMap[(int) $sv['id']] = $sv;
            }

            // Validate each variable against its rules and editability
            foreach ($variablesPayload as $item) {
                $varId = (int) $item['variable_id'];
                $val = (string) $item['variable_value'];
                if (!isset($spellVarMap[$varId])) {
                    return ApiResponse::error('Unknown variable provided: ' . $varId, 'UNKNOWN_VARIABLE', 422);
                }
                $sv = $spellVarMap[$varId];
                // Ensure variable belongs to this spell and is editable
                if ((int) $sv['spell_id'] !== $activeSpellId) {
                    return ApiResponse::error('Variable does not belong to this server spell: ' . $sv['env_variable'], 'INVALID_VARIABLE_SCOPE', 422);
                }
                if ((int) $sv['user_editable'] !== 1 || (int) $sv['user_viewable'] !== 1) {
                    return ApiResponse::error('Variable is not editable: ' . $sv['env_variable'], 'VARIABLE_NOT_EDITABLE', 403);
                }
            }

            $ok = ServerVariable::updateSpecificServerVariables((int) $server['id'], $variablesPayload);
            if (!$ok) {
                return ApiResponse::error('Failed to update server variables', 'VARIABLES_UPDATE_FAILED', 500);
            }
        }

        // Log the update
        App::getInstance(true)->getLogger()->debug('Server updated');
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        // Get updated server data
        $updatedServer = Server::getServerById($server['id']);
        $timeout = (int) 30;
        try {
            $wings = Wings::fromNode($node, $timeout);

            // If spell changed, trigger reinstall instead of just sync
            if ($spellChanged) {
                // Log wipe_files status (debug level)
                App::getInstance(true)->getLogger()->debug('Spell change detected. wipe_files requested: ' . ($wipeFilesRequested ? 'true' : 'false'));

                // Wipe files if requested before reinstalling
                if ($wipeFilesRequested) {
                    App::getInstance(true)->getLogger()->debug('Wiping server files before spell change reinstall');
                    $this->wipeServerFiles($wings, $server['uuid']);
                }

                $reinstallRequestedAt = new \DateTimeImmutable();
                $response = $wings->getServer()->reinstallServer($server['uuid']);
            } else {
                $response = $wings->getServer()->syncServer($server['uuid']);
            }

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

                return ApiResponse::error('Failed to send power action to Wings: ' . $error, 'WINGS_ERROR', $response->getStatusCode());
            }

            // Emit event if spell changed (reinstall)
            if ($spellChanged) {
                Server::markInstalling((int) $server['id'], $reinstallRequestedAt);

                global $eventManager;
                if (isset($eventManager) && $eventManager !== null) {
                    $eventManager->emit(
                        ServerEvent::onServerReinstalled(),
                        [
                            'user_uuid' => $user['uuid'],
                            'server_uuid' => $server['uuid'],
                        ]
                    );
                }
                WebhookDispatcher::dispatch('server.reinstalled', static fn (): array => [
                    'server' => WebhookPayloads::server(Server::getServerById((int) $server['id']) ?? $server),
                    'actor' => WebhookPayloads::actor($user),
                ]);
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to send power action to Wings: ' . $e->getMessage());

            return ApiResponse::error('Failed to send power action to Wings: ' . $e->getMessage(), 'FAILED_TO_SEND_POWER_ACTION_TO_WINGS', 500);
        }

        // Log activity
        $this->logActivity($server, $node, 'server_updated', [
            'server_uuid' => $server['uuid'],
        ], $user);

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerUserEvent::onServerUserUpdated(),
                [
                    'user_uuid' => $user['uuid'],
                    'server_uuid' => $server['uuid'],
                ]
            );
        }

        return ApiResponse::success([
            'server' => [
                'id' => $updatedServer['id'],
                'uuid' => $updatedServer['uuid'],
                'uuidShort' => $updatedServer['uuidShort'],
                'name' => $updatedServer['name'],
                'description' => $updatedServer['description'],
                'startup' => $updatedServer['startup'],
                'image' => $updatedServer['image'],
                'updated_at' => $updatedServer['updated_at'] ?? null,
            ],
        ], 'Server updated successfully', 200);
    }

    public function createCustomVariable(Request $request, string $uuidShort): Response
    {
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        $isOwner = (int) $server['owner_id'] === (int) $user['id'];
        if (!$isOwner) {
            $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::STARTUP_UPDATE);
            if ($permissionCheck !== null) {
                return $permissionCheck;
            }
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

        $variableId = ServerCustomVariable::createCustomVariable([
            'server_id' => (int) $server['id'],
            'user_id' => (int) $user['id'],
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

        $node = Node::getNodeById($server['node_id']);
        if ($node) {
            $this->logActivity($server, $node, 'server_custom_variable_created', [
                'server_uuid' => $server['uuid'],
                'env_variable' => $envVariable,
            ], $user);
        }

        return ApiResponse::success([
            'custom_variable' => ServerCustomVariable::getCustomVariableById((int) $variableId),
        ], 'Custom variable created successfully', 201);
    }

    public function deleteCustomVariable(Request $request, string $uuidShort, int $variableId): Response
    {
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        $isOwner = (int) $server['owner_id'] === (int) $user['id'];
        if (!$isOwner) {
            $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::STARTUP_UPDATE);
            if ($permissionCheck !== null) {
                return $permissionCheck;
            }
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

        $node = Node::getNodeById($server['node_id']);
        if ($node) {
            $this->logActivity($server, $node, 'server_custom_variable_deleted', [
                'server_uuid' => $server['uuid'],
                'env_variable' => $customVariable['env_variable'],
            ], $user);
        }

        return ApiResponse::success([], 'Custom variable deleted successfully', 200);
    }

    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/reinstall',
        summary: 'Reinstall server',
        description: 'Reinstall a server using Wings daemon. This will reset the server to its initial state. Optionally wipe all files before reinstalling.',
        tags: ['User - Server Management'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'wipe_files', type: 'boolean', description: 'Whether to delete all server files before reinstalling', default: false),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Server reinstalled successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'server', type: 'object', properties: [
                            new OA\Property(property: 'id', type: 'integer'),
                            new OA\Property(property: 'uuid', type: 'string'),
                            new OA\Property(property: 'uuidShort', type: 'string'),
                            new OA\Property(property: 'name', type: 'string'),
                            new OA\Property(property: 'description', type: 'string', nullable: true),
                            new OA\Property(property: 'updated_at', type: 'string', format: 'date-time', nullable: true),
                        ]),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing or invalid UUID short'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server'),
            new OA\Response(response: 404, description: 'Not found - Server or node not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to reinstall server'),
        ]
    )]
    public function reinstallServer(Request $request, string $uuidShort): Response
    {
        // Get authenticated user
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        // Get server details
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        // Check if user is owner (full access)
        $isOwner = (int) $server['owner_id'] === (int) $user['id'];

        // Check permissions for non-owners (reinstall is a critical operation)
        if (!$isOwner) {
            // Check for settings.reinstall permission
            $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL);
            if ($permissionCheck !== null) {
                return $permissionCheck;
            }
        }

        // Get request data for wipe_files option
        $data = json_decode($request->getContent(), true);
        $wipeFiles = isset($data['wipe_files']) && ($data['wipe_files'] === true || $data['wipe_files'] === 'true' || $data['wipe_files'] === 1);

        // Get node information
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        // Get updated server data
        $updatedServer = Server::getServerById($server['id']);
        $timeout = (int) 30;
        try {
            $wings = Wings::fromNode($node, $timeout);

            // Wipe files if requested
            if ($wipeFiles) {
                $this->wipeServerFiles($wings, $server['uuid']);
            }

            $reinstallRequestedAt = new \DateTimeImmutable();
            $response = $wings->getServer()->reinstallServer($server['uuid']);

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

                return ApiResponse::error('Failed to send power action to Wings: ' . $error, 'WINGS_ERROR', $response->getStatusCode());
            }

            // Track the reinstall so a daemon restart mid-install ends up as install_failed.
            Server::markInstalling((int) $server['id'], $reinstallRequestedAt);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to send power action to Wings: ' . $e->getMessage());

            return ApiResponse::error('Failed to send power action to Wings: ' . $e->getMessage(), 'FAILED_TO_SEND_POWER_ACTION_TO_WINGS', 500);
        }

        // Emit event
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerReinstalled(),
                [
                    'user_uuid' => $user['uuid'],
                    'server_uuid' => $server['uuid'],
                ]
            );
        }

        WebhookDispatcher::dispatch('server.reinstalled', static fn (): array => [
            'server' => WebhookPayloads::server(Server::getServerById((int) $server['id']) ?? $server),
            'actor' => WebhookPayloads::actor($user),
        ]);

        // Log activity
        $this->logActivity($server, $node, 'server_reinstalled', [
            'server_uuid' => $server['uuid'],
        ], $user);

        return ApiResponse::success([
            'server' => [
                'id' => $updatedServer['id'],
                'uuid' => $updatedServer['uuid'],
                'uuidShort' => $updatedServer['uuidShort'],
                'name' => $updatedServer['name'],
                'description' => $updatedServer['description'],
                'updated_at' => $updatedServer['updated_at'] ?? null,
            ],
        ], 'Server reinstalled successfully', 200);
    }

    /**
     * Abort an in-progress server install/reinstall (Calagopus).
     *
     * @param Request $request The HTTP request
     * @param string $uuidShort The server's short UUID
     *
     * @return Response The API response
     */
    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/install/abort',
        summary: 'Abort server install',
        description: 'Abort an in-progress install or reinstall on a Calagopus (wings_rs) node.',
        tags: ['User - Server'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Install abort requested'),
            new OA\Response(response: 401, description: 'Unauthorized'),
            new OA\Response(response: 403, description: 'Forbidden'),
            new OA\Response(response: 404, description: 'Server or node not found'),
            new OA\Response(response: 501, description: 'Daemon feature unsupported'),
            new OA\Response(response: 500, description: 'Internal server error'),
        ]
    )]
    public function abortInstall(Request $request, string $uuidShort): Response
    {
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        $isOwner = (int) $server['owner_id'] === (int) $user['id'];
        if (!$isOwner) {
            $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL);
            if ($permissionCheck !== null) {
                return $permissionCheck;
            }
        }

        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_INSTALL_ABORT)) {
            return DaemonCapabilities::unsupportedResponse($node, DaemonCapabilities::FEATURE_INSTALL_ABORT);
        }

        try {
            $wings = Wings::fromNode($node, 30);
            $response = $wings->getServer()->abortInstall($server['uuid']);

            if (!$response->isSuccessful()) {
                $error = $response->getError();

                return ApiResponse::error(
                    'Failed to abort install: ' . $error,
                    'WINGS_ERROR',
                    $response->getStatusCode() > 0 ? $response->getStatusCode() : 500
                );
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to abort install on Wings: ' . $e->getMessage());

            return ApiResponse::error('Failed to abort install: ' . $e->getMessage(), 'FAILED_TO_ABORT_INSTALL', 500);
        }

        $this->logActivity($server, $node, 'server_install_aborted', [
            'server_uuid' => $server['uuid'],
        ], $user);

        return ApiResponse::success([
            'server' => [
                'uuid' => $server['uuid'],
                'uuidShort' => $server['uuidShort'],
            ],
        ], 'Install abort requested', 200);
    }

    /**
     * Run a custom container script on the server (Calagopus).
     */
    public function runScript(Request $request, string $uuidShort): Response
    {
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        $isOwner = (int) $server['owner_id'] === (int) $user['id'];
        if (!$isOwner) {
            $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::SETTINGS_REINSTALL);
            if ($permissionCheck !== null) {
                return $permissionCheck;
            }
        }

        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_SERVER_SCRIPT)) {
            return DaemonCapabilities::unsupportedResponse($node, DaemonCapabilities::FEATURE_SERVER_SCRIPT);
        }

        $app = App::getInstance(true);
        $runScriptEnabled = $app->getConfig()->getSetting(ConfigInterface::SERVER_RUN_SCRIPT_ENABLED, 'false');
        $runScriptEnabled = ($runScriptEnabled === 'true' || $runScriptEnabled === true || $runScriptEnabled === '1' || $runScriptEnabled === 1);
        if (!$runScriptEnabled) {
            return ApiResponse::error('Running custom server scripts is currently disabled by the administrator', 'SERVER_SCRIPT_DISABLED', 403);
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('Invalid JSON body', 'INVALID_BODY', 400);
        }

        $containerImage = trim((string) ($body['container_image'] ?? ''));
        $entrypoint = trim((string) ($body['entrypoint'] ?? ''));
        $script = (string) ($body['script'] ?? '');
        if ($containerImage === '' || $entrypoint === '' || $script === '') {
            return ApiResponse::error('container_image, entrypoint, and script are required', 'MISSING_FIELDS', 400);
        }

        $spellForScript = Spell::getSpellById((int) ($server['spell_id'] ?? 0));
        if (!$spellForScript) {
            return ApiResponse::error('Spell not found for Docker image validation', 'SPELL_NOT_FOUND', 404);
        }
        $allowedScriptImages = Spell::parseDockerImages($spellForScript['docker_images'] ?? null);
        if ($allowedScriptImages === [] || !in_array($containerImage, $allowedScriptImages, true)) {
            return ApiResponse::error(
                'container_image must be one of the images configured for this spell',
                'INVALID_DOCKER_IMAGE',
                400
            );
        }

        $payload = [
            'container_image' => $containerImage,
            'entrypoint' => $entrypoint,
            'script' => $script,
            'environment' => is_array($body['environment'] ?? null) ? $body['environment'] : [],
        ];

        try {
            $wings = Wings::fromNode($node, 120);
            $response = $wings->getServer()->runServerScript($server['uuid'], $payload);
            if (!$response->isSuccessful()) {
                return ApiResponse::error('Failed to run script: ' . $response->getError(), 'WINGS_ERROR', $response->getStatusCode() ?: 500);
            }

            $this->logActivity($server, $node, 'server_script_run', [
                'container_image' => $containerImage,
            ], $user);

            return ApiResponse::success($response->getData(), 'Script started', 202);
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to run script: ' . $e->getMessage(), 'SCRIPT_FAILED', 500);
        }
    }

    /**
     * Daemon-side server version/hash (Calagopus).
     */
    public function getDaemonServerVersion(Request $request, string $uuidShort): Response
    {
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        if (!DaemonCapabilities::fromNode($node)->isWingsRs()) {
            return DaemonCapabilities::unsupportedResponse($node, 'server_version');
        }

        try {
            $wings = Wings::fromNode($node, 30);
            $response = $wings->getServer()->getServerVersion($server['uuid']);
            if (!$response->isSuccessful()) {
                return ApiResponse::error('Failed to get version: ' . $response->getError(), 'WINGS_ERROR', $response->getStatusCode() ?: 500);
            }

            return ApiResponse::success($response->getData(), 'Server version retrieved');
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to get version: ' . $e->getMessage(), 'VERSION_FAILED', 500);
        }
    }

    /**
     * Broadcast a websocket message to connected clients (Calagopus).
     */
    public function broadcastWs(Request $request, string $uuidShort): Response
    {
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        $isOwner = (int) $server['owner_id'] === (int) $user['id'];
        if (!$isOwner) {
            $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE);
            if ($permissionCheck !== null) {
                return $permissionCheck;
            }
        }

        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        if (!DaemonCapabilities::fromNode($node)->supports(DaemonCapabilities::FEATURE_WS_LIVE_PERMISSIONS)) {
            return DaemonCapabilities::unsupportedResponse($node, DaemonCapabilities::FEATURE_WS_LIVE_PERMISSIONS);
        }

        $body = json_decode($request->getContent(), true);
        if (!is_array($body)) {
            return ApiResponse::error('users, permissions, and message are required', 'INVALID_BODY', 400);
        }
        if (!isset($body['users']) || !is_array($body['users'])) {
            return ApiResponse::error('users must be an array', 'MISSING_USERS', 400);
        }
        if (!isset($body['permissions']) || !is_array($body['permissions'])) {
            return ApiResponse::error('permissions must be an array', 'MISSING_PERMISSIONS', 400);
        }
        if (!isset($body['message']) || !is_string($body['message']) || trim($body['message']) === '') {
            return ApiResponse::error('message is required', 'MISSING_MESSAGE', 400);
        }

        $payload = [
            'users' => array_values($body['users']),
            'permissions' => array_values($body['permissions']),
            'message' => $body['message'],
        ];

        try {
            $wings = Wings::fromNode($node, 30);
            $response = $wings->getServer()->broadcastWsMessage($server['uuid'], $payload);
            if (!$response->isSuccessful()) {
                return ApiResponse::error('Failed to broadcast: ' . $response->getError(), 'WINGS_ERROR', $response->getStatusCode() ?: 500);
            }

            return ApiResponse::success($response->getData(), 'Broadcast sent');
        } catch (\Exception $e) {
            return ApiResponse::error('Failed to broadcast: ' . $e->getMessage(), 'BROADCAST_FAILED', 500);
        }
    }

    /**
     * Send a console command to the server via Wings WebSocket.
     *
     * @param Request $request The HTTP request
     * @param string $uuidShort The server's short UUID
     *
     * @return Response The API response
     */
    #[OA\Post(
        path: '/api/user/servers/{uuidShort}/command',
        summary: 'Send console command',
        description: 'Send a console command to the server via Wings daemon WebSocket connection.',
        tags: ['User - Server Management'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'command', type: 'string', description: 'Console command to execute'),
                ],
                required: ['command']
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Command sent successfully',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'message', type: 'string', description: 'Success message'),
                        new OA\Property(property: 'command', type: 'string', description: 'Command that was sent'),
                    ]
                )
            ),
            new OA\Response(response: 400, description: 'Bad request - Missing command or server offline'),
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied or insufficient permissions'),
            new OA\Response(response: 404, description: 'Not found - Server or node not found'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to send command'),
        ]
    )]
    public function sendCommand(Request $request, string $uuidShort): Response
    {
        // Get authenticated user
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        // Get server details
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        // Check if user is owner (full access)
        $isOwner = (int) $server['owner_id'] === (int) $user['id'];

        // Check permissions for non-owners (control.console is required for sending commands)
        if (!$isOwner) {
            $permissionCheck = $this->checkPermission($request, $server, SubuserPermissions::CONTROL_CONSOLE);
            if ($permissionCheck !== null) {
                return $permissionCheck;
            }
        }

        // Get request data
        $data = json_decode($request->getContent(), true);
        if (!$data || !is_array($data)) {
            return ApiResponse::error('Invalid request data', 'INVALID_REQUEST', 400);
        }

        // Validate command
        if (!isset($data['command']) || !is_string($data['command'])) {
            return ApiResponse::error('Command is required', 'COMMAND_REQUIRED', 400);
        }

        $command = trim($data['command']);
        if ($command === '') {
            return ApiResponse::error('Command cannot be empty', 'COMMAND_EMPTY', 400);
        }

        // Get node information
        $node = Node::getNodeById($server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        try {
            $timeout = (int) 30;
            $wings = Wings::fromNode($node, $timeout);

            // Send command to Wings daemon
            $response = $wings->getServer()->sendCommands($server['uuid'], [$command]);

            if (!$response->isSuccessful()) {
                $error = $response->getError();
                if ($response->getStatusCode() === 400) {
                    return ApiResponse::error('Invalid command or server offline: ' . $error, 'INVALID_COMMAND', 400);
                } elseif ($response->getStatusCode() === 401) {
                    return ApiResponse::error('Unauthorized access to Wings daemon', 'WINGS_UNAUTHORIZED', 401);
                } elseif ($response->getStatusCode() === 403) {
                    return ApiResponse::error('Forbidden access to Wings daemon', 'WINGS_FORBIDDEN', 403);
                }

                return ApiResponse::error('Failed to send command to Wings: ' . $error, 'WINGS_ERROR', $response->getStatusCode());
            }

            // Log the command execution
            $node = Node::getNodeById($server['node_id']);
            if (!$node) {
                return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
            }
            $this->logActivity($server, $node, 'command_sent', [
                'command' => $command,
            ], $user);

            return ApiResponse::success([
                'message' => 'Command sent successfully',
                'command' => $command,
            ], 'Command sent successfully', 200);
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to send command to Wings: ' . $e->getMessage());

            return ApiResponse::error('Failed to send command: ' . $e->getMessage(), 'COMMAND_SEND_FAILED', 500);
        }
    }

    /**
     * Delete a server. Only server owners can delete their servers (subusers cannot delete servers).
     *
     * @param Request $request The HTTP request
     * @param string $uuidShort The server's short UUID
     *
     * @return Response The API response
     */
    #[OA\Delete(
        path: '/api/user/servers/{uuidShort}',
        summary: 'Delete server',
        description: 'Permanently delete a server. Only server owners can delete their servers. This action cannot be undone and will delete all server data, files, databases, and configurations.',
        tags: ['User - Server Management'],
        parameters: [
            new OA\Parameter(
                name: 'uuidShort',
                in: 'path',
                description: 'Server short UUID',
                required: true,
                schema: new OA\Schema(type: 'string')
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
            new OA\Response(response: 401, description: 'Unauthorized - User not authenticated'),
            new OA\Response(response: 403, description: 'Forbidden - Access denied to server or user is not the server owner'),
            new OA\Response(response: 404, description: 'Not found - Server or node not found'),
            new OA\Response(response: 422, description: 'Unprocessable Entity - Invalid server data'),
            new OA\Response(response: 500, description: 'Internal server error - Failed to delete server'),
        ]
    )]
    public function deleteServer(Request $request, string $uuidShort): Response
    {
        $app = App::getInstance(true);
        // Get authenticated user
        $app = App::getInstance(true, false);
        $user = $request->attributes->get('user');
        if (!$user) {
            return ApiResponse::error('User not authenticated', 'UNAUTHORIZED', 401);
        }

        $config = $app->getConfig();
        // The setting is stored as the string 'true' / 'false'; the string 'false' is truthy in PHP.
        $allowDeletion = $config->getSetting(ConfigInterface::SERVER_ALLOW_USER_SERVER_DELETION, 'false');
        if (!in_array($allowDeletion, ['true', '1'], true)) {
            return ApiResponse::error('Server deletion is not allowed', 'SERVER_DELETION_NOT_ALLOWED', 403);
        }

        // Get server details
        $server = Server::getServerByUuidShort($uuidShort);
        if (!$server) {
            return ApiResponse::error('Server not found', 'NOT_FOUND', 404);
        }

        if ($app->isDemoMode()) {
            if (in_array($server['id'], range(1, 10), true)) {
                return ApiResponse::error('Unmanaged actions are not permitted in demo mode', 'UNMANAGED_ACTIONS_NOT_PERMITTED', 400);
            }
        }

        // Only server owners can delete servers (subusers cannot delete servers)
        $isOwner = (int) $server['owner_id'] === (int) $user['id'];
        if (!$isOwner) {
            return ApiResponse::error('Only server owners can delete servers', 'PERMISSION_DENIED', 403);
        }

        // keep_backups=1 keeps the finished backups; the owner can download them later and an
        // administrator can create a new server from them. Decided before anything is removed:
        // when the node cannot be asked, the server is not deleted.
        $keepBackups = filter_var($request->query->get('keep_backups', false), FILTER_VALIDATE_BOOLEAN);
        $keepPlan = null;
        if ($keepBackups) {
            try {
                $keepPlan = \App\Services\Backup\ServerFromBackupService::planKeepOnDelete($server, Node::getNodeById((int) $server['node_id']));
            } catch (\App\Services\Backup\ServerFromBackupException $e) {
                return ApiResponse::error($e->getMessage(), $e->errorCode(), $e->status());
            }
        }

        // Clean up subdomains
        (new SubdomainCleanupService())->cleanupServerSubdomains((int) $server['id']);

        // Unclaim all allocations (primary + additional) before deleting the server
        $allAllocations = Allocation::getByServerId((int) $server['id']);
        if (!empty($allAllocations)) {
            $allocationIds = array_column($allAllocations, 'id');
            $allocationsUnclaimed = Allocation::unassignMultiple($allocationIds);
            if (!$allocationsUnclaimed) {
                App::getInstance(true)->getLogger()->error('Failed to unclaim allocations for server ID: ' . $server['id']);
                // Continue with deletion even if unclaiming fails
            } else {
                App::getInstance(true)->getLogger()->info('Unclaimed ' . count($allocationIds) . ' allocation(s) for server ID: ' . $server['id']);
            }
        }

        // Clean up server databases before deleting the server
        $this->cleanupServerDatabases((int) $server['id']);

        $config = $app->getConfig();

        // Get node info and owner info BEFORE deleting from database (needed for logging and email)
        $nodeInfo = Node::getNodeById($server['node_id']);
        $owner = \App\Chat\User::getUserById($server['owner_id']);

        // Log user activity (doesn't require server_id, so can be done before or after deletion)
        Activity::createActivity([
            'user_uuid' => $user['uuid'],
            'name' => 'delete_server',
            'context' => 'Deleted their own server: ' . $server['name'] . ' (UUID: ' . $server['uuid'] . ')',
            'ip_address' => CloudFlareRealIP::getRealIP(),
        ]);

        // Emit event BEFORE deleting from database
        global $eventManager;
        if (isset($eventManager) && $eventManager !== null) {
            $eventManager->emit(
                ServerEvent::onServerDeleted(),
                [
                    'server' => $server,
                    'deleted_by' => $user,
                ]
            );
        }

        // Send email notification BEFORE deleting from database
        try {
            if ($owner) {
                ServerDeleted::send([
                    'email' => $owner['email'],
                    'subject' => 'Server deleted on ' . $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_name' => $config->getSetting(ConfigInterface::APP_NAME, 'FeatherPanel'),
                    'app_url' => $config->getSetting(ConfigInterface::APP_URL, 'https://featherpanel.mythical.systems'),
                    'first_name' => $owner['first_name'],
                    'last_name' => $owner['last_name'],
                    'username' => $owner['username'],
                    'app_support_url' => $config->getSetting(ConfigInterface::APP_SUPPORT_URL, 'https://discord.mythical.systems'),
                    'uuid' => $owner['uuid'],
                    'enabled' => $config->getSetting(ConfigInterface::SMTP_ENABLED, 'false'),
                    'server_name' => $server['name'],
                    'deletion_time' => date('Y-m-d H:i:s'),
                ]);
            }
        } catch (\Exception $e) {
            App::getInstance(true)->getLogger()->error('Failed to send server deleted email: ' . $e->getMessage());
        }

        $keptBackups = 0;
        $nodeKeepsBackups = $keepPlan !== null && $keepPlan['node_keeps'];
        // Hard delete from database (must be done AFTER logging/events/email since they need server_id).
        // Kept backups are detached in the same transaction.
        $deleted = Server::hardDeleteServer((int) $server['id'], $keepPlan === null ? null : static function (\PDO $pdo) use ($server, $keepPlan, &$keptBackups): bool {
            $keptBackups = \App\Services\Backup\ServerFromBackupService::applyKeepOnDelete($server, $keepPlan, $pdo);

            return true;
        });
        if (!$deleted) {
            return ApiResponse::error('Failed to delete server', 'FAILED_TO_DELETE_SERVER', 500);
        }

        WebhookDispatcher::dispatch('server.deleted', static fn (): array => [
            'server' => WebhookPayloads::server($server),
            'hard_delete' => false,
            'actor' => WebhookPayloads::actor($user),
        ]);

        // Delete from Wings daemon (after database deletion)
        if ($nodeInfo) {
            $timeout = (int) 30;
            try {
                $wings = Wings::fromNode($nodeInfo, $timeout);

                $response = $wings->getServer()->deleteServer($server['uuid'], $keepBackups && $nodeKeepsBackups);
                if (!$response->isSuccessful()) {
                    $error = $response->getError();
                    App::getInstance(true)->getLogger()->warning('Failed to delete server from Wings: ' . $error);
                    // Continue even if Wings deletion fails - server is already deleted from database
                }
            } catch (\Exception $e) {
                App::getInstance(true)->getLogger()->error('Failed to delete server from Wings: ' . $e->getMessage());
                // Continue even if Wings deletion fails - server is already deleted from database
            }
        }

        return ApiResponse::success(['kept_backups' => $keptBackups], 'Server deleted successfully', 200);
    }

    /**
     * Whether the server_allow_startup_change setting allows custom startup commands.
     * Unset means not allowed: users can still go back to the spell's startup command.
     */
    public static function isStartupChangeAllowed(mixed $value): bool
    {
        return $value === 'true' || $value === true || $value === '1' || $value === 1;
    }

    /**
     * Whether the current user may receive startup configuration in server details.
     * A server owner always takes precedence over any stale subuser membership.
     */
    public static function canReadStartupConfiguration(bool $isOwner, bool $isSubuser, bool $isAdmin, array $subuserPermissions): bool
    {
        return $isOwner
            || !$isSubuser
            || $isAdmin
            || in_array(SubuserPermissions::STARTUP_READ, $subuserPermissions, true);
    }

    /**
     * Parse optional status filter from query parameters.
     * Supports `status=running` or legacy `running_only=true`.
     */
    private static function parseStatusFilter(Request $request): ?string
    {
        $status = trim((string) $request->query->get('status', ''));
        if ($status !== '') {
            return $status;
        }

        $runningOnlyParam = $request->query->get('running_only', 'false');
        $runningOnly = ($runningOnlyParam === 'true' || $runningOnlyParam === true || $runningOnlyParam === '1' || $runningOnlyParam === 1);

        return $runningOnly ? 'running' : null;
    }

    /**
     * Get user permissions for a specific server.
     * Returns full permissions for server owners, or subuser permissions for subusers.
     *
     * @param int $userId The user ID
     * @param int $serverId The server ID
     *
     * @return array The user's permissions
     */
    private function getUserServerPermissions(int $userId, int $serverId, string $userUuid): array
    {
        // Get server to check ownership
        $server = Server::getServerById($serverId);
        if (!$server) {
            return [];
        }

        // Full permissions array (for owner and subuser)
        $fullPermissions = [
            // Basic connection - REQUIRED for any WebSocket access
            'websocket.connect',

            // Console/Command control
            'control.console',           // Send console commands

            // Power control
            'control.start',             // Start server
            'control.stop',              // Stop server
            'control.restart',           // Restart server
            'control.kill',              // Kill server

            // Server management
            'control.settings',          // Modify server settings
            'control.startup',           // Modify startup command
            'control.sftp',              // SFTP access
            'control.database',          // Database management
            'control.backup',            // Backup management
            'control.allocation',        // Allocation management

            // File operations
            'files.read',                // Read files
            'files.write',               // Write files
            'files.delete',              // Delete files
            'files.upload',              // Upload files
            'files.download',            // Download files

            // Receive events
            'admin.websocket.errors',    // See detailed error messages
            'admin.websocket.install',   // See installation output
            'admin.websocket.transfer',  // See transfer logs
            'backup.read',               // See backup events
        ];

        // If user is the server owner, give full permissions
        if ((int) $server['owner_id'] === $userId) {
            return $fullPermissions;
        }

        // Staff with server access get full permissions even if they are also a subuser
        if (
            PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_SERVERS_VIEW)
            || PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_SERVERS_EDIT)
            || PermissionHelper::hasPermission($userUuid, Permissions::ADMIN_SERVERS_DELETE)
        ) {
            return $fullPermissions;
        }

        // Check if user is a subuser (or reaches the server through a team)
        $subuser = TeamAccess::effectiveSubuserRow($userId, $serverId);
        if ($subuser) {
            $subuserPerms = json_decode($subuser['permissions'] ?? '[]', true) ?: [];
            if (!is_array($subuserPerms)) {
                $subuserPerms = [];
            }

            // Always include websocket.connect - required for Wings JWT/WebSocket access.
            // generateServerJwt already gates on this permission before minting.
            if (!in_array(SubuserPermissions::WEBSOCKET_CONNECT, $subuserPerms, true) && !in_array('*', $subuserPerms, true)) {
                $subuserPerms[] = SubuserPermissions::WEBSOCKET_CONNECT;
            }

            return array_values(array_unique($subuserPerms));
        }

        // User is neither owner nor subuser nor staff
        return [];
    }

    /**
     * Helper method to wipe all server files before reinstall.
     * Lists all files in root directory and deletes them.
     */
    private function wipeServerFiles(Wings $wings, string $serverUuid): void
    {
        try {
            // List all files in root directory
            $listResponse = $wings->getServer()->listDirectory($serverUuid, '/');
            if (!$listResponse->isSuccessful()) {
                App::getInstance(true)->getLogger()->warning('Failed to list server files for wipe: ' . $listResponse->getError());

                return;
            }

            $responseData = $listResponse->getData();

            // Normalize list-shaped and wrapped directory payloads to a file-entry list.
            if (is_array($responseData) && isset($responseData['entries']) && is_array($responseData['entries'])) {
                $files = $responseData['entries'];
            } elseif (is_array($responseData) && isset($responseData['files']) && is_array($responseData['files'])) {
                $files = $responseData['files'];
            } elseif (is_array($responseData) && isset($responseData['contents']) && is_array($responseData['contents'])) {
                $files = $responseData['contents'];
            } elseif (is_array($responseData) && array_is_list($responseData)) {
                $files = $responseData;
            } else {
                $files = [];
            }

            if (empty($files) || !is_array($files)) {
                // No files to delete, which is fine
                App::getInstance(true)->getLogger()->info('No files found in server root directory to wipe');

                return;
            }

            App::getInstance(true)->getLogger()->debug('Found ' . count($files) . ' items in server root directory');

            // Extract file names from the list (Wings returns file objects with 'name' property)
            // Wings structure: { name: string, file: boolean, directory: boolean, mime: string, ... }
            $fileNames = [];
            foreach ($files as $file) {
                if (is_array($file)) {
                    // Check for name property (most common)
                    if (isset($file['name'])) {
                        $fileNames[] = $file['name'];
                    } elseif (isset($file['path'])) {
                        // Fallback to path if name not available
                        $fileNames[] = basename($file['path']);
                    } else {
                        // Log unexpected structure for debugging
                        App::getInstance(true)->getLogger()->debug('Unexpected file structure in wipe: ' . json_encode($file));
                    }
                } elseif (is_string($file)) {
                    $fileNames[] = $file;
                }
            }

            // Log what we're about to delete (debug level for details, info for summary)
            if (empty($fileNames)) {
                App::getInstance(true)->getLogger()->warning('No file names extracted from Wings response. Raw response structure: ' . json_encode(array_slice($files, 0, 3)));
            } else {
                App::getInstance(true)->getLogger()->debug('Wiping server files: Found ' . count($fileNames) . ' items to delete: ' . implode(', ', array_slice($fileNames, 0, 10)) . (count($fileNames) > 10 ? '...' : ''));
            }

            if (empty($fileNames)) {
                return;
            }

            // Delete all files in root
            $deleteResponse = $wings->getServer()->deleteFiles($serverUuid, '/', $fileNames);
            if (!$deleteResponse->isSuccessful()) {
                App::getInstance(true)->getLogger()->warning('Failed to delete some files during wipe: ' . $deleteResponse->getError());
                // Continue anyway - reinstall will proceed
            } else {
                App::getInstance(true)->getLogger()->info('Server files wiped before reinstall: ' . count($fileNames) . ' items deleted');
            }
        } catch (\Exception $e) {
            // Log error but don't fail reinstall
            App::getInstance(true)->getLogger()->error('Error wiping server files: ' . $e->getMessage());
        }
    }

    private function syncServerConfiguration(array $server): ?Response
    {
        $node = Node::getNodeById((int) $server['node_id']);
        if (!$node) {
            return ApiResponse::error('Node not found', 'NODE_NOT_FOUND', 404);
        }

        try {
            $wings = Wings::fromNode($node, 30);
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
     * Helper method to log server activity.
     */
    private function logActivity(array $server, array $node, string $event, array $metadata, array $user): void
    {
        ServerActivity::createActivity([
            'server_id' => $server['id'],
            'node_id' => $server['node_id'],
            'user_id' => $user['id'],
            'ip' => $user['last_ip'],
            'event' => $event,
            'metadata' => json_encode($metadata),
        ]);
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
}
