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

import { useEffect, useState, type ReactNode } from 'react';
import { LayoutGrid, Search } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useGlobalSearch } from '@/contexts/GlobalSearchContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { cn } from '@/lib/utils';

const NAME_MARK = '\u0000';

/** Current time, refreshed on the minute (and every second while seconds are shown). */
export function useNow(intervalMs = 1000): Date | null {
    const [now, setNow] = useState<Date | null>(null);
    useEffect(() => {
        setNow(new Date());
        const timer = window.setInterval(() => setNow(new Date()), intervalMs);
        return () => window.clearInterval(timer);
    }, [intervalMs]);
    return now;
}

/** Hour of day in the user's time zone. */
export function hourIn(date: Date, timeZone: string): number {
    try {
        const hour = new Intl.DateTimeFormat('en-GB', { hour: 'numeric', hourCycle: 'h23', timeZone }).format(date);
        return Number.parseInt(hour, 10) % 24;
    } catch {
        return date.getHours();
    }
}

export function formatClock(date: Date, locale: string, timeZone: string, seconds = false): string {
    try {
        return new Intl.DateTimeFormat(locale, {
            hour: 'numeric',
            minute: '2-digit',
            ...(seconds ? { second: '2-digit' } : {}),
            timeZone,
        }).format(date);
    } catch {
        return date.toLocaleTimeString();
    }
}

export function formatLongDate(date: Date, locale: string, timeZone: string): string {
    try {
        return new Intl.DateTimeFormat(locale, { weekday: 'long', month: 'long', day: 'numeric', timeZone }).format(
            date,
        );
    } catch {
        return date.toDateString();
    }
}

interface DashboardHeroProps {
    panelName: string;
    /** Display name of the user, or null while the session loads. */
    name: string | null;
    subtitle: ReactNode;
    subtitleTone?: 'neutral' | 'good' | 'warning';
    onArrange?: () => void;
}

/** Page greeting: panel name, a hello with the user's name, the date and time, and search. */
export function DashboardHero({ panelName, name, subtitle, subtitleTone = 'neutral', onArrange }: DashboardHeroProps) {
    const { t } = useTranslation();
    const { setOpen } = useGlobalSearch();
    const { timeZone, locale } = useDateFormatOptions();
    const now = useNow(10_000);

    const hour = now ? hourIn(now, timeZone) : 12;
    const greetingKey =
        hour < 5
            ? 'dashboard.home.greeting_evening'
            : hour < 12
              ? 'dashboard.home.greeting_morning'
              : hour < 18
                ? 'dashboard.home.greeting_afternoon'
                : 'dashboard.home.greeting_evening';
    const [before, after] = name ? t(greetingKey, { name: NAME_MARK }).split(NAME_MARK) : ['', ''];

    return (
        <section data-tour='dashboard-hero' className='relative min-w-0 pt-1'>
            <div className='flex min-w-0 flex-col gap-3 sm:flex-row sm:items-end sm:justify-between'>
                <div className='min-w-0'>
                    <p className='text-muted-foreground truncate text-xs font-medium'>{panelName}</p>
                    <h1 className='mt-1 text-xl font-semibold tracking-tight wrap-break-word sm:text-[1.375rem]'>
                        {name === null ? (
                            <span
                                className='bg-muted/50 inline-block h-6 w-56 animate-pulse rounded-md align-middle'
                                aria-busy='true'
                            />
                        ) : name ? (
                            <>
                                {before}
                                <span>{name}</span>
                                {after}
                            </>
                        ) : (
                            t('dashboard.home.greeting_fallback')
                        )}
                    </h1>
                    {subtitle && (
                        <p className={cn('text-muted-foreground mt-1 flex items-center gap-2 text-sm')}>
                            {subtitleTone !== 'neutral' && (
                                <span
                                    aria-hidden
                                    className={cn(
                                        'h-1.5 w-1.5 shrink-0 rounded-full',
                                        subtitleTone === 'warning' ? 'bg-amber-500' : 'bg-emerald-500',
                                    )}
                                />
                            )}
                            {subtitle}
                        </p>
                    )}
                    <div className='mt-3 flex flex-wrap items-center gap-1.5'>
                        <button
                            type='button'
                            onClick={() => setOpen(true)}
                            className='border-border text-foreground/90 hover:bg-foreground/[0.05] inline-flex h-8 items-center gap-2 rounded-md border px-2.5 text-[13px] font-medium transition-colors'
                        >
                            <Search className='text-muted-foreground h-3.5 w-3.5' aria-hidden />
                            {t('dashboard.hero.jump')}
                            <kbd className='border-border text-muted-foreground hidden rounded border px-1 font-mono text-[10px] sm:inline'>
                                {t('dashboard.hero.jump_shortcut')}
                            </kbd>
                        </button>
                        {onArrange && (
                            <button
                                type='button'
                                data-tour='dashboard-arrange'
                                onClick={onArrange}
                                className='text-muted-foreground hover:text-foreground hover:bg-foreground/[0.05] inline-flex h-8 items-center gap-2 rounded-md px-2.5 text-[13px] font-medium transition-colors'
                            >
                                <LayoutGrid className='h-3.5 w-3.5' aria-hidden />
                                {t('dashboard.arrange.open')}
                            </button>
                        )}
                    </div>
                </div>
                <div className='shrink-0 sm:text-right' aria-live='off'>
                    <p className='text-foreground/90 text-sm font-medium tabular-nums'>
                        {now ? formatClock(now, locale, timeZone) : '\u00a0'}
                    </p>
                    <p className='text-muted-foreground text-xs'>
                        {now ? formatLongDate(now, locale, timeZone) : '\u00a0'}
                    </p>
                </div>
            </div>
        </section>
    );
}
