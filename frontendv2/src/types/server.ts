// Server-related TypeScript interfaces

/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

import type { DaemonCapabilitiesMap } from '@/lib/daemonCapabilities';

export interface ServerOwner {
    id: number;
    username: string;
    email: string;
    avatar?: string;
    first_name?: string;
    last_name?: string;
}

export interface ServerAllocation {
    id: number;
    ip: string;
    port: number;
    alias?: string;
    ip_alias?: string;
}

export interface ServerNode {
    id: number;
    name: string;
    fqdn: string;
    scheme: string;
    maintenance_mode: boolean;
    behind_proxy: boolean;
    memory: number;
    memory_overallocate: number;
    disk: number;
    disk_overallocate: number;
    upload_size: number;
    daemon_listen: number;
    daemon_sftp: number;
    daemon_base: string;
    sftp_subdomain?: string | null;
    location_id: number;
    location?: ServerLocation;
    daemon_type?: 'featherwings' | 'wings_rs';
    /** Static matrix merged with what the daemon reports live on /api/system. */
    capabilities?: Partial<DaemonCapabilitiesMap>;
}

export interface ServerLocation {
    id: number;
    name: string;
    description: string;
    flag_code?: string;
}

export interface ServerRealm {
    id: number;
    name: string;
    description?: string;
}

export interface ServerSpell {
    id: number;
    uuid?: string | null;
    name: string;
    description?: string;
    banner?: string;
    icon?: string;
    author?: string;
    version?: string;
    docker_images?: string | Record<string, string>;
    default_docker_image?: string | null;
    startup?: string;
    realm_id?: number;
}

export interface Variable {
    id: number;
    server_id: number;
    variable_id: number;
    variable_value: string;
    name: string;
    description: string;
    env_variable: string;
    default_value: string;
    user_viewable: number;
    user_editable: number;
    rules: string;
    field_type: string;
}

export interface CustomVariable {
    id: number;
    server_id: number;
    user_id: number;
    name: string;
    env_variable: string;
    variable_value: string;
    is_encrypted: number;
    created_at?: string;
    updated_at?: string;
}

export interface ServerStats {
    memory_bytes: number;
    memory_limit_bytes: number;
    cpu_absolute: number;
    cpu_limit: number;
    disk_bytes: number;
    disk_limit_bytes: number;
    network_rx_bytes: number;
    network_tx_bytes: number;
    disk_io?: {
        read_bytes: number;
        write_bytes: number;
    };
    uptime: number;
    state: 'running' | 'starting' | 'stopping' | 'stopped' | 'offline' | 'error';
}

export interface ServerRuntimeInfo {
    healthy: boolean;
    status: 'ok' | 'unresponsive' | 'desynced' | 'recovered' | string;
    message?: string;
    checked_at?: number;
}

export interface Server {
    id: number;
    uuid: string;
    uuidShort: string;
    identifier: string;
    name: string;
    description?: string;
    status:
        | 'installing'
        | 'install_failed'
        | 'suspended'
        | 'restoring_backup'
        | 'running'
        | 'starting'
        | 'stopping'
        | 'stopped'
        | 'offline'
        | 'error';
    suspended: number; // 0 = not suspended, 1 = suspended
    suspension_reason?: string | null;
    /** When set, the server is removed or suspended after this date. */
    expires_at?: string | null;
    user_id: number;
    owner_id: number;
    node_id: number;
    realm_id: number;
    spell_id: number;
    folder_id?: number | null;
    runtime?: ServerRuntimeInfo;

    // Limits
    memory: number;
    swap: number;
    disk: number;
    io: number;
    cpu: number;
    threads?: string;

    // Network
    allocation_id: number;
    allocation_limit: number;
    current_allocations?: number;
    can_add_more?: boolean;
    primary_allocation_id?: number;
    database_limit: number;
    backup_limit: number;
    /** DB override; null/omit = inherit panel default */
    backup_retention_mode?: string | null;
    panel_backup_retention_mode?: string;
    backup_retention_mode_override?: string | null;
    effective_backup_retention_mode?: string;
    fifo_rolling_enabled?: boolean;
    /** Start automatically after node reboot/reconnect */
    auto_start?: number | boolean;
    /** Extra delay (seconds) before this server auto-starts */
    auto_start_delay?: number;
    manually_stopped?: number | boolean;

    // Timestamps
    created_at: string;
    updated_at: string;

