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
import { useNavigation } from '@/hooks/useNavigation';
import { useTranslation } from '@/contexts/TranslationContext';
import { findActiveHub } from '@/lib/navigationHubs';
import { cn } from '@/lib/utils';

/**
 * Tabs for the pages that share one sidebar entry (Network: allocations, subdomains, firewall...).
 * Renders nothing on pages that are not part of a hub, so headers can always include it.
 */
export function NavigationHubTabs({ className }: { className?: string }) {
    const pathname = usePathname() ?? '';
    const { navigationItems } = useNavigation();
    const { t } = useTranslation();
    const hub = findActiveHub(navigationItems);
    if (!hub?.hubItems) return null;

    const pages = hub.hubItems;
    // The longest matching URL wins, so /admin/nodes/status is "Status", not also "Nodes".
    const currentUrl = pages
        .map((page) => page.url)
        .filter(
            (url) => pathname === url || (url !== '/admin' && url !== '/dashboard' && pathname.startsWith(url + '/')),
        )
        .sort((a, b) => b.length - a.length)[0];

    const tabs = [
        ...(hub.hubOverviewUrl
            ? [{ id: `${hub.id}-overview`, url: hub.hubOverviewUrl, name: t('navigation.hubOverview') }]
            : []),
        ...pages.map((page) => ({ id: page.id, url: page.url, name: page.name })),
    ];

    return (
        <nav aria-label={hub.name} className={cn('border-b border-[var(--fp-surface-border)]', className)}>
            <ul className='hide-scrollbar -mb-px flex items-center gap-5 overflow-x-auto'>
                {tabs.map((tab) => {
                    const current = tab.url === hub.hubOverviewUrl ? pathname === tab.url : tab.url === currentUrl;
                    return (
                        <li key={tab.id} className='shrink-0'>
                            <Link
                                href={tab.url}
                                aria-current={current ? 'page' : undefined}
                                className={cn(
                                    'flex h-9 items-center border-b-2 text-[13px] whitespace-nowrap transition-colors',
                                    current
                                        ? 'border-foreground text-foreground font-medium'
                                        : 'text-muted-foreground hover:text-foreground border-transparent',
                                )}
                            >
                                {tab.name}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
