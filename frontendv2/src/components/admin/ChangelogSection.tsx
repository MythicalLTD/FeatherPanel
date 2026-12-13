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

import React from 'react';
import { cn } from '@/lib/utils';

interface ChangelogSectionProps {
    title: string;
    items: string[];
    color: 'emerald' | 'blue' | 'purple' | 'amber' | 'red';
    icon: string;
}

export function ChangelogSection({ title, items, color, icon }: ChangelogSectionProps) {
    if (!items || items.length === 0) return null;

    const colorClasses = {
        emerald: 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400',
        blue: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
        purple: 'text-primary bg-primary/10 border-primary/20',
        amber: 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
        red: 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400',
    };

    const dotClasses = {
        emerald: 'bg-emerald-500',
        blue: 'bg-sky-500',
        purple: 'bg-primary',
        amber: 'bg-amber-500',
        red: 'bg-red-500',
    };

    return (
        <div className='space-y-3 md:space-y-4'>
            <div className='flex items-center gap-2'>
                <div
                    className={cn(
                        'flex h-5 w-5 shrink-0 items-center justify-center rounded-md border text-[11px] font-medium md:h-6 md:w-6 md:text-xs',
                        colorClasses[color],
                    )}
                >
                    {icon}
                </div>
                <h4 className='text-foreground truncate text-sm font-semibold'>{title}</h4>
            </div>
            <ul className='space-y-2'>
                {items.map((item, index) => (
                    <li key={index} className='group flex items-start gap-2 md:gap-3'>
                        <div
                            className={cn(
                                'mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full opacity-40 transition-opacity group-hover:opacity-100',
                                dotClasses[color],
                            )}
                        />
                        <span className='wrap-break-words text-xs leading-relaxed md:text-sm'>{item}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}
