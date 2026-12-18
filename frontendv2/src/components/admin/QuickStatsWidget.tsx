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
import { SkeletonLine } from './AdminWidgetLoading';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { getModuleForPath, getModuleStates } from '@/lib/modules';
import { cn } from '@/lib/utils';
import { AnimatedNumber } from '@/components/ui/animated-number';
import { Boxes, Cpu, HardDrive, Server, Sparkles, Users, type LucideIcon } from 'lucide-react';

/** Columns per visible tile count, so the row always spans the full width. */
const STAT_GRID: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'grid-cols-2',
    3: 'grid-cols-2 sm:grid-cols-3',
    4: 'grid-cols-2 lg:grid-cols-4',
    5: 'grid-cols-2 sm:grid-cols-3 2xl:grid-cols-5',
    6: 'grid-cols-2 sm:grid-cols-3 2xl:grid-cols-6',
};

interface QuickStatsWidgetProps {
    stats?: {
        servers: number;
        users: number;
        nodes: number;
        spells: number;
        vm_nodes: number;
        vm_instances: number;
    };
    loading?: boolean;
}

export function QuickStatsWidget({ stats, loading }: QuickStatsWidgetProps) {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const modules = getModuleStates(settings);

    const allItems = [
        {
            name: t('admin.stats.total_servers'),
            value: stats?.servers,
            href: '/admin/servers',
            icon: Server as LucideIcon,
        },
        {
            name: t('admin.stats.total_users'),
            value: stats?.users,
            href: '/admin/users',
            icon: Users as LucideIcon,
        },
        {
            name: t('admin.stats.total_nodes'),
            value: stats?.nodes,
            href: '/admin/nodes',
            icon: HardDrive as LucideIcon,
        },
        {
            name: t('admin.stats.total_spells'),
            value: stats?.spells,
            href: '/admin/spells',
            icon: Sparkles as LucideIcon,
        },
        {
            name: t('admin.stats.total_vm_nodes'),
            value: stats?.vm_nodes,
            href: '/admin/vds-nodes',
            icon: Cpu as LucideIcon,
        },
        {
            name: t('admin.stats.total_vm_instances'),
            value: stats?.vm_instances,
            href: '/admin/vm-instances',
            icon: Boxes as LucideIcon,
        },
    ];
    const items = allItems
        .map((item) => ({ ...item, module: getModuleForPath(item.href) }))
        .filter((item) => !item.module || modules[item.module]);

    // One strip of numbers with hairline dividers: no icon tiles, glows or lift on hover.
    return (
        <div
            className={cn('fp-surface grid overflow-hidden rounded-lg border', STAT_GRID[items.length] ?? STAT_GRID[6])}
        >
            {items.map((item, index) => (
                <Link
                    key={item.href}
                    href={item.href}
                    className={cn(
                        // Hairline dividers drawn to the top and left; the container clips the outer edges.
                        'group hover:bg-foreground/[0.02] relative flex min-w-0 items-center gap-3 px-4 py-3 shadow-[-1px_-1px_0_0_var(--fp-surface-border)] transition-colors',
                        // An odd tile left over in the two column phone grid takes the whole row.
                        items.length % 2 === 1 && index === items.length - 1 && 'col-span-2 sm:col-span-1',
                    )}
                >
                    <span className='fp-surface-inset text-muted-foreground group-hover:text-foreground flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border transition-colors'>
                        <item.icon className='h-4 w-4' aria-hidden />
                    </span>
                    <span className='min-w-0'>
                        <span className='block text-lg leading-tight font-semibold tracking-tight' aria-busy={loading}>
                            {loading ? (
                                <span className='flex h-6 items-center' role='status'>
                                    <SkeletonLine className='h-5 w-10' />
                                    <span className='sr-only'>{t('common.loading')}</span>
                                </span>
                            ) : typeof item.value === 'number' ? (
                                <AnimatedNumber value={item.value} />
                            ) : (
                                <span className='text-muted-foreground'>{t('common.nA')}</span>
                            )}
                        </span>
                        <span className='text-muted-foreground block truncate text-xs'>{item.name}</span>
                    </span>
                </Link>
            ))}
        </div>
    );
}
