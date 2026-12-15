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

import React, { useState, useEffect, useCallback } from 'react';
import { useParams, useRouter } from 'next/navigation';
import axios from 'axios';
import {
    Plus,
    Loader2,
    Archive,
    RefreshCw,
    Search,
    HardDrive,
    AlertTriangle,
    RotateCcw,
    Info,
    Clock,
    Trash2,
} from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { useVmInstance } from '@/contexts/VmInstanceContext';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { StatBand } from '@/components/featherui/StatBand';
import { cn, formatMib } from '@/lib/utils';
import { isBackupLimitDisabled } from '@/lib/server-utils';

import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { VdsPageHeader } from '@/components/vds/VdsPageHeader';
import { VdsPageLoading } from '@/components/vds/VdsPageLoading';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Dialog, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { isReauthCancelled, useVdsReauth } from '@/components/vds/VdsReauth';

type VmBackup = {
    id: number;
    vm_instance_id: number;
    vmid: number;
    storage: string;
    volid: string;
    size_bytes: number;
    ctime: number;
    created_at?: string | null;
    format?: string | null;
    is_stale?: boolean;
    status?: string;
};

type ListBackupsResponse = {
    success: boolean;
    data: {
        backups: VmBackup[];
        backup_limit: number;
        storages: string[];
        fifo_rolling_enabled?: boolean;
        panel_backup_retention_mode?: string;
        effective_backup_retention_mode?: string;
    };
    message?: string;
};

