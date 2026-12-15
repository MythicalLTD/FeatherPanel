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

import { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import {
    Globe,
    History,
    MonitorCog,
    Network,
    RefreshCw,
    Server,
    Settings2,
    ShieldCheck,
    Users,
    type LucideIcon,
} from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListPagination } from '@/components/featherui/ListPagination';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatDateInTz, formatDateTimeInTz, formatTimeInTz } from '@/lib/dateUtils';
import type { TeamActivityEntry } from '@/lib/teams';

const PAGE_SIZE = 20;
const CATEGORIES = ['team', 'member', 'role', 'server', 'vds', 'webspace', 'network'] as const;

function eventIcon(event: string): LucideIcon {
    if (event.startsWith('team.network.')) return Network;
    if (event.startsWith('member.')) return Users;
    if (event.startsWith('role.')) return ShieldCheck;
    if (event.startsWith('server.')) return Server;
    if (event.startsWith('vds.')) return MonitorCog;
    if (event.startsWith('webspace.')) return Globe;
    return Settings2;
}

export function TeamActivityTab({
    teamUuid,
    people,
}: {
    teamUuid: string;
    /** Owner and members, for the "who" filter. */
    people: { uuid: string; username: string }[];
}) {
    const { t } = useTranslation();
    const [entries, setEntries] = useState<TeamActivityEntry[]>([]);
    const [page, setPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);
    const [total, setTotal] = useState(0);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [userFilter, setUserFilter] = useState('');
    const [category, setCategory] = useState('');
    // When the entries were loaded: "today" and "yesterday" are relative to it.
    const [loadedAt, setLoadedAt] = useState(0);

    const load = useCallback(
        async (target: number) => {
            setLoading(true);
            try {
                const { data } = await axios.get(`/api/user/teams/${teamUuid}/activity`, {
                    params: {
                        page: target,
                        limit: PAGE_SIZE,
                        user: userFilter || undefined,
                        category: category || undefined,
                    },
                });
                setEntries(data?.data?.activities ?? []);
                setLoadedAt(Date.now());
                setTotalPages(data?.data?.pagination?.total_pages ?? 1);
                setTotal(data?.data?.pagination?.total ?? 0);
                setLoadError(null);
            } catch (error) {
                setLoadError(getApiErrorMessage(error, t, 'teams.activity.loadFailed'));
            } finally {
                setLoading(false);
            }
        },
        [teamUuid, t, userFilter, category],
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
        const described = text !== key ? text : entry.event;
        const reason = entry.metadata?.reason;
        if (reason === 'owner_left') return `${described} (${t('teams.activity.reasons.ownerLeft')})`;
        if (reason === 'owner_changed') return `${described} (${t('teams.activity.reasons.ownerChanged')})`;
        return described;
    };

    // Entries grouped by calendar day in the user's timezone, newest first (the API order).
    const groups = useMemo(() => {
        const today = formatDateInTz(new Date(loadedAt));
        const yesterday = formatDateInTz(new Date(loadedAt - 86_400_000));
        const out: { label: string; entries: TeamActivityEntry[] }[] = [];
        for (const entry of entries) {
            const day = formatDateInTz(entry.created_at);
            const label =
                day === today ? t('teams.activity.today') : day === yesterday ? t('teams.activity.yesterday') : day;
            const last = out[out.length - 1];
            if (last && last.label === label) last.entries.push(entry);
            else out.push({ label, entries: [entry] });
        }
        return out;
    }, [entries, loadedAt, t]);

    const filtered = userFilter !== '' || category !== '';

    return (
        <div className='space-y-4'>
            <div className='flex flex-wrap items-center justify-between gap-3'>
                <div>
                    <h3 className='text-base font-semibold'>{t('teams.activity.title')}</h3>
                    <p className='text-muted-foreground text-sm'>{t('teams.activity.description')}</p>
                </div>
                <div className='flex flex-wrap items-center gap-2'>
                    <Select
                        value={userFilter}
                        onChange={(e) => {
                            setUserFilter(e.target.value);
                            setPage(1);
                        }}
                        aria-label={t('teams.activity.filterUser')}
                        className='w-auto'
                        data-testid='team-activity-user'
                    >
                        <option value=''>{t('teams.activity.everyone')}</option>
                        {people.map((person) => (
                            <option key={person.uuid} value={person.uuid}>
                                {person.username}
                            </option>
                        ))}
                    </Select>
                    <Select
                        value={category}
                        onChange={(e) => {
                            setCategory(e.target.value);
                            setPage(1);
                        }}
                        aria-label={t('teams.activity.filterCategory')}
                        className='w-auto'
                        data-testid='team-activity-category'
                    >
                        <option value=''>{t('teams.activity.allEvents')}</option>
                        {CATEGORIES.map((value) => (
                            <option key={value} value={value}>
                                {t(`teams.activity.categories.${value}`)}
                            </option>
                        ))}
                    </Select>
                    <Button variant='outline' size='icon' onClick={() => void load(page)} title={t('common.refresh')}>
                        <RefreshCw className='h-4 w-4' />
                    </Button>
                </div>
            </div>
            {loading ? (
                <TableSkeleton count={4} />
            ) : loadError && entries.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load(page)} />
            ) : entries.length === 0 ? (
                <EmptyState
                    icon={History}
                    title={filtered ? t('teams.activity.noMatches') : t('teams.activity.emptyTitle')}
                    action={
                        filtered ? (
                            <Button
                                variant='outline'
                                onClick={() => {
                                    setUserFilter('');
                                    setCategory('');
                                    setPage(1);
                                }}
                            >
                                {t('teams.activity.clearFilters')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <div className='space-y-4' data-testid='team-activity'>
                    {groups.map((group) => (
                        <section key={group.label} className='space-y-2'>
                            <h4 className='text-muted-foreground text-xs font-semibold tracking-wide uppercase'>
                                {group.label}
                            </h4>
                            <ol className='fp-surface divide-y divide-[var(--fp-surface-border)] overflow-hidden rounded-lg border'>
                                {group.entries.map((entry) => {
                                    const Icon = eventIcon(entry.event);
                                    return (
                                        <li key={entry.id} className='flex items-start gap-3 px-4 py-3'>
                                            <div className='fp-icon-tile mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-md'>
                                                <Icon className='h-3.5 w-3.5' />
                                            </div>
                                            <div className='min-w-0 flex-1'>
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
                                                {formatTimeInTz(entry.created_at)}
                                            </time>
                                        </li>
                                    );
                                })}
                            </ol>
                        </section>
                    ))}
                </div>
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
