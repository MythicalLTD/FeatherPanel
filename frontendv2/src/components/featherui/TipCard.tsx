/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
    40|by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

'use client';

import React, { createContext, useContext, type ComponentType } from 'react';
import { ChevronRight, Lightbulb, X } from 'lucide-react';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/contexts/TranslationContext';

interface TipCardProps {
    title?: React.ReactNode;
    icon?: ComponentType<{ className?: string }>;
    children: React.ReactNode;
    /** Tints the icon only; the card surface stays the same across variants. */
    variant?: 'default' | 'warning' | 'danger';
    className?: string;
}

const iconTone = {
    default: 'text-muted-foreground',
    warning: 'text-amber-500',
    danger: 'text-red-500',
};

/** Set by TipGrid: its tips render as plain entries of one panel instead of separate cards. */
const TipGroupContext = createContext(false);

/** The one "what is this page / tips" card used across the admin area. */
export function TipCard({ title, icon: Icon = Lightbulb, children, variant = 'default', className }: TipCardProps) {
    const grouped = useContext(TipGroupContext);
    return (
        <section className={cn('flex gap-3', grouped ? 'p-0' : 'fp-surface-solid rounded-lg border p-4', className)}>
            <Icon className={cn('mt-0.5 h-4 w-4 shrink-0', iconTone[variant])} />
            <div className='min-w-0 flex-1 space-y-1'>
                {title ? <h3 className='text-foreground text-sm font-medium'>{title}</h3> : null}
                <div className='text-muted-foreground text-[13px] leading-relaxed [&_li]:leading-relaxed [&_p]:text-[13px] [&_ul]:space-y-1'>
                    {children}
                </div>
            </div>
        </section>
    );
}

/**
 * Page tips, folded into one quiet disclosure at the bottom of the page. People who know the page
 * never see them; people who need them open them once.
 */
export function TipGrid({
    children,
    className,
    onDismiss,
    dismissLabel,
}: {
    children: React.ReactNode;
    className?: string;
    /** Shows a small close button in the summary row (for tips the user can hide for good). */
    onDismiss?: () => void;
    dismissLabel?: string;
}) {
    const { t } = useTranslation();
    const count = React.Children.toArray(children).filter(Boolean).length;
    if (count === 0) return null;
    return (
        <details className={cn('group fp-surface-solid rounded-lg border', className)}>
            <summary className='text-muted-foreground hover:text-foreground flex cursor-pointer list-none items-center gap-2 px-4 py-3 text-sm select-none [&::-webkit-details-marker]:hidden'>
                <Lightbulb className='h-4 w-4 shrink-0' aria-hidden />
                <span className='font-medium'>{t('ui.pageTips.summary')}</span>
                <span className='text-muted-foreground/70 text-xs'>
                    {t('ui.pageTips.count', { count: String(count) })}
                </span>
                <span className='ml-auto flex items-center gap-1'>
                    {onDismiss ? (
                        <button
                            type='button'
                            aria-label={dismissLabel}
                            title={dismissLabel}
                            onClick={(e) => {
                                e.preventDefault();
                                onDismiss();
                            }}
                            className='hover:bg-foreground/[0.06] hover:text-foreground flex h-6 w-6 items-center justify-center rounded-md transition-colors'
                        >
                            <X className='h-3.5 w-3.5' aria-hidden />
                        </button>
                    ) : null}
                    <ChevronRight className='h-4 w-4 shrink-0 transition-transform group-open:rotate-90' aria-hidden />
                </span>
            </summary>
            <TipGroupContext.Provider value={true}>
                <div className='grid gap-x-8 gap-y-5 border-t border-[var(--fp-surface-border)] px-4 py-4 md:grid-cols-2 xl:grid-cols-3'>
                    {children}
                </div>
            </TipGroupContext.Provider>
        </details>
    );
}
