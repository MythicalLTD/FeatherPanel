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

'use client';

import { useCallback, useSyncExternalStore } from 'react';

/** Synced to the account through lib/ui-prefs-sync.ts. */
export const CONSOLE_STATS_LAYOUT_STORAGE_KEY = 'featherpanel_console_stats_layout';

/** `top`: stats as one band above the console. `side`: stats in a column next to the console (wide screens). */
export type ConsoleStatsLayout = 'top' | 'side';

export const CONSOLE_STATS_LAYOUTS: ConsoleStatsLayout[] = ['top', 'side'];

const DEFAULT_LAYOUT: ConsoleStatsLayout = 'top';

const listeners = new Set<() => void>();

function readLayout(): ConsoleStatsLayout {
    try {
        const raw = localStorage.getItem(CONSOLE_STATS_LAYOUT_STORAGE_KEY);
        return raw === 'side' || raw === 'top' ? raw : DEFAULT_LAYOUT;
    } catch {
        return DEFAULT_LAYOUT;
    }
}

function subscribe(onStoreChange: () => void) {
    listeners.add(onStoreChange);
    const onStorage = (e: StorageEvent) => {
        if (e.key === CONSOLE_STATS_LAYOUT_STORAGE_KEY) onStoreChange();
    };
    window.addEventListener('storage', onStorage);
    return () => {
        listeners.delete(onStoreChange);
        window.removeEventListener('storage', onStorage);
    };
}

export function useConsoleStatsLayout() {
    const statsLayout = useSyncExternalStore(subscribe, readLayout, () => DEFAULT_LAYOUT);

    const setStatsLayout = useCallback((next: ConsoleStatsLayout) => {
        try {
            localStorage.setItem(CONSOLE_STATS_LAYOUT_STORAGE_KEY, next);
        } catch {
            // ignore
        }
        listeners.forEach((listener) => listener());
    }, []);

    return { statsLayout, setStatsLayout };
}
