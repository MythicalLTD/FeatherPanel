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

import { AdminWidgetLoading } from './AdminWidgetLoading';

import Link from 'next/link';

import { HardDrive } from 'lucide-react';
import { PageCard } from '@/components/featherui/PageCard';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';
import type { HealthNode } from '@/hooks/useSystemHealth';
import { Sensitive } from '@/components/common/Sensitive';

function LoadMeter({ label, percent }: { label: string; percent: number | null }) {
    const pct = percent ?? 0;
    const tone = pct > 90 ? 'bg-rose-500' : pct > 75 ? 'bg-amber-500' : 'bg-emerald-500';
    return (
        <div className='w-24 sm:w-28'>
            <div className='text-muted-foreground flex items-baseline justify-between gap-2 text-[11px]'>
                <span>{label}</span>
                <span className='text-foreground font-semibold tabular-nums'>
                    {percent === null ? '…' : `${percent}%`}
                </span>
            </div>
            <div className='bg-muted/60 mt-1 h-1.5 overflow-hidden rounded-full'>
                <div
                    className={cn('h-full rounded-full transition-[width] duration-500', tone)}
                    style={{ width: `${Math.min(100, pct)}%` }}
                />
            </div>
        </div>
    );
}

interface NodesOverviewWidgetProps {
    nodes: HealthNode[];
    loading: boolean;
    unavailable?: boolean;
}

export function NodesOverviewWidget({ nodes, loading, unavailable }: NodesOverviewWidgetProps) {
    const { t } = useTranslation();
    const list = nodes.slice(0, 6);
    return (
        <PageCard
            className='space-y-4 p-4 sm:p-5 [&>div:first-child]:flex-wrap [&>div:first-child]:gap-3 [&>div:first-child]:pb-4'
            title={t('admin.nodes_overview.title')}
            icon={HardDrive}
            description={t('admin.nodes_overview.description')}
            action={
                <Link
                    href='/admin/nodes/status'
                    className='text-muted-foreground hover:bg-accent hover:text-foreground inline-flex min-h-11 items-center rounded-lg px-2 text-xs font-medium transition-colors'
                >
                    {t('admin.nodes_overview.view_all')}
                </Link>
            }
        >
            {loading ? (
                <AdminWidgetLoading label={t('admin.nodes_overview.title')} />
            ) : unavailable ? (
                <p className='text-muted-foreground py-8 text-sm'>{t('admin.system_health.status.unavailable')}</p>
            ) : list.length === 0 ? (
                <div className='space-y-3 py-2 text-center'>
                    <p className='text-muted-foreground text-sm'>{t('admin.nodes_overview.empty')}</p>
                    <Link
                        href='/admin/nodes'
                        className='bg-secondary inline-flex min-h-11 items-center rounded-lg px-4 text-sm font-medium'
                    >
                        {t('admin.welcome.manage_nodes')}
                    </Link>
                </div>
            ) : (
                <div className='divide-border divide-y'>
                    {list.map((node) => {
                        const healthy = node.status === 'healthy';
                        const knownStatus = healthy || node.status === 'unhealthy';
                        const utilization = node.utilization;
                        const memoryPct =
                            utilization?.memory_total && typeof utilization.memory_used === 'number'
                                ? Math.round((utilization.memory_used / utilization.memory_total) * 100)
                                : null;
                        const cpu =
                            typeof utilization?.cpu_percent === 'number' ? Math.round(utilization.cpu_percent) : null;
                        return (
                            <Link
                                key={node.id}
                                href={`/admin/nodes/${node.id}/edit`}
                                className='hover:bg-muted/30 -mx-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-3 rounded-md px-2 py-3.5 transition-colors'
                            >
                                <div className='min-w-0 flex-1 basis-36 space-y-1'>
                                    <p className='text-sm font-medium wrap-break-word'>{node.name}</p>
                                    <p className='text-muted-foreground text-xs wrap-break-word'>
                                        <Sensitive>{node.fqdn}</Sensitive>
                                    </p>
                                    {typeof node.server_count === 'number' && (
                                        <p className='text-muted-foreground text-xs'>
                                            {t('admin.nodes_overview.servers_count', {
                                                count: String(node.server_count),
                                            })}
                                        </p>
                                    )}
                                </div>
                                <div className='flex flex-wrap items-center gap-4 text-xs'>
                                    {utilization && (
                                        <div className='flex gap-4'>
                                            <LoadMeter label='CPU' percent={cpu} />
                                            <LoadMeter label='RAM' percent={memoryPct} />
                                        </div>
                                    )}
                                    <span className='inline-flex min-w-[5.5rem] items-center gap-1.5 font-medium'>
                                        <span
                                            className={cn(
                                                'h-2 w-2 rounded-full',
                                                !knownStatus
                                                    ? 'bg-muted-foreground/50'
                                                    : healthy
                                                      ? 'bg-emerald-500'
                                                      : 'bg-red-500',
                                            )}
                                            aria-hidden
                                        />
                                        <span
                                            className={cn(
                                                !knownStatus
                                                    ? 'text-muted-foreground'
                                                    : healthy
                                                      ? 'text-foreground'
                                                      : 'text-red-700 dark:text-red-400',
                                            )}
                                        >
                                            {healthy
                                                ? t('admin.nodes_overview.healthy')
                                                : knownStatus
                                                  ? t('admin.nodes_overview.unhealthy')
                                                  : t('common.unknown')}
                                        </span>
                                    </span>
                                </div>
                            </Link>
                        );
                    })}
                </div>
            )}
        </PageCard>
    );
}
