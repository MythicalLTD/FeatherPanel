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
    default: 'bg-primary text-primary-foreground hover:bg-primary/90',
    destructive: 'bg-red-500/10 text-red-500 border border-red-500/20 hover:bg-red-500/20',
    outline:
        'border border-[var(--fp-surface-border)] bg-[hsl(var(--fp-surface-tint)/0.55)] hover:bg-primary/10 hover:border-primary/30 text-foreground',
    secondary: 'bg-secondary text-secondary-foreground hover:bg-secondary/80',
    ghost: 'hover:bg-accent hover:text-accent-foreground',
    link: 'text-primary underline-offset-4 hover:underline',
    warning: 'bg-orange-500/10 text-orange-500 border border-orange-500/20 hover:bg-orange-500/20',
    glass: 'border border-border/70 bg-background/70 text-foreground shadow-sm backdrop-blur-md hover:border-primary/40 hover:bg-background/90',
    plain: 'bg-transparent text-foreground hover:bg-accent hover:text-accent-foreground',
};

const sizes = {
    default: 'h-9 px-4',
    sm: 'h-8 rounded-md px-3 text-sm',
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
            'inline-flex items-center justify-center whitespace-nowrap rounded-lg text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 relative';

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
