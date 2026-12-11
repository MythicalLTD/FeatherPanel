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

export interface RoleBadgeSource {
    custom_badge?: string | null;
    badge_icon?: string | null;
    display_name?: string;
    name?: string;
}

export interface Role {
    id: number;
    name: string;
    display_name: string;
    custom_badge?: string | null;
    badge_icon?: string | null;
    color: string;
    created_at: string;
    updated_at: string;
    /** Accounts assigned to the role (admin role list only). */
    user_count?: number;
    /** Whether the role holds admin.root (admin role list only). */
    grants_root?: boolean;
    /** Whether new accounts receive this role on sign-up (admin role list only). */
    is_default_registration?: boolean;
}

export interface RoleDeleteTarget {
    id: number;
    name: string;
    display_name: string;
    color: string;
}

export interface RoleDeleteCheck {
    role_id: number;
    can_delete: boolean;
    blockers: { code: string; message: string }[];
    user_count: number;
    requires_reassign: boolean;
    is_default_registration: boolean;
    grants_root: boolean;
    is_own_role: boolean;
    reassign_targets: RoleDeleteTarget[];
}

export interface RolePermission {
    id: number;
    role_id: number;
    permission: string;
}

export interface RoleForm {
    name: string;
    display_name: string;
    custom_badge: string;
    badge_icon: string;
    color: string;
}

export function getRoleBadgeLabel(role: RoleBadgeSource): string {
    const customBadge = role.custom_badge?.trim();
    if (customBadge) {
        return customBadge;
    }

    return role.display_name || role.name || '-';
}

export const ROLE_COLOR_PRESETS = [
    '#5B8DEF',
    '#1976d2',
    '#43a047',
    '#fbc02d',
    '#ef4444',
    '#a855f7',
    '#f97316',
    '#14b8a6',
    '#1a1a1a',
    '#ec4899',
    '#8c00ff',
    '#06b6d4',
];

export function slugifyRoleName(displayName: string): string {
    return displayName
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 64);
}

export function pickDefaultRoleColor(roleCount: number): string {
    return ROLE_COLOR_PRESETS[roleCount % ROLE_COLOR_PRESETS.length];
}

export function randomRoleColor(): string {
    return ROLE_COLOR_PRESETS[Math.floor(Math.random() * ROLE_COLOR_PRESETS.length)];
}
