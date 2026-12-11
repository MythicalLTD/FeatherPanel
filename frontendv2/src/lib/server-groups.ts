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

import axios from 'axios';

export interface ServerGroupServer {
    id: number;
    uuid: string;
    uuid_short: string;
    name: string;
}

export interface ServerGroup {
    id: number;
    name: string;
    color: string | null;
    sort_order: number;
    created_at: string | null;
    updated_at: string | null;
    servers: ServerGroupServer[];
    server_uuids: string[];
}

/** Colors offered in the group editor (any hex color is accepted by the API). */
export const SERVER_GROUP_COLORS = [
    '#6366f1',
    '#8b5cf6',
    '#ec4899',
    '#ef4444',
    '#f97316',
    '#eab308',
    '#22c55e',
    '#14b8a6',
    '#0ea5e9',
    '#64748b',
] as const;

type GroupsPayload = { data?: { groups?: ServerGroup[]; group?: ServerGroup | null } };

function groupsOf(payload: GroupsPayload): ServerGroup[] {
    return Array.isArray(payload?.data?.groups) ? payload.data.groups : [];
}

export const serverGroupsApi = {
    async list(): Promise<ServerGroup[]> {
        const { data } = await axios.get<GroupsPayload>('/api/user/server-groups');
        return groupsOf(data);
    },
    async create(name: string, color: string | null, servers?: string[]): Promise<ServerGroup[]> {
        const { data } = await axios.post<GroupsPayload>('/api/user/server-groups', { name, color, servers });
        return groupsOf(data);
    },
    async update(id: number, fields: { name?: string; color?: string | null }): Promise<ServerGroup[]> {
        const { data } = await axios.patch<GroupsPayload>(`/api/user/server-groups/${id}`, {
            ...fields,
            ...(fields.color === null ? { color: '' } : {}),
        });
        return groupsOf(data);
    },
    async remove(id: number): Promise<ServerGroup[]> {
        const { data } = await axios.delete<GroupsPayload>(`/api/user/server-groups/${id}`);
        return groupsOf(data);
    },
    async setServers(id: number, servers: string[]): Promise<ServerGroup[]> {
        const { data } = await axios.put<GroupsPayload>(`/api/user/server-groups/${id}/servers`, { servers });
        return groupsOf(data);
    },
    async reorder(ids: number[]): Promise<ServerGroup[]> {
        const { data } = await axios.put<GroupsPayload>('/api/user/server-groups/order', { ids });
        return groupsOf(data);
    },
};
