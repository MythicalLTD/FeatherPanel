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

import { lazy, Suspense } from 'react';
import * as React from 'react';
import Link from 'next/link';
import axios from 'axios';
import { ArrowDownToLine, ArrowUpFromLine, CalendarDays, Loader2, Network, Server, AlertCircle } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageHeader } from '@/components/featherui/PageHeader';
import { PageCard } from '@/components/featherui/PageCard';
import type { BandwidthDay } from '@/components/bandwidth/BandwidthDailyChart';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';

// Loaded on demand so recharts isn't pulled in when this page is only prefetched.
const BandwidthDailyChart = lazy(() =>
    import('@/components/bandwidth/BandwidthDailyChart').then((m) => ({ default: m.BandwidthDailyChart })),
);

interface Traffic {
    rx_bytes: number;
    tx_bytes: number;
}

interface NodeTraffic extends Traffic {
    node_id: number;
    node_name: string | null;
}

interface ServerTraffic extends Traffic {
    server_id: number;
    uuid_short: string | null;
    name: string | null;
    node_id: number | null;
    /** The server now runs on a node this admin may not see. */
    hidden?: boolean;
}

interface Overview {
    timezone: string;
    from: string;
    to: string;
    node_id: number | null;
    days: BandwidthDay[];
    total: Traffic;
    today: Traffic;
    this_month: Traffic;
    nodes: NodeTraffic[];
    top_servers: ServerTraffic[];
    settings: { enabled: boolean };
}

const RANGES = [7, 30, 90, 365] as const;

function StatTile({ label, traffic }: { label: string; traffic: Traffic }) {
    const { t } = useTranslation();
    return (
        <div className='fp-surface-inset rounded-lg border p-4'>
            <p className='text-muted-foreground text-xs font-medium'>{label}</p>
            <p className='mt-1 text-2xl font-semibold'>{formatBytes(traffic.rx_bytes + traffic.tx_bytes, 2)}</p>
            <div className='text-muted-foreground mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs'>
                <span className='flex items-center gap-1'>
                    <ArrowDownToLine className='h-3.5 w-3.5 text-blue-500' />
                    {t('bandwidth.in_value', { value: formatBytes(traffic.rx_bytes, 2) })}
                </span>
                <span className='flex items-center gap-1'>
                    <ArrowUpFromLine className='h-3.5 w-3.5 text-emerald-500' />
                    {t('bandwidth.out_value', { value: formatBytes(traffic.tx_bytes, 2) })}
                </span>
            </div>
        </div>
    );
}

