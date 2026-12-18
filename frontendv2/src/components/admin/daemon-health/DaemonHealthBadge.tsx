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

import { cn } from '@/lib/utils';
import { STATUS_TONE_DOT, STATUS_TONE_TEXT, statusTone } from '@/lib/status-tone';
import { useTranslation } from '@/contexts/TranslationContext';
import type { DaemonStatus } from './types';

const statusStyle = (status: DaemonStatus) => {
    const tone = statusTone(status);
    return {
        pill: cn('border-border', STATUS_TONE_TEXT[tone]),
        dot: STATUS_TONE_DOT[tone],
        text: tone === 'success' ? 'text-emerald-600 dark:text-emerald-400' : STATUS_TONE_TEXT[tone],
    };
};

export const DAEMON_STATUS_STYLES: Record<DaemonStatus, { pill: string; dot: string; text: string }> = {
    healthy: statusStyle('healthy'),
    degraded: statusStyle('degraded'),
    unhealthy: statusStyle('unhealthy'),
    unreachable: statusStyle('unreachable'),
    unsupported: statusStyle('unsupported'),
};

interface DaemonHealthBadgeProps {
    status: DaemonStatus | null | undefined;
    failingChecks?: string[];
    size?: 'sm' | 'md';
    className?: string;
}

/** Pill showing a node daemon's readiness: healthy, degraded, unhealthy, unreachable or unsupported. */
export function DaemonHealthBadge({ status, failingChecks, size = 'sm', className }: DaemonHealthBadgeProps) {
    const { t } = useTranslation();
    if (!status) {
        return (
            <span
                className={cn(
                    'border-border text-muted-foreground inline-flex h-6 items-center gap-1.5 rounded-md border px-2 text-xs font-medium',
                    className,
                )}
            >
                <span
                    className='h-1.5 w-1.5 animate-pulse rounded-full bg-sky-500 motion-reduce:animate-none'
                    aria-hidden
                />
                {t('admin.daemonHealth.status.checking')}
            </span>
        );
    }
    const style = DAEMON_STATUS_STYLES[status] ?? DAEMON_STATUS_STYLES.unreachable;
    const title =
        failingChecks && failingChecks.length > 0
            ? t('admin.daemonHealth.failing_checks', { checks: failingChecks.join(', ') })
            : t(`admin.daemonHealth.status_hint.${status}`);

    return (
        <span
            title={title}
            className={cn(
                'inline-flex items-center gap-1.5 rounded-md border font-medium whitespace-nowrap',
                size === 'sm' ? 'h-6 px-2 text-xs' : 'h-7 px-2.5 text-sm',
                style.pill,
                className,
            )}
        >
            <span className={cn('h-1.5 w-1.5 rounded-full', style.dot)} aria-hidden />
            {t(`admin.daemonHealth.status.${status}`)}
        </span>
    );
}
