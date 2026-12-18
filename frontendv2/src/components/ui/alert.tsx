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

import * as React from 'react';
import { cn } from '@/lib/utils';

const Alert = React.forwardRef<
    HTMLDivElement,
    React.HTMLAttributes<HTMLDivElement> & { variant?: 'default' | 'destructive' | 'warning' }
>(({ className, variant = 'default', ...props }, ref) => (
    <div
        ref={ref}
        role='alert'
        className={cn(
            'relative w-full rounded-lg border px-3.5 py-3 text-sm [&>svg]:absolute [&>svg]:top-3.5 [&>svg]:left-3.5 [&>svg]:h-4 [&>svg]:w-4 [&>svg~*]:pl-6',
            variant === 'default' && 'border-border text-foreground [&>svg]:text-muted-foreground',
            variant === 'destructive' &&
                'text-foreground border-red-500/30 [&_h5]:text-red-600 dark:[&_h5]:text-red-400 [&>svg]:text-red-600 dark:[&>svg]:text-red-400',
            variant === 'warning' &&
                'text-foreground border-amber-500/30 [&_h5]:text-amber-700 dark:[&_h5]:text-amber-400 [&>svg]:text-amber-600 dark:[&>svg]:text-amber-400',
            className,
        )}
        {...props}
    />
));
Alert.displayName = 'Alert';

const AlertTitle = React.forwardRef<HTMLParagraphElement, React.HTMLAttributes<HTMLHeadingElement>>(
    ({ className, ...props }, ref) => (
        <h5 ref={ref} className={cn('mb-1 leading-5 font-medium', className)} {...props} />
    ),
);
AlertTitle.displayName = 'AlertTitle';

const AlertDescription = React.forwardRef<HTMLParagraphElement, React.HTMLAttributes<HTMLParagraphElement>>(
    ({ className, ...props }, ref) => (
        <div ref={ref} className={cn('text-muted-foreground text-sm [&_p]:leading-relaxed', className)} {...props} />
    ),
);
AlertDescription.displayName = 'AlertDescription';

export { Alert, AlertTitle, AlertDescription };
