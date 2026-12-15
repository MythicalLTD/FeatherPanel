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

'use client';

import { useTranslation } from '@/contexts/TranslationContext';

/** "Team: Ops" chip for a VDS or WebSpace the user reaches through a team; nothing when there is none. */
export function TeamAccessBadge({ teams }: { teams?: { uuid: string; name: string }[] | null }) {
    const { t } = useTranslation();
    if (!teams || teams.length === 0) return null;
    return (
        <span
            className='border-border text-muted-foreground inline-flex h-6 items-center rounded-md border px-2 text-xs font-medium'
            title={teams.map((team) => team.name).join(', ')}
            data-testid='team-access-badge'
        >
            {t('servers.teamAccess', { team: teams[0].name })}
        </span>
    );
}
