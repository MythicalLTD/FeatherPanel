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

import { ServerCog } from 'lucide-react';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/contexts/TranslationContext';

/** Marks a server or VDS that belongs to the panel itself instead of a user account. */
export function SystemBadge({ className }: { className?: string }) {
    const { t } = useTranslation();

    return (
        <span
            title={t('admin.system_resources.badge_hint')}
            className={cn(
                'border-primary/30 bg-primary/10 text-primary inline-flex shrink-0 items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-semibold',
                className,
            )}
        >
            <ServerCog className='h-3 w-3' aria-hidden='true' />
            {t('admin.system_resources.badge')}
        </span>
    );
}
