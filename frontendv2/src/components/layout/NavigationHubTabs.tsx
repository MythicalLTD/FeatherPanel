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
import { findActiveHub } from '@/lib/navigationHubs';
import { PanelIcon } from '@/components/icons/PanelIcon';
import { cn } from '@/lib/utils';

/**
 * Tabs for the pages that share one sidebar entry (Network: allocations, subdomains, firewall...).
 * Renders nothing on pages that are not part of a hub, so headers can always include it.
 */
export function NavigationHubTabs({ className }: { className?: string }) {
    const pathname = usePathname() ?? '';
    const { navigationItems } = useNavigation();
    const hub = findActiveHub(navigationItems);
    if (!hub?.hubItems) return null;

    const isCurrent = (url: string) => pathname === url || pathname.startsWith(url + '/');

    return (
        <nav aria-label={hub.name} className={cn('-mx-1 overflow-x-auto', className)}>
            <ul className='flex min-w-max items-center gap-1 px-1'>
                {hub.hubItems.map((page) => {
                    const current = isCurrent(page.url);
                    return (
                        <li key={page.id}>
                            <Link
                                href={page.url}
                                aria-current={current ? 'page' : undefined}
                                className={cn(
                                    'flex h-8 items-center gap-1.5 rounded-md px-2.5 text-sm transition-colors',
                                    current
                                        ? 'bg-primary/10 text-foreground font-medium'
                                        : 'text-muted-foreground hover:bg-muted/60 hover:text-foreground',
                                )}
                            >
                                <PanelIcon source={page} size={14} label={page.name} className='shrink-0' />
                                {page.name}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
