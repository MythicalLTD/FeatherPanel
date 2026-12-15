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

import type { ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';
import { ChevronRight, Loader2, User } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz } from '@/lib/dateUtils';
import { activityClockTime, activityDayKey, activityDayLabel } from '@/lib/activity-days';
import { cn } from '@/lib/utils';
import { COLOUR_TONE_TEXT, toneFromClasses } from '@/lib/status-tone';
import { FallbackImg } from '@/components/ui/fallback-img';

export interface ActivityFeedRow {
    id: string | number;
    title: string;
    /** Short detail under the title, e.g. the file or schedule the event was about. */
    summary?: string;
    icon: LucideIcon;
    /** Colour classes for the icon tile; only success, warning and danger colours are kept (as icon colour). */
    iconClassName?: string;
    who: string;
    avatar?: string | null;
    /** Already masked when the user hides IPs. */
    ip?: ReactNode;
    timestamp?: string;
}

/** An activity log as rows grouped under day headers, in one card. */
export function ActivityFeed({
    rows,
    total,
    loading,
    onOpen,
}: {
    rows: ActivityFeedRow[];
    total: number;
    loading?: boolean;
    onOpen?: (id: ActivityFeedRow['id']) => void;
}) {
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();

    return (
        <div className='fp-surface overflow-hidden rounded-lg border'>
            <div className='text-muted-foreground border-border/60 flex items-center justify-between gap-2 border-b px-4 py-2.5 text-xs'>
                <span className='font-medium'>{t('serverActivities.eventCount', { count: String(total) })}</span>
                {loading && <Loader2 className='h-3.5 w-3.5 animate-spin' aria-hidden />}
            </div>
            <ul className={cn('transition-opacity', loading && 'opacity-60')}>
                {rows.map((row, index) => {
                    const Icon = row.icon;
                    const tone = toneFromClasses(row.iconClassName);
                    const showDay =
                        index === 0 || activityDayKey(rows[index - 1].timestamp) !== activityDayKey(row.timestamp);
                    const body = (
                        <>
                            <span
                                className={cn(
                                    'fp-icon-tile flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border',
                                )}
                            >
                                <Icon className={cn('h-4 w-4', tone && COLOUR_TONE_TEXT[tone])} />
                            </span>
                            <span className='min-w-0 flex-1'>
                                <span className='block truncate text-sm font-medium'>{row.title}</span>
                                <span className='text-muted-foreground flex min-w-0 items-center gap-1.5 text-xs'>
                                    <span className='shrink-0 sm:hidden'>{row.who}</span>
                                    {row.summary && <span className='shrink-0 sm:hidden'>·</span>}
                                    {row.summary && <span className='truncate'>{row.summary}</span>}
                                </span>
                            </span>
                            <span className='hidden w-36 shrink-0 items-center gap-2 sm:flex'>
                                <FallbackImg
                                    src={row.avatar}
                                    className='h-5 w-5 rounded-full'
                                    fallback={
                                        <span className='bg-muted text-muted-foreground flex h-5 w-5 items-center justify-center rounded-full'>
                                            <User className='h-3 w-3' />
                                        </span>
                                    }
                                />
                                <span className='truncate text-xs font-medium'>{row.who}</span>
                            </span>
                            {row.ip && (
                                <span className='text-muted-foreground hidden w-28 shrink-0 truncate font-mono text-xs lg:block'>
                                    {row.ip}
                                </span>
                            )}
                            <time
                                dateTime={row.timestamp}
                                title={row.timestamp ? formatDateTimeInTz(row.timestamp, dateOpts) : undefined}
                                className='text-muted-foreground w-20 shrink-0 text-right text-xs tabular-nums sm:w-24'
                            >
                                {activityClockTime(row.timestamp)}
                            </time>
                            {onOpen && (
                                <ChevronRight className='text-muted-foreground/60 hidden h-4 w-4 shrink-0 sm:block' />
                            )}
                        </>
                    );
                    return (
                        <li key={row.id} className='border-border/50 [&:not(:first-child)]:border-t'>
                            {showDay && (
                                <div className='bg-muted/30 text-muted-foreground border-border/50 border-b px-4 py-1.5 text-[11px] font-semibold tracking-wide uppercase'>
                                    {activityDayLabel(row.timestamp, t)}
                                </div>
                            )}
                            {onOpen ? (
                                <button
                                    type='button'
                                    onClick={() => onOpen(row.id)}
                                    aria-label={`${row.title}, ${t('serverActivities.viewDetails')}`}
                                    className='hover:bg-primary/5 focus-visible:bg-primary/5 flex w-full items-center gap-3 px-4 py-2.5 text-left transition-colors outline-none'
                                >
                                    {body}
                                </button>
                            ) : (
                                <div className='flex items-center gap-3 px-4 py-2.5'>{body}</div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
