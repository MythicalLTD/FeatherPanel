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

import { useState, useEffect } from 'react';
import axios from 'axios';
import type { PluginSidebarResponse } from '@/types/navigation';

// Global cache to share across all components
let cachedPluginData: PluginSidebarResponse['data']['sidebar'] | null = null;
let cachedServerContext: string | null = null;
let isLoading = false;
let loadPromise: Promise<void> | null = null;

const getServerSidebarContext = (): string | null => {
    if (typeof document === 'undefined') return null;
    const match = document.cookie.match(/(?:^|;\s*)serverUuid=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : null;
};

const fetchPluginSidebar = async (): Promise<PluginSidebarResponse['data']['sidebar'] | null> => {
    const { data } = await axios
        .get<PluginSidebarResponse>('/api/system/plugin-sidebar', { timeout: 8000 })
        .catch(() => ({ data: { success: false, data: null } }));

    if (data.success && data.data?.sidebar) {
        cachedPluginData = data.data.sidebar;
        cachedServerContext = getServerSidebarContext();
        return data.data.sidebar;
    }

    return null;
};

export function invalidatePluginRoutesCache(): void {
    cachedPluginData = null;
    cachedServerContext = null;
    isLoading = false;
    loadPromise = null;
}

/**
 * Shared hook for accessing plugin routes data
 * Uses a global cache to ensure the API is only called once across all components
 */
export function usePluginRoutes() {
    const [pluginData, setPluginData] = useState<PluginSidebarResponse['data']['sidebar'] | null>(cachedPluginData);
    const [ready, setReady] = useState(() => cachedPluginData !== null);

    useEffect(() => {
        const serverContext = getServerSidebarContext();
        const hasStaleServerContext = cachedPluginData !== null && cachedServerContext !== serverContext;

        if (cachedPluginData && !hasStaleServerContext) {
            setPluginData(cachedPluginData);
            setReady(true);
            return;
        }

        if (hasStaleServerContext) {
            invalidatePluginRoutesCache();
        }

        // If already loading, wait for that promise
        if (isLoading && loadPromise) {
            loadPromise.then(() => {
                setPluginData(cachedPluginData);
                setReady(true);
            });
            return;
        }

        // Start loading
        isLoading = true;
        loadPromise = (async () => {
            try {
                const sidebar = await fetchPluginSidebar();
                if (sidebar) {
                    setPluginData(sidebar);
                }
            } catch (error) {
                console.error('Failed to fetch plugin sidebar', error);
            } finally {
                isLoading = false;
                loadPromise = null;
                setReady(true);
            }
        })();

        loadPromise.then(() => {
            setPluginData(cachedPluginData);
            setReady(true);
        });
    }, []);

    return { data: pluginData, ready };
}

/**
 * Get all plugin paths for layout detection
 */
export function getPluginPaths(pluginData: PluginSidebarResponse['data']['sidebar'] | null): string[] {
    if (!pluginData) return [];

    const paths: string[] = [];

    // Extract client plugin paths
    if (pluginData.client) {
        Object.values(pluginData.client).forEach((item) => {
            if (item.redirect) {
                const redirectPath = item.redirect.startsWith('/') ? item.redirect : `/${item.redirect}`;
                paths.push(`/dashboard${redirectPath}`);
            }
        });
    }

    // Extract admin plugin paths
    if (pluginData.admin) {
        Object.values(pluginData.admin).forEach((item) => {
            if (item.redirect) {
                const redirectPath = item.redirect.startsWith('/') ? item.redirect : `/${item.redirect}`;
                paths.push(`/admin${redirectPath}`);
            }
        });
    }

    // Extract server plugin paths
    if (pluginData.server) {
        Object.values(pluginData.server).forEach((item) => {
            if (item.redirect) {
                const redirectPath = item.redirect.startsWith('/') ? item.redirect : `/${item.redirect}`;
                paths.push(redirectPath);
            }
        });
    }

    // Extract vds plugin paths
    if (pluginData.vds) {
        Object.values(pluginData.vds).forEach((item) => {
            if (item.redirect) {
                const redirectPath = item.redirect.startsWith('/') ? item.redirect : `/${item.redirect}`;
                paths.push(redirectPath);
            }
        });
    }

    // Extract webspace plugin paths
    if (pluginData.webspace) {
        Object.values(pluginData.webspace).forEach((item) => {
            if (item.redirect) {
                const redirectPath = item.redirect.startsWith('/') ? item.redirect : `/${item.redirect}`;
                paths.push(redirectPath);
            }
        });
    }

    return paths;
}
