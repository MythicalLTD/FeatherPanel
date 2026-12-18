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

import { useEffect } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import { ChevronRight, LayoutGrid } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useNavigation } from '@/hooks/useNavigation';
import { PageHeader } from '@/components/featherui/PageHeader';
import { EmptyState } from '@/components/featherui/EmptyState';
import { PanelIcon } from '@/components/icons/PanelIcon';
import { ModuleBadge } from '@/components/ui/module-badge';

/**
 * Overview of one admin section (Users & access, Nodes, Settings...): every page of the section
 * with one line on what it is for. The sidebar shows the section once; this page and the tabs at
 * the top of each page are how its pages are reached.
 */
export default function AdminSectionPage() {
    const { t } = useTranslation();
    const router = useRouter();
    const params = useParams<{ hub: string }>();
    const hubId = params?.hub ?? '';
    const { navigationItems, navReady } = useNavigation();

    const hub = navigationItems.find((item) => item.hub === hubId && item.hubItems?.length);
    // A section with a single page the admin can open has no overview: go straight to that page.
    const lonePage = hub ? null : navigationItems.find((item) => item.hub === hubId && !item.hubItems);

    useEffect(() => {
        if (navReady && lonePage) router.replace(lonePage.url);
    }, [navReady, lonePage, router]);

    if (!navReady || lonePage) return null;

    if (!hub?.hubItems) {
        return (
            <EmptyState
                icon={LayoutGrid}
                title={t('navigation.hubOverviewEmpty.title')}
                description={t('navigation.hubOverviewEmpty.description')}
            />
        );
    }

    // The module tag only helps when a section mixes game, VDS and web hosting pages.
    const showModule = new Set(hub.hubItems.map((page) => page.module).filter(Boolean)).size > 1;

    return (
        <div className='space-y-6'>
            <PageHeader title={hub.name} description={hub.description} />
            <ul className='grid gap-3 sm:grid-cols-2 xl:grid-cols-3'>
                {hub.hubItems.map((page) => (
                    <li key={page.id}>
                        <Link
                            href={page.url}
                            className='group fp-surface fp-surface-interactive flex h-full items-start gap-3 rounded-lg border p-4'
                        >
                            <span className='fp-icon-tile flex h-8 w-8 shrink-0 items-center justify-center rounded-md'>
                                <PanelIcon source={page} size={16} label={page.name} className='shrink-0' />
                            </span>
                            <span className='min-w-0 flex-1 space-y-1'>
                                <span className='flex items-center gap-2'>
                                    <span className='text-foreground truncate text-sm font-medium'>{page.name}</span>
                                    {showModule && page.module ? <ModuleBadge module={page.module} /> : null}
                                </span>
                                {page.description ? (
                                    <span className='text-muted-foreground line-clamp-2 block text-[13px] leading-snug'>
                                        {page.description}
                                    </span>
                                ) : null}
                            </span>
                            <ChevronRight
                                className='text-muted-foreground/50 group-hover:text-foreground mt-2 h-4 w-4 shrink-0 transition-colors'
                                aria-hidden
                            />
                        </Link>
                    </li>
                ))}
            </ul>
        </div>
    );
}
