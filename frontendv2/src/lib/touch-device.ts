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

// A tablet with a trackpad can report a fine primary pointer and still accept touch input.
export const TOUCH_DEVICE_QUERY = '(max-width: 768px), (any-pointer: coarse)';

export function isTouchDevice(): boolean {
    return typeof window !== 'undefined' && window.matchMedia(TOUCH_DEVICE_QUERY).matches;
}
