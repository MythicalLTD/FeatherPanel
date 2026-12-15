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
import { getUsagePercentage, getProgressColor, getProgressWidth } from '@/lib/server-utils';

interface ResourceBarProps {
    label: string;
    used: number;
    limit: number;
    formatter?: (value: number) => string;
}

export function ResourceBar({ label, used, limit, formatter }: ResourceBarProps) {
    const percentage = getUsagePercentage(used, limit);
    const isUnlimited = limit === 0;

    return (
        <div className='flex min-w-0 flex-col gap-1'>
            <div className='flex min-w-0 items-center justify-between gap-2 text-xs'>
                <span className='text-muted-foreground shrink truncate'>{label}</span>
                <span className='text-foreground/80 max-w-[min(100%,11rem)] truncate text-right tabular-nums sm:max-w-none'>
                    {isUnlimited
                        ? `${formatter ? formatter(used) : used} / ∞`
                        : `${formatter ? formatter(used) : used} / ${formatter ? formatter(limit) : limit}`}
                </span>
            </div>
            <div className='bg-foreground/[0.07] h-1 overflow-hidden rounded-full'>
                <div
                    className={cn('h-full transition-all duration-500', getProgressColor(percentage, isUnlimited))}
                    style={{ width: getProgressWidth(used, limit) }}
                />
            </div>
        </div>
    );
}

/** One cell of the inset resource grid on server cards: label and percent, value, limit, meter. */
export function ResourceCell({
    label,
    used,
    limit,
    formatter,
    className,
    showPercent = true,
}: ResourceBarProps & { className?: string; showPercent?: boolean }) {
    const isUnlimited = limit === 0;
    const percentage = getUsagePercentage(used, limit);
    const format = (v: number) => (formatter ? formatter(v) : String(v));
    return (
        <div className={cn('flex min-w-0 flex-col gap-1 px-3 py-2.5', className)}>
            <div className='flex items-center justify-between gap-1 text-[11px] font-medium'>
                <span className='text-muted-foreground truncate'>{label}</span>
                {showPercent && !isUnlimited && (
                    <span className='text-muted-foreground tabular-nums'>{Math.round(percentage)}%</span>
                )}
            </div>
            <div className='truncate text-sm font-semibold'>{format(used)}</div>
            <div className='text-muted-foreground truncate text-[11px]'>/ {isUnlimited ? '∞' : format(limit)}</div>
            <div className='bg-foreground/[0.07] mt-0.5 h-1 overflow-hidden rounded-full'>
                <div
                    className={cn(
                        'h-full rounded-full transition-[width] duration-500',
                        isUnlimited ? 'bg-foreground/25' : getProgressColor(percentage),
                    )}
                    style={{ width: isUnlimited ? '0%' : getProgressWidth(used, limit) }}
                />
            </div>
        </div>
    );
}
