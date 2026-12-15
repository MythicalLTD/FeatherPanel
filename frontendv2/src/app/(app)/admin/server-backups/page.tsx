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
import { toast } from 'sonner';
import { Archive, ArchiveRestore, Download, RefreshCw, Search, Trash2 } from 'lucide-react';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListPagination } from '@/components/featherui/ListPagination';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatBytes } from '@/lib/format';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import Permissions from '@/lib/permissions';
import { FailedBackupDeletions } from '@/components/admin/FailedBackupDeletions';

type Scope = 'kept' | 'all' | 'failed';

type AdminBackup = {
    uuid: string;
    name: string;
    adapter: string;
    bytes: number;
    is_successful: boolean;
    is_locked: boolean;
    created_at: string | null;
    completed_at: string | null;
    kept: boolean;
    kept_at: string | null;
    has_snapshot: boolean;
    server: { id: number; name: string; uuid: string; uuid_short: string } | null;
    source_server: { uuid: string | null; name: string | null };
    node: { id: number; name: string } | null;
    owner: { id: number; username: string; email: string } | null;
    restorable: boolean;
};

export default function AdminServerBackupsPage() {
    const { t } = useTranslation();
    const router = useRouter();
    const { hasPermission } = useSession();
    const [scope, setScope] = useState<Scope>('kept');
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [page, setPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);
    const [totalRecords, setTotalRecords] = useState(0);
    const [backups, setBackups] = useState<AdminBackup[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [busy, setBusy] = useState<string | null>(null);

    const canCreate =
        hasPermission(Permissions.ADMIN_SERVERS_CREATE) && hasPermission(Permissions.ADMIN_BACKUPS_RESTORE);
    const canDownload = hasPermission(Permissions.ADMIN_BACKUPS_DOWNLOAD);
    const canDelete = hasPermission(Permissions.ADMIN_BACKUPS_DELETE);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(search.trim());
            setPage(1);
        }, 400);
        return () => clearTimeout(timer);
    }, [search]);

    const [refreshToken, setRefreshToken] = useState(0);
    const [failedTotal, setFailedTotal] = useState<number | null>(null);

    useEffect(() => {
        axios
            .get('/api/admin/backups/failed-deletions', { params: { page: 1, limit: 1 } })
            .then(({ data }) => setFailedTotal(Number(data?.data?.pagination?.total_records ?? 0)))
            .catch(() => setFailedTotal(null));
    }, []);

    const load = useCallback(async () => {
        if (scope === 'failed') return;
        setLoading(true);
        try {
            setLoadError(null);
            const { data } = await axios.get('/api/admin/server-backups', {
                params: { scope, search: debouncedSearch || undefined, page, limit: 20 },
            });
            setBackups(data?.data?.backups ?? []);
            setTotalPages(Number(data?.data?.pagination?.total_pages ?? 1));
            setTotalRecords(Number(data?.data?.pagination?.total_records ?? 0));
        } catch (error) {
            setLoadError(getApiErrorMessage(error, t, 'admin.serverBackups.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [scope, debouncedSearch, page, t]);

    useEffect(() => {
        void load();
    }, [load]);

    const download = async (backup: AdminBackup) => {
        setBusy(backup.uuid);
        try {
            const { data } = await axios.get(`/api/admin/server-backups/${backup.uuid}/download`);
            const url = data?.data?.download_url;
            if (url) {
                window.open(url, '_blank', 'noopener,noreferrer');
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.serverBackups.downloadFailed'));
        } finally {
            setBusy(null);
        }
    };

    const remove = async (backup: AdminBackup) => {
        if (!confirm(t('admin.serverBackups.deleteConfirm', { name: backup.name }))) return;
        setBusy(backup.uuid);
        try {
            await axios.delete(`/api/admin/server-backups/${backup.uuid}`);
            toast.success(t('admin.serverBackups.deleteSuccess'));
            void load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.serverBackups.deleteFailed'));
        } finally {
            setBusy(null);
        }
    };

    const adapterLabel = (adapter: string) => {
        if (adapter === 'wings') return t('admin.serverBackups.adapters.wings');
        if (adapter === 'pbs') return t('admin.serverBackups.adapters.pbs');
        if (adapter === 's3') return t('admin.serverBackups.adapters.s3');
        if (adapter === 'resumable') return t('admin.serverBackups.adapters.resumable');
        return adapter;
    };

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('admin.serverBackups.title')}
                description={t('admin.serverBackups.description')}
                icon={Archive}
                actions={
                    <Button
                        variant='outline'
                        size='icon'
                        onClick={() => (scope === 'failed' ? setRefreshToken((n) => n + 1) : void load())}
                        title={t('common.refresh')}
                    >
                        <RefreshCw className='h-4 w-4' />
                    </Button>
                }
            />

            <div className='flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between'>
                <Tabs
                    value={scope}
                    onValueChange={(value) => {
                        setScope(value as Scope);
                        setPage(1);
                    }}
                >
                    <TabsList className='flex h-auto w-full flex-wrap justify-start gap-1 sm:w-auto [&>button]:h-8'>
                        <TabsTrigger value='kept'>{t('admin.serverBackups.tabKept')}</TabsTrigger>
                        <TabsTrigger value='all'>{t('admin.serverBackups.tabAll')}</TabsTrigger>
                        <TabsTrigger value='failed' data-testid='tab-failed-deletions'>
                            {t('admin.serverBackups.tabFailed')}
                            {failedTotal !== null && failedTotal > 0 && (
                                <span className='bg-destructive/15 text-destructive ml-1.5 rounded-md px-1.5 text-xs font-semibold tabular-nums'>
                                    {failedTotal}
                                </span>
                            )}
                        </TabsTrigger>
                    </TabsList>
                </Tabs>
                <div className='w-full sm:w-80'>
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('admin.serverBackups.searchPlaceholder')}
                        icon={<Search className='h-4 w-4' />}
                    />
                </div>
            </div>

            {scope === 'failed' ? (
                <FailedBackupDeletions
                    key={refreshToken}
                    search={debouncedSearch}
                    canRetry={canDelete}
                    onTotalChange={setFailedTotal}
                />
            ) : loading ? (
                <TableSkeleton count={5} />
            ) : loadError && backups.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load()} />
            ) : backups.length === 0 ? (
                <EmptyState
                    icon={Archive}
                    title={
                        scope === 'kept' ? t('admin.serverBackups.emptyKeptTitle') : t('admin.serverBackups.emptyTitle')
                    }
                    description={
                        scope === 'kept'
                            ? t('admin.serverBackups.emptyKeptDescription')
                            : t('admin.serverBackups.emptyDescription')
                    }
                />
            ) : (
                <>
                    <ResourceTable>
                        {backups.map((backup) => {
                            const badges: ResourceBadge[] = [
                                { label: adapterLabel(backup.adapter) },
                                backup.kept
                                    ? {
                                          label: t('admin.serverBackups.badgeKept'),
                                          className: 'bg-amber-500/10 text-amber-700 dark:text-amber-400',
                                      }
                                    : {
                                          label: t('admin.serverBackups.badgeLive'),
                                          className: 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400',
                                      },
                            ];
                            if (!backup.is_successful) {
                                badges.push({
                                    label: t('admin.serverBackups.badgeUnfinished'),
                                    className: 'bg-destructive/15 text-destructive',
                                });
                            }
                            if (!backup.has_snapshot) {
                                badges.push({
                                    label: t('admin.serverBackups.badgeNoSettings'),
                                    className: 'bg-muted text-muted-foreground',
                                });
                            }
                            const serverName =
                                backup.source_server?.name ??
                                backup.source_server?.uuid ??
                                t('admin.serverBackups.unknownServer');
                            return (
                                <ResourceCard
                                    key={backup.uuid}
                                    icon={Archive}
                                    title={backup.name}
                                    subtitle={t('admin.serverBackups.subtitle', {
                                        server: String(serverName),
                                        size: formatBytes(backup.bytes),
                                    })}
                                    description={[
                                        backup.node
                                            ? t('admin.serverBackups.onNode', { node: backup.node.name })
                                            : null,
                                        backup.owner
                                            ? t('admin.serverBackups.ownedBy', { owner: backup.owner.username })
                                            : null,
                                        backup.kept && backup.kept_at
                                            ? t('admin.serverBackups.keptSince', { time: String(backup.kept_at) })
                                            : backup.created_at
                                              ? t('admin.serverBackups.createdAt', { time: String(backup.created_at) })
                                              : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                    badges={badges}
                                    actions={
                                        <div className='flex items-center gap-1'>
                                            {canCreate && backup.restorable && (
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    onClick={() =>
                                                        router.push(
                                                            `/admin/servers/create?from_backup=${encodeURIComponent(backup.uuid)}`,
                                                        )
                                                    }
                                                    title={t('admin.serverBackups.createServer')}
                                                >
                                                    <ArchiveRestore className='mr-1 h-4 w-4' />
                                                    <span className='hidden md:inline'>
                                                        {t('admin.serverBackups.createServer')}
                                                    </span>
                                                </Button>
                                            )}
                                            {canDownload && backup.is_successful && backup.adapter !== 'pbs' && (
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    disabled={busy === backup.uuid}
                                                    onClick={() => void download(backup)}
                                                    title={t('admin.serverBackups.download')}
                                                >
                                                    <Download className='h-4 w-4' />
                                                </Button>
                                            )}
                                            {canDelete && backup.kept && (
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    disabled={busy === backup.uuid || backup.is_locked}
                                                    onClick={() => void remove(backup)}
                                                    title={t('common.delete')}
                                                >
                                                    <Trash2 className='h-4 w-4' />
                                                </Button>
                                            )}
                                        </div>
                                    }
                                />
                            );
                        })}
                    </ResourceTable>
                    {totalPages > 1 && (
                        <ListPagination
                            page={page}
                            totalPages={totalPages}
                            totalItems={totalRecords}
                            pageSize={20}
                            onPageChange={setPage}
                            className='mt-4'
                        />
                    )}
                </>
            )}
        </div>
    );
}