export default function VdsBackupsPage() {
    const { id } = useParams() as { id: string };
    const router = useRouter();
    const { t } = useTranslation();
    const withReauth = useVdsReauth();
    const dateOpts = useDateFormatOptions();
    const { instance, loading: instanceLoading } = useVmInstance();
    const { fetchWidgets, getWidgets } = usePluginWidgets('vds-backups');

    const [backups, setBackups] = useState<VmBackup[]>([]);
    const [backupLimit, setBackupLimit] = useState<number>(0);
    const [fifoRolling, setFifoRolling] = useState(false);
    const [, setStorages] = useState<string[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [creating, setCreating] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [restoring, setRestoring] = useState(false);
    const [search, setSearch] = useState('');

    const [confirmCreateOpen, setConfirmCreateOpen] = useState(false);
    const [confirmDeleteOpen, setConfirmDeleteOpen] = useState(false);
    const [confirmRestoreOpen, setConfirmRestoreOpen] = useState(false);
    const [selectedForRecovery, setSelectedForRecovery] = useState<VmBackup | null>(null);
    const [selectedForDelete, setSelectedForDelete] = useState<VmBackup | null>(null);
    const [selectedForRestore, setSelectedForRestore] = useState<VmBackup | null>(null);

    const backupDisplayTime = (backup: VmBackup) => {
        const ts = backup.ctime > 0 ? backup.ctime : backup.created_at;
        return ts ? formatDateTimeInTz(ts, dateOpts) : '-';
    };

    const fetchBackups = useCallback(
        async (quiet = false) => {
            if (!id) return;
            if (!quiet) setLoading(true);
            try {
                const { data } = await axios.get<ListBackupsResponse>(`/api/user/vm-instances/${id}/backups`);
                if (!data.success) {
                    setLoadError(getApiErrorMessageFromPayload(data, t, 'serverBackups.failedToFetch'));
                    return;
                }
                setLoadError(null);
                setBackups(data.data.backups || []);
                setBackupLimit(data.data.backup_limit ?? 0);
                setFifoRolling(Boolean(data.data.fifo_rolling_enabled));
                setStorages(data.data.storages || []);
            } catch (err) {
                setLoadError(getApiErrorMessage(err, t, 'serverBackups.failedToFetch'));
            } finally {
                if (!quiet) setLoading(false);
            }
        },
        [id, t],
    );

    useEffect(() => {
        if (!instanceLoading && !instance) {
            router.push('/dashboard');
            return;
        }
        if (!instanceLoading) {
            fetchBackups();
        }
    }, [instanceLoading, instance, fetchBackups, router]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        // Auto-refresh if any backup is pending or recently created
        const hasPending = backups.some((b) => (b.status === 'pending' || b.status === 'running') && !b.is_stale);
        const hasRecent = backups.some((b) => {
            const created = b.ctime ? b.ctime * 1000 : 0;
            return created > Date.now() - 120_000;
        });

        if (!hasPending && !hasRecent) return;

        const interval = setInterval(() => {
            if (document.visibilityState === 'visible') void fetchBackups(true);
        }, 10000);
        return () => clearInterval(interval);
    }, [backups, fetchBackups]);

    const backupsDisabled = isBackupLimitDisabled(backupLimit);
    const limitReached = backupsDisabled || (backupLimit > 0 && backups.length >= backupLimit && !fifoRolling);

    const handleRecoverBackup = async () => {
        if (!selectedForRecovery) return;
        try {
            await axios.post(`/api/user/vm-instances/${id}/backups/${selectedForRecovery.id}/recover`, {
                confirm_interrupted: true,
            });
            setSelectedForRecovery(null);
            toast.success(t('serverBackups.recoverSuccess'));
            await fetchBackups();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'serverBackups.recoverFailed'));
        }
    };

    const handleCreateBackup = async () => {
        if (limitReached) {
            toast.error(
                t('serverBackups.backupLimitReachedDescription', {
                    limit: String(backupLimit),
                }),
            );
            return;
        }
        setCreating(true);
        try {
            const { data } = await axios.post(`/api/user/vm-instances/${id}/backups`, {
                // Storage is enforced server-side from the VDS node default.
            });
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.startFailed'));
                return;
            }
            toast.success(t('serverBackups.startSuccess'));
            setConfirmCreateOpen(false);
            fetchBackups();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'serverBackups.startFailed'));
        } finally {
            setCreating(false);
        }
    };

    const handleDeleteBackup = async () => {
        if (!selectedForDelete) return;
        setDeleting(true);
        try {
            const { data } = await axios.delete(`/api/user/vm-instances/${id}/backups`, {
                data: {
                    backup_id: selectedForDelete.id,
                    volid: selectedForDelete.volid,
                    storage: selectedForDelete.storage,
                },
            });
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.deleteFailed'));
                return;
            }
            toast.success(t('serverBackups.deleteSuccessShort'));
            setConfirmDeleteOpen(false);
            setSelectedForDelete(null);
            fetchBackups();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'serverBackups.deleteFailed'));
        } finally {
            setDeleting(false);
        }
    };

    const handleRestoreBackup = async () => {
        if (!selectedForRestore) return;
        setRestoring(true);
        try {
            const { data } = await withReauth((headers) =>
                axios.post(
                    `/api/user/vm-instances/${id}/backups/restore`,
                    { volid: selectedForRestore.volid, storage: selectedForRestore.storage },
                    { headers },
                ),
            );
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.restoreStartFailed'));
                return;
            }
            const restoreId = data.data?.restore_id;
            toast.success(t('serverBackups.restoreStarted'));
            setConfirmRestoreOpen(false);
            setSelectedForRestore(null);

            // Poll restore status
            if (restoreId) {
                pollRestoreStatus(restoreId);
            }
        } catch (err) {
            if (isReauthCancelled(err)) return;
            toast.error(getApiErrorMessage(err, t, 'serverBackups.restoreStartFailed'));
        } finally {
            setRestoring(false);
        }
    };

    const pollRestoreStatus = async (restoreId: string) => {
        const maxAttempts = 120; // 10 minutes max
        let attempts = 0;

        const poll = async () => {
            if (attempts >= maxAttempts) {
                toast.error(t('serverBackups.restoreTakingLong'));
                return;
            }

            try {
                const { data } = await axios.get(`/api/user/vm-instances/restore-status/${restoreId}`);
                if (!data.success) return;

                const status = data.data?.status;
                if (status === 'active') {
                    toast.success(t('serverBackups.restoreCompleted'));
                    fetchBackups();
                    return;
                } else if (status === 'failed') {
                    toast.error(
                        getApiErrorMessageFromPayload(
                            { message: data.data?.error, error_code: data.data?.error_code },
                            t,
                            'serverBackups.restoreFailed',
                        ),
                    );
                    return;
                }

                // Still restoring, poll again
                attempts++;
                setTimeout(poll, 5000);
            } catch (err) {
                console.error('Error polling restore status:', err);
            }
        };

        poll();
    };

    const filteredBackups = backups.filter((b) =>
        search.trim()
            ? b.volid.toLowerCase().includes(search.toLowerCase()) ||
              b.storage.toLowerCase().includes(search.toLowerCase())
            : true,
    );

    const latestVmBackup = backups
        .filter((b) => b.status !== 'failed' && b.status !== 'pending' && b.status !== 'running')
        .reduce<VmBackup | null>((a, b) => (!a || b.ctime > a.ctime ? b : a), null);

    if (instanceLoading || (loading && backups.length === 0)) {
        return <VdsPageLoading label={t('common.loading')} />;
    }

    return (
        <div className='space-y-8 pb-12'>
            <WidgetRenderer widgets={getWidgets('vds-backups', 'top-of-page')} />

            <VdsPageHeader
                title={t('serverBackups.title')}
                description={
                    <div className='flex flex-wrap items-center gap-x-3 gap-y-2'>
                        <span>{t('vds.backups.description')}</span>
                    </div>
                }
                actions={
                    <div className='flex w-full items-center gap-2 sm:w-auto sm:gap-3'>
                        {backups.length > 0 && (
                            <Button
                                size='default'
                                disabled={limitReached || loading}
                                onClick={() => setConfirmCreateOpen(true)}
                                className='order-1 flex-1 transition-all active:scale-95 sm:order-2 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverBackups.createBackup')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={() => void fetchBackups()}
                            disabled={loading}
                            className='order-2 sm:order-1'
                            aria-label={t('serverBackups.refresh')}
                        >
                            <RefreshCw className={cn('h-4 w-4 sm:mr-2', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('serverBackups.refresh')}</span>
                        </Button>
                    </div>
                }
            />

            {fifoRolling && backupLimit > 0 && (
                <div className='rounded-lg border border-sky-500/30 px-3.5 py-3 text-sm'>
                    <div className='flex items-start gap-3'>
                        <div className='mt-0.5 shrink-0'>
                            <Info className='h-4 w-4 text-sky-500' />
                        </div>
                        <div className='space-y-1'>
                            <h3 className='text-foreground font-medium'>{t('serverBackups.fifoRollingTitle')}</h3>
                            <p className='text-muted-foreground'>
                                {t('serverBackups.fifoRollingDescription', { limit: String(backupLimit) })}
                            </p>
                        </div>
                    </div>
                </div>
            )}

            {limitReached && !loadError && (
                <div className='fp-surface-inset rounded-lg border px-3.5 py-3 text-sm'>
                    <div className='flex items-start gap-3'>
                        <div className='mt-0.5 shrink-0'>
                            <AlertTriangle className='h-4 w-4 text-amber-500' />
                        </div>
                        <div className='space-y-1'>
                            <h3 className='text-foreground font-medium'>
                                {backupsDisabled
                                    ? t('vds.backups.disabledTitle')
                                    : t('serverBackups.backupLimitReached')}
                            </h3>
                            <p className='text-muted-foreground'>
                                {backupsDisabled
                                    ? t('vds.backups.disabledDescription')
                                    : t('vds.backups.limitReachedDescription', { limit: String(backupLimit) })}
                            </p>
                        </div>
                    </div>
                </div>
            )}

            <div className='space-y-6'>
                {backups.length > 0 && (
                    <StatBand
                        items={[
                            {
                                key: 'count',
                                label: t('serverBackups.stats.count'),
                                icon: Archive,
                                value: String(backups.length),
                                sub: [
                                    backupsDisabled
                                        ? t('common.disabled')
                                        : backupLimit > 0
                                          ? t('serverBackups.stats.of_limit', { limit: String(backupLimit) })
                                          : t('serverBackups.stats.no_limit'),
                                    fifoRolling ? 'FIFO' : null,
                                ]
                                    .filter(Boolean)
                                    .join(' · '),
                                segments: backupLimit > 0 ? { filled: backups.length, total: backupLimit } : undefined,
                                tone: limitReached && !backupsDisabled ? 'warning' : 'default',
                            },
                            {
                                key: 'size',
                                label: t('serverBackups.stats.size'),
                                icon: HardDrive,
                                value: formatMib(
                                    backups.reduce((sum, b) => sum + (b.size_bytes || 0), 0) / 1024 / 1024,
                                ),
                                sub: t('serverBackups.stats.size_hint', { count: String(backups.length) }),
                            },
                            {
                                key: 'latest',
                                label: t('serverBackups.stats.latest'),
                                icon: Clock,
                                value: latestVmBackup
                                    ? formatRelativeTime(
                                          latestVmBackup.ctime > 0 ? latestVmBackup.ctime : latestVmBackup.created_at,
                                          dateOpts,
                                      )
                                    : t('serverBackups.stats.never'),
                                // Old backups already show the full date as the value; only add it under a relative time.
                                sub:
                                    latestVmBackup &&
                                    formatRelativeTime(
                                        latestVmBackup.ctime > 0 ? latestVmBackup.ctime : latestVmBackup.created_at,
                                        dateOpts,
                                    ) !== backupDisplayTime(latestVmBackup)
                                        ? backupDisplayTime(latestVmBackup)
                                        : undefined,
                            },
                        ]}
                    />
                )}
                <div className={cn('flex items-center gap-4', loadError && backups.length === 0 && 'hidden')}>
                    <div className='group relative w-full min-w-0 flex-1'>
                        <Search className='text-muted-foreground/80 group-focus-within:text-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors' />
                        <Input
                            placeholder={t('serverBackups.searchPlaceholder')}
                            aria-label={t('serverBackups.searchPlaceholder')}
                            variant='surface'
                            className='pl-9'
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </div>
                </div>

                {loadError && backups.length === 0 ? (
                    <ErrorState message={loadError} onRetry={() => void fetchBackups()} />
                ) : filteredBackups.length === 0 ? (
                    <EmptyState
                        title={t('serverBackups.noBackups')}
                        description={
                            backupLimit === 0
                                ? t('serverBackups.noBackupsNoLimit')
                                : t('serverBackups.noBackupsDescription')
                        }
                        icon={Archive}
                        action={
                            !limitReached ? (
                                <Button size='default' onClick={() => setConfirmCreateOpen(true)} disabled={loading}>
                                    <Plus className='mr-2 h-4 w-4' />
                                    {t('serverBackups.createBackup')}
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className='fp-surface divide-border/60 divide-y overflow-hidden rounded-lg border'>
                        {filteredBackups.map((backup) => {
                            const isPending = backup.status === 'pending' || backup.status === 'running';
                            const isFailed = backup.status === 'failed';
                            const fileName = backup.volid ? backup.volid.split('/').pop() : `#${backup.id}`;

                            return (
                                <div
                                    key={backup.id}
                                    className='flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:gap-4'
                                >
                                    <div className='flex min-w-0 flex-1 items-center gap-3'>
                                        <span
                                            className={cn(
                                                'fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg',
                                                isPending && 'text-sky-600 dark:text-sky-400',
                                                isFailed && 'text-red-600 dark:text-red-400',
                                            )}
                                        >
                                            {isPending ? (
                                                <Loader2 className='h-4 w-4 animate-spin' />
                                            ) : (
                                                <Archive className='h-4 w-4' />
                                            )}
                                        </span>
                                        <div className='min-w-0'>
                                            <p className='truncate text-sm font-medium'>{backupDisplayTime(backup)}</p>
                                            <p className='text-muted-foreground truncate font-mono text-[11px]'>
                                                {fileName}
                                                {backup.storage ? ` · ${backup.storage}` : ''}
                                            </p>
                                        </div>
                                    </div>
                                    <div className='flex shrink-0 items-center justify-between gap-3 sm:justify-end'>
                                        {isPending ? (
                                            <span className='border-border text-foreground/80 inline-flex h-6 items-center gap-1.5 rounded-md border px-2 text-xs font-medium'>
                                                {t(
                                                    backup.is_stale
                                                        ? 'serverBackups.statusStale'
                                                        : 'serverBackups.inProgress',
                                                )}
                                            </span>
                                        ) : isFailed ? (
                                            <span className='border-border text-foreground/80 inline-flex h-6 items-center gap-1.5 rounded-md border px-2 text-xs font-medium'>
                                                <span className='h-1.5 w-1.5 shrink-0 rounded-full bg-red-500' />
                                                {t('serverBackups.failed')}
                                            </span>
                                        ) : (
                                            <span className='text-sm tabular-nums'>
                                                {formatMib(backup.size_bytes / 1024 / 1024)}
                                            </span>
                                        )}
                                        {isPending && backup.is_stale ? (
                                            <Button
                                                variant='outline'
                                                size='sm'
                                                onClick={() => setSelectedForRecovery(backup)}
                                            >
                                                {t('serverBackups.recoverAction')}
                                            </Button>
                                        ) : isPending ? null : (
                                            <div className='flex items-center gap-1'>
                                                {!isFailed && (
                                                    <Button
                                                        variant='outline'
                                                        size='sm'
                                                        onClick={() => {
                                                            setSelectedForRestore(backup);
                                                            setConfirmRestoreOpen(true);
                                                        }}
                                                    >
                                                        <RotateCcw className='mr-1.5 h-3.5 w-3.5' />
                                                        {t('serverBackups.restore')}
                                                    </Button>
                                                )}
                                                <Button
                                                    variant='ghost'
                                                    size='sm'
                                                    className='text-muted-foreground h-8 w-8 p-0 hover:text-red-500'
                                                    title={t('serverBackups.delete')}
                                                    aria-label={t('serverBackups.delete')}
                                                    onClick={() => {
                                                        setSelectedForDelete(backup);
                                                        setConfirmDeleteOpen(true);
                                                    }}
                                                >
                                                    <Trash2 className='h-4 w-4' />
                                                </Button>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>

            <Dialog
                open={selectedForRecovery !== null}
                onOpenChange={(open) => {
                    if (!open) setSelectedForRecovery(null);
                }}
            >
                <div className='space-y-6 p-4'>
                    <DialogHeader>
                        <DialogTitle>{t('serverBackups.recoverTitle')}</DialogTitle>
                        <DialogDescription>{t('serverBackups.recoverDescription')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant='outline' onClick={() => setSelectedForRecovery(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button variant='destructive' onClick={() => void handleRecoverBackup()}>
                            {t('serverBackups.recoverAction')}
                        </Button>
                    </DialogFooter>
                </div>
            </Dialog>

            {/* Create backup confirm dialog */}
            <Dialog open={confirmCreateOpen} onOpenChange={setConfirmCreateOpen}>
                <div className='space-y-6 p-4'>
                    <DialogHeader>
                        <DialogTitle>{t('serverBackups.createBackup')}</DialogTitle>
                        <DialogDescription>{t('serverBackups.createBackupDescription')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter className='gap-3'>
                        <Button
                            variant='outline'
                            onClick={() => setConfirmCreateOpen(false)}
                            disabled={creating}
                            className='rounded-lg'
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button variant='destructive' onClick={handleCreateBackup} disabled={creating}>
                            {creating ? <Loader2 className='mr-2 h-4 w-4 animate-spin' /> : null}
                            {t('serverBackups.create')}
                        </Button>
                    </DialogFooter>
                </div>
            </Dialog>

            {/* Delete backup confirm dialog */}
            <Dialog open={confirmDeleteOpen} onOpenChange={setConfirmDeleteOpen}>
                <div className='space-y-6 p-4'>
                    <DialogHeader>
                        <DialogTitle>{t('serverBackups.confirmDeleteTitle')}</DialogTitle>
                        <DialogDescription>{t('serverBackups.deleteConfirm')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter className='gap-3'>
                        <Button
                            variant='outline'
                            onClick={() => setConfirmDeleteOpen(false)}
                            disabled={deleting}
                            className='rounded-lg'
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button variant='destructive' onClick={handleDeleteBackup} disabled={deleting}>
                            {deleting ? <Loader2 className='mr-2 h-4 w-4 animate-spin' /> : null}
                            {t('serverBackups.delete')}
                        </Button>
                    </DialogFooter>
                </div>
            </Dialog>

            {/* Restore backup confirm dialog */}
            <Dialog open={confirmRestoreOpen} onOpenChange={setConfirmRestoreOpen}>
                <div className='space-y-6 p-4'>
                    <DialogHeader>
                        <DialogTitle>{t('serverBackups.confirmRestoreTitle')}</DialogTitle>
                        <DialogDescription>
                            <div className='space-y-3'>
                                <p className='flex items-center gap-2 font-semibold text-amber-700 dark:text-amber-400'>
                                    <AlertTriangle className='h-4 w-4' />
                                    {t('serverBackups.restoreWarning')}
                                </p>
                                <p>{t('serverBackups.restoreConfirm')}</p>
                                {selectedForRestore && (
                                    <div className='fp-surface-inset mt-4 rounded-lg border p-3'>
                                        <p className='text-muted-foreground font-mono text-sm'>
                                            {selectedForRestore.volid}
                                        </p>
                                        <p className='text-muted-foreground mt-1 text-xs'>
                                            {backupDisplayTime(selectedForRestore)}
                                        </p>
                                    </div>
                                )}
                            </div>
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className='gap-3'>
                        <Button
                            variant='outline'
                            onClick={() => setConfirmRestoreOpen(false)}
                            disabled={restoring}
                            className='rounded-lg'
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button variant='destructive' onClick={handleRestoreBackup} disabled={restoring}>
                            {restoring ? (
                                <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                            ) : (
                                <RotateCcw className='mr-2 h-4 w-4' />
                            )}
                            {t('serverBackups.restore')}
                        </Button>
                    </DialogFooter>
                </div>
            </Dialog>

            <WidgetRenderer widgets={getWidgets('vds-backups', 'bottom-of-page')} />
        </div>
    );
}
