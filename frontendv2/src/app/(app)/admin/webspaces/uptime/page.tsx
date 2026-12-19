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

import { useCallback, useEffect, useState } from 'react';
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { Activity, AlertTriangle, RefreshCw } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatRelativeTime } from '@/lib/dateUtils';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { DataTable } from '@/components/featherui/DataTable';
import { ErrorState } from '@/components/featherui/ErrorState';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ListPagination } from '@/components/featherui/ListPagination';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { StatusBadge } from '@/components/servers/StatusBadge';

const STATES = ['down', 'up', 'paused', 'unknown'] as const;
type UptimeState = (typeof STATES)[number];

const BADGE_STATUS: Record<UptimeState, string> = {
    up: 'online',
    down: 'down',
    paused: 'stopped',
    unknown: 'unknown',
};

const ERROR_KEYS = ['container_stopped', 'timeout', 'connection_refused', 'connection_failed'];
const REFRESH_MS = 60_000;

interface UptimeItem {
    uuid: string;
    name: string;
    domain: string | null;
    web_node_name: string;
    node_online: boolean | null;
    state: UptimeState;
    http_code: number | null;
    response_time_ms: number | null;
    error: string | null;
    down_since: string | null;
    last_checked_at: string | null;
    uptime_7d: number | null;
    uptime_30d: number | null;
}

interface UptimeData {
    items: UptimeItem[];
    summary: Record<UptimeState, number>;
    offline_nodes: string[];
    outdated_nodes: string[];
    alerts_enabled: boolean;
    pagination: { total_pages: number };
}

function Notice({ children }: { children: React.ReactNode }) {
    return (
        <div className='flex items-start gap-3 rounded-lg border border-amber-500/20 bg-amber-500/5 p-4 text-sm'>
            <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-500' />
            <p className='min-w-0 [overflow-wrap:anywhere]'>{children}</p>
        </div>
    );
}