    // Relations
    owner?: ServerOwner;
    node?: ServerNode;
    location?: ServerLocation;
    realm?: ServerRealm;
    spell?: ServerSpell;
    stats?: ServerStats;
    allocation?: ServerAllocation;
    subdomain?: {
        domain: string;
        subdomain: string;
    };
    /** Present when the panel may require a subdomain before start/restart. */
    subdomain_requirement?: {
        required: boolean;
        compliant: boolean;
        bypassed: boolean;
        enforced: boolean;
    };

    // Access control
    is_subuser: boolean;
    subuser_permissions?: string[];
    /** Teams granting access to this server (empty or missing when access is personal or via subuser). */
    team_access?: { uuid: string; name: string }[];

    // Additional metadata
    docker_image?: string;
    image?: string;
    startup?: string;
    environment?: Record<string, string>;
}

export interface ServerFolder {
    id: number;
    user_id: number;
    name: string;
    description?: string;
    created_at: string;
    updated_at: string;
    servers: Server[];
}

export type ViewMode = 'folders' | 'list' | 'table' | 'compact' | 'detailed' | 'status-grouped' | 'minimal';

export type ServerStatus = Server['status'];

export interface ServerFilters {
    search?: string;
    status?: ServerStatus;
    node_id?: number;
    realm_id?: number;
    spell_id?: number;
    folder_id?: number | null;
}

export interface ServersResponse {
    success: boolean;
    data: {
        servers: Server[];
        folders?: ServerFolder[];
        pagination?: {
            current_page: number;
            per_page: number;
            total: number;
            total_pages: number;
        };
    };
    message?: string;
}

export interface DatabaseFilters {
    search?: string;
}

export interface Database {
    id: number;
    server_id: number;
    database_host_id: number;
    database: string;
    username: string;
    remote: string;
    password?: string;
    max_connections: number;
    created_at: string;
    updated_at: string;
    database_host?: string;
    database_subdomain?: string | null;
    database_port?: number;
    database_type?: string;
    host_name?: string;
    /** Set when the database is a dedicated FeatherNest instance. */
    feathernest?: FeatherNestInstanceView;
}

export type FeatherNestEngine = 'mariadb' | 'mysql' | 'postgresql' | 'redis' | 'mongodb';

export interface FeatherNestLimits {
    cpu: number;
    memory: number;
    disk: number;
    pids?: number;
}

export interface FeatherNestInstanceStats {
    status: string;
    health: string;
    cpu_percent: number;
    memory_bytes: number;
    memory_limit_bytes: number;
    disk_bytes: number;
    disk_limit_bytes: number;
    network_rx_bytes: number;
    network_tx_bytes: number;
    uptime_seconds: number;
}

export interface FeatherNestInstanceView {
    instance_id: string;
    engine: FeatherNestEngine;
    exposure: 'public' | 'private';
    host: string;
    port: number;
    uri: string;
    limits: FeatherNestLimits | null;
    browsable: boolean;
    state?: string | null;
    state_reason?: string | null;
    image?: string | null;
    stats?: FeatherNestInstanceStats | null;
    backups?: number;
}

export interface FeatherNestBackup {
    id: string;
    engine: string;
    size: number;
    checksum: string;
    location: string;
    created_at: string;
    completed: boolean;
    error?: string;
}

export interface DatabaseHost {
    id: number;
    name: string;
    database_type: string;
    database_host: string;
    database_subdomain?: string | null;
    database_port: number;
    /** Present on FeatherNest nodes: what a server user may pick. */
    feathernest?: {
        engines: FeatherNestEngine[];
        exposure: 'public' | 'private';
        default_limits: FeatherNestLimits;
    };
}

export interface DatabasesResponse {
    success: boolean;
    data: {
        data: Database[];
        pagination: {
            current_page: number;
            per_page: number;
            total: number;
            last_page: number;
            from: number;
            to: number;
        };
    };
    message?: string;
}
export interface BackupFilters {
    search?: string;
}

export interface BackupItem {
    is_stale?: boolean;
    id: number;
    server_id: number;
    uuid: string;
    name: string;
    ignored_files: string;
    disk: string;
    is_successful: number;
    is_locked: number;
    bytes: number;
    created_at: string;
    updated_at: string;
    completed_at?: string;
    destination_id?: number | null;
    /** Bring-your-own storage the backup lives on (null = node disk / panel storage). */
    destination?: {
        id: number;
        name: string | null;
        provider: string | null;
        state: 'active' | 'error' | 'revoked' | 'orphaned' | null;
    } | null;
}

