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
import axios from 'axios';
import { History, RefreshCw } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListPagination } from '@/components/featherui/ListPagination';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import type { TeamActivityEntry } from '@/lib/teams';

const PAGE_SIZE = 20;

export function TeamActivityTab({ teamUuid }: { teamUuid: string }) {
    const { t } = useTranslation();
    const [entries, setEntries] = useState<TeamActivityEntry[]>([]);
    const [page, setPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);
    const [total, setTotal] = useState(0);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);

    const load = useCallback(
        async (target: number) => {
            setLoading(true);
            try {
                const { data } = await axios.get(`/api/user/teams/${teamUuid}/activity`, {
                    params: { page: target, limit: PAGE_SIZE },
                });
                setEntries(data?.data?.activities ?? []);
                setTotalPages(data?.data?.pagination?.total_pages ?? 1);
                setTotal(data?.data?.pagination?.total ?? 0);
                setLoadError(null);
            } catch (error) {
                setLoadError(getApiErrorMessage(error, t, 'teams.activity.loadFailed'));
            } finally {
                setLoading(false);
            }
        },
        [teamUuid, t],
    );

    useEffect(() => {
        void load(page);
    }, [load, page]);

    const describe = (entry: TeamActivityEntry): string => {
        const params: Record<string, string> = { actor: entry.user?.username ?? t('teams.activity.someone') };
        for (const [key, value] of Object.entries(entry.metadata ?? {})) {
            params[key] = Array.isArray(value) ? value.join(', ') : value === null ? '-' : String(value);
        }
        params.role = params.role ?? t('teams.noRole');
        params.from_role = params.from_role ?? t('teams.noRole');
        const key = `teams.events.${entry.event.replace(/\./g, '_')}`;
        const text = t(key, params);
        return text !== key ? text : entry.event;
    };

    return (
        <div className='space-y-4'>
            <div className='flex flex-wrap items-center justify-between gap-3'>
                <div>
                    <h3 className='text-base font-semibold'>{t('teams.activity.title')}</h3>
                    <p className='text-muted-foreground text-sm'>{t('teams.activity.description')}</p>
                </div>
                <Button variant='outline' size='icon' onClick={() => void load(page)} title={t('common.refresh')}>
                    <RefreshCw className='h-4 w-4' />
                </Button>
            </div>
            {loading ? (
                <TableSkeleton count={4} />
            ) : loadError && entries.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load(page)} />
            ) : entries.length === 0 ? (
                <EmptyState icon={History} title={t('teams.activity.emptyTitle')} />
            ) : (
                <ol
                    className='fp-surface divide-y divide-[var(--fp-surface-border)] overflow-hidden rounded-lg border'
                    data-testid='team-activity'
                >
                    {entries.map((entry) => (
                        <li key={entry.id} className='flex flex-wrap items-start justify-between gap-2 px-4 py-3'>
                            <div className='min-w-0'>
                                <p className='text-sm'>{describe(entry)}</p>
                                <p className='text-muted-foreground font-mono text-xs'>
                                    {entry.event}
                                    {entry.ip_address ? ` · ${entry.ip_address}` : ''}
                                </p>
                            </div>
                            <time
                                className='text-muted-foreground shrink-0 text-xs'
                                dateTime={entry.created_at}
                                title={formatDateTimeInTz(entry.created_at)}
                            >
                                {formatRelativeTime(entry.created_at)}
                            </time>
                        </li>
                    ))}
                </ol>
            )}
            {totalPages > 1 && (
                <ListPagination
                    page={page}
                    totalPages={totalPages}
                    totalItems={total}
                    pageSize={PAGE_SIZE}
                    disabled={loading}
                    onPageChange={setPage}
                />
            )}
        </div>
    );
}