export default function WebsiteUptimePage() {
    const { t } = useTranslation();
    const router = useRouter();
    const dateOpts = useDateFormatOptions();
    const [data, setData] = useState<UptimeData | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [page, setPage] = useState(1);
    const [state, setState] = useState<UptimeState | ''>('');
    const [search, setSearch] = useState('');
    const [query, setQuery] = useState('');

    useEffect(() => {
        const timer = setTimeout(() => setQuery(search), 300);
        return () => clearTimeout(timer);
    }, [search]);

    const load = useCallback(
        async (signal?: AbortSignal) => {
            setLoading(true);
            try {
                const response = await axios.get('/api/admin/webspaces/uptime', {
                    params: { page, limit: 25, state: state || undefined, search: query || undefined },
                    signal,
                });
                setData(response.data.data);
                setError(null);
            } catch (e) {
                if (!axios.isCancel(e)) setError(getApiErrorMessage(e, t, 'adminWebsiteUptime.loadFailed'));
            } finally {
                if (!signal?.aborted) setLoading(false);
            }
        },
        [page, state, query, t],
    );

    useEffect(() => {
        const controller = new AbortController();
        void load(controller.signal);
        const timer = setInterval(() => void load(controller.signal), REFRESH_MS);
        return () => {
            controller.abort();
            clearInterval(timer);
        };
    }, [load]);

    const detail = (row: UptimeItem): string => {
        if (row.state === 'down') {
            const reason =
                row.http_code !== null
                    ? `HTTP ${row.http_code}`
                    : t(
                          `adminWebsiteUptime.errors.${row.error && ERROR_KEYS.includes(row.error) ? row.error : 'unknown'}`,
                      );
            return row.down_since
                ? `${reason} · ${t('adminWebsiteUptime.since', { time: formatRelativeTime(row.down_since, dateOpts) })}`
                : reason;
        }
        if (row.state === 'up') {
            return row.response_time_ms !== null
                ? `HTTP ${row.http_code} · ${row.response_time_ms} ms`
                : `HTTP ${row.http_code}`;
        }
        return t(`adminWebsiteUptime.hints.${row.state}`);
    };
    const badge = (row: UptimeItem) => (
        <StatusBadge status={BADGE_STATUS[row.state]} label={t(`adminWebsiteUptime.states.${row.state}`)} />
    );
    const lastCheck = (row: UptimeItem) =>
        row.last_checked_at ? formatRelativeTime(row.last_checked_at, dateOpts) : t('adminWebsiteUptime.never');
    const percent = (value: number | null) => (value === null ? '–' : `${value}%`);
    const total = data ? STATES.reduce((sum, key) => sum + data.summary[key], 0) : 0;

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('adminWebsiteUptime.title')}
                description={t('adminWebsiteUptime.description')}
                icon={Activity}
                actions={
                    <Button variant='outline' size='sm' onClick={() => void load()} loading={loading}>
                        <RefreshCw className='mr-2 h-4 w-4' />
                        {t('common.refresh')}
                    </Button>
                }
            />

            {data && data.offline_nodes.length > 0 && (
                <Notice>{t('adminWebsiteUptime.offlineNodes', { nodes: data.offline_nodes.join(', ') })}</Notice>
            )}
            {data && data.outdated_nodes.length > 0 && (
                <Notice>{t('adminWebsiteUptime.outdatedNodes', { nodes: data.outdated_nodes.join(', ') })}</Notice>
            )}
            {data && !data.alerts_enabled && <Notice>{t('adminWebsiteUptime.alertsOff')}</Notice>}

            <div className='flex flex-col gap-3 sm:flex-row sm:items-center'>
                <Input
                    className='sm:max-w-sm'
                    placeholder={t('adminWebsiteUptime.search')}
                    aria-label={t('adminWebsiteUptime.search')}
                    value={search}
                    onChange={(e) => {
                        setSearch(e.target.value);
                        setPage(1);
                    }}
                />
                <div className='flex flex-wrap gap-2'>
                    {(['', ...STATES] as const).map((key) => (
                        <Button
                            key={key || 'all'}
                            size='sm'
                            variant={state === key ? 'selected' : 'outline'}
                            aria-pressed={state === key}
                            onClick={() => {
                                setState(key);
                                setPage(1);
                            }}
                        >
                            {t(`adminWebsiteUptime.states.${key || 'all'}`)}
                            <span className='text-muted-foreground ml-1.5 text-xs tabular-nums'>
                                {data ? (key ? data.summary[key] : total) : ''}
                            </span>
                        </Button>
                    ))}
                </div>
            </div>

            {error ? (
                <ErrorState message={error} onRetry={() => void load()} />
            ) : !data ? (
                <TableSkeleton count={5} />
            ) : data.items.length === 0 ? (
                <ListEmptyState
                    icon={Activity}
                    title={t('adminWebsiteUptime.emptyTitle')}
                    description={t('adminWebsiteUptime.emptyDescription')}
                    filtered={state !== '' || search !== ''}
                    onClearFilters={() => {
                        setState('');
                        setSearch('');
                        setPage(1);
                    }}
                />
            ) : (
                <DataTable
                    rows={data.items}
                    rowKey={(row) => row.uuid}
                    onRowClick={(row) => router.push(`/admin/webspaces/${row.uuid}`)}
                    columns={[
                        {
                            key: 'site',
                            header: t('adminWebsiteUptime.columns.site'),
                            cell: (row) => (
                                <div className='min-w-0'>
                                    <p className='font-medium [overflow-wrap:anywhere]'>{row.name}</p>
                                    {row.domain && (
                                        <p className='text-muted-foreground text-xs [overflow-wrap:anywhere]'>
                                            {row.domain}
                                        </p>
                                    )}
                                </div>
                            ),
                        },
                        { key: 'state', header: t('adminWebsiteUptime.columns.state'), cell: badge },
                        {
                            key: 'detail',
                            header: t('adminWebsiteUptime.columns.result'),
                            className: 'text-muted-foreground',
                            cell: detail,
                        },
                        {
                            key: 'checked',
                            header: t('adminWebsiteUptime.columns.checked'),
                            className: 'text-muted-foreground whitespace-nowrap',
                            cell: lastCheck,
                        },
                        {
                            key: 'd7',
                            header: t('adminWebsiteUptime.columns.days7'),
                            className: 'whitespace-nowrap tabular-nums',
                            cell: (row) => percent(row.uptime_7d),
                        },
                        {
                            key: 'd30',
                            header: t('adminWebsiteUptime.columns.days30'),
                            className: 'whitespace-nowrap tabular-nums',
                            cell: (row) => percent(row.uptime_30d),
                        },
                        {
                            key: 'node',
                            header: t('adminWebsiteUptime.columns.node'),
                            className: 'text-muted-foreground',
                            cell: (row) => row.web_node_name,
                        },
                    ]}
                    mobileCard={(row) => (
                        <div className='min-w-0 space-y-1'>
                            <div className='flex items-center justify-between gap-2'>
                                <p className='min-w-0 font-medium [overflow-wrap:anywhere]'>{row.name}</p>
                                {badge(row)}
                            </div>
                            <p className='text-muted-foreground text-sm [overflow-wrap:anywhere]'>{detail(row)}</p>
                            <p className='text-muted-foreground text-xs'>
                                {t('adminWebsiteUptime.mobileUptime', {
                                    days7: percent(row.uptime_7d),
                                    days30: percent(row.uptime_30d),
                                })}{' '}
                                · {lastCheck(row)}
                            </p>
                        </div>
                    )}
                />
            )}
            {data && data.pagination.total_pages > 1 && (
                <ListPagination page={page} totalPages={data.pagination.total_pages} onPageChange={setPage} />
            )}
        </div>
    );
}
