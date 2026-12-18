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

import * as React from 'react';
import * as ProgressPrimitive from '@radix-ui/react-progress';

import { cn } from '@/lib/utils';

const Progress = React.forwardRef<
    React.ElementRef<typeof ProgressPrimitive.Root>,
    React.ComponentPropsWithoutRef<typeof ProgressPrimitive.Root> & { indicatorClassName?: string }
>(({ className, value, indicatorClassName, ...props }, ref) => {
    // Clamp so values >100% (e.g. disk over limit) don't produce invalid CSS like translateX(--197%)
    const clamped = Math.min(100, Math.max(0, value ?? 0));

    return (
        <ProgressPrimitive.Root
            ref={ref}
            className={cn('bg-foreground/[0.08] relative h-1.5 w-full overflow-hidden rounded-full', className)}
            {...props}
            value={clamped}
        >
            <ProgressPrimitive.Indicator
                className={cn(
                    'bg-primary h-full w-full flex-1 transition-transform duration-500 ease-out',
                    indicatorClassName,
                )}
                style={{ transform: `translateX(-${100 - clamped}%)` }}
            />
        </ProgressPrimitive.Root>
    );
});
Progress.displayName = ProgressPrimitive.Root.displayName;

export { Progress };
