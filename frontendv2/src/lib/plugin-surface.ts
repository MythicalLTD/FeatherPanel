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

export interface SurfaceRoute {
    area?: string;
    method?: string;
    path?: string;
    handler?: string;
    /** Logic graph a `graph` handler route runs. */
    graph_id?: string;
}

export interface SurfaceContext {
    serverUuid?: string;
    vdsId?: string;
    webspaceUuid?: string;
}

export function isNativeSurface(
    item: { render?: string; blocks?: unknown } | null | undefined,
): item is { render: 'native'; blocks: unknown[] } {
    return item?.render === 'native' && Array.isArray(item.blocks) && item.blocks.length > 0;
}

export function resolvePluginRouteUrl(
    plugin: string,
    route: SurfaceRoute,
    context: SurfaceContext = {},
): string | null {
    const suffix = (route.path ?? '').replace(/^\/+/, '');
    if (!plugin || suffix === '') return null;
    const area = route.area ?? 'user';
    if (area === 'admin') return `/api/admin/${plugin}/${suffix}`;
    if (area === 'server') {
        const uuid = context.serverUuid || context.vdsId || context.webspaceUuid;
        if (!uuid) return `/api/user/servers/{uuidShort}/addons/${plugin}/${suffix}`;
        return `/api/user/servers/${uuid}/addons/${plugin}/${suffix}`;
    }
    if (area === 'public') return `/api/addons/${plugin}/${suffix}`;
    return `/api/user/${plugin}/${suffix}`;
}

export function readPath(data: unknown, path: string): unknown {
    if (!path) return data;
    let current: unknown = data;
    for (const part of path.split('.').filter(Boolean)) {
        if (current && typeof current === 'object' && part in (current as Record<string, unknown>)) {
            current = (current as Record<string, unknown>)[part];
        } else {
            return undefined;
        }
    }
    return current;
}

export function asRecords(data: unknown, field = ''): Record<string, unknown>[] {
    const value = field ? readPath(data, field) : data;
    const rows = Array.isArray(value)
        ? value
        : value && typeof value === 'object'
          ? [value as Record<string, unknown>]
          : [];
    return rows.filter(
        (row): row is Record<string, unknown> => Boolean(row) && typeof row === 'object' && !Array.isArray(row),
    );
}

export function asText(value: unknown): string {
    if (value === null || value === undefined) return '';
    if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') return String(value);
    try {
        return JSON.stringify(value, null, 2);
    } catch {
        return '';
    }
}

export function renderInlineMarkdown(text: string): string {
    const escaped = text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    return escaped
        .replace(/`([^`\n]+)`/g, '<code>$1</code>')
        .replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>')
        .replace(/(?<![*\w])\*([^*\n]+)\*(?![*\w])/g, '<em>$1</em>');
}

/**
 * Rows of a bound response. Plugin routes answer with a plain list, a
 * `{ data: [...] }` page (Modrinth search) or `{ rows | items: [...] }`.
 */
export function surfaceRows(data: unknown, field = ''): Record<string, unknown>[] {
    let value = field ? readPath(data, field) : data;
    if (!Array.isArray(value) && value && typeof value === 'object') {
        const obj = value as Record<string, unknown>;
        for (const key of ['data', 'rows', 'items']) {
            if (Array.isArray(obj[key])) {
                value = obj[key];
                break;
            }
        }
    }
    const rows = Array.isArray(value) ? value : [];
    return rows.filter(
        (row): row is Record<string, unknown> => Boolean(row) && typeof row === 'object' && !Array.isArray(row),
    );
}

export interface SurfacePagination {
    current_page: number;
    total_pages: number;
}

export function surfacePagination(data: unknown): SurfacePagination | null {
    const candidates = [data, data && typeof data === 'object' ? (data as Record<string, unknown>).data : undefined];
    for (const candidate of candidates) {
        const meta = candidate && typeof candidate === 'object' ? (candidate as Record<string, unknown>).meta : null;
        const pagination = meta && typeof meta === 'object' ? (meta as Record<string, unknown>).pagination : undefined;
        if (pagination && typeof pagination === 'object') {
            const p = pagination as Record<string, unknown>;
            const current = Number(p.current_page ?? 1);
            const total = Number(p.total_pages ?? 1);
            return {
                current_page: Number.isFinite(current) && current > 0 ? current : 1,
                total_pages: Number.isFinite(total) && total > 0 ? total : 1,
            };
        }
    }
    return null;
}

/** Value at a dotted path, as text. */
export function pickText(row: unknown, path: string): string {
    return asText(readPath(row, path));
}

export function stringMap(value: unknown): Record<string, string> {
    if (!value || typeof value !== 'object' || Array.isArray(value)) return {};
    const out: Record<string, string> = {};
    for (const [key, path] of Object.entries(value as Record<string, unknown>)) {
        if (typeof path === 'string') out[key] = path;
    }
    return out;
}