export default function AdminServerBandwidthPage() {
    const { t } = useTranslation();
    const [range, setRange] = React.useState<(typeof RANGES)[number]>(30);
    const [nodeId, setNodeId] = React.useState<string>('');
    const [nodeOptions, setNodeOptions] = React.useState<NodeTraffic[]>([]);
    const [data, setData] = React.useState<Overview | null>(null);
    const [loading, setLoading] = React.useState(true);
    const [error, setError] = React.useState<string | null>(null);

    React.useEffect(() => {
        let cancelled = false;
        // Results of the previous filter would show under the new one while it loads.
        setData(null);
        setLoading(true);
        setError(null);
        axios
            .get('/api/admin/bandwidth', { params: { days: range, node_id: nodeId || undefined } })
            .then(({ data: body }) => {
                if (cancelled || !body?.success) return;
                const overview = body.data as Overview;
                setData(overview);
                if (!nodeId) setNodeOptions(overview.nodes);
            })
            .catch((err) => {
                if (!cancelled) setError(getApiErrorMessage(err, t, 'adminServerBandwidth.fetchError'));
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
    }, [range, nodeId, t]);

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('adminServerBandwidth.title')}
                description={t('adminServerBandwidth.subtitle')}
                icon={Network}
                actions={
                    <div className='flex flex-wrap items-center gap-2'>
                        <select
                            className='fp-field'
                            value={nodeId}
                            onChange={(e) => setNodeId(e.target.value)}
                            aria-label={t('adminServerBandwidth.node_filter')}
                        >
                            <option value=''>{t('adminServerBandwidth.all_nodes')}</option>
                            {nodeOptions.map((n) => (
                                <option key={n.node_id} value={String(n.node_id)}>
                                    {n.node_name ?? t('adminServerBandwidth.node_fallback', { id: String(n.node_id) })}
                                </option>
                            ))}
                        </select>
                        <div className='bg-muted/40 flex rounded-lg p-0.5 text-xs font-medium'>
                            {RANGES.map((r) => (
                                <button
                                    key={r}
                                    type='button'
                                    onClick={() => setRange(r)}
                                    className={cn(
                                        'rounded-md px-3 py-1 transition-colors',
                                        range === r
                                            ? 'bg-background text-foreground shadow-sm'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    {t('bandwidth.range_days', { days: String(r) })}
                                </button>
                            ))}
                        </div>
                    </div>
                }
            />

            {error && (
                <div className='bg-destructive/10 border-destructive/20 flex items-center gap-2 rounded-lg border p-4'>
                    <AlertCircle className='text-destructive h-5 w-5' />
                    <p className='text-destructive text-sm font-medium'>{error}</p>
                </div>
            )}

            {data && !data.settings.enabled && (
                <div className='fp-surface-inset rounded-lg border p-4 text-sm'>
                    {t('adminServerBandwidth.disabled_note')}
                </div>
            )}

            {loading && !data ? (
                <div className='flex items-center justify-center p-12'>
                    <Loader2 className='text-primary h-8 w-8 animate-spin' />
                </div>
            ) : (
                data && (
                    <>
                        <div className='grid gap-4 md:grid-cols-3'>
                            <StatTile label={t('adminServerBandwidth.today')} traffic={data.today} />
                            <StatTile label={t('adminServerBandwidth.this_month')} traffic={data.this_month} />
                            <StatTile
                                label={t('adminServerBandwidth.range_total', { days: String(range) })}
                                traffic={data.total}
                            />
                        </div>

                        <PageCard
                            title={t('adminServerBandwidth.daily_title')}
                            description={t('bandwidth.utc_note')}
                            icon={CalendarDays}
                        >
                            <Suspense fallback={null}>
                                <BandwidthDailyChart days={data.days} from={data.from} to={data.to} />
                            </Suspense>
                        </PageCard>

                        <div className='grid gap-6 xl:grid-cols-2'>
                            <PageCard
                                title={t('adminServerBandwidth.per_node')}
                                description={t('adminServerBandwidth.per_node_description')}
                                icon={Network}
                            >
                                {data.nodes.length === 0 ? (
                                    <p className='text-muted-foreground py-6 text-center text-sm'>
                                        {t('bandwidth.chart.empty')}
                                    </p>
                                ) : (
                                    <table className='w-full text-sm'>
                                        <thead className='text-muted-foreground text-left text-xs'>
                                            <tr>
                                                <th className='py-2 font-medium'>
                                                    {t('adminServerBandwidth.col_node')}
                                                </th>
                                                <th className='py-2 text-right font-medium'>
                                                    {t('bandwidth.chart.in')}
                                                </th>
                                                <th className='py-2 text-right font-medium'>
                                                    {t('bandwidth.chart.out')}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {data.nodes.map((n) => (
                                                <tr key={n.node_id} className='border-border/40 border-t'>
                                                    <td className='py-2'>
                                                        {n.node_name ??
                                                            t('adminServerBandwidth.node_fallback', {
                                                                id: String(n.node_id),
                                                            })}
                                                    </td>
                                                    <td className='py-2 text-right'>{formatBytes(n.rx_bytes, 2)}</td>
                                                    <td className='py-2 text-right'>{formatBytes(n.tx_bytes, 2)}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                )}
                            </PageCard>

                            <PageCard
                                title={t('adminServerBandwidth.top_servers')}
                                description={t('adminServerBandwidth.top_servers_description')}
                                icon={Server}
                            >
                                {data.top_servers.length === 0 ? (
                                    <p className='text-muted-foreground py-6 text-center text-sm'>
                                        {t('bandwidth.chart.empty')}
                                    </p>
                                ) : (
                                    <table className='w-full text-sm'>
                                        <thead className='text-muted-foreground text-left text-xs'>
                                            <tr>
                                                <th className='py-2 font-medium'>
                                                    {t('adminServerBandwidth.col_server')}
                                                </th>
                                                <th className='py-2 text-right font-medium'>
                                                    {t('bandwidth.chart.in')}
                                                </th>
                                                <th className='py-2 text-right font-medium'>
                                                    {t('bandwidth.chart.out')}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {data.top_servers.map((s) => (
                                                <tr key={s.server_id} className='border-border/40 border-t'>
                                                    <td className='py-2'>
                                                        {s.name ? (
                                                            <Link
                                                                href={`/admin/servers/${s.server_id}/edit`}
                                                                className='hover:text-primary font-medium'
                                                            >
                                                                {s.name}
                                                            </Link>
                                                        ) : (
                                                            <span className='text-muted-foreground'>
                                                                {t(
                                                                    s.hidden
                                                                        ? 'adminServerBandwidth.hidden_server'
                                                                        : 'adminServerBandwidth.deleted_server',
                                                                    { id: String(s.server_id) },
                                                                )}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className='py-2 text-right'>{formatBytes(s.rx_bytes, 2)}</td>
                                                    <td className='py-2 text-right'>{formatBytes(s.tx_bytes, 2)}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                )}
                            </PageCard>
                        </div>
                    </>
                )
            )}
        </div>
    );
}
