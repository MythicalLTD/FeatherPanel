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
import { MODULE_BADGES, type PanelModule } from '@/lib/modules';

// One quiet tone for every module: the label tells them apart, colour would only add noise.
const MODULE_TONES: Record<PanelModule, string> = {
    game: 'text-muted-foreground ring-border',
    web: 'text-muted-foreground ring-border',
    vds: 'text-muted-foreground ring-border',
};

/** Small GAME / WEB / VDS tag. Same look in sidebars, command palette and dashboard. */
export function ModuleBadge({ module, className }: { module: PanelModule; className?: string }) {
    return (
        <span
            className={cn(
                'inline-flex shrink-0 items-center rounded px-1 py-0.5 text-[11px] leading-none font-medium tracking-wide ring-1 ring-inset',
                MODULE_TONES[module],
                className,
            )}
        >
            {MODULE_BADGES[module]}
        </span>
    );
}
