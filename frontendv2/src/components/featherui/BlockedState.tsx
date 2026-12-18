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

import type { ComponentType, ReactNode } from 'react';
import { Lock } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

interface BlockedStateProps {
    title: string;
    description?: ReactNode;
    icon?: ComponentType<{ className?: string }>;
    actionLabel?: string;
    onAction?: () => void;
    className?: string;
}

/** Quiet full-page block for "no access" and "not found" screens. */
export function BlockedState({
    title,
    description,
    icon: Icon = Lock,
    actionLabel,
    onAction,
    className,
}: BlockedStateProps) {
    return (
        <div
            role='alert'
            className={cn('flex min-h-[320px] flex-col items-center justify-center px-4 py-16 text-center', className)}
        >
            <span className='fp-icon-tile mb-4 inline-flex h-9 w-9 items-center justify-center rounded-md'>
                <Icon className='h-4 w-4' aria-hidden />
            </span>
            <h1 className='text-foreground text-base font-semibold'>{title}</h1>
            {description ? <p className='text-muted-foreground mt-1 max-w-sm text-sm'>{description}</p> : null}
            {actionLabel && onAction ? (
                <Button variant='outline' className='mt-5' onClick={onAction}>
                    {actionLabel}
                </Button>
            ) : null}
        </div>
    );
}

export default BlockedState;
