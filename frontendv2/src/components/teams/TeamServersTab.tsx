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

import { useEffect, useMemo, useState } from 'react';
import Link from 'next/link';
import axios from 'axios';
import { toast } from 'sonner';
import { Cpu, Link2Off, Loader2, MemoryStick, Plus, Search, Server, Terminal } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CheckboxField } from '@/components/ui/checkbox';
import { StatusBadge } from '@/components/servers/StatusBadge';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServersWebSocket } from '@/hooks/useServersWebSocket';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { formatBytes } from '@/lib/format';
import { TEAM_PERMISSIONS, teamCan, type TeamBatchResult, type TeamDetail, type TeamServer } from '@/lib/teams';

type AvailableServer = { uuidShort: string; name: string; description: string | null };

/** Live stats come from one websocket per server, so only the first ones get them. */
const MAX_LIVE_SERVERS = 30;
const MAX_BATCH_SERVERS = 50;

export function TeamServersTab({ detail, reload }: { detail: TeamDetail; reload: () => Promise<void> }) {
    const { t } = useTranslation();
    const canManage = teamCan(detail, TEAM_PERMISSIONS.SERVERS_MANAGE);
    const [attachOpen, setAttachOpen] = useState(false);
    const [available, setAvailable] = useState<AvailableServer[]>([]);
    const [loadingAvailable, setLoadingAvailable] = useState(false);
    const [selected, setSelected] = useState<string[]>([]);
    const [availableSearch, setAvailableSearch] = useState('');
    const [attaching, setAttaching] = useState(false);
    const [detachTarget, setDetachTarget] = useState<TeamServer | null>(null);
    const [detaching, setDetaching] = useState(false);
    const [search, setSearch] = useState('');
    const base = `/api/user/teams/${detail.team.uuid}`;
    const { serverLiveData, isServerConnected, syncServers } = useServersWebSocket();

    const liveKey = useMemo(
        () =>
            detail.servers
                .filter((server) => !server.suspended)
                .slice(0, MAX_LIVE_SERVERS)
                .map((server) => server.uuidShort)
                .join(','),
        [detail.servers],
    );

    useEffect(() => {
        void syncServers(liveKey ? liveKey.split(',') : []);
    }, [liveKey, syncServers]);

    const query = search.trim().toLowerCase();
    const visibleServers = detail.servers.filter(
        (server) =>
            !query ||
            server.name.toLowerCase().includes(query) ||
            (server.owner_username ?? '').toLowerCase().includes(query) ||
            (server.node_name ?? '').toLowerCase().includes(query),
    );
    const availableQuery = availableSearch.trim().toLowerCase();
    const visibleAvailable = available.filter(
        (server) => !availableQuery || server.name.toLowerCase().includes(availableQuery),
    );
    const allVisibleSelected =
        visibleAvailable.length > 0 && visibleAvailable.every((server) => selected.includes(server.uuidShort));

    const openAttach = async () => {
        setAttachOpen(true);
        setSelected([]);
        setAvailableSearch('');
        setLoadingAvailable(true);
        try {
            const { data } = await axios.get(`${base}/servers/available`);
            setAvailable(data?.data?.servers ?? []);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.servers.loadAvailableFailed'));
        } finally {
            setLoadingAvailable(false);
        }
    };

    const toggle = (uuidShort: string, checked: boolean) =>
        setSelected((current) => (checked ? [...current, uuidShort] : current.filter((value) => value !== uuidShort)));

    const toggleAllVisible = () =>
        setSelected((current) =>
            allVisibleSelected
                ? current.filter((value) => !visibleAvailable.some((server) => server.uuidShort === value))
                : Array.from(new Set([...current, ...visibleAvailable.map((server) => server.uuidShort)])),
        );

    const attach = async () => {
        if (selected.length === 0) return;
        setAttaching(true);
        try {
            const { data } = await axios.post(`${base}/servers`, { servers: selected });
            const results: TeamBatchResult[] = data?.data?.results ?? [];
            const added = results.filter((result) => result.ok).length;
            const failed = results.filter((result) => !result.ok);
            if (added > 0) {
                toast.success(
                    added === 1
                        ? t('teams.servers.attached')
                        : t('teams.servers.attachedMany', { count: String(added) }),
                );
            }
            for (const result of failed) {
                const name =
                    available.find((server) => server.uuidShort === result.server)?.name ?? result.server ?? '';
                toast.error(`${name}: ${getApiErrorMessageFromPayload(result, t, 'teams.servers.attachFailed')}`);
            }
            setAttachOpen(false);
            await reload();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.servers.attachFailed'));
        } finally {
            setAttaching(false);
        }
    };

    const detach = async () => {
        if (!detachTarget) return;
        setDetaching(true);
        try {
            await axios.delete(`${base}/servers/${detachTarget.uuidShort}`);
            toast.success(t('teams.servers.detached'));
            setDetachTarget(null);
            await reload();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.servers.detachFailed'));
        } finally {
            setDetaching(false);
        }
    };

    const runningCount = detail.servers.filter(
        (server) => (serverLiveData[server.uuidShort]?.status ?? server.status) === 'running',
    ).length;

    return (
        <div className='space-y-4'>
            <div className='flex flex-wrap items-center justify-between gap-3'>
                <div>
                    <h3 className='text-base font-semibold'>{t('teams.servers.title')}</h3>
                    <p className='text-muted-foreground text-sm'>
                        {detail.servers.length > 0
                            ? t('teams.servers.runningSummary', {
                                  running: String(runningCount),
                                  total: String(detail.servers.length),
                              })
                            : t('teams.servers.description')}
                    </p>
                </div>
                {canManage && (
                    <Button size='sm' onClick={() => void openAttach()} data-testid='team-attach-open'>
                        <Plus className='mr-1 h-4 w-4' />
                        {t('teams.servers.attach')}
                    </Button>
                )}
            </div>

            {detail.servers.length > 5 && (
                <Input
                    variant='surface'
                    icon={<Search className='h-4 w-4' />}
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder={t('teams.servers.searchPlaceholder')}
                    aria-label={t('teams.servers.searchPlaceholder')}
                />
            )}

            {detail.servers.length === 0 ? (
                <EmptyState
                    icon={Server}
                    title={t('teams.servers.emptyTitle')}
                    description={t('teams.servers.emptyDescription')}
                />
            ) : visibleServers.length === 0 ? (
                <EmptyState icon={Search} title={t('teams.servers.noMatches')} />
            ) : (
                <ResourceTable>
                    {visibleServers.map((server) => {
                        const live = serverLiveData[server.uuidShort];
                        const connected = isServerConnected(server.uuidShort);
                        const status = server.suspended ? 'suspended' : (live?.status ?? server.status ?? 'offline');
                        const stats = live?.stats && status === 'running' ? live.stats : null;
                        return (
                            <ResourceCard
                                key={server.uuid}
                                icon={Server}
                                title={server.name}
                                subtitle={t('teams.servers.subtitle', {
                                    owner: server.owner_username ?? '-',
                                    node: server.node_name ?? '-',
                                })}
                                badges={<StatusBadge status={status} t={t} liveConnected={connected} />}
                                description={
                                    <span className='text-muted-foreground flex flex-wrap items-center gap-3 text-xs'>
                                        {stats && (
                                            <>
                                                <span className='inline-flex items-center gap-1'>
                                                    <Cpu className='h-3.5 w-3.5' />
                                                    {`${stats.cpuUsage.toFixed(1)}%`}
                                                </span>
                                                <span className='inline-flex items-center gap-1'>
                                                    <MemoryStick className='h-3.5 w-3.5' />
                                                    {formatBytes(stats.memoryUsage, 1)}
                                                </span>
                                            </>
                                        )}
                                        {server.added_by && (
                                            <span>{t('teams.servers.addedBy', { user: server.added_by })}</span>
                                        )}
                                    </span>
                                }
                                actions={
                                    <div className='flex items-center gap-1'>
                                        <Button size='sm' variant='outline' asChild>
                                            <Link href={`/server/${server.uuidShort}`}>
                                                <Terminal className='mr-1 h-4 w-4' />
                                                {t('teams.servers.console')}
                                            </Link>
                                        </Button>
                                        {server.can_detach && (
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                onClick={() => setDetachTarget(server)}
                                                title={t('teams.servers.detach')}
                                                aria-label={t('teams.servers.detach')}
                                            >
                                                <Link2Off className='h-4 w-4' />
                                            </Button>
                                        )}
                                    </div>
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            <Dialog open={attachOpen} onOpenChange={(open) => !attaching && setAttachOpen(open)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('teams.servers.attachTitle')}</DialogTitle>
                        <DialogDescription>{t('teams.servers.attachDescription')}</DialogDescription>
                    </DialogHeader>
                    <div className='space-y-3 py-2'>
                        {loadingAvailable ? (
                            <Loader2 className='text-muted-foreground h-5 w-5 animate-spin' />
                        ) : available.length === 0 ? (
                            <p className='text-muted-foreground text-sm'>{t('teams.servers.noneAvailable')}</p>
                        ) : (
                            <>
                                {available.length > 5 && (
                                    <Input
                                        icon={<Search className='h-4 w-4' />}
                                        value={availableSearch}
                                        onChange={(e) => setAvailableSearch(e.target.value)}
                                        placeholder={t('teams.servers.searchPlaceholder')}
                                        aria-label={t('teams.servers.searchPlaceholder')}
                                    />
                                )}
                                <div className='flex items-center justify-between gap-2 text-sm'>
                                    <span className='text-muted-foreground'>
                                        {t('teams.servers.selectedCount', { count: String(selected.length) })}
                                    </span>
                                    {visibleAvailable.length > 1 && (
                                        <Button size='sm' variant='ghost' onClick={toggleAllVisible}>
                                            {allVisibleSelected
                                                ? t('teams.servers.selectNone')
                                                : t('teams.servers.selectAll')}
                                        </Button>
                                    )}
                                </div>
                                <div
                                    className='max-h-72 space-y-2 overflow-y-auto rounded-md border p-3'
                                    data-testid='team-attach-list'
                                >
                                    {visibleAvailable.map((server) => (
                                        <CheckboxField
                                            key={server.uuidShort}
                                            checked={selected.includes(server.uuidShort)}
                                            onCheckedChange={(checked) => toggle(server.uuidShort, checked)}
                                            label={server.name}
                                            description={server.description ?? undefined}
                                        />
                                    ))}
                                </div>
                                {selected.length > MAX_BATCH_SERVERS && (
                                    <p className='text-sm text-red-600 dark:text-red-400'>
                                        {t('teams.servers.tooMany', { max: String(MAX_BATCH_SERVERS) })}
                                    </p>
                                )}
                            </>
                        )}
                    </div>
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setAttachOpen(false)} disabled={attaching}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            onClick={() => void attach()}
                            disabled={selected.length === 0 || selected.length > MAX_BATCH_SERVERS || attaching}
                            data-testid='team-attach'
                        >
                            {attaching && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {selected.length > 1
                                ? t('teams.servers.attachMany', { count: String(selected.length) })
                                : t('teams.servers.attach')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={detachTarget !== null}
                onOpenChange={(open) => !open && setDetachTarget(null)}
                title={t('teams.servers.detachTitle')}
                description={t('teams.servers.detachDescription', { server: detachTarget?.name ?? '' })}
                confirmLabel={t('teams.servers.detach')}
                cancelLabel={t('common.cancel')}
                onConfirm={detach}
                loading={detaching}
            />
        </div>
    );
}
