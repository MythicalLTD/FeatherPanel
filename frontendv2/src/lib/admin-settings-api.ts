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

// Setting Types
export interface BaseSetting {
    name: string;
    description: string;
    type: 'text' | 'select' | 'textarea' | 'toggle' | 'number' | 'password' | 'image';
    required: boolean;
    placeholder: string;
    validation: string;
    category: string;
    sensitive?: boolean;
}

export interface TextSetting extends BaseSetting {
    type: 'text';
    value: string;
    options: string[];
}

export interface SelectSetting extends BaseSetting {
    type: 'select';
    value: string;
    options: string[];
}

export interface TextareaSetting extends BaseSetting {
    type: 'textarea';
    value: string;
    options: string[];
}

export interface ToggleSetting extends BaseSetting {
    type: 'toggle';
    value: boolean; // API might return "true"/"false" strings sometimes, but let's try to stick to boolean or handle conversion
    options: string[];
}

export interface NumberSetting extends BaseSetting {
    type: 'number';
    value: number;
    options: string[];
}

export interface PasswordSetting extends BaseSetting {
    type: 'password';
    value: string;
    options: string[];
    sensitive: true;
}

export interface ImageSetting extends BaseSetting {
    type: 'image';
    value: string;
    options: string[];
}

export type Setting =
    TextSetting | SelectSetting | TextareaSetting | ToggleSetting | NumberSetting | PasswordSetting | ImageSetting;

// Category Types
export interface CategoryConfig {
    name: string;
    description: string;
    icon: string;
    settings: string[];
}

export interface Category {
    id: string;
    name: string;
    description: string;
    icon: string;
    settings_count: number;
}

export interface OrganizedSettings {
    [category: string]: {
        category: CategoryConfig;
        settings: {
            [key: string]: Setting;
        };
    };
}

export interface SettingsResponse {
    settings: Record<string, Setting>;
    categories: Record<string, CategoryConfig>;
    organized_settings: OrganizedSettings;
}

// API Functions
export const adminSettingsApi = {
    fetchSettings: async () => {
        const { data } = await axios.get<{ success: boolean; data: SettingsResponse; message?: string }>(
            '/api/admin/settings',
        );
        return data;
    },

    updateSettings: async (settings: Record<string, string | number | boolean>) => {
        const { data } = await axios.patch<{ success: boolean; message?: string }>('/api/admin/settings', settings);
        return data;
    },

    uploadLogs: async () => {
        const { data } = await axios.post<{
            success: boolean;
            data: {
                web: { success: boolean; id?: string; url?: string; raw?: string; error?: string };
                app: { success: boolean; id?: string; url?: string; raw?: string; error?: string };
                runner?: { success: boolean; id?: string; url?: string; raw?: string; error?: string };
                mail?: { success: boolean; id?: string; url?: string; raw?: string; error?: string };
            };
            message?: string;
        }>('/api/admin/log-viewer/upload');
        return data;
    },

    /** Starts a panel update on the host. With the FeatherCLI updater it returns at once (async: true). */
    triggerDockerUpdate: async (options: DockerUpdateOptions = {}) => {
        const { data } = await axios.post<{
            success: boolean;
            message?: string;
            data?: {
                async?: boolean;
                updater?: (Partial<DockerUpdateJob> & { triggered_at?: string; output?: string }) | null;
            };
        }>('/api/admin/settings/docker/update', options);
        return data;
    },

    getDockerUpdaterStatus: async () => {
        const { data } = await axios.get<{ success: boolean; message?: string; data?: DockerUpdaterStatus }>(
            '/api/admin/settings/docker/updater',
        );
        return data;
    },

    getDockerUpdateJob: async (since = 0, id?: string) => {
        const { data } = await axios.get<{ success: boolean; message?: string; data?: DockerUpdateJob }>(
            '/api/admin/settings/docker/updater/job',
            { params: { since, ...(id ? { id } : {}) } },
        );
        return data;
    },

    getDockerUpdaterBranches: async () => {
        const { data } = await axios.get<{
            success: boolean;
            message?: string;
            data?: { name: string; sha?: string }[];
        }>('/api/admin/settings/docker/updater/branches');
        return data;
    },
};

export interface DockerUpdateOptions {
    channel?: 'stable' | 'dev';
    branch?: string;
    sha?: string;
    backup?: boolean;
}

export type DockerUpdateJobState = 'running' | 'succeeded' | 'failed' | 'interrupted';

export interface DockerUpdateJob {
    id: string;
    state: DockerUpdateJobState;
    channel: 'stable' | 'dev';
    branch?: string | null;
    sha?: string | null;
    backup: boolean;
    requested_by?: string | null;
    started_at: string;
    finished_at?: string | null;
    exit_code?: number | null;
    log: string[];
    log_next: number;
    step?: number;
    steps?: number;
    step_title?: string;
}

export interface DockerUpdaterStatus {
    updater: string;
    updater_version?: string;
    channel: 'stable' | 'dev';
    branch?: string | null;
    images: Record<string, string>;
    registry?: string;
    backup_before_update: boolean;
    auto_update: 'off' | 'daily' | 'weekly';
    rollback_pinned: boolean;
    busy: boolean;
    job?: DockerUpdateJob | null;
}
