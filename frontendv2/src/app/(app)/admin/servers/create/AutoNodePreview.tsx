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

import { useEffect, useState } from 'react';
import axios from 'axios';
import { Loader2, Server, TriangleAlert, Gauge } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Progress } from '@/components/ui/progress';
import { Sensitive } from '@/components/common/Sensitive';
import { maskEndpoint } from '@/lib/ip-mask';
import { cn } from '@/lib/utils';

export interface PlacementCandidate {
    node_id: number;
    name: string;
    location_id: number;
    /** Lower is better: 0 is idle, 1 is full. */
    score: number;
    /** 'live' = CPU/RAM/disk readings of the node, 'allocation' = share of the node promised to servers. */
    source: 'live' | 'allocation';
    load: { cpu?: number; memory?: number; disk?: number } | null;
    allocated: { memory?: number; disk?: number };
    server_count: number;
    free_allocations: number;
}

export interface PlacementPreview {
    node: PlacementCandidate | null;
    allocation: { id: number; ip: string; port: number } | null;
    ranked: PlacementCandidate[];
    excluded: { node_id: number; name: string; reason: string }[];
}

interface PreviewParams {
    locationId: number | null;
    memory: number;
    disk: number;
}

type PreviewState =
    { status: 'idle' } | { status: 'loading' } | { status: 'error' } | { status: 'ready'; data: PlacementPreview };

/** Asks the panel which node an "auto" create would use, again whenever the inputs change. */
export function usePlacementPreview({ locationId, memory, disk }: PreviewParams, enabled: boolean): PreviewState {
    const [state, setState] = useState<PreviewState>({ status: 'idle' });

    useEffect(() => {
        if (!enabled || !locationId) {
            setState({ status: 'idle' });
            return;
        }
        let cancelled = false;
        // Inputs changed: the previous result belongs to the old inputs, so show loading until the new one arrives.
        setState({ status: 'loading' });
        const timer = window.setTimeout(() => {
            axios
                .get('/api/admin/servers/placement/preview', {
                    params: { location_id: locationId, memory: Math.max(0, memory), disk: Math.max(0, disk) },
                })
                .then(({ data }) => {
                    if (!cancelled) setState({ status: 'ready', data: data.data as PlacementPreview });
                })
                .catch(() => {
                    if (!cancelled) setState({ status: 'error' });
                });
        }, 350);
        return () => {
            cancelled = true;
            window.clearTimeout(timer);
        };
    }, [enabled, locationId, memory, disk]);

    return state;
}

function pct(value: number | undefined): number | null {
    return typeof value === 'number' ? Math.round(value * 100) : null;
}

interface AutoNodePreviewProps {
    state: PreviewState;
    /** Show the other nodes and why some were skipped. */
    detailed?: boolean;
}

export function AutoNodePreview({ state, detailed = false }: AutoNodePreviewProps) {
    const { t } = useTranslation();

    if (state.status === 'idle') {
        return <p className='text-muted-foreground text-sm'>{t('admin.servers.form.auto_node.need_location')}</p>;
    }
    if (state.status === 'loading') {
        return (
            <div className='text-muted-foreground flex items-center gap-2 text-sm'>
                <Loader2 className='h-4 w-4 animate-spin' />
                {t('admin.servers.form.auto_node.loading')}
            </div>
        );
    }
    if (state.status === 'error') {
        return (
            <div className='flex items-start gap-2 text-sm text-amber-600 dark:text-amber-400'>
                <TriangleAlert className='mt-0.5 h-4 w-4 shrink-0' />
                {t('admin.servers.form.auto_node.error')}
            </div>
        );
    }

    const { node, allocation, ranked } = state.data;
    // Nodes outside the chosen location are not interesting; the rest explain why a node was passed over.
    const excluded = state.data.excluded.filter((row) => row.reason !== 'location' && row.reason !== 'not_in_pool');

    return (
        <div className='space-y-4'>
            {node ? (
                <div className='border-border/50 bg-muted/20 rounded-xl border p-4'>
                    <div className='flex flex-wrap items-center justify-between gap-2'>
                        <div className='flex items-center gap-2'>
                            <Server className='text-primary h-4 w-4' />
                            <span className='text-muted-foreground text-sm'>
                                {t('admin.servers.form.auto_node.chosen')}
                            </span>
                            <span className='text-foreground font-semibold'>{node.name}</span>
                        </div>
                        {allocation ? (
                            <span className='text-muted-foreground text-xs'>
                                {t('admin.servers.form.auto_node.allocation')}{' '}
                                <Sensitive>{maskEndpoint(allocation.ip, allocation.port, false)}</Sensitive>
                            </span>
                        ) : null}
                    </div>
                    <p className='text-muted-foreground mt-1 text-xs'>
                        {node.source === 'live'
                            ? t('admin.servers.form.auto_node.source_live')
                            : t('admin.servers.form.auto_node.source_allocation')}
                    </p>
                </div>
            ) : (
                <div className='flex items-start gap-2 rounded-xl border border-amber-500/40 bg-amber-500/5 p-4 text-sm'>
                    <TriangleAlert className='mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400' />
                    <p>{t('admin.servers.form.auto_node.none')}</p>
                </div>
            )}

            {detailed && ranked.length > 0 ? (
                <div className='space-y-2'>
                    <p className='text-muted-foreground flex items-center gap-1.5 text-xs font-medium uppercase'>
                        <Gauge className='h-3.5 w-3.5' />
                        {t('admin.servers.form.auto_node.ranking')}
                    </p>
                    {ranked.map((candidate, index) => {
                        const percent = Math.round(candidate.score * 100);
                        const details =
                            candidate.source === 'live'
                                ? [
                                      ['cpu', pct(candidate.load?.cpu)],
                                      ['ram', pct(candidate.load?.memory)],
                                      ['disk', pct(candidate.load?.disk)],
                                  ]
                                : [
                                      ['ram_allocated', pct(candidate.allocated.memory)],
                                      ['disk_allocated', pct(candidate.allocated.disk)],
                                  ];
                        return (
                            <div
                                key={candidate.node_id}
                                className={cn(
                                    'border-border/50 rounded-lg border p-3',
                                    index === 0 && 'border-primary/40 bg-primary/5',
                                )}
                            >
                                <div className='flex items-center justify-between gap-2 text-sm'>
                                    <span className='font-medium'>{candidate.name}</span>
                                    <span className='text-muted-foreground text-xs'>{percent}%</span>
                                </div>
                                <Progress value={percent} className='mt-2 h-1.5' />
                                <p className='text-muted-foreground mt-2 text-xs'>
                                    {details
                                        .filter(([, value]) => value !== null)
                                        .map(([key, value]) =>
                                            t(`admin.servers.form.auto_node.metric.${key}`, { value: String(value) }),
                                        )
                                        .join(' · ')}
                                </p>
                            </div>
                        );
                    })}
                </div>
            ) : null}

            {detailed && excluded.length > 0 ? (
                <div className='space-y-1'>
                    <p className='text-muted-foreground text-xs font-medium uppercase'>
                        {t('admin.servers.form.auto_node.skipped')}
                    </p>
                    {excluded.map((row) => (
                        <p key={row.node_id} className='text-muted-foreground text-xs'>
                            <span className='text-foreground font-medium'>{row.name}</span>
                            {' · '}
                            {t(`admin.servers.form.auto_node.reason.${row.reason}`)}
                        </p>
                    ))}
                </div>
            ) : null}
        </div>
    );
}
