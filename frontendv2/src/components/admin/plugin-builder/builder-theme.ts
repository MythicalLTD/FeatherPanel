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

export type BuilderTheme = 'light' | 'dark';

/** Isolate a preview or canvas so it can follow (or override) the panel theme via CSS variables. */
export function builderThemeProps(theme: BuilderTheme): {
    className: string;
    'data-fp-theme': BuilderTheme;
    'data-fos-theme': BuilderTheme;
    style: { colorScheme: BuilderTheme };
} {
    return {
        className: cn(theme),
        'data-fp-theme': theme,
        'data-fos-theme': theme,
        style: { colorScheme: theme },
    };
}
