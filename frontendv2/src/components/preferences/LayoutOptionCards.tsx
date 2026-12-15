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

import { Check } from 'lucide-react';
import { cn } from '@/lib/utils';

/** A labelled row of picture cards, for settings where seeing the result beats reading a name. */
export function VisualChoiceGroup({
    label,
    hint,
    columns = 2,
    children,
}: {
    label: string;
    hint?: string;
    columns?: 2 | 3;
    children: React.ReactNode;
}) {
    return (
        <div className='space-y-3'>
            <div>
                <p className='text-foreground text-sm font-medium'>{label}</p>
                {hint && <p className='text-muted-foreground mt-0.5 text-xs leading-relaxed'>{hint}</p>}
            </div>
            <div
                role='group'
                aria-label={label}
                className={cn('grid grid-cols-2 gap-3', columns === 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2')}
            >
                {children}
            </div>
        </div>
    );
}

export function VisualOption({
    active,
    onClick,
    label,
    hint,
    preview,
}: {
    active: boolean;
    onClick: () => void;
    label: string;
    hint?: string;
    preview: React.ReactNode;
}) {
    return (
        <button
            type='button'
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'group flex flex-col gap-2.5 rounded-lg border p-2.5 text-left transition-colors',
                active
                    ? 'border-primary bg-primary/[0.06]'
                    : 'border-border/60 hover:border-primary/40 hover:bg-muted/30',
            )}
        >
            {preview}
            <div className='flex items-start justify-between gap-2 px-0.5'>
                <div className='min-w-0'>
                    <p className={cn('text-sm font-medium', active ? 'text-foreground' : 'text-foreground/85')}>
                        {label}
                    </p>
                    {hint && <p className='text-muted-foreground mt-0.5 text-xs leading-snug'>{hint}</p>}
                </div>
                <span
                    className={cn(
                        'mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full border transition-colors',
                        active ? 'border-primary bg-primary text-primary-foreground' : 'border-border',
                    )}
                    aria-hidden
                >
                    {active && <Check className='h-2.5 w-2.5' strokeWidth={3} />}
                </span>
            </div>
        </button>
    );
}

/* Wireframes: plain blocks, with the part the setting changes drawn in the accent color. */

function Frame({ children, className }: { children: React.ReactNode; className?: string }) {
    return (
        <div
            className={cn(
                'border-border/60 bg-background/60 relative h-20 w-full overflow-hidden rounded-md border',
                className,
            )}
            aria-hidden
        >
            {children}
        </div>
    );
}

const block = 'bg-foreground/[0.12] absolute rounded-[2px]';
const accent = 'bg-primary/60 absolute rounded-[2px]';

/** Three short content lines inside the given box (percent insets). */
function ContentLines({ top, left, right }: { top: string; left: string; right: string }) {
    return (
        <div className='absolute flex flex-col gap-1' style={{ top, left, right }}>
            <div className='bg-foreground/[0.12] h-1.5 w-3/4 rounded-[2px]' />
            <div className='bg-foreground/[0.08] h-1.5 w-full rounded-[2px]' />
            <div className='bg-foreground/[0.08] h-1.5 w-5/6 rounded-[2px]' />
        </div>
    );
}

export function ShellWireframe({ variant }: { variant: 'modern' | 'classic' }) {
    if (variant === 'classic') {
        return (
            <Frame>
                <div className='bg-foreground/[0.14] border-border/60 absolute inset-x-0 top-0 h-3 border-b' />
                <div className='bg-primary/50 absolute top-3 bottom-0 left-0 w-[24%]' />
                <ContentLines top='34%' left='31%' right='8%' />
            </Frame>
        );
    }
    return (
        <Frame>
            <div className={cn(accent, 'top-1.5 bottom-1.5 left-1.5 w-[22%] rounded-[3px]')} />
            <div className={cn(block, 'top-1.5 right-1.5 left-[29%] h-2.5 rounded-[3px]')} />
            <ContentLines top='38%' left='31%' right='8%' />
        </Frame>
    );
}

