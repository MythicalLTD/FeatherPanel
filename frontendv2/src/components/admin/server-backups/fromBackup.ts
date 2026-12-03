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

import type { ServerFormData, User } from '@/app/(app)/admin/servers/create/types';

type Translate = (key: string, params?: Record<string, string>) => string;

export interface BackupPrefill {
    name?: string;
    description?: string | null;
    owner_id?: number | null;
    node_id?: number | null;
    realms_id?: number | null;
    spell_id?: number | null;
    spell_name?: string | null;
    image?: string | null;
    startup?: string | null;
    memory?: number | null;
    swap?: number | null;
    disk?: number | null;
    io?: number | null;
    cpu?: number | null;
    threads?: string | null;
    oom_killer?: boolean;
    allocation_limit?: number | null;
    database_limit?: number | null;
    backup_limit?: number | null;
    variables?: Record<string, string>;
    primary_port?: number | null;
}

export interface BackupSummary {
    id: number;
    uuid: string;
    name: string;
    adapter: string;
    bytes: number;
    is_successful: boolean;
    is_locked: boolean;
    created_at: string | null;
    completed_at: string | null;
    kept: boolean;
    kept_at: string | null;
    server_id: number | null;
    source_server?: { uuid: string | null; uuid_short?: string | null; name: string | null };
    has_snapshot: boolean;
    restorable: boolean;
}

export interface FromBackupInfo {
    backup: BackupSummary;
    /** null: any node (remote storage); otherwise the nodes that hold the archive. */
    allowedNodes: { id: number; name: string; location_id: number | null; fqdn: string }[] | null;
    owner: User | null;
    source: 'backup' | 'server' | 'none';
    warnings: string[];
    prefill: BackupPrefill | null;
}

const num = (value: unknown): number | null => {
    if (value === null || value === undefined || value === '') return null;
    const n = Number(value);
    return Number.isFinite(n) ? n : null;
};

/** Fill the create-server form from the settings stored with a backup. */
export function applyBackupPrefill(prev: ServerFormData, info: FromBackupInfo): ServerFormData {
    const p = info.prefill;
    const next: ServerFormData = { ...prev, skipScripts: true };
    if (!p) return next;

    if (p.name) next.name = p.name;
    if (p.description) next.description = p.description;
    if (info.owner) next.ownerId = info.owner.id;
    if (p.realms_id) next.realmId = p.realms_id;
    if (p.spell_id) next.spellId = p.spell_id;
    if (p.image) next.dockerImage = p.image;
    if (p.startup) next.startup = p.startup;

    const memory = num(p.memory);
    if (memory !== null) {
        next.memoryUnlimited = memory === 0;
        if (memory > 0) next.memory = memory;
    }
    const swap = num(p.swap);
    if (swap !== null) {
        next.swapType = swap === 0 ? 'disabled' : swap < 0 ? 'unlimited' : 'limited';
        if (swap > 0) next.swap = swap;
    }
    const disk = num(p.disk);
    if (disk !== null) {
        next.diskUnlimited = disk === 0;
        if (disk > 0) next.disk = disk;
    }
    const cpu = num(p.cpu);
    if (cpu !== null) {
        next.cpuUnlimited = cpu === 0;
        if (cpu > 0) next.cpu = cpu;
    }
    const io = num(p.io);
    if (io !== null && io > 0) next.io = io;
    if (typeof p.oom_killer === 'boolean') next.oomKiller = p.oom_killer;
    if (p.threads) next.threads = String(p.threads);

    const databaseLimit = num(p.database_limit);
    if (databaseLimit !== null) next.databaseLimit = databaseLimit;
    const allocationLimit = num(p.allocation_limit);
    if (allocationLimit !== null) next.allocationLimit = allocationLimit;
    const backupLimit = num(p.backup_limit);
    if (backupLimit !== null) next.backupLimit = backupLimit;

    return next;
}

/** Readable text for a warning returned with the backup settings. */
export function backupWarningLabel(warning: string, t: Translate): string {
    if (warning === 'spell_missing') return t('admin.serverBackups.warnings.spellMissing');
    if (warning === 'owner_missing') return t('admin.serverBackups.warnings.ownerMissing');
    if (warning.startsWith('variable_dropped:')) {
        return t('admin.serverBackups.warnings.variableDropped', {
            variable: warning.slice('variable_dropped:'.length),
        });
    }
    return warning;
}
