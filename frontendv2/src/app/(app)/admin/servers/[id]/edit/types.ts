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

export interface Server {
    id: number;
    uuid: string;
    uuid_short: string;
    name: string;
    description: string | null;
    suspended: number;
    owner_id: number | null;
    /** 1 = system server owned by the panel (no owner). */
    is_system?: number | boolean;
    node_id: number;
    allocation_id: number;
    realms_id: number;
    spell_id: number;
    memory: number;
    swap: number;
    disk: number;
    io: number;
    cpu: number;
    threads: string | null;
    oom_killer: number;
    database_limit: number;
    allocation_limit: number;
    backup_limit: number;
    backup_retention_mode: string | null;
    /** NULL = panel default, 0 = unlimited. */
    bandwidth_limit_gb?: number | null;
    /** NULL = panel default, 0 = no speed limit. */
    bandwidth_rate_limit_mbit?: number | null;
    bandwidth_rate_limit_in_mbit?: number | null;
    bandwidth_rate_limit_out_mbit?: number | null;
    bandwidth_bonus_current_gb?: number | null;
    startup: string;
    image: string;
    skip_scripts: number;
    skip_zerotrust?: number;
    show_on_status?: number;
    auto_start?: number;
    auto_start_delay?: number;
    manually_stopped?: number;
    external_id: string | null;
    installed_at: string | null;
    created_at: string;
    updated_at: string;
}

export interface User {
    id: number;
    uuid: string;
    username: string;
    email: string;
    avatar?: string;
    last_seen?: string;
    role?: {
        name: string;
        display_name: string;
        color: string;
    };
}

export interface Location {
    id: number;
    name: string;
}

export interface Node {
    id: number;
    name: string;
    fqdn: string;
    location_id: number;
    daemon_type?: 'featherwings' | 'wings_rs';
    capabilities?: Partial<Record<string, boolean>>;
}

export interface Allocation {
    id: number;
    ip: string;
    port: number;
    ip_alias?: string | null;
    notes?: string | null;
    server_id: number | null;
    node_id: number;
    is_primary?: boolean;
}

export interface Realm {
    id: number;
    name: string;
    description?: string;
}

export interface Spell {
    id: number;
    name: string;
    description?: string;
    startup: string;
    docker_images: string; // JSON string
    default_docker_image?: string | null;
    realms_id: number;
}

export interface SpellVariable {
    id: number;
    name: string;
    description: string;
    env_variable: string;
    default_value: string;
    user_viewable: number;
    user_editable: number;
    rules: string;
    field_type: string;
}

export interface CustomVariable {
    id: number;
    server_id: number;
    user_id: number;
    name: string;
    env_variable: string;
    variable_value: string;
    is_encrypted: number;
    created_at?: string;
    updated_at?: string;
}

export interface ServerFormData {
    name: string;
    description: string;
    owner_id: number | null;
    is_system: boolean;
    skip_scripts: boolean;
    skip_zerotrust: boolean;
    show_on_status: boolean;
    auto_start: boolean;
    auto_start_delay: number;
    external_id: string;
    expires_at: string | null;

    // Application
    realms_id: number | null;
    spell_id: number | null;
    image: string;
    startup: string;

    // Resources
    memory: number;
    swap: number;
    disk: number;
    cpu: number;
    io: number;
    oom_killer: boolean;
    threads: string;

    // Limits
    database_limit: number;
    allocation_limit: number;
    backup_limit: number;
    /** inherit = use panel default; stored as null in API */
    backup_retention_mode: 'inherit' | 'hard_limit' | 'fifo_rolling';
    /** Traffic quota in GB; '' = panel default, 0 = unlimited. */
    bandwidth_limit_gb: string;
    /** Speed limit in Mbit/s; '' = panel default, 0 = none. */
    bandwidth_rate_limit_mbit: string;
    bandwidth_rate_limit_in_mbit: string;
    bandwidth_rate_limit_out_mbit: string;
    bandwidth_bonus_gb: string;

    // Allocations
    allocation_id: number | null;

    // Spell variables
    variables: Record<string, string>;

    /** Wings bind mounts enabled for this server (subset of assignable for node+spell) */
    mount_ids: number[];
}

export interface SelectedEntities {
    owner: User | null;
    realm: Realm | null;
    spell: Spell | null;
    allocation: Allocation | null;
}

export interface ServerAllocations {
    allocations: Allocation[];
    server: {
        current_allocations: number;
        allocation_limit: number;
        can_add_more: boolean;
    } | null;
}

export interface TabProps {
    form: ServerFormData;
    setForm: React.Dispatch<React.SetStateAction<ServerFormData>>;
    errors: Record<string, string>;
}
