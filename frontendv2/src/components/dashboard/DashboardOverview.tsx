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
import Link from 'next/link';
import { AlertOctagon, AlertTriangle, ArrowRight, Info, type LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';

/** Card used by every dashboard widget: title row with an optional link, then content. */
export function DashboardPanel({
    title,
    icon: Icon,
    count,
    badge,
    action,
    children,
    flush = false,
    className,
}: {
    title: string;
    icon?: LucideIcon;
    count?: number;
    /** Small chip next to the title (e.g. live indicator). */
    badge?: ReactNode;
    action?: { label: string; href: string };
    children: ReactNode;
    /** Rows run edge to edge (dividers) instead of sitting in a padded body. */
    flush?: boolean;
    className?: string;
}) {
    return (
        <section className={cn('fp-surface min-w-0 overflow-hidden rounded-lg border', className)}>
            <header className='flex min-w-0 items-center justify-between gap-3 px-4 pt-3 pb-2'>
                <div className='flex min-w-0 items-center gap-2'>
                    {Icon && <Icon className='text-muted-foreground h-4 w-4 shrink-0' aria-hidden />}
                    <h2 className='truncate text-sm font-semibold'>{title}</h2>
                    {typeof count === 'number' && (
                        <span className='text-muted-foreground text-xs tabular-nums'>{count}</span>
                    )}
                    {badge}
                </div>
                {action && (
                    <Link
                        href={action.href}
                        className='text-muted-foreground hover:text-foreground inline-flex shrink-0 items-center gap-1 text-xs font-medium'
                    >
                        {action.label}
                        <ArrowRight className='h-3 w-3' aria-hidden />
                    </Link>
                )}
            </header>
            <div className={cn(flush ? 'divide-border border-border divide-y border-t' : 'px-4 pb-4')}>{children}</div>
        </section>
    );
}

export interface DashboardStatItem {
    key: string;
    icon: LucideIcon;
    label: string;
    value: string;
    hint?: string;
    tone?: 'default' | 'warning';
    href: string;
    /** Running out of total: draws a thin segmented status bar under the number. */
    running?: number;
    total?: number;
}

const BAND_COLS: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'grid-cols-2',
    3: 'grid-cols-1 sm:grid-cols-3',
    4: 'grid-cols-2 lg:grid-cols-4',
};

function bandBorders(i: number, n: number): string {
    const out: string[] = [];
    if (n === 2) {
        if (i === 1) out.push('border-l');
    } else if (n === 3) {
        if (i > 0) out.push('border-t sm:border-t-0 sm:border-l');
    } else if (n >= 4) {
        if (i % 2 === 1) out.push('border-l');
        if (i >= 2) out.push('border-t lg:border-t-0');
        if (i > 0) out.push('lg:border-l');
    }
    return out.join(' ');
}

function StatusSegments({ running, total }: { running: number; total: number }) {
    const max = Math.min(total, 24);
    const lit = total > 0 ? Math.round((running / total) * max) : 0;
    return (
        <span className='mt-3 flex h-1.5 gap-0.5' aria-hidden>
            {Array.from({ length: max }, (_, i) => (
                <span key={i} className={cn('min-w-0 flex-1 rounded-full', i < lit ? 'bg-emerald-500' : 'bg-muted')} />
            ))}
        </span>
    );
}

