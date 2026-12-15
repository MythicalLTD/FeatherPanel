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
import { COLOUR_TONE_DOT, stripColourClasses, toneFromClasses } from '@/lib/status-tone';

interface BadgeProps extends React.HTMLAttributes<HTMLDivElement> {
    variant?: 'default' | 'secondary' | 'destructive' | 'outline';
}

/**
 * A small label. Status colour shows as a dot in front of the text, never as a tinted pill, so a
 * page of badges stays calm and every status reads the same way across the panel.
 */
export function Badge({ className, variant = 'default', children, ...props }: BadgeProps) {
    const tone = variant === 'destructive' ? 'critical' : toneFromClasses(className);
    const rest = stripColourClasses(className);

    const variants = {
        default: 'border-border text-foreground/85',
        secondary: 'border-transparent bg-secondary text-secondary-foreground',
        destructive: 'border-border text-foreground/85',
        outline: 'text-muted-foreground border-border',
    };

    return (
        <div
            className={cn(
                'focus:ring-ring inline-flex items-center gap-1.5 rounded-md border px-1.5 py-0.5 text-[11px] leading-none font-medium transition-colors focus:ring-2 focus:ring-offset-2 focus:outline-none',
                variants[variant],
                rest,
            )}
            {...props}
        >
            {tone ? (
                <span aria-hidden className={cn('h-1.5 w-1.5 shrink-0 rounded-full', COLOUR_TONE_DOT[tone])} />
            ) : null}
            {children}
        </div>
    );
}