export interface BackupsResponse {
    success: boolean;
    data: {
        data: BackupItem[];
        pagination: {
            current_page: number;
            per_page: number;
            total: number;
            last_page: number;
            from: number;
            to: number;
        };
        panel_backup_retention_mode?: string;
        backup_retention_mode_override?: string | null;
        effective_backup_retention_mode?: string;
        fifo_rolling_enabled?: boolean;
        limit_usage?: BackupLimitUsage;
    };
    message?: string;
}

/** Backups that use the server backup limit. Backups on the user's own storage are not counted unless the admin says so. */
export interface BackupLimitUsage {
    used: number;
    limit: number;
    total: number;
    byo_counts_toward_limit: boolean;
    byo_enabled: boolean;
}
export interface ImportItem {
    id: number;
    server_id: number;
    user: string;
    host: string;
    port: number;
    source_location: string;
    destination_location: string;
    type: 'sftp' | 'ftp';
    wipe: boolean;
    wipe_all_files: boolean;
    status: 'pending' | 'importing' | 'completed' | 'failed';
    error: string | null;
    started_at: string | null;
    completed_at: string | null;
    created_at: string;
    updated_at: string;
}

export interface ImportsResponse {
    success: boolean;
    data: {
        imports: ImportItem[];
    };
    message?: string;
}

export interface AllocationItem {
    id: number;
    node_id: number;
    ip: string;
    port: number;
    ip_alias?: string;
    /** Note set by an administrator (read-only for server users). */
    notes?: string;
    /** Note kept by the server's users; cleared when the allocation leaves the server. */
    server_notes?: string | null;
    is_primary: boolean;
}

export interface AllocationPagination {
    page: number;
    limit: number;
    total: number;
    totalPages: number;
    hasNext: boolean;
    hasPrev: boolean;
    from: number;
    to: number;
}

export interface AllocationsResponse {
    success: boolean;
    data: {
        server: {
            id: number;
            name: string;
            uuid: string;
            allocation_limit: number;
            current_allocations: number;
            can_add_more: boolean;
            primary_allocation_id?: number;
        };
        allocations: AllocationItem[];
    };
    message?: string;
}

export interface AvailableAllocationsResponse {
    success: boolean;
    data: {
        allocations: Omit<AllocationItem, 'is_primary'>[];
        pagination: AllocationPagination;
        search?: {
            query: string;
            has_results: boolean;
        };
    };
    message?: string;
}

export interface FirewallRule {
    id: number;
    created_at: string;
    updated_at: string;
    server_uuid: string;
    remote_ip: string;
    server_port: number;
    priority: number;
    type: 'allow' | 'block';
    protocol: 'tcp' | 'udp';
}

export interface CreateFirewallRuleRequest {
    remote_ip: string;
    server_port: number;
    priority?: number;
    type: 'allow' | 'block';
    protocol?: 'tcp' | 'udp';
}

export interface FirewallRulesResponse {
    success: boolean;
    data: {
        data: FirewallRule[];
    };
    message?: string;
}

export interface Proxy {
    id: number;
    server_id: number;
    domain: string;
    ip: string;
    port: number;
    ssl: boolean;
    use_lets_encrypt: boolean;
    client_email?: string | null;
    ssl_cert?: string | null;
    ssl_key?: string | null;
    created_at: string;
    updated_at: string;
}

export interface ProxyCreateRequest {
    domain: string;
    port: string;
    ssl: boolean;
    use_lets_encrypt: boolean;
    client_email?: string;
    ssl_cert?: string;
    ssl_key?: string;
}

export interface ProxiesResponse {
    success: boolean;
    data: {
        proxies: Proxy[];
    };
    message?: string;
}

export interface DnsVerifyResponse {
    success: boolean;
    data: {
        verified: boolean;
        expected_ip?: string;
        message?: string;
    };
    message?: string;
}

export interface SubdomainDomain {
    id: number;
    uuid: string;
    domain: string;
}

export interface SubdomainEntry {
    id: number;
    uuid: string;
    domain: string;
    subdomain: string;
    record_type: string;
    port?: number;
    created_at: string;
    updated_at?: string;
}

export interface SubdomainOverview {
    current_total: number;
    max_allowed: number;
    domains: SubdomainDomain[];
    subdomains: SubdomainEntry[];
}

export interface SubdomainCreateRequest {
    domain_uuid: string;
    subdomain: string;
}

export interface Schedule {
    id: number;
    server_id: number;
    name: string;
    cron_day_of_week: string;
    cron_month: string;
    cron_day_of_month: string;
    cron_hour: string;
    cron_minute: string;
    timezone: string;
    is_active: number;
    is_processing: number;
    only_when_online: number;
    /** JSON run conditions ({ match, rules }), or null when the schedule always runs. */
    conditions?: string | null;
    last_run_at: string | null;
    next_run_at: string | null;
    created_at: string;
    updated_at: string;
}

