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

import type { LucideIcon } from 'lucide-react';

/** Admin-toggleable panel modules. */
export type PanelModule = 'game' | 'web' | 'vds';

export interface NavigationItem {
    id: string;
    name: string;
    title: string;
    url: string;
    icon: LucideIcon | string; // LucideIcon for built-in, string (emoji/url) for plugins
    lucideIcon?: string; // Lucide icon name for dynamic loading (e.g., "camera", "search") - if provided, will be used instead of icon
    /** Iconify id (`tabler:home`), image URL, emoji, or lucide name - highest priority when set. */
    panelIcon?: string;
    isActive: boolean;
    category: 'main' | 'admin' | 'server' | 'vds' | 'webspace';
    permission?: string;
    isPlugin?: boolean;
    pluginJs?: string;
    pluginRedirect?: string;
    pluginName?: string;
    pluginTag?: string;
    showBadge?: boolean;
    description?: string;
    group?: string;
    priority?: number;
    sidebarOrderIndex?: number;
    badge?: string;
    /** Module the item belongs to: hidden when that module is off, and badged GAME / WEB / VDS. */
    module?: PanelModule;
    children?: NavigationItem[]; // Optional submenu items
    /**
     * Hub the item belongs to (e.g. 'network'). Items of one hub share a single sidebar entry and
     * are switched with tabs on the page itself, so related pages do not each take a sidebar row.
     */
    hub?: string;
    /** Set on the merged sidebar entry of a hub: the pages it stands for, in sidebar order. */
    hubItems?: NavigationItem[];
    /** Set on the merged entry of a hub that has an overview page (admin sections). */
    hubOverviewUrl?: string;
    /** Premium custom / external link */
    openInNewTab?: boolean;
    isCustom?: boolean;
}

export interface PluginSidebarItem {
    name: string;
    icon: string;
    lucideIcon?: string; // Lucide icon name (e.g., "camera", "search") - if provided, will be used instead of icon emoji
    /** Iconify id or bare name - overrides lucideIcon when set. */
    panelIcon?: string;
    js?: string;
    redirect?: string;
    component?: string;
    description?: string;
    category: string;
    plugin: string;
    pluginName?: string;
    permission?: string;
    hidden?: boolean;
    showBadge?: boolean;
    group?: string;
    priority?: number; // Lower numbers render first within the same sidebar group
    allowedOnlyOnSpells?: number[] | null; // Array of spell IDs if restricted, null if no restrictions
    render?: 'native' | 'iframe';
    blocks?: unknown[];
    routes?: Record<string, { area?: string; method?: string; path?: string; handler?: string }>;
}

export interface PluginSidebarResponse {
    success: boolean;
    data: {
        sidebar: {
            server: Record<string, PluginSidebarItem>;
            vds: Record<string, PluginSidebarItem>;
            webspace: Record<string, PluginSidebarItem>;
            client: Record<string, PluginSidebarItem>;
            admin: Record<string, PluginSidebarItem>;
        };
    };
}