/** One card split into cells: the headline counts of the dashboard, in the same style as the admin KPIs. */
export function DashboardStatBand({ items, compact = false }: { items: DashboardStatItem[]; compact?: boolean }) {
    if (items.length === 0) return null;
    return (
        <section
            className={cn(
                'fp-surface grid overflow-hidden rounded-lg border [&>*]:border-[var(--fp-surface-border)]',
                BAND_COLS[items.length] ?? BAND_COLS[4],
            )}
        >
            {items.map(({ key, icon: Icon, label, value, hint, tone, href, running, total }, i) => (
                <Link
                    key={key}
                    href={href}
                    className={cn(
                        'group hover:bg-muted/30 flex min-w-0 flex-col transition-colors',
                        compact ? 'px-4 py-3' : 'px-5 py-4',
                        bandBorders(i, items.length),
                    )}
                >
                    <span className='flex min-w-0 items-center justify-between gap-2'>
                        <span className='text-muted-foreground flex min-w-0 items-center gap-2 text-xs font-medium'>
                            <Icon className='h-3.5 w-3.5 shrink-0' aria-hidden />
                            <span className='truncate'>{label}</span>
                        </span>
                        <ArrowRight
                            className='text-muted-foreground h-3.5 w-3.5 shrink-0 opacity-0 transition-opacity group-hover:opacity-100'
                            aria-hidden
                        />
                    </span>
                    <span className={cn('mt-2 font-semibold tracking-tight', compact ? 'text-2xl' : 'text-3xl')}>
                        {value}
                    </span>
                    {typeof running === 'number' && typeof total === 'number' && total > 0 && (
                        <StatusSegments running={running} total={total} />
                    )}
                    {hint && (
                        <span
                            className={cn(
                                'mt-2 flex min-w-0 items-center gap-1.5 text-xs',
                                tone === 'warning' ? 'text-amber-600 dark:text-amber-400' : 'text-muted-foreground',
                            )}
                        >
                            {tone === 'warning' && (
                                <span className='h-1.5 w-1.5 shrink-0 rounded-full bg-amber-500' aria-hidden />
                            )}
                            <span className='truncate'>{hint}</span>
                        </span>
                    )}
                </Link>
            ))}
        </section>
    );
}

export type AttentionTone = 'danger' | 'warning' | 'info';

export interface AttentionItem {
    id: string;
    tone: AttentionTone;
    title: string;
    description?: string | null;
    href: string;
}

const TONES: Record<AttentionTone, { icon: LucideIcon; className: string }> = {
    danger: {
        icon: AlertOctagon,
        className: 'border-red-500/30 text-foreground [&>svg:first-child]:text-red-500',
    },
    warning: {
        icon: AlertTriangle,
        className: 'border-amber-500/30 text-foreground [&>svg:first-child]:text-amber-500',
    },
    info: {
        icon: Info,
        className: 'border-border text-foreground [&>svg:first-child]:text-sky-500',
    },
};

/** Items that need the user, worst first. Renders nothing when there are none. */
export function DashboardAttention({
    title,
    items,
    max = 4,
    moreLabel,
}: {
    title: string;
    items: AttentionItem[];
    max?: number;
    moreLabel?: (count: number) => string;
}) {
    if (items.length === 0) return null;
    const order: AttentionTone[] = ['danger', 'warning', 'info'];
    const sorted = [...items].sort((a, b) => order.indexOf(a.tone) - order.indexOf(b.tone));
    const shown = sorted.slice(0, max);
    const rest = sorted.length - shown.length;

    return (
        <section aria-label={title} className='space-y-2'>
            <h2 className='text-muted-foreground text-xs font-medium'>{title}</h2>
            <div className='grid gap-2 sm:grid-cols-2 xl:grid-cols-3'>
                {shown.map((item) => {
                    const tone = TONES[item.tone];
                    const Icon = tone.icon;
                    return (
                        <Link
                            key={item.id}
                            href={item.href}
                            className={cn(
                                'hover:bg-foreground/[0.03] flex min-w-0 items-start gap-3 rounded-lg border px-3 py-2.5 transition-colors',
                                tone.className,
                            )}
                        >
                            <Icon className='mt-0.5 h-4 w-4 shrink-0' aria-hidden />
                            <span className='min-w-0 flex-1'>
                                <span className='line-clamp-2 text-sm font-medium wrap-break-word'>{item.title}</span>
                                {item.description && (
                                    <span className='text-muted-foreground block truncate text-xs'>
                                        {item.description}
                                    </span>
                                )}
                            </span>
                            <ArrowRight className='mt-0.5 h-4 w-4 shrink-0 opacity-60' aria-hidden />
                        </Link>
                    );
                })}
            </div>
            {rest > 0 && moreLabel && <p className='text-muted-foreground text-xs'>{moreLabel(rest)}</p>}
        </section>
    );
}
