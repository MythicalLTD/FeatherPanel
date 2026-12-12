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

import type { TranslateFn } from '@/lib/api-errors';

export interface TeamSummary {
    uuid: string;
    name: string;
    description: string | null;
    is_owner: boolean;
    role: { name: string; priority: number } | null;
    permissions: string[];
    member_count: number;
    server_count: number;
    created_at: string;
}

export interface TeamInvite {
    team_uuid: string;
    team_name: string;
    team_description: string | null;
    role: string | null;
    invited_by: string | null;
    owner: string;
    created_at: string;
}

export interface TeamRole {
    id: number;
    name: string;
    priority: number;
    is_default: boolean;
    permissions: string[];
    member_count: number;
    can_manage: boolean;
}

export interface TeamMember {
    id: number;
    user: { uuid: string; username: string; email: string | null; avatar: string | null };
    role: { id: number; name: string; priority: number } | null;
    custom_permissions: string[] | null;
    permissions: string[];
    status: 'active' | 'invited';
    invited_by: string | null;
    joined_at: string | null;
    created_at: string;
    rank: number;
    is_self: boolean;
    can_manage: boolean;
}

export interface TeamServer {
    uuid: string;
    uuidShort: string;
    name: string;
    description: string | null;
    status: string | null;
    suspended: boolean;
    owner_username: string | null;
    node_name: string | null;
    added_by: string | null;
    attached_at: string;
    can_detach: boolean;
}

export interface TeamDetail {
    team: { uuid: string; name: string; description: string | null; created_at: string; updated_at: string };
    owner: { uuid: string; username: string; avatar: string | null } | null;
    me: {
        is_owner: boolean;
        rank: number | null;
        role: { id: number; name: string; priority: number } | null;
        permissions: string[];
    };
    members: TeamMember[];
    roles: TeamRole[];
    servers: TeamServer[];
    permission_groups: Record<string, { permissions: string[] }>;
}

export interface TeamActivityEntry {
    id: number;
    event: string;
    metadata: Record<string, unknown> | null;
    ip_address: string | null;
    created_at: string;
    user: { uuid: string; username: string; avatar: string | null } | null;
}

export const TEAM_PERMISSIONS = {
    SETTINGS_UPDATE: 'team.settings.update',
    MEMBERS_INVITE: 'team.members.invite',
    MEMBERS_MANAGE: 'team.members.manage',
    ROLES_MANAGE: 'team.roles.manage',
    SERVERS_MANAGE: 'team.servers.manage',
    NETWORKS_MANAGE: 'team.networks.manage',
    ACTIVITY_READ: 'team.activity.read',
} as const;

/** Whether the current member holds a team permission node. */
export function teamCan(detail: TeamDetail | null, permission: string): boolean {
    if (!detail) return false;
    return detail.me.is_owner || detail.me.permissions.includes(permission);
}

function camel(key: string): string {
    return key.replace(/[-_]([a-z])/g, (_, letter: string) => letter.toUpperCase());
}

/** Translation key bases for a permission node ("team.members.invite" or a server node like "file.read"). */
function permissionKeyBases(permission: string): string[] {
    if (permission.startsWith('team.')) {
        return [`teams.permissions.${camel(permission.slice(5).replace('.', '_'))}`];
    }
    const [category, key] = permission.split('.');
    if (!category || !key) return [];
    const base = `serverSubusers.permissionCategories.${category}.permissions.`;
    return camel(key) === key ? [base + key] : [base + camel(key), base + key];
}

function lookup(t: TranslateFn, permission: string, field: 'name' | 'description'): string | null {
    for (const base of permissionKeyBases(permission)) {
        const key = `${base}.${field}`;
        const value = t(key);
        if (value !== key) return value;
    }
    return null;
}

export function permissionName(t: TranslateFn, permission: string): string {
    return lookup(t, permission, 'name') ?? permission;
}

export function permissionDescription(t: TranslateFn, permission: string): string {
    return lookup(t, permission, 'description') ?? '';
}

export function permissionGroupName(t: TranslateFn, group: string): string {
    if (group === 'team') return t('teams.permissionGroup.name');
    const key = `serverSubusers.permissionCategories.${group}.name`;
    const value = t(key);
    return value !== key ? value : group;
}
