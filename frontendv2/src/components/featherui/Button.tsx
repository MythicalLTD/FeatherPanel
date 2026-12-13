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
import { cn } from '@/lib/utils';
import { Loader2 } from 'lucide-react';
import { Slot } from '@radix-ui/react-slot';

const variants = {
    // The fill casts its own colour: a shadow tinted with the primary hue, not a grey one.
    default: 'bg-primary text-primary-foreground shadow-sm shadow-primary/30 hover:bg-primary/90',
    destructive: 'bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/25 hover:bg-red-500/15',
    outline:
        'border border-[var(--fp-surface-border)] bg-[hsl(var(--fp-surface-tint))] hover:bg-foreground/[0.05] text-foreground',
    secondary: 'bg-secondary text-secondary-foreground hover:bg-secondary/80',
    ghost: 'hover:bg-foreground/[0.05] text-foreground',
    link: 'text-primary underline-offset-4 hover:underline',
    warning: 'bg-amber-500/10 text-amber-700 dark:text-amber-400 border border-amber-500/25 hover:bg-amber-500/15',
    // Kept for callers that ask for it; it is the outline button now that surfaces are flat.
    glass: 'border border-[var(--fp-surface-border)] bg-[hsl(var(--fp-surface-tint))] hover:bg-foreground/[0.05] text-foreground',
    plain: 'bg-transparent text-foreground hover:bg-foreground/[0.05]',
    /** Active state of a toggle or filter group: neutral, not a call to action. */
    selected: 'border border-foreground/20 bg-foreground/[0.08] text-foreground hover:bg-foreground/[0.1]',
};

const sizes = {
    default: 'h-9 px-3.5',
    sm: 'h-8 px-3 text-[13px]',
    lg: 'h-10 px-5 text-sm',
    icon: 'h-9 w-9',
};

export interface ButtonProps extends React.ButtonHTMLAttributes<HTMLButtonElement> {
    variant?: keyof typeof variants;
    size?: keyof typeof sizes;
    asChild?: boolean;
    loading?: boolean;
}

const Button = React.forwardRef<HTMLButtonElement, ButtonProps>(
    (
        { className, variant = 'default', size = 'default', asChild = false, loading, children, disabled, ...props },
        ref,
    ) => {
        const Comp = asChild ? Slot : 'button';
        const baseStyles =
            'inline-flex items-center justify-center whitespace-nowrap rounded-md text-sm font-medium transition-colors disabled:pointer-events-none [&_svg]:shrink-0 disabled:opacity-50 relative';

        return (
            <Comp
                className={cn(baseStyles, variants[variant], sizes[size], className)}
                ref={ref}
                disabled={disabled || loading}
                {...props}
            >
                {asChild ? (
                    children
                ) : (
                    <>
                        {loading && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                        {children}
                    </>
                )}
            </Comp>
        );
    },
);
Button.displayName = 'Button';

export { Button };
