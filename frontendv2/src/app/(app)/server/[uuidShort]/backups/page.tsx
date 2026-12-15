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

import { DataTable, RowActionsMenu } from '@/components/featherui/DataTable';

import React, { useState, useEffect, useCallback } from 'react';
import { useParams, useRouter, useSearchParams } from 'next/navigation';
import axios from 'axios';
import { useLiveRefresh } from '@/hooks/useLiveRefresh';
import { realtimeTopics } from '@/lib/realtime';
import {
    Plus,
    Trash2,
    Loader2,
    Archive,
    RefreshCw,
    Search,
    ChevronLeft,
    ChevronRight,
    HardDrive,
    Database,
    Lock,
    Unlock,
    RotateCcw,
    Download,
    AlertTriangle,
    Clock,
    Info,
    FolderOpen,
} from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { DatabaseDumpsPanel } from '@/components/server/backup/DatabaseDumpsPanel';
import { BackupStorageBadge } from '@/components/server/backup/BackupStorageBadge';
import { BackupBrowseSheet } from '@/components/server/backup/BackupBrowseSheet';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import { cn, formatMib } from '@/lib/utils';
import { StatusBadge } from '@/components/servers/StatusBadge';
import { triggerSignedUrlDownload } from '@/lib/trigger-signed-download';
import { isBackupLimitDisabled } from '@/lib/server-utils';

import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { ServerPageTips } from '@/components/server/ServerPageTips';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Checkbox } from '@/components/ui/checkbox';
import { PageLoading } from '@/components/featherui/PageLoading';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Dialog, DialogTitle, DialogDescription, DialogHeader, DialogFooter } from '@/components/ui/dialog';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';

import { BackupItem, BackupsResponse, BackupLimitUsage, Server } from '@/types/server';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { ListPagination } from '@/components/featherui/ListPagination';
import { useQueryDialog } from '@/hooks/useQueryDialog';
import type { BackupKind } from '@/components/server/backup/backup-payload';
import { BackupCreateDialog } from './BackupCreateDialog';

/** Backups whose own storage was removed or disconnected cannot be downloaded or restored. */
const storageGone = (b: BackupItem) => b.destination?.state === 'orphaned' || b.destination?.state === 'revoked';

type BackupTab = 'files' | 'databases';

function BackupStatus({
    backup,
}: {
    backup: { completed_at?: string | null; is_successful?: number | boolean; is_stale?: boolean };
}) {
    const { t } = useTranslation();
    const pending = !backup.completed_at && !backup.is_successful;
    const status = pending ? (backup.is_stale ? 'warning' : 'creating') : backup.is_successful ? 'completed' : 'failed';
    const label = pending
        ? t(backup.is_stale ? 'serverBackups.statusStale' : 'serverBackups.statusCreating')
        : backup.is_successful
          ? t('serverBackups.statusSuccessful')
          : t('serverBackups.statusFailed');
    return <StatusBadge status={status} label={label} />;
}

