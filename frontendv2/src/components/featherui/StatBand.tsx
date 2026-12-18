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
import { cn } from '@/lib/utils';

export interface StatBandItem {
    key: string;
    label: string;
    icon?: LucideIcon;
    value: ReactNode;
    /** Small line under the value. */
    sub?: ReactNode;
    tone?: 'default' | 'warning' | 'danger';
    /** Filled out of total, drawn as segments (up to 24) under the value. */
    segments?: { filled: number; total: number };
    /** Percent (0-100) drawn as a thin meter under the value; ignored when segments are given. */
    meter?: number | null;
    /** `usage`: a high value is bad (default). `coverage`: a high value is good, e.g. 2FA adoption. */
    meterKind?: 'usage' | 'coverage';
    /** Makes the cell a button, e.g. to filter the list below by it. */
    onClick?: () => void;
    /** Marks a clickable cell as the filter in use. */
    active?: boolean;
}

const COLS: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'grid-cols-2',
    3: 'grid-cols-1 sm:grid-cols-3',
    4: 'grid-cols-2 lg:grid-cols-4',
};

function borders(i: number, n: number): string {
    if (n === 2) return i === 1 ? 'border-l' : '';
    if (n === 3) return i > 0 ? 'border-t sm:border-t-0 sm:border-l' : '';
    const out: string[] = [];
    if (i % 2 === 1) out.push('border-l');
    if (i >= 2) out.push('border-t lg:border-t-0');
    if (i > 0) out.push('lg:border-l');
    return out.join(' ');
}

function meterTone(percent: number, kind: 'usage' | 'coverage' = 'usage'): string {
    if (kind === 'coverage') return percent >= 50 ? 'bg-emerald-500' : 'bg-amber-500';
    if (percent >= 90) return 'bg-rose-500';
    if (percent >= 75) return 'bg-amber-500';
    return 'bg-emerald-500';
}

/** Headline numbers of a page as one card split into cells, in the style of the admin KPIs. */
export function StatBand({ items, className }: { items: StatBandItem[]; className?: string }) {
    if (items.length === 0) return null;
    const n = Math.min(items.length, 4);
    return (
        <section
            className={cn(
                'fp-surface grid overflow-hidden rounded-lg border [&>*]:border-[var(--fp-surface-border)]',
                COLS[n],
                className,
            )}
        >
            {items.slice(0, 4).map((item, i) => {
                const { key, label, icon: Icon, value, sub, tone = 'default', segments, meter, meterKind } = item;
                const body = (
                    <>
                        <span className='text-muted-foreground flex min-w-0 items-center gap-1.5 text-xs font-medium'>
                            {Icon && <Icon className='h-3.5 w-3.5 shrink-0' aria-hidden />}
                            <span className='truncate'>{label}</span>
                        </span>
                        <span
                            className={cn(
                                'mt-1.5 truncate text-2xl font-semibold tracking-tight',
                                tone === 'warning' && 'text-amber-600 dark:text-amber-400',
                                tone === 'danger' && 'text-destructive',
                            )}
                        >
                            {value}
                        </span>
                        {segments && segments.total > 0 ? (
                            <span className='mt-2 flex h-1.5 gap-0.5' aria-hidden>
                                {Array.from({ length: Math.min(segments.total, 24) }, (_, s) => {
                                    const max = Math.min(segments.total, 24);
                                    const lit = Math.round(
                                        (Math.min(segments.filled, segments.total) / segments.total) * max,
                                    );
                                    return (
                                        <span
                                            key={s}
                                            className={cn(
                                                'min-w-0 flex-1 rounded-full',
                                                s < lit
                                                    ? segments.filled >= segments.total
                                                        ? 'bg-amber-500'
                                                        : 'bg-emerald-500'
                                                    : 'bg-muted',
                                            )}
                                        />
                                    );
                                })}
                            </span>
                        ) : typeof meter === 'number' ? (
                            <span className='bg-muted mt-2 h-1.5 overflow-hidden rounded-full' aria-hidden>
                                <span
                                    className={cn('block h-full rounded-full', meterTone(meter, meterKind))}
                                    style={{ width: `${Math.max(0, Math.min(100, meter))}%` }}
                                />
                            </span>
                        ) : null}
                        {sub && <span className='text-muted-foreground mt-1.5 truncate text-xs'>{sub}</span>}
                    </>
                );
                const cell = cn('flex min-w-0 flex-col px-4 py-3.5 text-left sm:px-5', borders(i, n));
                if (!item.onClick) {
                    return (
                        <div key={key} className={cell}>
                            {body}
                        </div>
                    );
                }
                return (
                    <button
                        key={key}
                        type='button'
                        onClick={item.onClick}
                        aria-pressed={item.active}
                        className={cn(
                            cell,
                            'hover:bg-muted/40 focus-visible:ring-ring relative transition-colors focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset',
                            item.active &&
                                'bg-muted/50 after:bg-primary after:absolute after:inset-x-0 after:bottom-0 after:h-0.5',
                        )}
                    >
                        {body}
                    </button>
                );
            })}
        </section>
    );
}