export function SidebarPositionWireframe({ position }: { position: 'left' | 'right' | 'bottom' }) {
    if (position === 'bottom') {
        return (
            <Frame>
                <div className={cn(block, 'top-1.5 right-1.5 left-1.5 h-2.5')} />
                <ContentLines top='30%' left='10%' right='10%' />
                <div className='bg-primary/25 absolute bottom-1.5 left-1/2 flex -translate-x-1/2 gap-1 rounded-full p-1'>
                    {[0, 1, 2, 3, 4].map((i) => (
                        <div key={i} className='bg-primary/70 h-2 w-2 rounded-full' />
                    ))}
                </div>
            </Frame>
        );
    }
    const left = position === 'left';
    return (
        <Frame>
            <div className={cn(accent, 'top-1.5 bottom-1.5 w-[22%]', left ? 'left-1.5' : 'right-1.5')} />
            <div className={cn(block, 'top-1.5 h-2.5', left ? 'right-1.5 left-[29%]' : 'right-[29%] left-1.5')} />
            <ContentLines top='38%' left={left ? '31%' : '6%'} right={left ? '6%' : '31%'} />
        </Frame>
    );
}

export function TopBarWireframe({ sticky }: { sticky: boolean }) {
    return (
        <Frame>
            {/* Scrolled-down page: content runs under the top edge. */}
            <div className='absolute inset-x-2 flex flex-col gap-1' style={{ top: sticky ? '6px' : '-6px' }}>
                {[0, 1, 2, 3, 4, 5, 6].map((i) => (
                    <div
                        key={i}
                        className={cn(
                            'h-1.5 rounded-[2px]',
                            i % 3 === 0 ? 'bg-foreground/[0.12]' : 'bg-foreground/[0.08]',
                        )}
                        style={{ width: `${[70, 95, 85, 60, 90, 80, 75][i]}%` }}
                    />
                ))}
            </div>
            {sticky && <div className='bg-primary/60 border-background absolute inset-x-0 top-0 h-3 border-b' />}
            <div className='bg-foreground/[0.2] absolute top-[45%] right-0.5 h-5 w-0.5 rounded-full' />
        </Frame>
    );
}

export function ConsoleStatsWireframe({ layout }: { layout: 'top' | 'side' }) {
    const tiles = [0, 1, 2, 3];
    if (layout === 'side') {
        return (
            <Frame>
                <div className='bg-foreground/[0.1] absolute top-1.5 right-[30%] bottom-1.5 left-1.5 rounded-[3px]' />
                <div className='absolute top-1.5 right-1.5 bottom-1.5 flex w-[24%] flex-col gap-1'>
                    {tiles.map((i) => (
                        <div key={i} className='bg-primary/50 flex-1 rounded-[2px]' />
                    ))}
                </div>
            </Frame>
        );
    }
    return (
        <Frame>
            <div className='absolute top-1.5 right-1.5 left-1.5 flex h-3.5 gap-1'>
                {tiles.map((i) => (
                    <div key={i} className='bg-primary/50 flex-1 rounded-[2px]' />
                ))}
            </div>
            <div className='bg-foreground/[0.1] absolute top-7 right-1.5 bottom-1.5 left-1.5 rounded-[3px]' />
        </Frame>
    );
}

export function DensityWireframe({ density }: { density: 'compact' | 'comfortable' | 'spacious' }) {
    const rows = density === 'compact' ? 7 : density === 'comfortable' ? 5 : 4;
    const gap = density === 'compact' ? 'gap-1' : density === 'comfortable' ? 'gap-2' : 'gap-3';
    return (
        <Frame>
            <div className={cn('absolute inset-x-2.5 top-2 flex flex-col', gap)}>
                {Array.from({ length: rows }, (_, i) => (
                    <div key={i} className='flex items-center gap-1.5'>
                        <div className='bg-primary/50 h-1.5 w-1.5 shrink-0 rounded-[2px]' />
                        <div
                            className='bg-foreground/[0.12] h-1.5 rounded-[2px]'
                            style={{ width: `${[60, 80, 50, 70, 65, 75, 55][i]}%` }}
                        />
                    </div>
                ))}
            </div>
        </Frame>
    );
}
