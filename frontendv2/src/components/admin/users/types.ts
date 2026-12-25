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

export interface UserRole {
    name: string;
    display_name: string;
    custom_badge?: string | null;
    badge_icon?: string | null;
    color: string;
}

export interface ProviderRef {
    uuid: string;
    name: string | null;
}

export interface UserSsoIdentity {
    provider: string;
    email?: string | null;
    last_login_at?: string | null;
    created_at?: string | null;
}

export interface UserOverview {
    counts: Record<string, number>;
    identities: UserSsoIdentity[];
    providers: {
        oidc: ProviderRef | null;
        ldap: ProviderRef | null;
    };
}

export interface ApiUser {
    id?: number;
    uuid: string;
    avatar: string;
    username: string;
    first_name?: string;
    last_name?: string;
    email?: string;
    email_verified?: boolean;
    locale?: string;
    external_id?: string | null;
    first_ip?: string;
    last_ip?: string;
    banned?: string;
    ban_reason?: string | null;
    banned_at?: string | null;
    ban_expires_at?: string | null;
    banned_by?: { uuid?: string | null; username?: string | null } | null;
    two_fa_enabled?: string;
    two_fa_blocked?: string;
    password_set?: string;
    deleted?: boolean | string;
    deletion_requested_at?: string | null;
    deletion_scheduled_at?: string | null;
    deletion_mode?: string | null;
    locked?: boolean | string;
    first_seen?: string;
    last_seen?: string;
    created_at?: string;
    updated_at?: string;
    role_id?: number;
    role?: UserRole;
    webspace_limit?: number;
    discord_oauth2_id?: string | null;
    discord_oauth2_linked?: string;
    discord_oauth2_username?: string | null;
    discord_oauth2_name?: string | null;
    oidc_provider?: string | null;
    oidc_subject?: string | null;
    oidc_email?: string | null;
    ldap_provider_uuid?: string | null;
    ldap_dn?: string | null;
    activities?: { name: string; context: string; ip_address: string; created_at: string }[];
    mails?: { id: number; subject: string; status: string; created_at: string }[];
    overview?: UserOverview;
}

/** The API returns MariaDB enums as 'true' / 'false' strings, some fields as real booleans. */
export function isFlagOn(value: unknown): boolean {
    return value === true || value === 'true' || value === 1 || value === '1';
}
