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
        emerald: 'text-emerald-600 dark:text-emerald-400',
        blue: 'text-sky-600 dark:text-sky-400',
        purple: 'text-primary',
        amber: 'text-amber-600 dark:text-amber-400',
        red: 'text-red-600 dark:text-red-400',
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
                        'fp-icon-tile flex h-5 w-5 shrink-0 items-center justify-center rounded-md border text-[11px] font-medium md:h-6 md:w-6 md:text-xs',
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