export default function ServerBackupsPage() {
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const params = useParams();
    const router = useRouter();
    const searchParams = useSearchParams();
    const uuidShort = params.uuidShort as string;
    const tabParam = searchParams.get('tab');
    const activeTab: BackupTab = tabParam === 'databases' ? 'databases' : 'files';

    const setActiveTab = (tab: BackupTab) => {
        const next = new URLSearchParams(searchParams.toString());
        if (tab === 'files') {
            next.delete('tab');
        } else {
            next.set('tab', tab);
        }
        const qs = next.toString();
        router.replace(qs ? `/server/${uuidShort}/backups?${qs}` : `/server/${uuidShort}/backups`, { scroll: false });
    };

    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const canRead = hasPermission('backup.read');
    const canCreate = hasPermission('backup.create');
    const createDialog = useQueryDialog('create');
    const [dumpsVersion, setDumpsVersion] = useState(0);
    const createKind: BackupKind =
        createDialog.value === 'database' ? 'database' : createDialog.value === 'full' ? 'full' : 'files';
    const canRestore = hasPermission('backup.restore');
    const canDownload = hasPermission('backup.download');
    const canDelete = hasPermission('backup.delete');
    const canBrowseFiles = hasPermission('file.read');
    const [browseBackup, setBrowseBackup] = useState<BackupItem | null>(null);

    const [backups, setBackups] = useState<BackupItem[]>([]);
    const [loading, setLoading] = useState(true);
    const [server, setServer] = useState<Server | null>(null);
    const [searchQuery, setSearchQuery] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [page, setPage] = useState(1);
    const [pagination, setPagination] = useState({
        current_page: 1,
        total: 0,
        last_page: 1,
        per_page: 20,
    });

    const { fetchWidgets, getWidgets } = usePluginWidgets('server-backups');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const [restoreDialogOpen, setRestoreDialogOpen] = useState(false);
    const [confirmDialogOpen, setConfirmDialogOpen] = useState(false);

    const [restoring, setRestoring] = useState(false);
    const [actionLoading, setActionLoading] = useState(false);

    const [backupToRestore, setBackupToRestore] = useState<BackupItem | null>(null);
    const [truncateDirectory, setTruncateDirectory] = useState(false);

    const [confirmAction, setConfirmAction] = useState<{
        title: string;
        description: string;
        action: () => Promise<void>;
        variant?: 'default' | 'destructive';
    } | null>(null);

    const [selectedUuids, setSelectedUuids] = useState<string[]>([]);
    const [limitUsage, setLimitUsage] = useState<BackupLimitUsage | null>(null);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(searchQuery);
            setPage(1);
        }, 500);
        return () => clearTimeout(timer);
    }, [searchQuery]);

    const [loadError, setLoadError] = useState<string | null>(null);

    const fetchBackups = useCallback(
        async (targetPage = page, quiet = false) => {
            if (!uuidShort) return;

            try {
                if (!quiet) setLoading(true);
                const [backupsRes, serverRes] = await Promise.all([
                    axios.get<BackupsResponse>(`/api/user/servers/${uuidShort}/backups`, {
                        params: {
                            page: targetPage,
                            search: debouncedSearch || undefined,
                        },
                    }),
                    quiet
                        ? Promise.resolve(null)
                        : axios
                              .get<{ success: boolean; data: Server }>(`/api/user/servers/${uuidShort}`)
                              .catch(() => null),
                ]);
                setLoadError(null);

                if (backupsRes.data.success) {
                    setBackups(backupsRes.data.data.data);
                    if (!quiet) setSelectedUuids([]);
                    setLimitUsage(backupsRes.data.data.limit_usage ?? null);
                    const p = backupsRes.data.data.pagination;
                    setPagination({
                        current_page: p.current_page,
                        total: p.total,
                        last_page: p.last_page,
                        per_page: p.per_page,
                    });
                }

                if (serverRes?.data.success) {
                    setServer(serverRes.data.data);
                }
            } catch (error) {
                console.error('Error fetching backups:', error);
                const message = getApiErrorMessage(error, t, 'serverBackups.failedToFetch');
                if (quiet) toast.error(message);
                else setLoadError(message);
            } finally {
                if (!quiet) setLoading(false);
            }
        },
        [uuidShort, debouncedSearch, page, t],
    );

    useEffect(() => {
        if (!permissionsLoading && !canRead) {
            toast.error(t('serverBackups.noBackupPermission'));
            router.push(`/server/${uuidShort}`);
            return;
        }

        if (canRead) {
            fetchBackups();
        }
    }, [canRead, permissionsLoading, fetchBackups, uuidShort, router, t]);

    // Live: Wings reports a finished backup / restore and the panel pushes an event.
    // Polling (only while a backup is running) is the fallback without the hub.
    const hasCreating = backups.some((b) => !b.completed_at && !b.is_successful && !b.is_stale);
    useLiveRefresh({
        topics: [uuidShort && realtimeTopics.server(uuidShort)],
        types: ['backups.updated'],
        refresh: () => void fetchBackups(page, true),
        poll: hasCreating,
        pollMs: 10000,
        enabled: canRead,
    });

    const handleRestoreBackup = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!backupToRestore) return;

        try {
            setRestoring(true);
            const { data } = await axios.post(
                `/api/user/servers/${uuidShort}/backups/${backupToRestore.uuid}/restore`,
                {
                    truncate_directory: truncateDirectory,
                },
            );

            if (data.success) {
                toast.success(t('serverBackups.restoreSuccess'));
                setRestoreDialogOpen(false);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.restoreFailed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverBackups.restoreFailed'));
        } finally {
            setRestoring(false);
        }
    };

    const handleRecoverBackup = (backup: BackupItem) => {
        setConfirmAction({
            title: t('serverBackups.recoverTitle'),
            description: t('serverBackups.recoverDescription'),
            variant: 'destructive',
            action: async () => {
                try {
                    const { data } = await axios.post(`/api/user/servers/${uuidShort}/backups/${backup.uuid}/recover`, {
                        confirm_interrupted: true,
                    });
                    if (data.success) {
                        toast.success(t('serverBackups.recoverSuccess'));
                        await fetchBackups();
                    } else {
                        toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.recoverFailed'));
                    }
                } catch (error) {
                    toast.error(getApiErrorMessage(error, t, 'serverBackups.recoverFailed'));
                }
            },
        });
        setConfirmDialogOpen(true);
    };

    const handleDeleteBackup = (backup: BackupItem) => {
        setConfirmAction({
            title: t('serverBackups.confirmDeleteTitle'),
            description: t('serverBackups.deleteConfirm'),
            variant: 'destructive',
            action: async () => {
                const { data } = await axios.delete(`/api/user/servers/${uuidShort}/backups/${backup.uuid}`);
                if (data.success) {
                    toast.success(t('serverBackups.deleteSuccess'));
                    fetchBackups();
                } else {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.deleteFailed'));
                }
            },
        });
        setConfirmDialogOpen(true);
    };

    const deletableBackups = backups.filter((b) => b.is_locked !== 1);
    const allDeletableSelected =
        deletableBackups.length > 0 && deletableBackups.every((b) => selectedUuids.includes(b.uuid));

    const toggleBackupSelection = (uuid: string) => {
        setSelectedUuids((prev) => (prev.includes(uuid) ? prev.filter((id) => id !== uuid) : [...prev, uuid]));
    };

    const toggleSelectAllDeletable = () => {
        if (allDeletableSelected) {
            setSelectedUuids([]);
        } else {
            setSelectedUuids(deletableBackups.map((b) => b.uuid));
        }
    };

    const handleBulkDeleteResult = (data: {
        success: boolean;
        message?: string;
        data?: { deleted_count?: number; skipped_count?: number; failed_count?: number };
    }) => {
        if (!data.success) {
            toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.bulkDeleteFailed'));
            return;
        }
        const deleted = data.data?.deleted_count ?? 0;
        const skipped = data.data?.skipped_count ?? 0;
        const failed = data.data?.failed_count ?? 0;
        if (skipped > 0 || failed > 0) {
            toast.success(
                t('serverBackups.bulkDeletePartial', {
                    deleted: String(deleted),
                    skipped: String(skipped),
                    failed: String(failed),
                }),
            );
        } else {
            toast.success(t('serverBackups.bulkDeleteSuccess', { count: String(deleted) }));
        }
        setSelectedUuids([]);
        fetchBackups();
    };

    const handleDeleteSelected = () => {
        if (selectedUuids.length === 0) return;
        setConfirmAction({
            title: t('serverBackups.confirmBulkDeleteTitle'),
            description: t('serverBackups.confirmBulkDeleteDescription', {
                count: String(selectedUuids.length),
            }),
            variant: 'destructive',
            action: async () => {
                try {
                    const { data } = await axios.delete(`/api/user/servers/${uuidShort}/backups/bulk-delete`, {
                        data: { uuids: selectedUuids },
                    });
                    handleBulkDeleteResult(data);
                } catch (error) {
                    toast.error(getApiErrorMessage(error, t, 'serverBackups.bulkDeleteFailed'));
                }
            },
        });
        setConfirmDialogOpen(true);
    };

    const handleDeleteAll = () => {
        setConfirmAction({
            title: t('serverBackups.confirmDeleteAllTitle'),
            description: t('serverBackups.confirmDeleteAllDescription'),
            variant: 'destructive',
            action: async () => {
                try {
                    const { data } = await axios.delete(`/api/user/servers/${uuidShort}/backups/bulk-delete`, {
                        data: { all: true },
                    });
                    handleBulkDeleteResult(data);
                } catch (error) {
                    toast.error(getApiErrorMessage(error, t, 'serverBackups.bulkDeleteFailed'));
                }
            },
        });
        setConfirmDialogOpen(true);
    };

    const handleLockBackup = (backup: BackupItem, lock: boolean) => {
        setConfirmAction({
            title: lock ? t('serverBackups.confirmLockTitle') : t('serverBackups.confirmUnlockTitle'),
            description: lock ? t('serverBackups.lockConfirm') : t('serverBackups.unlockConfirm'),
            action: async () => {
                const endpoint = lock ? 'lock' : 'unlock';
                const { data } = await axios.post(`/api/user/servers/${uuidShort}/backups/${backup.uuid}/${endpoint}`);
                if (data.success) {
                    toast.success(lock ? t('serverBackups.lockSuccess') : t('serverBackups.unlockSuccess'));
                    fetchBackups();
                } else {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.failedToPerformAction'));
                }
            },
        });
        setConfirmDialogOpen(true);
    };

    const handleDownloadBackup = async (backup: BackupItem) => {
        try {
            const { data } = await axios.get(`/api/user/servers/${uuidShort}/backups/${backup.uuid}/download`);
            if (data.success) {
                triggerSignedUrlDownload(data.data.download_url);
                toast.success(t('serverBackups.downloadSuccess'));
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverBackups.downloadFailed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverBackups.downloadFailed'));
        }
    };

    // Only backups on the host's storage use the limit; the rest live on the user's own storage.
    const backupCountTotal = limitUsage ? limitUsage.used : pagination.total;
    const uncountedBackups = limitUsage ? Math.max(0, limitUsage.total - limitUsage.used) : 0;
    const ownStorageAvailable = Boolean(limitUsage?.byo_enabled && !limitUsage.byo_counts_toward_limit);
    const fifoRolling = Boolean(server?.fifo_rolling_enabled);
    const backupsDisabled = server ? isBackupLimitDisabled(server.backup_limit) : false;
    const atBackupCapacity =
        !!server &&
        !backupsDisabled &&
        !fifoRolling &&
        server.backup_limit > 0 &&
        backupCountTotal >= server.backup_limit;
    const showHeaderCreateAction = canCreate && (activeTab === 'databases' || backups.length > 0);

    const backupLimit = server?.backup_limit ?? 0;
    const totalBytes = backups.reduce((sum, b) => sum + (b.bytes || 0), 0);
    const latestBackup = backups
        .filter((b) => b.is_successful === 1)
        .reduce<BackupItem | null>(
            (latest, b) =>
                !latest || (b.completed_at ?? b.created_at) > (latest.completed_at ?? latest.created_at) ? b : latest,
            null,
        );
    const lockedCount = backups.filter((b) => b.is_locked === 1).length;
    const failedCount = backups.filter((b) => b.completed_at && b.is_successful !== 1).length;
    const statItems: StatBandItem[] = [
        {
            key: 'count',
            label: t('serverBackups.stats.count'),
            icon: Archive,
            value: String(backupCountTotal),
            sub: [
                server
                    ? backupsDisabled
                        ? t('common.disabled')
                        : backupLimit > 0
                          ? t('serverBackups.stats.of_limit', { limit: String(backupLimit) })
                          : t('serverBackups.stats.no_limit')
                    : null,
                fifoRolling ? 'FIFO' : null,
                uncountedBackups > 0
                    ? t('serverBackups.storageTarget.uncounted', { count: String(uncountedBackups) })
                    : null,
            ]
                .filter(Boolean)
                .join(' · '),
            segments: backupLimit > 0 ? { filled: backupCountTotal, total: backupLimit } : undefined,
            tone: atBackupCapacity ? 'warning' : 'default',
        },
        {
            key: 'size',
            label: t('serverBackups.stats.size'),
            icon: HardDrive,
            value: formatMib(totalBytes / 1024 / 1024),
            sub: t('serverBackups.stats.size_hint', { count: String(backups.length) }),
        },
        {
            key: 'latest',
            label: t('serverBackups.stats.latest'),
            icon: Clock,
            value: latestBackup
                ? formatRelativeTime(latestBackup.completed_at ?? latestBackup.created_at, dateOpts)
                : t('serverBackups.stats.never'),
            sub: latestBackup?.name,
        },
        failedCount > 0
            ? {
                  key: 'failed',
                  label: t('serverBackups.stats.failed'),
                  icon: AlertTriangle,
                  value: String(failedCount),
                  sub: t('serverBackups.stats.failed_hint'),
                  tone: 'danger',
              }
            : {
                  key: 'locked',
                  label: t('serverBackups.stats.locked'),
                  icon: Lock,
                  value: String(lockedCount),
                  sub: t('serverBackups.stats.locked_hint'),
              },
    ];

    if (permissionsLoading || (activeTab === 'files' && loading && backups.length === 0)) {
        return <PageLoading />;
    }

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('serverBackups.title')}
                description={
                    <div className='flex flex-wrap items-center gap-x-3 gap-y-2'>
                        <span>{t('serverBackups.description')}</span>
                    </div>
                }
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto sm:flex-nowrap sm:items-center sm:gap-3'>
                        {showHeaderCreateAction && (
                            <Button
                                size='default'
                                disabled={loading}
                                onClick={() => createDialog.open()}
                                className='order-1 min-w-0 flex-1 transition-all active:scale-95 sm:order-2 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverBackups.createBackup')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={() => fetchBackups()}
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

            <WidgetRenderer widgets={getWidgets('server-backups', 'backup-header')} />

            <Tabs
                value={activeTab}
                onValueChange={(value) => setActiveTab(value === 'databases' ? 'databases' : 'files')}
                className='space-y-6'
            >
                <TabsList>
                    <TabsTrigger value='files' className='gap-1.5 px-3'>
                        <HardDrive className='h-4 w-4' />
                        {t('serverBackups.tabFiles')}
                    </TabsTrigger>
                    <TabsTrigger value='databases' className='gap-1.5 px-3'>
                        <Database className='h-4 w-4' />
                        {t('serverBackups.tabDatabases')}
                    </TabsTrigger>
                </TabsList>

                <TabsContent value='files' className='mt-0 space-y-6'>
                    {backups.length > 0 && <StatBand items={statItems} />}

                    {server && fifoRolling && server.backup_limit > 0 && (
                        <div className='rounded-lg border border-sky-500/30 px-3.5 py-3 text-sm'>
                            <div className='flex items-start gap-3'>
                                <div className='mt-0.5 shrink-0'>
                                    <Info className='h-4 w-4 text-sky-500' />
                                </div>
                                <div className='space-y-1'>
                                    <h3 className='text-foreground font-medium'>
                                        {t('serverBackups.fifoRollingTitle')}
                                    </h3>
                                    <p className='text-muted-foreground'>
                                        {t('serverBackups.fifoRollingDescription', {
                                            limit: String(server.backup_limit),
                                        })}
                                    </p>
                                </div>
                            </div>
                        </div>
                    )}

                    {backupsDisabled && (
                        <div className='fp-surface-inset rounded-lg border px-3.5 py-3 text-sm'>
                            <div className='flex items-start gap-3'>
                                <div className='mt-0.5 shrink-0'>
                                    <AlertTriangle className='h-4 w-4 text-amber-500' />
                                </div>
                                <div className='space-y-1'>
                                    <h3 className='text-foreground font-medium'>{t('common.disabled')}</h3>
                                    <p className='text-muted-foreground'>{t('serverBackups.noBackupsNoLimit')}</p>
                                </div>
                            </div>
                        </div>
                    )}

                    {atBackupCapacity && (
                        <div className='fp-surface-inset rounded-lg border px-3.5 py-3 text-sm'>
                            <div className='flex items-start gap-3'>
                                <div className='mt-0.5 shrink-0'>
                                    <AlertTriangle className='h-4 w-4 text-amber-500' />
                                </div>
                                <div className='space-y-1'>
                                    <h3 className='text-foreground font-medium'>
                                        {t('serverBackups.backupLimitReached')}
                                    </h3>
                                    <p className='text-muted-foreground'>
                                        {t('serverBackups.backupLimitReachedDescription', {
                                            limit: String(server?.backup_limit || 0),
                                        })}
                                        {ownStorageAvailable ? ` ${t('serverBackups.storageTarget.limitHint')}` : ''}
                                    </p>
                                </div>
                            </div>
                        </div>
                    )}

                    <div className='flex flex-col gap-4 sm:flex-row sm:items-center'>
                        <div className='group relative w-full min-w-0 flex-1'>
                            <Search className='text-muted-foreground/80 group-focus-within:text-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors' />
                            <Input
                                placeholder={t('serverBackups.searchPlaceholder')}
                                variant='surface'
                                className='pl-9'
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                            />
                        </div>
                        {canDelete && backups.length > 0 && (
                            <div className='flex shrink-0 items-center gap-2'>
                                {selectedUuids.length > 0 ? (
                                    <Button
                                        variant='destructive'
                                        size='sm'
                                        onClick={handleDeleteSelected}
                                        disabled={actionLoading}
                                    >
                                        <Trash2 className='mr-2 h-4 w-4' />
                                        {t('serverBackups.deleteSelected')} ({selectedUuids.length})
                                    </Button>
                                ) : (
                                    <Button
                                        variant='ghost'
                                        size='sm'
                                        onClick={handleDeleteAll}
                                        disabled={loading || actionLoading || pagination.total === 0}
                                        className='text-red-500 hover:text-red-500'
                                    >
                                        <Trash2 className='mr-2 h-4 w-4' />
                                        {t('serverBackups.deleteAll')}
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>

                    {pagination.total > pagination.per_page && (
                        <ListPagination
                            page={pagination.current_page}
                            totalPages={pagination.last_page}
                            disabled={loading}
                            onPageChange={(nextPage) => fetchBackups(nextPage)}
                        />
                    )}

                    {loadError && backups.length === 0 ? (
                        <ErrorState message={loadError} onRetry={() => fetchBackups()} />
                    ) : backups.length === 0 ? (
                        <EmptyState
                            title={t('serverBackups.noBackups')}
                            description={
                                server?.backup_limit === 0
                                    ? t('serverBackups.noBackupsNoLimit')
                                    : t('serverBackups.noBackupsDescription')
                            }
                            icon={Archive}
                            action={
                                canCreate ? (
                                    <Button size='default' onClick={() => createDialog.open()}>
                                        <Plus className='mr-2 h-4 w-4' />
                                        {t('serverBackups.createBackup')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <DataTable
                            rows={backups}
                            rowKey={(backup) => backup.id}
                            columns={[
                                ...(canDelete
                                    ? [
                                          {
                                              key: 'select',
                                              header: (
                                                  <Checkbox
                                                      checked={allDeletableSelected}
                                                      onCheckedChange={toggleSelectAllDeletable}
                                                      disabled={deletableBackups.length === 0}
                                                      aria-label={t('serverBackups.selectAll')}
                                                  />
                                              ),
                                              className: 'w-10',
                                              cell: (backup: (typeof backups)[number]) => (
                                                  <Checkbox
                                                      checked={selectedUuids.includes(backup.uuid)}
                                                      disabled={backup.is_locked === 1}
                                                      onCheckedChange={() => toggleBackupSelection(backup.uuid)}
                                                      aria-label={backup.name}
                                                  />
                                              ),
                                          },
                                      ]
                                    : []),
                                {
                                    key: 'name',
                                    header: t('serverBackups.name'),
                                    cell: (backup) => (
                                        <div className='flex min-w-0 items-center gap-3'>
                                            <span className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                                                <Archive className='h-4 w-4' />
                                            </span>
                                            <div className='min-w-0'>
                                                <p className='truncate font-medium'>{backup.name}</p>
                                                {backup.is_locked === 1 && (
                                                    <p className='flex items-center gap-1 text-xs text-amber-700 dark:text-amber-400'>
                                                        <Lock className='h-3 w-3' />
                                                        {t('serverBackups.statusLocked')}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                    ),
                                },
                                {
                                    key: 'status',
                                    header: t('common.status'),
                                    cell: (backup) => <BackupStatus backup={backup} />,
                                },
                                {
                                    key: 'size',
                                    header: t('serverBackups.size'),
                                    className: 'text-muted-foreground whitespace-nowrap',
                                    cell: (backup) => formatMib(backup.bytes / 1024 / 1024),
                                },
                                {
                                    key: 'disk',
                                    header: t('serverBackups.storage'),
                                    className: 'text-muted-foreground',
                                    cell: (backup) => <BackupStorageBadge backup={backup} />,
                                },
                                {
                                    key: 'created',
                                    header: t('serverBackups.created'),
                                    className: 'text-muted-foreground whitespace-nowrap text-xs',
                                    cell: (backup) => formatDateTimeInTz(backup.created_at, dateOpts),
                                },
                            ]}
                            mobileCard={(backup) => (
                                <div className='flex min-w-0 items-start gap-3'>
                                    {canDelete && (
                                        <Checkbox
                                            checked={selectedUuids.includes(backup.uuid)}
                                            disabled={backup.is_locked === 1}
                                            onCheckedChange={() => toggleBackupSelection(backup.uuid)}
                                            aria-label={backup.name}
                                            className='mt-1'
                                        />
                                    )}
                                    <div className='min-w-0 space-y-1.5'>
                                        <p className='truncate font-medium'>{backup.name}</p>
                                        <BackupStatus backup={backup} />
                                        <BackupStorageBadge backup={backup} />
                                        <p className='text-muted-foreground text-xs'>
                                            {formatMib(backup.bytes / 1024 / 1024)} ·{' '}
                                            {formatDateTimeInTz(backup.created_at, dateOpts)}
                                        </p>
                                    </div>
                                </div>
                            )}
                            actions={(backup) =>
                                (canRestore || canDownload || canDelete) && (
                                    <RowActionsMenu
                                        items={[
                                            {
                                                label: t('serverBackups.restore'),
                                                icon: RotateCcw,
                                                hidden: !(
                                                    canRestore &&
                                                    backup.is_successful === 1 &&
                                                    !storageGone(backup)
                                                ),
                                                disabled: backup.is_locked === 1,
                                                onClick: () => {
                                                    setBackupToRestore(backup);
                                                    setRestoreDialogOpen(true);
                                                },
                                            },
                                            {
                                                label: t('serverBackups.browse.action'),
                                                icon: FolderOpen,
                                                hidden: !(
                                                    canBrowseFiles &&
                                                    backup.is_successful === 1 &&
                                                    !storageGone(backup) &&
                                                    supportsDaemonFeature(
                                                        server?.node?.capabilities,
                                                        'backup_browse',
                                                        server?.node?.daemon_type,
                                                    )
                                                ),
                                                onClick: () => setBrowseBackup(backup),
                                            },
                                            {
                                                label: t('serverBackups.download'),
                                                icon: Download,
                                                hidden: !(
                                                    canDownload &&
                                                    backup.is_successful === 1 &&
                                                    backup.disk !== 'pbs' &&
                                                    !storageGone(backup)
                                                ),
                                                onClick: () => handleDownloadBackup(backup),
                                            },
                                            {
                                                label: t('serverBackups.recoverAction'),
                                                icon: AlertTriangle,
                                                hidden: !(canDelete && backup.is_stale),
                                                onClick: () => handleRecoverBackup(backup),
                                            },
                                            {
                                                label:
                                                    backup.is_locked === 1
                                                        ? t('serverBackups.unlock')
                                                        : t('serverBackups.lock'),
                                                icon: backup.is_locked === 1 ? Unlock : Lock,
                                                onClick: () => handleLockBackup(backup, backup.is_locked === 0),
                                            },
                                            {
                                                label: t('serverBackups.delete'),
                                                icon: Trash2,
                                                destructive: true,
                                                separated: true,
                                                hidden: !canDelete,
                                                disabled: backup.is_locked === 1,
                                                onClick: () => handleDeleteBackup(backup),
                                            },
                                        ]}
                                    />
                                )
                            }
                        />
                    )}

                    {pagination.total > pagination.per_page && (
                        <div className='border-border/40 flex items-center justify-between border-t px-6 py-8'>
                            <p className='text-muted-foreground text-sm font-semibold'>
                                {t('serverActivities.pagination.showing', {
                                    from: String((pagination.current_page - 1) * pagination.per_page + 1),
                                    to: String(
                                        Math.min(pagination.current_page * pagination.per_page, pagination.total),
                                    ),
                                    total: String(pagination.total),
                                })}
                            </p>
                            <div className='flex items-center gap-3'>
                                <Button
                                    aria-label={t('common.previousPage')}
                                    variant='glass'
                                    size='sm'
                                    disabled={pagination.current_page === 1 || loading}
                                    onClick={() => {
                                        setPage((p) => p - 1);
                                        fetchBackups(pagination.current_page - 1);
                                    }}
                                    className='h-10 w-10 rounded-lg p-0'
                                >
                                    <ChevronLeft className='h-5 w-5' />
                                </Button>
                                <span className='fp-icon-tile flex h-9 min-w-12 items-center justify-center rounded-lg border px-4 text-sm font-semibold'>
                                    {pagination.current_page} / {pagination.last_page}
                                </span>
                                <Button
                                    aria-label={t('common.nextPage')}
                                    variant='glass'
                                    size='sm'
                                    disabled={pagination.current_page === pagination.last_page || loading}
                                    onClick={() => {
                                        setPage((p) => p + 1);
                                        fetchBackups(pagination.current_page + 1);
                                    }}
                                    className='h-10 w-10 rounded-lg p-0'
                                >
                                    <ChevronRight className='h-5 w-5' />
                                </Button>
                            </div>
                        </div>
                    )}
                </TabsContent>

                <TabsContent value='databases' className='mt-0'>
                    <DatabaseDumpsPanel
                        key={dumpsVersion}
                        uuidShort={uuidShort}
                        canCreate={canCreate}
                        onCreate={() => createDialog.open('database')}
                    />
                </TabsContent>
            </Tabs>

            <WidgetRenderer widgets={getWidgets('server-backups', 'backup-bottom')} />

            {canCreate && (
                <BackupCreateDialog
                    uuidShort={uuidShort}
                    open={createDialog.isOpen}
                    onOpenChange={createDialog.onOpenChange}
                    initialKind={createKind}
                    onCreated={(kind) => {
                        if (kind === 'database') {
                            setDumpsVersion((v) => v + 1);
                            router.replace(`/server/${uuidShort}/backups?tab=databases`, { scroll: false });
                        } else {
                            void fetchBackups();
                        }
                    }}
                />
            )}

            <Dialog open={restoreDialogOpen} onClose={() => setRestoreDialogOpen(false)} className='max-w-xl'>
                <div className='space-y-6 p-2'>
                    <DialogHeader>
                        <div className='flex items-center gap-4'>
                            <div className='fp-surface-inset flex h-10 w-10 items-center justify-center rounded-lg border'>
                                <RotateCcw className='h-5 w-5 text-amber-500' />
                            </div>
                            <div className='space-y-0.5'>
                                <DialogTitle>{t('serverBackups.confirmRestoreTitle')}</DialogTitle>
                                <DialogDescription>{t('serverBackups.restoreBackupDescription')}</DialogDescription>
                            </div>
                        </div>
                    </DialogHeader>

                    <div className='fp-surface-inset mx-1 space-y-3 rounded-lg border p-5'>
                        <div className='text-muted-foreground flex items-center gap-3'>
                            <AlertTriangle className='h-5 w-5' />
                            <h4 className='text-xs leading-none font-semibold'>{t('serverBackups.caution')}</h4>
                        </div>
                        <p className='text-foreground text-sm leading-relaxed font-medium'>
                            {t('serverBackups.truncateDirectoryHelp')}
                        </p>
                    </div>

                    <form onSubmit={handleRestoreBackup} className='space-y-6' data-fp-save-shortcut>
                        <div
                            className='fp-surface fp-surface-interactive group mx-1 flex cursor-pointer items-center gap-4 rounded-lg border p-5'
                            onClick={() => setTruncateDirectory(!truncateDirectory)}
                        >
                            <Checkbox
                                id='truncate-directory'
                                checked={truncateDirectory}
                                onCheckedChange={(checked) => setTruncateDirectory(checked === true)}
                                className='h-6 w-6'
                            />
                            <div className='space-y-0.5'>
                                <label
                                    htmlFor='truncate-directory'
                                    className='group-hover:text-primary block cursor-pointer text-sm leading-tight font-semibold transition-colors'
                                >
                                    {t('serverBackups.truncateDirectory')}
                                </label>
                                <p className='text-muted-foreground text-xs font-medium'>
                                    {t('serverBackups.truncateDirectoryDescription')}
                                </p>
                            </div>
                        </div>

                        <DialogFooter>
                            <Button
                                type='button'
                                variant='ghost'
                                className='flex-1'
                                onClick={() => setRestoreDialogOpen(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button type='submit' disabled={restoring} variant='destructive' className='flex-1'>
                                {restoring ? (
                                    <Loader2 className='h-5 w-5 animate-spin' />
                                ) : (
                                    t('serverBackups.confirmRestore')
                                )}
                            </Button>
                        </DialogFooter>
                    </form>
                </div>
            </Dialog>

            <ConfirmDialog
                open={confirmDialogOpen}
                onOpenChange={setConfirmDialogOpen}
                destructive={confirmAction?.variant === 'destructive'}
                title={
                    <span className='flex items-center gap-4'>
                        <span
                            className={cn(
                                'flex h-12 w-12 items-center justify-center rounded-lg border',
                                confirmAction?.variant === 'destructive'
                                    ? 'border-red-500/20 bg-red-500/10'
                                    : 'bg-primary/10 border-primary/20',
                            )}
                        >
                            {confirmAction?.variant === 'destructive' ? (
                                <Trash2 className='h-6 w-6 text-red-500' />
                            ) : (
                                <Info className='text-primary h-6 w-6' />
                            )}
                        </span>
                        <span className='text-xl leading-none font-semibold'>{confirmAction?.title}</span>
                    </span>
                }
                description={confirmAction?.description}
                cancelLabel={t('common.cancel')}
                confirmLabel={actionLoading ? <Loader2 className='h-5 w-5 animate-spin' /> : t('common.confirm')}
                loading={actionLoading}
                onConfirm={async () => {
                    setActionLoading(true);
                    try {
                        await confirmAction?.action();
                        setConfirmDialogOpen(false);
                    } finally {
                        setActionLoading(false);
                    }
                }}
            />
            <BackupBrowseSheet
                open={browseBackup !== null}
                onOpenChange={(open) => !open && setBrowseBackup(null)}
                uuidShort={uuidShort}
                backupUuid={browseBackup?.uuid ?? null}
                backupName={browseBackup?.name ?? ''}
                canDownload={hasPermission('file.read-content')}
            />
            <ServerPageTips page='backups' />
        </div>
    );
}
