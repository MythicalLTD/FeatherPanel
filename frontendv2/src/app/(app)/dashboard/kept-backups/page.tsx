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
import { toast } from 'sonner';
import { Archive, ArchiveRestore, Download, Loader2, RefreshCw, Trash2 } from 'lucide-react';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Select } from '@/components/ui/select-native';
import { Checkbox } from '@/components/ui/checkbox';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatBytes } from '@/lib/format';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import type { BackupSummary } from '@/components/admin/server-backups/fromBackup';

type KeptBackup = BackupSummary & {
    node: { id: number; name: string } | null;
    allowed_node_ids: number[] | null;
};

type OwnServer = { uuidShort: string; name: string; node_id: number; owner_id?: number };

export default function KeptBackupsPage() {
    const { t } = useTranslation();
    const { user } = useSession();
    const [backups, setBackups] = useState<KeptBackup[]>([]);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState<string | null>(null);
    const [servers, setServers] = useState<OwnServer[]>([]);
    const [restoreTarget, setRestoreTarget] = useState<KeptBackup | null>(null);
    const [restoreServer, setRestoreServer] = useState('');
    const [truncate, setTruncate] = useState(true);
    const [restoring, setRestoring] = useState(false);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get('/api/user/kept-backups');
            setBackups(data?.data?.backups ?? []);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'keptBackups.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        void load();
    }, [load]);

    const openRestore = async (backup: KeptBackup) => {
        setRestoreTarget(backup);
        setRestoreServer('');
        setTruncate(true);
        try {
            const { data } = await axios.get('/api/user/servers', { params: { limit: 100 } });
            setServers(data?.data?.servers ?? []);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'keptBackups.serversLoadFailed'));
        }
    };

    // Own servers on a node the backup can be restored onto.
    const eligibleServers = useMemo(() => {
        if (!restoreTarget) return [];
        return servers.filter(
            (server) =>
                (user ? Number(server.owner_id ?? user.id) === Number(user.id) : true) &&
                (restoreTarget.allowed_node_ids === null ||
                    restoreTarget.allowed_node_ids.includes(Number(server.node_id))),
        );
    }, [servers, restoreTarget, user]);

    const restore = async () => {
        if (!restoreTarget || !restoreServer) return;
        setRestoring(true);
        try {
            await axios.post(`/api/user/kept-backups/${restoreTarget.uuid}/restore`, {
                server: restoreServer,
                truncate_directory: truncate,
            });
            toast.success(t('keptBackups.restoreStarted'));
            setRestoreTarget(null);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'keptBackups.restoreFailed'));
        } finally {
            setRestoring(false);
        }
    };

    const download = async (backup: KeptBackup) => {
        setBusy(backup.uuid);
        try {
            const { data } = await axios.get(`/api/user/kept-backups/${backup.uuid}/download`);
            const url = data?.data?.download_url;
            if (url) {
                window.open(url, '_blank', 'noopener,noreferrer');
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'keptBackups.downloadFailed'));
        } finally {
            setBusy(null);
        }
    };

    const remove = async (backup: KeptBackup) => {
        if (!confirm(t('keptBackups.deleteConfirm', { name: backup.name }))) return;
        setBusy(backup.uuid);
        try {
            await axios.delete(`/api/user/kept-backups/${backup.uuid}`);
            toast.success(t('keptBackups.deleteSuccess'));
            void load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'keptBackups.deleteFailed'));
        } finally {
            setBusy(null);
        }
    };

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('keptBackups.title')}
                description={t('keptBackups.description')}
                icon={Archive}
                actions={
                    <Button variant='outline' size='icon' onClick={() => void load()} title={t('common.refresh')}>
                        <RefreshCw className='h-4 w-4' />
                    </Button>
                }
            />

            {loading ? (
                <TableSkeleton count={3} />
            ) : backups.length === 0 ? (
                <EmptyState
                    icon={Archive}
                    title={t('keptBackups.emptyTitle')}
                    description={t('keptBackups.emptyDescription')}
                />
            ) : (
                <ResourceTable>
                    {backups.map((backup) => {
                        const badges: ResourceBadge[] = [{ label: backup.adapter.toUpperCase() }];
                        if (backup.is_locked) {
                            badges.push({
                                label: t('keptBackups.locked'),
                                className: 'bg-muted text-muted-foreground',
                            });
                        }
                        return (
                            <ResourceCard
                                key={backup.uuid}
                                icon={Archive}
                                title={backup.name}
                                subtitle={t('keptBackups.subtitle', {
                                    server: String(backup.source_server?.name ?? backup.source_server?.uuid ?? '-'),
                                    size: formatBytes(backup.bytes),
                                })}
                                description={
                                    backup.kept_at
                                        ? t('keptBackups.keptSince', { time: String(backup.kept_at) })
                                        : undefined
                                }
                                badges={badges}
                                actions={
                                    <div className='flex items-center gap-1'>
                                        {backup.restorable && (
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                onClick={() => void openRestore(backup)}
                                                title={t('keptBackups.restore')}
                                            >
                                                <ArchiveRestore className='mr-1 h-4 w-4' />
                                                <span className='hidden md:inline'>{t('keptBackups.restore')}</span>
                                            </Button>
                                        )}
                                        {backup.adapter !== 'pbs' && (
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                disabled={busy === backup.uuid}
                                                onClick={() => void download(backup)}
                                                title={t('keptBackups.download')}
                                            >
                                                <Download className='h-4 w-4' />
                                            </Button>
                                        )}
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            disabled={busy === backup.uuid || backup.is_locked}
                                            onClick={() => void remove(backup)}
                                            title={t('common.delete')}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    </div>
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            <Dialog
                open={restoreTarget !== null}
                onOpenChange={(open) => !open && !restoring && setRestoreTarget(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('keptBackups.restoreTitle')}</DialogTitle>
                        <DialogDescription>
                            {t('keptBackups.restoreDescription', { name: restoreTarget?.name ?? '' })}
                        </DialogDescription>
                    </DialogHeader>
                    <div className='space-y-4 py-2'>
                        {eligibleServers.length === 0 ? (
                            <p className='text-muted-foreground text-sm'>{t('keptBackups.noEligibleServers')}</p>
                        ) : (
                            <Select
                                label={t('keptBackups.targetServer')}
                                value={restoreServer}
                                onChange={(e) => setRestoreServer(e.target.value)}
                            >
                                <option value=''>{t('keptBackups.chooseServer')}</option>
                                {eligibleServers.map((server) => (
                                    <option key={server.uuidShort} value={server.uuidShort}>
                                        {server.name}
                                    </option>
                                ))}
                            </Select>
                        )}
                        <div className='flex items-start gap-3'>
                            <Checkbox
                                id='kept-restore-truncate'
                                checked={truncate}
                                onCheckedChange={setTruncate}
                                className='mt-0.5'
                            />
                            <label htmlFor='kept-restore-truncate' className='cursor-pointer text-sm'>
                                {t('keptBackups.truncate')}
                            </label>
                        </div>
                    </div>
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setRestoreTarget(null)} disabled={restoring}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={() => void restore()} disabled={!restoreServer || restoring}>
                            {restoring && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('keptBackups.restoreConfirm')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
