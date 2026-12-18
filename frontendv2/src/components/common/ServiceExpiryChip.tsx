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

import { CalendarClock } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { cn } from '@/lib/utils';
import { formatDateInTz } from '@/lib/dateUtils';
import { daysUntilExpiry, formatExpiryAbsolute, getExpiryTone, type ExpiryTone } from '@/lib/service-expiry';

const toneClass: Record<ExpiryTone, string> = {
    expired: 'border-red-500/30 text-red-600 dark:text-red-400',
    warning: 'border-amber-500/30 text-amber-700 dark:text-amber-400',
    normal: 'border-border text-muted-foreground',
};

interface ServiceExpiryChipProps {
    expiresAt?: string | null;
    className?: string;
    /** Compact chips show the date without the time (e.g. cards and dense list rows). */
    compact?: boolean;
}

/**
 * Read-only badge for service `expires_at`. Renders nothing when unset.
 */
export function ServiceExpiryChip({ expiresAt, className, compact = false }: ServiceExpiryChipProps) {
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const days = daysUntilExpiry(expiresAt);
    const tone = getExpiryTone(days);
    const absolute = formatExpiryAbsolute(expiresAt, dateOpts);

    if (days === null || tone === null || !absolute) return null;

    const label =
        tone === 'expired'
            ? t('service_expiry.expired')
            : days === 0
              ? t('service_expiry.expires_today')
              : days <= 7
                ? t('service_expiry.expires_in_days', { days: String(days) })
                : t('service_expiry.expires_on', {
                      date: compact ? formatDateInTz(expiresAt, dateOpts) : absolute,
                  });

    const title =
        tone === 'expired'
            ? t('service_expiry.expired_hint', { date: absolute })
            : t('service_expiry.hint', { date: absolute });

    return (
        <span
            className={cn(
                'inline-flex h-6 max-w-full min-w-0 items-center gap-1.5 rounded-md border px-2 text-xs font-medium',
                toneClass[tone],
                className,
            )}
            title={title}
        >
            <CalendarClock className='h-3.5 w-3.5 shrink-0' aria-hidden />
            <span className='truncate tabular-nums'>{label}</span>
        </span>
    );
}
