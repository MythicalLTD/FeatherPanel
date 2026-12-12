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

export type DaemonType = 'featherwings' | 'wings_rs';

export type DaemonFeature =
    | 'core'
    | 'modules'
    | 'live_config'
    | 'host_terminal'
    | 'self_update'
    | 'trash'
    | 'firewall'
    | 'fastdl'
    | 'diagnostics'
    | 'docker'
    | 'docker_disk'
    | 'proxy'
    | 'import'
    | 'share'
    | 'archive_browse'
    | 'file_search'
    | 'reconcile'
    | 'deauthorize'
    | 'container_exec'
    | 'system_logs'
    | 'install_abort'
    | 'backup_abort'
    | 'directory_download'
    | 'file_op_progress'
    | 'backup_browse'
    | 'server_script'
    | 'ws_live_permissions'
    | 'user_ignored_files'
    | 'device_passthrough'
    | 'crash_policy'
    | 'private_networks'
    | 'file_fingerprints'
    | 'paginated_file_list'
    | 'transfer_backups'
    | 'compress_7z'
    | 'file_history'
    | 'file_collaboration'
    | 'install_exit_code'
    | 'cpu_shares'
    | 'allocation_firewall'
    | 'credential_propagation'
    | 'chunked_upload'
    | 'bandwidth';

export type DaemonCapabilitiesMap = Record<DaemonFeature, boolean>;

const FEATHERWINGS_CAPS: DaemonCapabilitiesMap = {
    core: true,
    modules: true,
    live_config: true,
    host_terminal: true,
    self_update: true,
    trash: true,
    firewall: true,
    fastdl: true,
    diagnostics: true,
    docker: true,
    docker_disk: true,
    proxy: true,
    import: true,
    share: true,
    archive_browse: true,
    file_search: true,
    reconcile: true,
    deauthorize: true,
    container_exec: true,
    system_logs: false,
    install_abort: false,
    backup_abort: false,
    directory_download: false,
    file_op_progress: true,
    backup_browse: false,
    server_script: false,
    ws_live_permissions: false,
    user_ignored_files: false,
    device_passthrough: false,
    crash_policy: false,
    private_networks: false,
    file_fingerprints: false,
    paginated_file_list: false,
    transfer_backups: false,
    compress_7z: false,
    file_history: true,
    file_collaboration: true,
    install_exit_code: true,
    cpu_shares: true,
    allocation_firewall: true,
    credential_propagation: true,
    chunked_upload: true,
    bandwidth: true,
};

const WINGS_RS_CAPS: DaemonCapabilitiesMap = {
    core: true,
    modules: false,
    live_config: false,
    host_terminal: false,
    self_update: true,
    trash: true,
    firewall: false,
    fastdl: false,
    diagnostics: false,
    docker: true,
    docker_disk: false,
    proxy: false,
    import: false,
    share: false,
    archive_browse: true,
    file_search: true,
    reconcile: false,
    deauthorize: true,
    container_exec: false,
    system_logs: true,
    install_abort: true,
    backup_abort: true,
    directory_download: true,
    file_op_progress: true,
    backup_browse: true,
    server_script: true,
    ws_live_permissions: true,
    user_ignored_files: false,
    device_passthrough: false,
    crash_policy: false,
    private_networks: false,
    file_fingerprints: true,
    paginated_file_list: true,
    transfer_backups: true,
    compress_7z: true,
    file_history: true,
    file_collaboration: true,
    install_exit_code: false,
    cpu_shares: false,
    allocation_firewall: false,
    credential_propagation: false,
    chunked_upload: false,
    bandwidth: false,
};

export function normalizeDaemonType(type?: string | null): DaemonType {
    return type === 'wings_rs' ? 'wings_rs' : 'featherwings';
}

export function capabilitiesForType(type?: string | null): DaemonCapabilitiesMap {
    return normalizeDaemonType(type) === 'wings_rs' ? { ...WINGS_RS_CAPS } : { ...FEATHERWINGS_CAPS };
}

/**
 * Resolve whether a feature is supported.
 * Prefer explicit caps when present; otherwise fall back to the matrix for daemonType.
 * Missing keys in a partial caps object are resolved from the daemon type matrix (not treated as allowed).
 */
export function supportsDaemonFeature(
    caps: Partial<DaemonCapabilitiesMap> | null | undefined,
    feature: DaemonFeature,
    daemonType?: string | null,
): boolean {
    const fallback = capabilitiesForType(daemonType);
    if (caps && typeof caps[feature] === 'boolean') {
        return caps[feature] === true;
    }
    return fallback[feature] === true;
}

/**
 * Merge API-provided caps with the static matrix so missing keys default correctly for the daemon type.
 */
export function resolveCapabilities(
    caps: Partial<DaemonCapabilitiesMap> | null | undefined,
    daemonType?: string | null,
): DaemonCapabilitiesMap {
    return { ...capabilitiesForType(daemonType), ...(caps ?? {}) };
}

/**
 * Keep only known feature keys with boolean values from a daemon's live /api/system "features" map
 * (or a plain list of enabled feature names).
 */
export function normalizeLiveFeatures(raw: unknown): Partial<DaemonCapabilitiesMap> {
    const known = new Set<string>(Object.keys(FEATHERWINGS_CAPS));
    const out: Partial<DaemonCapabilitiesMap> = {};
    if (Array.isArray(raw)) {
        for (const item of raw) {
            if (typeof item === 'string' && known.has(item)) {
                out[item as DaemonFeature] = true;
            }
        }
        return out;
    }
    if (!raw || typeof raw !== 'object') {
        return out;
    }
    for (const [key, value] of Object.entries(raw as Record<string, unknown>)) {
        if (!known.has(key)) continue;
        if (typeof value === 'boolean') {
            out[key as DaemonFeature] = value;
        } else if (value === 1 || value === '1' || value === 'true') {
            out[key as DaemonFeature] = true;
        } else if (value === 0 || value === '0' || value === 'false') {
            out[key as DaemonFeature] = false;
        }
    }
    return out;
}

/**
 * Live features reported by the daemon win over the API caps, which win over the static matrix.
 */
export function resolveCapabilitiesWithLive(
    caps: Partial<DaemonCapabilitiesMap> | null | undefined,
    daemonType?: string | null,
    liveFeatures?: unknown,
): DaemonCapabilitiesMap {
    return { ...resolveCapabilities(caps, daemonType), ...normalizeLiveFeatures(liveFeatures) };
}

export function defaultDaemonBase(type?: string | null): string {
    return normalizeDaemonType(type) === 'wings_rs'
        ? '/var/lib/calagopus-wings/volumes'
        : '/var/lib/featherpanel/volumes';
}
