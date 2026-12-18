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

import * as React from 'react';
import { cn } from '@/lib/utils';

export interface InputProps extends Omit<React.InputHTMLAttributes<HTMLInputElement>, 'size'> {
    /** Visual error state; string also renders an error message below the field. */
    error?: boolean | string;
    label?: string;
    description?: string;
    icon?: React.ReactNode;
    /** `surface`: opaque card fill and hairline border, for fields that sit directly on the page (list search bars). */
    variant?: 'default' | 'surface';
}

const Input = React.forwardRef<HTMLInputElement, InputProps>(
    ({ className, type, error, label, description, icon, id, variant = 'default', ...props }, ref) => {
        const hasError = Boolean(error);
        const errorMessage = typeof error === 'string' ? error : undefined;
        const inputId = id || (label ? `input-${label.replace(/\s+/g, '-').toLowerCase()}` : undefined);

        const field = (
            <div className={cn('w-full min-w-0', icon && 'group relative')}>
                {icon && (
                    <div className='text-muted-foreground group-focus-within:text-foreground absolute top-1/2 left-3 z-10 -translate-y-1/2 transition-colors [&>svg]:h-4 [&>svg]:w-4'>
                        {icon}
                    </div>
                )}
                <input
                    id={inputId}
                    type={type}
                    className={cn(
                        'placeholder:text-muted-foreground/60 text-foreground h-9 w-full rounded-md border py-2 text-sm transition-colors duration-150 focus:ring-2 focus:outline-none disabled:cursor-not-allowed disabled:opacity-50',
                        variant === 'surface' ? 'fp-surface-field' : 'bg-foreground/[0.02]',
                        icon ? 'pr-3 pl-9' : 'px-3',
                        hasError
                            ? 'border-destructive focus:border-destructive focus:ring-destructive/20'
                            : variant === 'surface'
                              ? 'focus:border-primary/60 focus:ring-primary/15'
                              : 'border-border focus:border-primary/60 focus:ring-primary/15 hover:border-foreground/20',
                        className,
                    )}
                    ref={ref}
                    aria-invalid={hasError || undefined}
                    {...props}
                />
            </div>
        );

        if (!label && !description && !errorMessage) {
            return field;
        }

        return (
            <div className='w-full'>
                {label && (
                    <label htmlFor={inputId} className='text-foreground mb-1.5 block text-sm font-medium'>
                        {label}
                    </label>
                )}
                {description && <p className='text-muted-foreground mb-1.5 text-xs'>{description}</p>}
                {field}
                {errorMessage && (
                    <p className='text-destructive mt-2 flex items-center gap-1 text-sm' role='alert'>
                        {errorMessage}
                    </p>
                )}
            </div>
        );
    },
);
Input.displayName = 'Input';

export { Input };
