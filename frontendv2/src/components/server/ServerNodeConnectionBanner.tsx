/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
    10|by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

'use client';

import { WifiOff, AlertTriangle } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerWingsReachability } from '@/contexts/ServerWingsReachabilityContext';

export function ServerNodeConnectionBanner() {
    const { t } = useTranslation();
    const { connectionStatus, isNodeUnreachable } = useServerWingsReachability();

    if (!isNodeUnreachable) {
        return null;
    }

    const isError = connectionStatus === 'error';
    const Icon = isError ? AlertTriangle : WifiOff;

    return (
        <div
            role='status'
            className='mb-4 flex items-start gap-3 rounded-lg border border-amber-500/30 px-3.5 py-2.5 text-sm'
        >
            <Icon className='mt-0.5 h-4 w-4 shrink-0 text-amber-500' />
            <div className='min-w-0 flex-1'>
                <p className='text-foreground font-medium'>
                    {isError ? t('servers.console.connection.error') : t('servers.console.connection.disconnected')}
                </p>
                <p className='text-muted-foreground mt-0.5'>
                    {isError
                        ? t('servers.console.connection.error_hint')
                        : t('servers.console.connection.disconnected_hint')}
                </p>
            </div>
        </div>
    );
}
