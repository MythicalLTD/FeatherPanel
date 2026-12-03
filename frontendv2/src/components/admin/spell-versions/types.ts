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

export interface SpellVersionStatus {
    spell_id: number;
    source: 'feathercloud' | 'url' | null;
    source_identifier: string | null;
    current_version: string | null;
    latest_version: string | null;
    checked_at: string | null;
    pinned: boolean;
    update_available: boolean;
    revision: number;
}

export interface SpellRevisionSummary {
    id: number;
    spell_id: number;
    revision: number;
    source: string;
    version_label: string | null;
    changelog: string | null;
    snapshot_hash: string;
    metadata: Record<string, unknown> | null;
    created_by: string | null;
    created_by_username?: string | null;
    created_at: string | null;
}

export interface SpellVariableSnapshot {
    env_variable: string;
    name: string;
    description: string;
    default_value: string;
    user_viewable: boolean;
    user_editable: boolean;
    rules: string;
    field_type: string;
}

export interface SpellDiff {
    fields: Array<{ field: string; before: unknown; after: unknown }>;
    variables: {
        added: SpellVariableSnapshot[];
        removed: SpellVariableSnapshot[];
        changed: Array<{
            env_variable: string;
            name: string;
            changes: Record<string, { before: unknown; after: unknown }>;
        }>;
    };
}

export interface SpellServerPlan {
    server_id: number;
    name: string;
    keep: Record<string, string>;
    add: Record<string, string>;
    removed: Record<string, string>;
    invalid: Array<{ env_variable: string; value: string; rules: string; error: string }>;
}

export interface SpellVariablePlan {
    added: string[];
    removed: string[];
    changed: string[];
    unchanged: string[];
    rules_changed: string[];
    servers: SpellServerPlan[];
    invalid_count: number;
}

export interface SpellChangePreview {
    hash?: string;
    /** Hash of the local spell the preview was built from. */
    local_hash?: string;
    version?: string | null;
    source?: string;
    revision?: SpellRevisionSummary;
    diff: SpellDiff;
    variable_plan: SpellVariablePlan;
    server_count: number;
}

export type RemovedVariablesMode = 'keep' | 'delete';
