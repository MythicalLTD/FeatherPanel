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
// On narrow screens the strip scrolls sideways; bring the current tab into view without moving the page.
function keepInView(el: HTMLAnchorElement | null) {
    const list = el?.closest('ul');
    if (!el || !list || list.scrollWidth <= list.clientWidth) return;
    const item = el.parentElement ?? el;
    list.scrollLeft = item.offsetLeft - list.offsetLeft - 16;
}

export function NavigationHubTabs({ className }: { className?: string }) {
    const pathname = usePathname() ?? '';
    const { navigationItems } = useNavigation();
    const { t } = useTranslation();
    const hub = findActiveHub(navigationItems);
    if (!hub?.hubItems) return null;

    const pages = hub.hubItems;
    // The longest matching URL wins, so /admin/nodes/status is "Status", not also "Nodes". A page's
    // sub-pages (ticket settings: categories, priorities, statuses) count as that page.
    const matches = (url: string) =>
        pathname === url || (url !== '/admin' && url !== '/dashboard' && pathname.startsWith(url + '/'));
    const owner = new Map<string, string>();
    for (const page of pages) {
        owner.set(page.url, page.url);
        for (const child of page.children ?? []) owner.set(child.url, page.url);
    }
    const currentMatch = [...owner.keys()].filter(matches).sort((a, b) => b.length - a.length)[0];
    // Pages whose URL sits outside the item's own path (article editors) rely on the item's isActive.
    const currentUrl = currentMatch ? owner.get(currentMatch) : pages.find((page) => page.isActive)?.url;

    const tabs = [
        ...(hub.hubOverviewUrl
            ? [{ id: `${hub.id}-overview`, url: hub.hubOverviewUrl, name: t('navigation.hubOverview') }]
            : []),
        ...pages.map((page) => ({ id: page.id, url: page.url, name: page.name })),
    ];

    return (
        <nav aria-label={hub.name} className={cn('border-b border-[var(--fp-surface-border)]', className)}>
            <ul className='-mb-px flex items-center gap-x-5 overflow-x-auto [scrollbar-width:none] sm:flex-wrap sm:overflow-visible [&::-webkit-scrollbar]:hidden'>
                {tabs.map((tab) => {
                    const current = tab.url === hub.hubOverviewUrl ? pathname === tab.url : tab.url === currentUrl;
                    return (
                        <li key={tab.id} className='shrink-0'>
                            <Link
                                href={tab.url}
                                ref={current ? keepInView : undefined}
                                aria-current={current ? 'page' : undefined}
                                className={cn(
                                    'flex h-11 items-center border-b-2 text-[13px] whitespace-nowrap transition-colors sm:h-9',
                                    current
                                        ? 'border-primary text-foreground font-medium'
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
