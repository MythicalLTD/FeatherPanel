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

import { Search } from 'lucide-react';
import { useGlobalSearch } from '@/contexts/GlobalSearchContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

/** Navbar search field. Kept apart from the dialog so the dialog can load on first open. */
export function GlobalSearchTrigger({
    variant = 'classic',
    className,
}: {
    variant?: 'classic' | 'modern';
    className?: string;
}) {
    const { setOpen } = useGlobalSearch();
    const { t } = useTranslation();
    const isModern = variant === 'modern';

    return (
        <button
            type='button'
            onClick={() => setOpen(true)}
            className={cn(
                'group text-muted-foreground hover:text-foreground focus-visible:ring-ring focus-visible:ring-offset-background @container flex min-w-0 items-center gap-2 transition-all focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none',
                isModern
                    ? 'bg-foreground/[0.03] hover:bg-foreground/[0.05] border-border w-full rounded-lg border px-2.5 py-1.5'
                    : 'fp-surface-inset hover:bg-accent/50 hidden w-full rounded-lg border px-3 py-2 md:flex',
                className,
            )}
            aria-label={t('globalSearch.open')}
        >
            <Search className='h-4 w-4 shrink-0 opacity-70' aria-hidden />
            <span className='truncate text-left text-[13px]'>{t('globalSearch.placeholder')}</span>
            <kbd
                className={cn(
                    'border-border ml-auto hidden shrink-0 rounded border px-1.5 py-px font-mono text-[11px] opacity-70 @[18rem]:inline',
                )}
            >
                {t('globalSearch.shortcut')}
            </kbd>
        </button>
    );
}
