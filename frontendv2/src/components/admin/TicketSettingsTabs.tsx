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

import Link from 'next/link';
import { usePathname } from 'next/navigation';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

const TABS = [
    { href: '/admin/tickets/categories', key: 'navigation.items.ticketCategories' },
    { href: '/admin/tickets/priorities', key: 'navigation.items.ticketPriorities' },
    { href: '/admin/tickets/statuses', key: 'navigation.items.ticketStatuses' },
] as const;

/**
 * The three ticket settings pages are one topic: a segmented switch between them, shown under the
 * page header so each one can be reached from the others (the hub tab opens the first).
 */
export function TicketSettingsTabs({ className }: { className?: string }) {
    const pathname = usePathname() ?? '';
    const { t } = useTranslation();
    return (
        <nav
            aria-label={t('navigation.items.ticketConfigs')}
            className={cn('fp-surface-field inline-flex flex-wrap gap-0.5 rounded-md border p-0.5', className)}
        >
            {TABS.map((tab) => {
                const current = pathname === tab.href || pathname.startsWith(`${tab.href}/`);
                return (
                    <Link
                        key={tab.href}
                        href={tab.href}
                        aria-current={current ? 'page' : undefined}
                        className={cn(
                            'inline-flex h-8 items-center rounded px-3 text-sm whitespace-nowrap transition-colors',
                            current
                                ? 'bg-foreground/[0.08] text-foreground font-medium'
                                : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {t(tab.key)}
                    </Link>
                );
            })}
        </nav>
    );
}
