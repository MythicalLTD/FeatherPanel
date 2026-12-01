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
