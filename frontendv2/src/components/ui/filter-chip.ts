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

/** Toggle chip used by filter rows (dashboard servers, activity categories, analytics ranges). */
export function filterChipClass(active: boolean | undefined, className?: string) {
    return cn(
        'inline-flex h-8 shrink-0 items-center gap-1.5 rounded-lg border px-2.5 text-xs font-medium whitespace-nowrap transition-colors',
        active
            ? 'border-foreground/20 bg-foreground/[0.06] text-foreground'
            : 'border-border/70 bg-background/40 text-muted-foreground hover:text-foreground hover:border-border',
        className,
    );
}
