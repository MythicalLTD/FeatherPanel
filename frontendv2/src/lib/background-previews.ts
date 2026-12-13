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

export type StaticBackgroundKind = 'gradient' | 'solid' | 'image';

export const STATIC_BACKGROUND_PREVIEWS: Record<Exclude<StaticBackgroundKind, 'image'>, string> = {
    gradient:
        'linear-gradient(135deg, hsl(var(--primary) / 0.35) 0%, hsl(var(--primary) / 0.08) 50%, hsl(var(--primary) / 0.35) 100%)',
    solid: 'hsl(var(--background))',
};
