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

export function DashboardStatTile({
    icon: Icon,
    label,
    value,
    hint,
    href,
    tone = 'default',
}: {
    icon: LucideIcon;
    label: string;
    value: string;
    hint?: string;
    href: string;
    tone?: 'default' | 'warning';
}) {
    return (
        <Link
            href={href}
            className='fp-surface fp-surface-interactive flex min-w-0 flex-col rounded-lg border p-3 sm:p-4'
        >
            <span className='flex min-w-0 items-center gap-2'>
                <Icon className='text-muted-foreground h-3.5 w-3.5 shrink-0' aria-hidden />
                <span className='text-muted-foreground truncate text-xs font-medium'>{label}</span>
            </span>
            <span className='mt-2 text-2xl font-semibold tracking-tight tabular-nums'>{value}</span>
            {hint && (
                <span
                    className={cn(
                        'mt-0.5 truncate text-xs',
                        tone === 'warning' ? 'text-amber-600 dark:text-amber-400' : 'text-muted-foreground',
                    )}
                >
                    {hint}
                </span>
            )}
        </Link>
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
