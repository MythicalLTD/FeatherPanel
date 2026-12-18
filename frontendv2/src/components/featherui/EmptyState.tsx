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
import { LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';

interface EmptyStateProps {
    title: string;
    description?: string;
    icon: LucideIcon;
    action?: React.ReactNode;
    className?: string;
}

export function EmptyState({ title, description, icon: Icon, action, className }: EmptyStateProps) {
    return (
        <div
            className={cn(
                'fp-surface fp-empty relative flex flex-col items-center justify-center gap-3 overflow-hidden rounded-lg border border-dashed px-4 py-12 text-center',
                className,
            )}
        >
            <Icon aria-hidden className='fp-empty-icon text-muted-foreground/70 h-6 w-6' strokeWidth={1.5} />
            <div className='max-w-sm space-y-1'>
                <h2 className='text-sm font-semibold'>{title}</h2>
                {description ? (
                    <p className='text-muted-foreground text-[13px] leading-relaxed'>{description}</p>
                ) : null}
            </div>
            {action && <div className='mt-1'>{action}</div>}
        </div>
    );
}