export interface ScheduleCreateRequest {
    name: string;
    cron_minute: string;
    cron_hour: string;
    cron_day_of_month: string;
    cron_month: string;
    cron_day_of_week: string;
    timezone: string;
    only_when_online: number;
    is_active: number;
    /** Run conditions on server state and resource usage; null removes them. */
    conditions?: { match: 'all' | 'any'; rules: unknown[] } | null;
}

export type ScheduleUpdateRequest = ScheduleCreateRequest;

export interface SchedulePagination {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number;
    to: number;
}

export interface Task {
    id: number;
    schedule_id: number;
    sequence_id: number;
    action: string;
    payload: string;
    time_offset: number;
    is_queued: number;
    continue_on_failure: number;
    created_at: string;
    updated_at: string;
}

export interface TaskCreateRequest {
    action: string;
    payload: string;
    time_offset: number;
    continue_on_failure: number;
}

export interface TaskUpdateRequest extends TaskCreateRequest {
    sequence_id?: number;
}

export const LIFECYCLE_HOOK_TYPES = ['pre_start', 'pre_stop', 'post_start', 'post_stop', 'server_crash'] as const;

/** Hook types that fire after the container has stopped: container steps cannot run there. */
export const LIFECYCLE_HOOK_TYPES_WITHOUT_CONTAINER: readonly LifecycleHookType[] = ['post_stop'];
export type LifecycleHookType = (typeof LIFECYCLE_HOOK_TYPES)[number];

export function isLifecycleHookType(value: string): value is LifecycleHookType {
    return (LIFECYCLE_HOOK_TYPES as readonly string[]).includes(value);
}

export function parseLifecycleHookType(value: string | null | undefined): LifecycleHookType {
    return value && isLifecycleHookType(value) ? value : 'pre_start';
}
export type LifecycleTaskType =
    'discord_webhook' | 'container_command' | 'container_shell' | 'backup' | 'http_request' | 'sleep';

export interface LifecycleHookStep {
    id: number;
    hook_id: number;
    sequence_id: number;
    task_type: LifecycleTaskType;
    payload: string;
    continue_on_failure: number;
    created_at?: string;
    updated_at?: string;
}

export interface LifecycleHook {
    id: number | null;
    server_id: number;
    hook_type: LifecycleHookType;
    is_active: number;
    steps: LifecycleHookStep[];
}
export interface Subuser {
    id: number;
    server_id: number;
    user_id: number;
    username?: string;
    email: string;
    permissions: string[];
    /** Paths this subuser cannot see or open (gitignore-style patterns). */
    ignored_files?: string[];
    created_at: string;
    updated_at: string;
}

export interface SubuserPagination {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number;
    to: number;
}

export interface SubusersResponse {
    success: boolean;
    data: {
        data: Subuser[];
        pagination: SubuserPagination;
    };
    message?: string;
}

export interface SubuserPermissionsResponse {
    success: boolean;
    data: {
        permissions: string[];
        grouped_permissions: Record<
            string,
            {
                permissions: string[];
            }
        >;
    };
    message?: string;
}

export interface RealmsResponse {
    success: boolean;
    data: {
        realms: ServerRealm[];
    };
    message?: string;
}

export interface SpellsResponse {
    success: boolean;
    data: {
        spells: ServerSpell[];
    };
    message?: string;
}

export interface SpellDetailsResponse {
    success: boolean;
    data: {
        spell: ServerSpell;
        variables: Variable[];
    };
    message?: string;
}

export interface FileObject {
    name: string;
    mode: string;
    mode_bits: string;
    size: number;
    isFile: boolean;
    symlink: boolean;
    mimetype: string;
    created_at: string;
    modified_at: string;
    /** Recursive byte size of directory contents (FeatherWings when directory_sizes is enabled). */
    directory_size?: number;
    /** Virtual row in the file manager that opens the trash UI instead of the real folder. */
    isTrashShortcut?: boolean;
    /** Item count in trash (virtual folder row only). */
    trashItemCount?: number;
    // API Response raw fields
    created?: string;
    modified?: string;
    directory?: boolean;
    file?: boolean;
    mime?: string;
}

export interface FilesResponse {
    contents: FileObject[];
    limited?: boolean;
    limit?: number;
    total?: number;
}

export interface FileUploadStatus {
    id: string;
    name: string;
    size: number;
    status: 'pending' | 'processing' | 'uploading' | 'completed' | 'error';
    progress: number;
    error?: string;
}
