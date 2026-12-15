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
import { STATUS_TONE_TEXT, statusTone } from '@/lib/status-tone';

interface StatusBadgeProps {
    status: string;
    t?: (key: string, params?: Record<string, string>) => string;
    /** Overrides the translated label (defaults to `servers.status.<status>`). */
    label?: string;
    /** Pulse the status dot when receiving live stats (e.g. Wings websocket) */
    liveConnected?: boolean;
    size?: 'sm' | 'md';
    title?: string;
    className?: string;
}

/**
 * The one status pill used across servers, VDS and WebSpaces: a neutral outline, a
 * coloured dot, and a tinted label only for problem states.
 */
export function StatusBadge({ status, t, label, liveConnected, size = 'sm', title, className }: StatusBadgeProps) {
    // Unknown states from the API ("needs_reconciliation") still read as words, not raw identifiers.
    const fallback = status ? status.charAt(0).toUpperCase() + status.slice(1).replace(/_/g, ' ') : status;
    const displayStatus = label ?? (t ? t(`servers.status.${status}`, { defaultValue: fallback }) : fallback);
    const showLivePulse = liveConnected && status === 'running';

    return (
        <span
            className={cn(
                'border-border inline-flex max-w-full items-center gap-1.5 rounded-md border font-medium whitespace-nowrap',
                size === 'sm' ? 'h-6 px-2 text-xs' : 'h-7 px-2.5 text-sm',
                STATUS_TONE_TEXT[statusTone(status)],
                className,
            )}
            title={title ?? (showLivePulse && t ? t('servers.liveConnected') : undefined)}
        >
            <span
                className={cn(
                    'h-1.5 w-1.5 shrink-0 rounded-full',
                    getStatusDotColor(status),
                    showLivePulse && 'fp-live-dot',
                )}
                aria-hidden
            />
            <span className='truncate'>{displayStatus}</span>
        </span>
    );
}
