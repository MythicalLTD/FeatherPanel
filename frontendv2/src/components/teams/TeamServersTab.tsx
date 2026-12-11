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

import { useState } from 'react';
import Link from 'next/link';
import axios from 'axios';
import { toast } from 'sonner';
import { Link2Off, Loader2, Plus, Server, Terminal } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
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
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { TEAM_PERMISSIONS, teamCan, type TeamDetail, type TeamServer } from '@/lib/teams';

type AvailableServer = { uuidShort: string; name: string; description: string | null };

export function TeamServersTab({ detail, reload }: { detail: TeamDetail; reload: () => Promise<void> }) {
    const { t } = useTranslation();
    const canManage = teamCan(detail, TEAM_PERMISSIONS.SERVERS_MANAGE);
    const [attachOpen, setAttachOpen] = useState(false);
    const [available, setAvailable] = useState<AvailableServer[]>([]);
    const [loadingAvailable, setLoadingAvailable] = useState(false);
    const [choice, setChoice] = useState('');
    const [attaching, setAttaching] = useState(false);
    const [detachTarget, setDetachTarget] = useState<TeamServer | null>(null);
    const [detaching, setDetaching] = useState(false);
    const base = `/api/user/teams/${detail.team.uuid}`;

    const openAttach = async () => {
        setAttachOpen(true);
        setChoice('');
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

    const attach = async () => {
        if (!choice) return;
        setAttaching(true);
        try {
            await axios.post(`${base}/servers`, { server: choice });
            toast.success(t('teams.servers.attached'));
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

    return (
        <div className='space-y-4'>
            <div className='flex flex-wrap items-center justify-between gap-3'>
                <div>
                    <h3 className='text-base font-semibold'>{t('teams.servers.title')}</h3>
                    <p className='text-muted-foreground text-sm'>{t('teams.servers.description')}</p>
                </div>
                {canManage && (
                    <Button size='sm' onClick={() => void openAttach()} data-testid='team-attach-open'>
                        <Plus className='mr-1 h-4 w-4' />
                        {t('teams.servers.attach')}
                    </Button>
                )}
            </div>

            {detail.servers.length === 0 ? (
                <EmptyState
                    icon={Server}
                    title={t('teams.servers.emptyTitle')}
                    description={t('teams.servers.emptyDescription')}
                />
            ) : (
                <ResourceTable>
                    {detail.servers.map((server) => {
                        const badges: ResourceBadge[] = [];
                        if (server.suspended) {
                            badges.push({
                                label: t('servers.status.suspended'),
                                className: 'bg-red-500/10 text-red-600 dark:text-red-400',
                            });
                        } else if (server.status) {
                            badges.push({ label: server.status, className: 'bg-muted text-muted-foreground' });
                        }
                        return (
                            <ResourceCard
                                key={server.uuid}
                                icon={Server}
                                title={server.name}
                                subtitle={t('teams.servers.subtitle', {
                                    owner: server.owner_username ?? '-',
                                    node: server.node_name ?? '-',
                                })}
                                badges={badges}
                                description={
                                    server.added_by ? t('teams.servers.addedBy', { user: server.added_by }) : undefined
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
                    <div className='py-2'>
                        {loadingAvailable ? (
                            <Loader2 className='text-muted-foreground h-5 w-5 animate-spin' />
                        ) : available.length === 0 ? (
                            <p className='text-muted-foreground text-sm'>{t('teams.servers.noneAvailable')}</p>
                        ) : (
                            <Select
                                label={t('teams.servers.server')}
                                value={choice}
                                onChange={(e) => setChoice(e.target.value)}
                                data-testid='team-attach-select'
                            >
                                <option value=''>{t('teams.servers.choose')}</option>
                                {available.map((server) => (
                                    <option key={server.uuidShort} value={server.uuidShort}>
                                        {server.name}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </div>
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setAttachOpen(false)} disabled={attaching}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={() => void attach()} disabled={!choice || attaching} data-testid='team-attach'>
                            {attaching && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('teams.servers.attach')}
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
