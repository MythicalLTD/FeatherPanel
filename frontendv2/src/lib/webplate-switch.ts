/*
This file is part of FeatherPanel.
 */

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

export interface WebPlateOption {
    id: number;
    name: string;
    runtime?: string;
    docker_image?: string;
    startup?: string | null;
    container_port?: number;
}

/**
 * WebPlates a site can switch to. The node cannot change the runtime of a site, and it
 * cannot remove a startup command once the site has one.
 */
export function selectableWebPlates<T extends WebPlateOption>(
    plates: T[],
    current: T | undefined,
    ownStartup?: string | null,
): T[] {
    if (!current) return [];
    const runtime = (current.runtime || 'static').toLowerCase();
    const hasStartup = runtime !== 'static' && Boolean((ownStartup || current.startup || '').trim());

    return plates.filter(
        (plate) =>
            plate.id === current.id ||
            ((plate.runtime || 'static').toLowerCase() === runtime &&
                (!hasStartup || Boolean((plate.startup || '').trim()))),
    );
}
