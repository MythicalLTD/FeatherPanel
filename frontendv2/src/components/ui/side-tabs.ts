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

/**
 * Shared classes for the vertical section nav on long edit/settings pages. It mirrors the main
 * sidebar: no box around it, muted items, the active one gets a soft fill, a primary icon and a
 * short bar on the left. On phones the items wrap into rows instead.
 */
export const SIDE_TABS_LIST_MD =
    'h-auto w-full flex-row flex-wrap justify-start gap-1 rounded-none !border-transparent !bg-transparent p-0 md:flex-col md:items-stretch md:gap-0.5';

export const SIDE_TABS_LIST_LG =
    'h-auto w-full flex-row flex-wrap justify-start gap-1 rounded-none !border-transparent !bg-transparent p-0 lg:flex-col lg:items-stretch lg:gap-0.5';

export const SIDE_TAB_TRIGGER =
    'text-muted-foreground hover:bg-muted/60 hover:text-foreground data-[state=active]:bg-muted data-[state=active]:text-foreground before:bg-primary relative h-9 w-auto shrink-0 justify-start gap-2.5 rounded-md px-3 text-sm font-normal whitespace-nowrap before:absolute before:top-1/2 before:left-0 before:h-4 before:w-[3px] before:-translate-y-1/2 before:rounded-r-full before:opacity-0 data-[state=active]:font-medium md:data-[state=active]:before:opacity-100 [&_svg]:mr-0 data-[state=active]:[&_svg]:text-primary';
