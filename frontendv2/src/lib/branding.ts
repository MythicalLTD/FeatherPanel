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

import type { AppSettings } from '@/types/settings';

/** Public site of the panel brand. */
export const FEATHERPANEL_MARKETING_URL = process.env.NEXT_PUBLIC_BRAND_URL || 'https://workbestgames.com';

/** Brand shown in the UI. */
export const BRAND_NAME = 'WorkBestGames';

/**
 * Where users can download the source code of this modified panel (AGPL-3.0, section 13).
 * Must point to a publicly reachable copy of the code that is running.
 */
export const SOURCE_CODE_URL =
    process.env.NEXT_PUBLIC_SOURCE_CODE_URL || 'https://github.com/RafaelTuber/workbestgames-panel';

export function shouldShowPoweredBy(
    settings: Pick<AppSettings, 'branding_show_powered_by'> | null | undefined,
): boolean {
    return (settings?.branding_show_powered_by ?? 'true') === 'true';
}

export function shouldShowVersion(settings: Pick<AppSettings, 'branding_show_version'> | null | undefined): boolean {
    return (settings?.branding_show_version ?? 'true') === 'true';
}
