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

export type PluginListStatus =
    'auto_disabled' | 'unavailable' | 'disabled' | 'not_loaded' | 'not_configured' | 'update' | 'active';

export type PluginListStatusInput = {
    enabled?: boolean;
    loaded?: boolean;
    autoDisabled?: boolean;
    quarantined?: boolean;
    missingConfigs?: string[];
    /** Kept on the plugin for the health log; not used for the list status. */
    lastError?: { message?: string } | null;
};

/**
 * Status shown in Admin → Plugins. A past health-log error is not enough
 * to mark a loaded, enabled addon as unavailable.
 */
export function pluginListStatus(plugin: PluginListStatusInput, updateAvailable = false): PluginListStatus {
    if (plugin.autoDisabled) {
        return 'auto_disabled';
    }
    if (plugin.quarantined || (plugin.enabled !== false && plugin.loaded === false)) {
        return 'unavailable';
    }
    if (plugin.enabled === false) {
        return 'disabled';
    }
    if ((plugin.missingConfigs?.length ?? 0) > 0) {
        return 'not_configured';
    }
    if (updateAvailable) {
        return 'update';
    }

    return 'active';
}
