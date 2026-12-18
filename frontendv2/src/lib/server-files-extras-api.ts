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

import api from './api';
import type { TrashEntry } from './files-api';

interface ApiResponse<T> {
    success: boolean;
    message: string;
    data: T;
}

export interface FileRevisionUser {
    uuid: string;
    username: string;
    avatar?: string | null;
}

export interface FileRevision {
    id: number;
    user: FileRevisionUser | null;
    size: number;
    is_snapshot: boolean;
    created: string;
}

export interface FileRevisionContent {
    id: number;
    file: string;
    content: string;
    size: number;
}

export interface TrashRestoration {
    id: string;
    inner: string;
    destination: string;
    directory: boolean;
    restored_at: string;
}

export interface TrashEntryDetail extends TrashEntry {
    restorations?: TrashRestoration[];
}

export interface TrashEntryRestoreResult {
    restored?: { from: string; to: string; restoration: string | null }[];
    conflicts?: { from: string }[];
}

/** File history (saved revisions) for the web file editor. */
export const fileHistoryApi = {
    list: async (uuidShort: string, file: string): Promise<FileRevision[]> => {
        const res = await api.get<ApiResponse<{ file: string; revisions: FileRevision[] }>>(
            `/user/servers/${uuidShort}/file-revisions`,
            { params: { file } },
        );
        return res.data.data?.revisions ?? [];
    },

    get: async (uuidShort: string, file: string, id: number): Promise<FileRevisionContent> => {
        const res = await api.get<ApiResponse<FileRevisionContent>>(`/user/servers/${uuidShort}/file-revisions/${id}`, {
            params: { file },
        });
        return res.data.data;
    },

    restore: async (uuidShort: string, file: string, id: number): Promise<void> => {
        await api.post(`/user/servers/${uuidShort}/file-revisions/${id}/restore`, { file });
    },
};

/** Calagopus wings-rs trash entries: partial restore and moving restored paths back. */
export const trashEntryApi = {
    get: async (uuidShort: string, entryId: string): Promise<TrashEntryDetail | null> => {
        const res = await api.get<ApiResponse<{ entry: TrashEntryDetail | null }>>(
            `/user/servers/${uuidShort}/trash/${encodeURIComponent(entryId)}`,
        );
        return res.data.data?.entry ?? null;
    },

    restoreFiles: async (
        uuidShort: string,
        entryId: string,
        files: { from: string; to?: string }[],
        overwrite = false,
    ): Promise<TrashEntryRestoreResult> => {
        const res = await api.post<ApiResponse<TrashEntryRestoreResult>>(
            `/user/servers/${uuidShort}/trash/${encodeURIComponent(entryId)}/restore`,
            { files, overwrite },
        );
        return res.data.data ?? {};
    },

    returnRestorations: async (uuidShort: string, entryId: string, ids: string[]): Promise<void> => {
        await api.post(`/user/servers/${uuidShort}/trash/${encodeURIComponent(entryId)}/return`, { ids });
    },
};

export const fileOperationsApi = {
    cancel: async (uuidShort: string, operationId: string): Promise<void> => {
        await api.delete(`/user/servers/${uuidShort}/file-operations/${encodeURIComponent(operationId)}`);
    },
};

export interface FileOperationProgress {
    type: string;
    path: string;
    /** 0-100, or null when the daemon does not know the total yet. */
    percent: number | null;
    processed: number;
    total: number;
}

/**
 * Read the progress payload of an "operation progress" websocket event.
 * FeatherWings sends bytes_processed / bytes_total; Calagopus sends progress / total.
 */
export function parseFileOperationProgress(raw: unknown): FileOperationProgress | null {
    let value: unknown = raw;
    if (typeof raw === 'string') {
        try {
            value = JSON.parse(raw);
        } catch {
            return null;
        }
    }
    if (!value || typeof value !== 'object') return null;
    const obj = value as Record<string, unknown>;
    const num = (v: unknown): number => (typeof v === 'number' && Number.isFinite(v) ? v : Number(v) || 0);
    const processed = num(obj.bytes_processed ?? obj.progress ?? obj.processed);
    const total = num(obj.bytes_total ?? obj.total);
    const percent = total > 0 ? Math.max(0, Math.min(100, Math.round((processed / total) * 100))) : null;
    const type = typeof obj.type === 'string' ? obj.type : '';
    const path =
        typeof obj.path === 'string' ? obj.path : typeof obj.destination_path === 'string' ? obj.destination_path : '';
    return { type, path, percent, processed, total };
}
