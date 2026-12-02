export type PluginListStatus =
    | 'auto_disabled'
    | 'unavailable'
    | 'disabled'
    | 'not_loaded'
    | 'not_configured'
    | 'update'
    | 'active';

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
export function pluginListStatus(
    plugin: PluginListStatusInput,
    updateAvailable = false,
): PluginListStatus {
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
