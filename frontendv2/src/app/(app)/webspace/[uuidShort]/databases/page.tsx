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

import { PageLoading } from '@/components/featherui/PageLoading';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useParams, useRouter, usePathname } from 'next/navigation';
import axios from 'axios';
import { toast } from 'sonner';
import {
    Plus,
    Trash2,
    KeyRound,
    ExternalLink,
    Loader2,
    Download,
    Upload,
    Database as DatabaseIcon,
    RefreshCw,
    Search,
    Eye,
    Copy,
    Server as ServerIcon,
    Globe,
    ShieldAlert,
} from 'lucide-react';
import { ListPagination } from '@/components/featherui/ListPagination';
import { useClientPagination } from '@/hooks/useClientPagination';
import { WebSpacePageHeader as PageHeader } from '@/components/webspace/WebSpacePageHeader';
import { WebSpacePageTips } from '@/components/webspace/WebSpacePageTips';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { DataTable, RowActionsMenu } from '@/components/featherui/DataTable';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogTitle, DialogDescription, DialogHeader, DialogFooter } from '@/components/ui/dialog';
import { useWebSpacePermissions } from '@/hooks/useWebSpacePermissions';
import { WebSpaceSubuserPermissions } from '@/lib/webspace-permissions';
import { useWebSpace } from '@/contexts/WebSpaceContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { WebSpacePageWidgets } from '@/components/webspace/WebSpacePageWidgets';
import { useSettings } from '@/contexts/SettingsContext';
import { appendPmaAuthParams, preparePmaAuthContext, storePmaAuthContext } from '@/lib/pma-auth-context';
import { cn, copyToClipboard as copyUtil } from '@/lib/utils';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { useQueryDialog } from '@/hooks/useQueryDialog';
import { WebSpaceDatabaseDialog } from './WebSpaceDatabaseDialog';

interface DatabaseRow {
    id: number;
    database: string;
    username: string;
    password?: string;
    remote?: string;
    database_type?: string;
    database_host_name?: string;
    database_host?: string;
    database_port?: number;
}

interface DatabaseHost {
    id: number;
    name: string;
    database_type: string;
}

