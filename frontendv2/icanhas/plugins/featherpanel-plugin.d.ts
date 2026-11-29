/**
 * FeatherPanel Plugin Client SDK typings.
 * Load the script from /components/_sdk/featherpanel-plugin.js
 */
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

export interface FeatherPanelPluginContext {
    serverUuid: string | null;
    vdsId: string | null;
    webspaceUuid: string | null;
    userUuid: string | null;
    userId: string | null;
    username: string | null;
    theme: string;
    route: string | null;
    widgetId: string | null;
    area: string | null;
}

export interface FeatherPanelPluginApi {
    version: number;
    context: () => FeatherPanelPluginContext;
    getTheme: () => string;
    onThemeChange: (fn: (theme: string, tokens?: Record<string, string> | null) => void) => () => void;
    toast: {
        success: (message: string) => void;
        error: (message: string) => void;
        info: (message: string) => void;
        message: (message: string) => void;
    };
    navigate: (path: string) => void;
    modal: (options?: Record<string, unknown>) => void;
    confirm: (message: string, options?: Record<string, unknown>) => Promise<boolean>;
    resize: () => void;
    ready: () => void;
}

declare global {
    interface Window {
        FeatherPanelPlugin?: FeatherPanelPluginApi;
    }
}

export {};
