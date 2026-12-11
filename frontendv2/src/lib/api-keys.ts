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

export type ApiKeyMode = 'full' | 'scoped';

export interface ApiClient {
    id: number;
    user_uuid: string;
    name: string;
    description?: string | null;
    public_key?: string;
    public_key_preview?: string;
    private_key?: string;
    allowed_ips?: string | null;
    notify_foreign_ip?: string;
    public_key_auth?: number | string | boolean;
    public_key_auth_last_used_at?: string | null;
    panel_permissions?: string[] | null;
    key_mode?: ApiKeyMode;
    permission_count?: number | null;
    expires_at?: string | null;
    is_expired?: boolean;
    last_used_at?: string | null;
    last_used_ip?: string | null;
    created_at: string;
    updated_at: string;
}

export interface GrantablePermission {
    value: string;
    description: string;
}

export interface GrantableCategory {
    category: string;
    permissions: GrantablePermission[];
}

export interface GrantablePermissions {
    categories: GrantableCategory[];
    area_permissions: string[];
    read_only_preset: string[];
    is_root: boolean;
}

/** Category the backend uses for the apikey.* area permissions. */
export const API_KEY_AREA_CATEGORY = 'API Key Access';

/** Translation keys for the apikey.* area permissions. */
export const API_KEY_AREA_LABELS: Record<string, string> = {
    'apikey.account': 'account.apiKeys.v2.areas.account',
    'apikey.account.read': 'account.apiKeys.v2.areas.accountRead',
    'apikey.servers': 'account.apiKeys.v2.areas.servers',
    'apikey.servers.read': 'account.apiKeys.v2.areas.serversRead',
};

/** Days before expiry when a key counts as "expiring soon". */
export const EXPIRING_SOON_DAYS = 7;

export type ExpiryState = 'never' | 'active' | 'expiring' | 'expired';

export type ExpiryPreset = 'never' | '30d' | '90d' | '1y' | 'custom';

/** Translation keys for the expiry presets. */
export const EXPIRY_PRESET_LABELS: Record<ExpiryPreset, string> = {
    never: 'account.apiKeys.v2.expiryPresets.never',
    '30d': 'account.apiKeys.v2.expiryPresets.30d',
    '90d': 'account.apiKeys.v2.expiryPresets.90d',
    '1y': 'account.apiKeys.v2.expiryPresets.1y',
    custom: 'account.apiKeys.v2.expiryPresets.custom',
};

/** The backend stores times as UTC "Y-m-d H:i:s". */
export function parseServerUtc(value?: string | null): Date | null {
    if (!value) return null;
    const date = new Date(value.includes('T') ? value : value.replace(' ', 'T') + 'Z');
    return Number.isNaN(date.getTime()) ? null : date;
}

export function expiryState(expiresAt?: string | null, now: number = Date.now()): ExpiryState {
    const date = parseServerUtc(expiresAt);
    if (!date) return 'never';
    const diff = date.getTime() - now;
    if (diff <= 0) return 'expired';
    if (diff <= EXPIRING_SOON_DAYS * 86400000) return 'expiring';
    return 'active';
}

export function isScopedKey(client: Pick<ApiClient, 'key_mode' | 'panel_permissions'>): boolean {
    return client.key_mode === 'scoped' || Array.isArray(client.panel_permissions);
}

export function hasIpAllowlist(client: Pick<ApiClient, 'allowed_ips'>): boolean {
    return client.allowed_ips != null && String(client.allowed_ips).trim() !== '';
}

const IPV4 = /^(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(\.(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}$/;

function isIpv6(value: string): boolean {
    if (!value.includes(':') || !/^[0-9a-fA-F:.]+$/.test(value)) return false;
    try {
        // The URL parser validates IPv6 literals.
        new URL('http://[' + value + ']/');
        return true;
    } catch {
        return false;
    }
}

export function isValidIpOrCidr(entry: string): boolean {
    const value = entry.trim();
    if (value === '') return false;
    const [ip, prefix, extra] = value.split('/');
    if (extra !== undefined) return false;
    const v4 = IPV4.test(ip);
    const v6 = !v4 && isIpv6(ip);
    if (!v4 && !v6) return false;
    if (prefix === undefined) return true;
    if (!/^\d{1,3}$/.test(prefix)) return false;
    const bits = Number(prefix);
    return v4 ? bits >= 0 && bits <= 32 : bits >= 0 && bits <= 128;
}

/** Entries of a newline / comma separated allowlist. */
export function splitIpList(text: string): string[] {
    return text
        .split(/[\n,]+/)
        .map((s) => s.trim())
        .filter(Boolean);
}

export function invalidIpEntries(text: string): string[] {
    return splitIpList(text).filter((entry) => !isValidIpOrCidr(entry));
}

/** ISO string for an expiry preset, or null for "never". Custom dates end at 23:59:59 local time. */
export function expiryPresetToIso(preset: ExpiryPreset, customDate: string, now: Date = new Date()): string | null {
    const days = preset === '30d' ? 30 : preset === '90d' ? 90 : preset === '1y' ? 365 : 0;
    if (days > 0) {
        return new Date(now.getTime() + days * 86400000).toISOString();
    }
    if (preset === 'custom' && /^\d{4}-\d{2}-\d{2}$/.test(customDate)) {
        const date = new Date(customDate + 'T23:59:59');
        return Number.isNaN(date.getTime()) ? null : date.toISOString();
    }
    return null;
}

/** YYYY-MM-DD in local time. */
export function toDateInputValue(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');
    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
}
