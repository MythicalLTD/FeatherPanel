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

import { useEffect, useState } from 'react';
import dynamic from 'next/dynamic';
import { useGlobalSearch } from '@/contexts/GlobalSearchContext';
import { importWithRetry } from '@/lib/importWithRetry';

const loadDialog = () => importWithRetry(() => import('@/components/global-search/GlobalSearchDialog'));
const GlobalSearchDialog = dynamic(loadDialog, { ssr: false });

/**
 * Mounts the search dialog the first time search opens, so its code is not part of every page.
 * The chunk is fetched while the browser is idle, so the first Ctrl+K still opens instantly.
 */
export default function DeferredGlobalSearchDialog() {
    const { open } = useGlobalSearch();
    const [mounted, setMounted] = useState(false);

    useEffect(() => {
        if (open) setMounted(true);
    }, [open]);

    useEffect(() => {
        if (typeof window === 'undefined') return;
        const warm = () => void loadDialog().catch(() => undefined);
        if ('requestIdleCallback' in window) {
            const id = window.requestIdleCallback(warm, { timeout: 4000 });
            return () => window.cancelIdleCallback(id);
        }
        const timer = setTimeout(warm, 2500);
        return () => clearTimeout(timer);
    }, []);

    return mounted ? <GlobalSearchDialog /> : null;
}