export default function WebSpaceDatabasesPage() {
    const params = useParams();
    const router = useRouter();
    const pathname = usePathname();
    const uuidShort = String(params.uuidShort || '');
    const { hasPermission, loading: permissionsLoading } = useWebSpacePermissions(uuidShort);
    const { webspace } = useWebSpace();
    const { t, locale } = useTranslation();
    const { settings } = useSettings();

    const canRead = hasPermission(WebSpaceSubuserPermissions['database.read']);
    const canCreate = hasPermission(WebSpaceSubuserPermissions['database.create']);
    const canDelete = hasPermission(WebSpaceSubuserPermissions['database.delete']);
    const canReset = hasPermission(WebSpaceSubuserPermissions['database.update']);
    const canViewPassword = hasPermission(WebSpaceSubuserPermissions['database.view_password']);

    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [rows, setRows] = useState<DatabaseRow[]>([]);
    const [hosts, setHosts] = useState<DatabaseHost[]>([]);
    const [searchQuery, setSearchQuery] = useState('');
    const [phpMyAdminInstalled, setPhpMyAdminInstalled] = useState(false);
    const [phpPgAdminInstalled, setPhpPgAdminInstalled] = useState(false);
    const [viewDialogOpen, setViewDialogOpen] = useState(false);
    const [confirmDeleteDialogOpen, setConfirmDeleteDialogOpen] = useState(false);
    const [sensitiveWarningOpen, setSensitiveWarningOpen] = useState(false);
    const [viewingDatabase, setViewingDatabase] = useState<DatabaseRow | null>(null);
    const [databaseToDelete, setDatabaseToDelete] = useState<DatabaseRow | null>(null);
    const [deletingId, setDeletingId] = useState<number | null>(null);
    const [showPassword, setShowPassword] = useState(false);
    const [rememberSensitiveChoice, setRememberSensitiveChoice] = useState(false);

    const databaseLimit = Number(webspace?.database_limit ?? 1);
    const atLimit = databaseLimit > 0 && rows.length >= databaseLimit;
    const createDialog = useQueryDialog('create');

    const load = useCallback(async () => {
        try {
            setLoading(true);
            const [listRes, hostsRes, pmaRes, ppaRes] = await Promise.all([
                axios.get(`/api/user/webspaces/${uuidShort}/databases`),
                axios.get(`/api/user/webspaces/${uuidShort}/databases/hosts`).catch(() => null),
                axios.get(`/api/user/webspaces/${uuidShort}/databases/phpmyadmin/check`).catch(() => null),
                axios.get(`/api/user/webspaces/${uuidShort}/databases/phppgadmin/check`).catch(() => null),
            ]);
            const payload = listRes.data?.data;
            const list = (payload?.data ?? payload ?? []) as DatabaseRow[];
            setLoadError(null);
            setRows(Array.isArray(list) ? list : []);
            setHosts((hostsRes?.data?.data?.hosts || []) as DatabaseHost[]);
            setPhpMyAdminInstalled(!!pmaRes?.data?.data?.installed);
            setPhpPgAdminInstalled(!!ppaRes?.data?.data?.installed);
        } catch (err) {
            setLoadError(getApiErrorMessage(err, t, 'webSpaces.databases.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, t]);

    useEffect(() => {
        if (!permissionsLoading && !canRead) {
            toast.error(t('webSpaces.databases.noDatabasePermission'));
            router.push(`/webspace/${uuidShort}`);
            return;
        }
        if (canRead) void load();
    }, [canRead, permissionsLoading, load, uuidShort, router, t]);

    const filtered = useMemo(() => {
        const q = searchQuery.trim().toLowerCase();
        if (!q) return rows;
        return rows.filter((row) =>
            [row.database, row.username, row.database_host, row.database_host_name]
                .filter(Boolean)
                .join(' ')
                .toLowerCase()
                .includes(q),
        );
    }, [rows, searchQuery]);

    const copyToClipboard = (text: string) => copyUtil(text, t);
    const getDatabaseDisplayHost = (db: DatabaseRow) => db.database_host_name || db.database_host || '';

    const openViewDatabase = (db: DatabaseRow) => {
        setViewingDatabase(db);
        const remembered = localStorage.getItem('featherpanel-remember-sensitive-info') === 'true';
        if (remembered) {
            setShowPassword(true);
            setViewDialogOpen(true);
        } else {
            setSensitiveWarningOpen(true);
        }
    };

    const confirmSensitiveWarning = () => {
        if (rememberSensitiveChoice) {
            localStorage.setItem('featherpanel-remember-sensitive-info', 'true');
        }
        setShowPassword(rememberSensitiveChoice);
        setSensitiveWarningOpen(false);
        setViewDialogOpen(true);
    };

    const handleDeleteDatabase = async () => {
        if (!databaseToDelete) return;
        try {
            setDeletingId(databaseToDelete.id);
            await axios.delete(`/api/user/webspaces/${uuidShort}/databases/${databaseToDelete.id}`);
            toast.success(t('webSpaces.databases.deleted'));
            setConfirmDeleteDialogOpen(false);
            await load();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'webSpaces.databases.deleteFailed'));
        } finally {
            setDeletingId(null);
        }
    };

    const dumpDatabase = async (id: number) => {
        try {
            const { data } = await axios.post(`/api/user/webspaces/${uuidShort}/databases/${id}/dump`);
            const sql = String(data?.data?.sql ?? '');
            const filename = String(data?.data?.filename ?? 'database.sql');
            const blob = new Blob([sql], { type: 'application/sql' });
            const href = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = href;
            a.download = filename;
            a.click();
            URL.revokeObjectURL(href);
            toast.success(t('webSpaces.databases.dumpOk'));
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'webSpaces.databases.dumpFailed'));
        }
    };

    const restoreDatabase = async (id: number) => {
        const input = document.createElement('input');
        input.type = 'file';
        input.accept = '.sql,text/plain';
        input.onchange = async () => {
            const file = input.files?.[0];
            if (!file) return;
            try {
                const sql = await file.text();
                await axios.post(`/api/user/webspaces/${uuidShort}/databases/${id}/restore`, { sql });
                toast.success(t('webSpaces.databases.restoreOk'));
            } catch (err) {
                toast.error(getApiErrorMessage(err, t, 'webSpaces.databases.restoreFailed'));
            }
        };
        input.click();
    };

    const resetPassword = async (id: number) => {
        try {
            const { data } = await axios.post(`/api/user/webspaces/${uuidShort}/databases/${id}/reset-password`);
            toast.success(t('webSpaces.databases.passwordReset'));
            if (data?.data?.password) {
                toast.message(t('webSpaces.databases.newPassword', { password: String(data.data.password) }), {
                    duration: 10000,
                });
            }
            await load();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'webSpaces.databases.resetFailed'));
        }
    };

    const openPhpMyAdmin = async (id: number) => {
        try {
            const { data } = await axios.post(`/api/user/webspaces/${uuidShort}/databases/${id}/phpmyadmin/token`);
            if (data?.success && data?.data?.url) {
                storePmaAuthContext(preparePmaAuthContext(settings, t, locale));
                window.open(appendPmaAuthParams(data.data.url, locale), '_blank');
                toast.success(t('serverDatabases.openingPhpMyAdmin'));
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverDatabases.failedToOpenPhpMyAdmin'));
            }
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'serverDatabases.failedToOpenPhpMyAdmin'));
        }
    };

    const openPhpPgAdmin = async (id: number) => {
        try {
            const { data } = await axios.post(`/api/user/webspaces/${uuidShort}/databases/${id}/phppgadmin/token`);
            if (data?.success && data?.data?.url) {
                window.open(data.data.url, '_blank', 'noopener,noreferrer');
                toast.success(t('webSpaces.databases.openingPhpPgAdmin'));
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'webSpaces.databases.failedToOpenPhpPgAdmin'));
            }
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'webSpaces.databases.failedToOpenPhpPgAdmin'));
        }
    };

    const pageFiltered = useClientPagination(filtered);
    const openRemote = rows.filter((db) => db.remote === '%').length;
    const engines = Array.from(new Set(rows.map((db) => db.database_type).filter(Boolean))) as string[];
    const statItems: StatBandItem[] = [
        {
            key: 'count',
            label: t('webSpaces.databases.stats.count'),
            icon: DatabaseIcon,
            value: databaseLimit > 0 ? `${rows.length} / ${databaseLimit}` : String(rows.length),
            segments: databaseLimit > 0 ? { filled: rows.length, total: databaseLimit } : undefined,
            sub: atLimit
                ? t('webSpaces.databases.databaseLimitReached')
                : t('webSpaces.databases.stats.room', {
                      count: databaseLimit > 0 ? String(databaseLimit - rows.length) : '∞',
                  }),
        },
        {
            key: 'engines',
            label: t('webSpaces.databases.stats.engines'),
            icon: ServerIcon,
            value: engines.length > 0 ? engines.join(', ') : '-',
            sub: t('webSpaces.databases.stats.hosts', { count: String(hosts.length) }),
        },
        {
            key: 'remote',
            label: t('webSpaces.databases.stats.remote'),
            icon: Globe,
            value: String(openRemote),
            tone: openRemote > 0 ? 'warning' : 'default',
            sub:
                openRemote > 0
                    ? t('webSpaces.databases.stats.remote_open')
                    : t('webSpaces.databases.stats.remote_closed'),
        },
    ];
    if (loading && rows.length === 0) {
        return <PageLoading />;
    }

    const showHeaderCreateAction = canCreate && rows.length > 0;

    return (
        <WebSpacePageWidgets pageId='webspace-databases'>
            <div key={pathname} className='space-y-8 pb-12'>
                <PageHeader
                    title={t('webSpaces.databases.title')}
                    description={t('webSpaces.databases.description')}
                    actions={
                        <div className='flex w-full items-center gap-2 sm:w-auto sm:gap-3'>
                            {showHeaderCreateAction && (
                                <Button
                                    size='default'
                                    disabled={atLimit || loading}
                                    onClick={() => createDialog.open()}
                                    className='order-1 flex-1 transition-all active:scale-95 sm:order-3 sm:flex-none'
                                >
                                    <Plus className='mr-2 h-4 w-4' />
                                    {t('webSpaces.databases.createDatabase')}
                                </Button>
                            )}
                            <Button
                                variant='glass'
                                size='default'
                                onClick={() => void load()}
                                disabled={loading}
                                className='order-2 sm:order-4'
                                aria-label={t('webSpaces.databases.refresh')}
                            >
                                <RefreshCw className={cn('h-4 w-4 sm:mr-2', loading && 'animate-spin')} />
                                <span className='hidden sm:inline'>{t('webSpaces.databases.refresh')}</span>
                            </Button>
                        </div>
                    }
                />
                <WebSpacePageTips page='databases' />

                {rows.length > 0 && <StatBand items={statItems} />}

                <div className='space-y-6'>
                    <div className='group relative w-full min-w-0 flex-1'>
                        <Search className='text-muted-foreground/80 group-focus-within:text-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors' />
                        <Input
                            placeholder={t('webSpaces.databases.searchPlaceholder')}
                            variant='surface'
                            className='pl-9'
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                        />
                    </div>

                    {loadError && rows.length === 0 ? (
                        <ErrorState message={loadError} onRetry={() => void load()} />
                    ) : filtered.length === 0 ? (
                        <EmptyState
                            title={t('webSpaces.databases.noDatabases')}
                            description={
                                hosts.length === 0
                                    ? t('webSpaces.databases.noHosts')
                                    : t('webSpaces.databases.noDatabasesDescription')
                            }
                            icon={DatabaseIcon}
                            action={
                                canCreate && !atLimit && hosts.length > 0 ? (
                                    <Button size='default' onClick={() => createDialog.open()}>
                                        <Plus className='mr-2 h-4 w-4' />
                                        {t('webSpaces.databases.createDatabase')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <>
                            <DataTable
                                rows={pageFiltered.paged}
                                rowKey={(db) => db.id}
                                columns={[
                                    {
                                        key: 'name',
                                        header: t('serverDatabases.databaseName'),
                                        cell: (db) => (
                                            <div className='flex min-w-0 items-center gap-3'>
                                                <span className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                                                    <DatabaseIcon className='h-4 w-4' />
                                                </span>
                                                <div className='min-w-0'>
                                                    <p className='truncate font-medium'>{db.database}</p>
                                                    <p className='text-muted-foreground text-xs'>{db.database_type}</p>
                                                </div>
                                            </div>
                                        ),
                                    },
                                    {
                                        key: 'user',
                                        header: t('serverDatabases.username'),
                                        cell: (db) => <span className='font-mono text-xs'>{db.username}</span>,
                                    },
                                    {
                                        key: 'host',
                                        header: t('serverDatabases.host'),
                                        cellClassName: 'font-mono text-xs',
                                        cell: (db) =>
                                            `${getDatabaseDisplayHost(db)}${db.database_port ? `:${db.database_port}` : ''}`,
                                    },
                                    {
                                        key: 'remote',
                                        header: t('serverDatabases.remote'),
                                        cell: (db) =>
                                            db.remote === '%' ? (
                                                <span className='inline-flex items-center gap-1.5 text-xs text-emerald-600 dark:text-emerald-400'>
                                                    <Globe className='h-3 w-3' />
                                                    {t('serverDatabases.allHosts')}
                                                </span>
                                            ) : (
                                                <span className='text-muted-foreground font-mono text-xs'>
                                                    {db.remote || '-'}
                                                </span>
                                            ),
                                    },
                                ]}
                                mobileCard={(db) => (
                                    <div className='min-w-0 space-y-1'>
                                        <p className='truncate font-medium'>{db.database}</p>
                                        <p className='text-muted-foreground text-xs'>
                                            {db.database_type ? `${db.database_type} · ` : ''}
                                            {db.username}
                                        </p>
                                        <p className='text-muted-foreground font-mono text-xs'>
                                            {getDatabaseDisplayHost(db)}
                                            {db.database_port ? `:${db.database_port}` : ''}
                                        </p>
                                    </div>
                                )}
                                actions={(db) => {
                                    const isPg = ['postgresql', 'pgsql', 'postgres'].includes(
                                        (db.database_type || '').toLowerCase(),
                                    );
                                    return (
                                        <RowActionsMenu
                                            items={[
                                                {
                                                    label: t('webSpaces.databases.view'),
                                                    icon: Eye,
                                                    onClick: () => openViewDatabase(db),
                                                    hidden: !canViewPassword,
                                                },
                                                {
                                                    label: 'phpMyAdmin',
                                                    icon: ExternalLink,
                                                    onClick: () => void openPhpMyAdmin(db.id),
                                                    hidden: !canViewPassword || !phpMyAdminInstalled || isPg,
                                                },
                                                {
                                                    label: 'phpPgAdmin',
                                                    icon: ExternalLink,
                                                    onClick: () => void openPhpPgAdmin(db.id),
                                                    hidden: !canViewPassword || !phpPgAdminInstalled || !isPg,
                                                },
                                                {
                                                    label: t('webSpaces.databases.dump'),
                                                    icon: Download,
                                                    onClick: () => void dumpDatabase(db.id),
                                                    hidden: !canRead,
                                                },
                                                {
                                                    label: t('webSpaces.databases.restore'),
                                                    icon: Upload,
                                                    onClick: () => void restoreDatabase(db.id),
                                                    hidden: !canReset,
                                                },
                                                {
                                                    label: t('webSpaces.databases.resetPassword'),
                                                    icon: KeyRound,
                                                    onClick: () => void resetPassword(db.id),
                                                    hidden: !canReset,
                                                },
                                                {
                                                    label: t('webSpaces.databases.deleteConfirm'),
                                                    icon: Trash2,
                                                    destructive: true,
                                                    onClick: () => {
                                                        setDatabaseToDelete(db);
                                                        setConfirmDeleteDialogOpen(true);
                                                    },
                                                    hidden: !canDelete,
                                                },
                                            ]}
                                        />
                                    );
                                }}
                            />
                            <ListPagination
                                page={pageFiltered.page}
                                totalPages={pageFiltered.totalPages}
                                totalItems={pageFiltered.totalItems}
                                pageSize={pageFiltered.pageSize}
                                onPageChange={pageFiltered.setPage}
                            />
                        </>
                    )}
                </div>

                <Dialog open={sensitiveWarningOpen} onClose={() => setSensitiveWarningOpen(false)} className='max-w-md'>
                    <div className='space-y-6 p-2'>
                        <DialogHeader className='text-center'>
                            <ShieldAlert className='mx-auto mb-2 h-6 w-6 text-amber-500' />
                            <DialogTitle>{t('serverDatabases.sensitiveInfoWarning')}</DialogTitle>
                            <DialogDescription>{t('serverDatabases.sensitiveInfoDescription')}</DialogDescription>
                        </DialogHeader>
                        <div
                            className='fp-surface group hover:bg-accent/50 mx-1 flex cursor-pointer items-center gap-4 rounded-lg border p-5 transition-all'
                            onClick={() => setRememberSensitiveChoice(!rememberSensitiveChoice)}
                        >
                            <Checkbox
                                id='remember-choice-ws'
                                checked={rememberSensitiveChoice}
                                onCheckedChange={(checked) => setRememberSensitiveChoice(checked === true)}
                                className='h-6 w-6'
                            />
                            <div className='space-y-0.5'>
                                <label
                                    htmlFor='remember-choice-ws'
                                    className='group-hover:text-primary block cursor-pointer text-sm leading-tight font-semibold transition-colors'
                                >
                                    {t('serverDatabases.rememberChoice')}
                                </label>
                                <p className='text-muted-foreground text-xs font-medium'>
                                    {t('serverDatabases.skipWarningInFuture')}
                                </p>
                            </div>
                        </div>
                        <DialogFooter className='gap-3'>
                            <Button variant='ghost' className='flex-1' onClick={() => setSensitiveWarningOpen(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button className='flex-1' onClick={confirmSensitiveWarning}>
                                {t('serverDatabases.viewDatabase')}
                            </Button>
                        </DialogFooter>
                    </div>
                </Dialog>

                <Dialog open={viewDialogOpen} onClose={() => setViewDialogOpen(false)} className='max-w-2xl'>
                    {viewingDatabase && (
                        <div className='space-y-6 p-2'>
                            <DialogHeader>
                                <div className='flex items-center gap-4'>
                                    <div className='fp-icon-tile flex h-9 w-9 items-center justify-center rounded-lg'>
                                        <DatabaseIcon className='h-4 w-4' />
                                    </div>
                                    <div className='space-y-0.5'>
                                        <DialogTitle>{viewingDatabase.database}</DialogTitle>
                                        <DialogDescription>
                                            {t('serverDatabases.databaseCredentials')}
                                        </DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>
                            <div className='space-y-6 px-1'>
                                <div className='fp-surface-inset space-y-4 rounded-lg border p-4'>
                                    <h3 className='text-primary/60 flex items-center gap-2 text-xs font-semibold'>
                                        {t('serverDatabases.connectionDetails')}
                                    </h3>
                                    <div className='grid grid-cols-1 gap-4 sm:grid-cols-3'>
                                        {[
                                            {
                                                label: t('serverDatabases.host'),
                                                value: getDatabaseDisplayHost(viewingDatabase),
                                            },
                                            {
                                                label: t('serverDatabases.port'),
                                                value: String(viewingDatabase.database_port || ''),
                                            },
                                            {
                                                label: t('serverDatabases.type'),
                                                value: viewingDatabase.database_type || '',
                                            },
                                        ].map((item) => (
                                            <div key={item.label} className='space-y-2'>
                                                <label className='text-muted-foreground text-xs font-medium'>
                                                    {item.label}
                                                </label>
                                                <div className='group relative'>
                                                    <Input
                                                        readOnly
                                                        value={item.value || 'N/A'}
                                                        className='pr-10 font-mono text-sm'
                                                    />
                                                    <Button
                                                        aria-label={t('common.copy')}
                                                        variant='ghost'
                                                        size='sm'
                                                        className='absolute top-1/2 right-1 h-7 w-7 -translate-y-1/2 p-0'
                                                        onClick={() => copyToClipboard(item.value || '')}
                                                    >
                                                        <Copy className='h-3.5 w-3.5' />
                                                    </Button>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                                <div className='fp-surface-inset space-y-4 rounded-lg border p-4'>
                                    <h3 className='text-primary/60 flex items-center gap-2 text-xs font-semibold'>
                                        {t('serverDatabases.loginCredentials')}
                                    </h3>
                                    <div className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
                                        <div className='space-y-2'>
                                            <label className='text-muted-foreground text-xs font-medium'>
                                                {t('serverDatabases.username')}
                                            </label>
                                            <div className='group relative'>
                                                <Input
                                                    readOnly
                                                    value={viewingDatabase.username}
                                                    className='pr-10 font-mono text-sm'
                                                />
                                                <Button
                                                    aria-label={t('common.copy')}
                                                    variant='ghost'
                                                    size='sm'
                                                    className='absolute top-1/2 right-1 h-7 w-7 -translate-y-1/2 p-0'
                                                    onClick={() => copyToClipboard(viewingDatabase.username)}
                                                >
                                                    <Copy className='h-3.5 w-3.5' />
                                                </Button>
                                            </div>
                                        </div>
                                        <div className='space-y-2'>
                                            <div className='flex items-center justify-between'>
                                                <label className='text-muted-foreground text-xs font-medium'>
                                                    {t('serverDatabases.password')}
                                                </label>
                                                <button
                                                    className='text-primary text-xs font-semibold hover:underline'
                                                    onClick={() => setShowPassword(!showPassword)}
                                                >
                                                    {showPassword ? t('common.hide') : t('common.show')}
                                                </button>
                                            </div>
                                            <div className='group relative'>
                                                <Input
                                                    readOnly
                                                    type={showPassword ? 'text' : 'password'}
                                                    value={
                                                        viewingDatabase.password &&
                                                        viewingDatabase.password !== '[REDACTED]'
                                                            ? viewingDatabase.password
                                                            : ''
                                                    }
                                                    className='pr-10 font-mono text-sm'
                                                />
                                                {viewingDatabase.password &&
                                                    viewingDatabase.password !== '[REDACTED]' && (
                                                        <Button
                                                            aria-label={t('common.copy')}
                                                            variant='ghost'
                                                            size='sm'
                                                            className='absolute top-1/2 right-1 h-7 w-7 -translate-y-1/2 p-0'
                                                            onClick={() =>
                                                                copyToClipboard(viewingDatabase.password || '')
                                                            }
                                                        >
                                                            <Copy className='h-3.5 w-3.5' />
                                                        </Button>
                                                    )}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <DialogFooter className='flex-col gap-4 sm:flex-row'>
                                <Button
                                    variant='ghost'
                                    onClick={() => {
                                        localStorage.removeItem('featherpanel-remember-sensitive-info');
                                        toast.success(t('serverDatabases.rememberedChoiceCleared'));
                                    }}
                                    className='text-xs font-semibold opacity-40 transition-opacity hover:opacity-100 sm:mr-auto'
                                >
                                    {t('serverDatabases.resetWarning')}
                                </Button>
                                <Button
                                    size='default'
                                    className='px-10 font-semibold'
                                    onClick={() => setViewDialogOpen(false)}
                                >
                                    {t('common.close')}
                                </Button>
                            </DialogFooter>
                        </div>
                    )}
                </Dialog>

                <Dialog
                    open={confirmDeleteDialogOpen}
                    onClose={() => setConfirmDeleteDialogOpen(false)}
                    className='max-w-md'
                >
                    <div className='space-y-6 p-2'>
                        <DialogHeader className='text-center'>
                            <Trash2 className='mx-auto mb-2 h-6 w-6 text-red-500' />
                            <DialogTitle>{t('webSpaces.databases.confirmDeleteTitle')}</DialogTitle>
                            <DialogDescription>
                                {t('webSpaces.databases.confirmDeleteDescription', {
                                    database: databaseToDelete?.database || '',
                                })}
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter className='gap-3'>
                            <Button
                                variant='ghost'
                                className='flex-1'
                                onClick={() => setConfirmDeleteDialogOpen(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button
                                variant='destructive'
                                className='flex-1'
                                onClick={() => void handleDeleteDatabase()}
                                disabled={deletingId !== null}
                            >
                                {deletingId !== null ? (
                                    <Loader2 className='h-5 w-5 animate-spin' />
                                ) : (
                                    t('common.delete')
                                )}
                            </Button>
                        </DialogFooter>
                    </div>
                </Dialog>
                {canCreate && (
                    <WebSpaceDatabaseDialog
                        uuidShort={uuidShort}
                        open={createDialog.isOpen}
                        onOpenChange={createDialog.onOpenChange}
                        blockedReason={
                            databaseLimit === 0
                                ? t('webSpaces.databases.noHosts')
                                : atLimit
                                  ? t('webSpaces.databases.databaseLimitReachedDescription', {
                                        limit: String(databaseLimit),
                                    })
                                  : null
                        }
                        onCreated={() => void load()}
                    />
                )}
            </div>
        </WebSpacePageWidgets>
    );
}
