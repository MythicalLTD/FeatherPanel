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

export type NetworkPolicy = 'allow' | 'deny';
export type RuleProtocol = 'tcp' | 'udp' | 'any';

export interface NetworkRule {
    from: string;
    to: string;
    protocol: RuleProtocol;
    ports: string;
}

export interface NetworkMember {
    server_id: number;
    server_uuid: string;
    server_uuid_short: string;
    server_name: string;
    node_id: number;
    node_name: string;
    alias: string | null;
    ip: string;
    automatic: boolean;
    gateway: string | null;
    hostname: string;
    mesh_ready: boolean;
}

export interface AdminPrivateNetwork {
    id: number;
    uuid: string;
    slug: string;
    name: string;
    description: string | null;
    subnet: string;
    slice_prefix: number;
    policy: NetworkPolicy;
    rules: NetworkRule[];
    owner_id: number | null;
    team_id: number | null;
    user_joinable: boolean;
    spell_configuration_ids: number[];
    auto_alias: string | null;
    domain: string;
    member_count?: number;
    owner_username?: string | null;
    team_name?: string | null;
    members?: NetworkMember[];
    slices?: { node_id: number; slice: string; gateway: string }[];
    capacity?: { nodes: number; per_node: number };
    owner?: { id: number; uuid: string; username: string } | null;
    team?: { id: number; uuid: string; name: string } | null;
}

export interface MeshKey {
    node_id: number;
    enabled: boolean;
    public_key: string | null;
    endpoint: string | null;
    mesh_ip: string;
    relay: boolean;
    via_node_id: number | null;
    keepalive: number;
    agent_version: string | null;
    applied_revision: number;
    last_seen_at: string | null;
    last_error: string | null;
}

export interface MeshNode {
    id: number;
    uuid: string;
    name: string;
    fqdn: string;
    mesh: MeshKey | null;
    wings_supported: boolean | null;
    suggested_endpoint: string;
}

export interface NetworkProxy {
    id: number;
    uuid: string;
    node_id: number;
    node_name: string;
    protocol: 'tcp' | 'udp';
    listen_ip: string;
    listen_port: number;
    network_id: number;
    network_name: string;
    network_slug: string;
    server_id: number;
    server_name: string;
    target_port: number;
    proxy_protocol: boolean;
}

export interface PushResult {
    node_id: number;
    ok: boolean;
    error?: string | null;
}
