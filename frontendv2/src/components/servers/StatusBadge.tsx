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

import { cn } from '@/lib/utils';
import { getStatusDotColor } from '@/lib/server-utils';

interface StatusBadgeProps {
    status: string;
    t?: (key: string) => string;
    /** Pulse the status dot when receiving live stats (e.g. Wings websocket) */
    liveConnected?: boolean;
}

export function StatusBadge({ status, t, liveConnected }: StatusBadgeProps) {
    // Neutral pill; colour lives in the dot. Problem states keep a tinted label.
    const tones: Record<string, string> = {
        suspended: 'text-red-600 dark:text-red-400',
        error: 'text-red-600 dark:text-red-400',
        failed: 'text-red-600 dark:text-red-400',
    };

    const displayStatus = t ? t(`servers.status.${status}`) : status;

    const showLivePulse = liveConnected && status === 'running';

    return (
        <span
            className={cn(
                'border-border text-foreground/80 inline-flex max-w-full items-center gap-1.5 rounded-md border px-1.5 py-0.5 text-xs font-medium',
                tones[status],
            )}
            title={showLivePulse && t ? t('servers.liveConnected') : undefined}
        >
            <span
                className={cn(
                    'h-1.5 w-1.5 shrink-0 rounded-full',
                    getStatusDotColor(status),
                    showLivePulse && 'fp-live-dot',
                )}
            />
            {displayStatus}
        </span>
    );
}
