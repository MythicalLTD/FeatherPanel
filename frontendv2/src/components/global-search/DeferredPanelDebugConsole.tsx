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
import { usePanelDebug } from '@/contexts/PanelDebugContext';
import { importWithRetry } from '@/lib/importWithRetry';

const PanelDebugConsole = dynamic(() => importWithRetry(() => import('@/components/global-search/PanelDebugConsole')), {
    ssr: false,
});

/** The debug console is rarely opened: load and mount it the first time it is asked for. */
export default function DeferredPanelDebugConsole() {
    const { open } = usePanelDebug();
    const [mounted, setMounted] = useState(false);

    useEffect(() => {
        if (open) setMounted(true);
    }, [open]);

    return mounted ? <PanelDebugConsole /> : null;
}
