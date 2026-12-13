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
import { useParams, useRouter } from 'next/navigation';
import axios from 'axios';
import { toast } from 'sonner';
import {
    ArrowLeft,
    Copy,
    Download,
    HardDrive,
    KeyRound,
    Lock,
    Play,
    Plus,
    Power,
    RefreshCw,
    RotateCcw,
    ScrollText,
    Square,
    Table2,
    Trash2,
    Zap,
} from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { PageLoading } from '@/components/featherui/PageLoading';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Sensitive } from '@/components/common/Sensitive';
import { cn, copyToClipboard } from '@/lib/utils';
import { getApiErrorMessage } from '@/lib/api-errors';
import type { FeatherNestBackup, FeatherNestInstanceView } from '@/types/server';

type PowerAction = 'start' | 'stop' | 'restart' | 'kill';

type PendingConfirm =
    | { kind: 'restore'; backup: FeatherNestBackup }
    | { kind: 'deleteBackup'; backup: FeatherNestBackup }
    | { kind: 'rotate' }
    | { kind: 'kill' };

const ENGINE_LABELS: Record<string, string> = {
    mariadb: 'MariaDB',
    mysql: 'MySQL',
    postgresql: 'PostgreSQL',
    redis: 'Redis',
    mongodb: 'MongoDB',
};

function formatBytes(bytes: number): string {
    if (!bytes || bytes < 1024) return `${bytes || 0} B`;
    const units = ['KiB', 'MiB', 'GiB', 'TiB'];
    let value = bytes / 1024;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return `${value.toFixed(1)} ${units[unit]}`;
}

function formatUptime(seconds: number): string {
    const d = Math.floor(seconds / 86400);
    const h = Math.floor((seconds % 86400) / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    if (d > 0) return `${d}d ${h}h`;
    if (h > 0) return `${h}h ${m}m`;
    return `${m}m`;
}

function stateTone(state?: string | null): string {
    switch (state) {
        case 'running':
            return 'bg-emerald-500/10 text-emerald-500 border-emerald-500/20';
        case 'restoring':
        case 'creating':
            return 'bg-amber-500/10 text-amber-500 border-amber-500/20';
        case 'stopped':
            return 'bg-muted text-muted-foreground border-border';
        default:
            return 'bg-red-500/10 text-red-500 border-red-500/20';
    }
}

export default function DatabaseInstancePage() {
    const { uuidShort, databaseId } = useParams() as { uuidShort: string; databaseId: string };
    const router = useRouter();
    const { t } = useTranslation();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const canRead = hasPermission('database.read');
    const canUpdate = hasPermission('database.update');
    const canViewPassword = hasPermission('database.view_password');

    const base = `/api/user/servers/${uuidShort}/databases/${databaseId}/instance`;

    const [databaseName, setDatabaseName] = useState('');
    const [instance, setInstance] = useState<FeatherNestInstanceView | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [backups, setBackups] = useState<FeatherNestBackup[]>([]);
    const [logs, setLogs] = useState<string[]>([]);
    const [logsLoading, setLogsLoading] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<PendingConfirm | null>(null);
    const [newPassword, setNewPassword] = useState<string | null>(null);

    const loadInstance = useCallback(async () => {
        try {
            const [dbRes, instRes] = await Promise.all([
                axios.get(`/api/user/servers/${uuidShort}/databases/${databaseId}`),
                axios.get(base),
            ]);
            if (dbRes.data?.success) {
                setDatabaseName(String(dbRes.data.data?.database ?? ''));
            }
            if (instRes.data?.success) {
                setInstance(instRes.data.data as FeatherNestInstanceView);
                setLoadError(null);
            }
        } catch (error) {
            setLoadError(getApiErrorMessage(error, t, 'serverDatabases.instance.loadFailed'));
        }
    }, [base, uuidShort, databaseId, t]);

    const loadBackups = useCallback(async () => {
        try {
            const { data } = await axios.get(`${base}/backups`);
            if (data?.success) {
                setBackups((data.data?.data as FeatherNestBackup[]) ?? []);
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.instance.backupsFailed'));
        }
    }, [base, t]);

    const loadLogs = useCallback(async () => {
        setLogsLoading(true);
        try {
            const { data } = await axios.get(`${base}/logs`, { params: { tail: 300 } });
            if (data?.success) {
                setLogs((data.data?.lines as string[]) ?? []);
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.instance.logsFailed'));
        } finally {
            setLogsLoading(false);
        }
    }, [base, t]);

    useEffect(() => {
        if (permissionsLoading || !canRead) {
            setLoading(false);
            return;
        }
        setLoading(true);
        Promise.all([loadInstance(), loadBackups(), loadLogs()]).finally(() => setLoading(false));
    }, [permissionsLoading, canRead, loadInstance, loadBackups, loadLogs]);

    const runPower = async (action: PowerAction) => {
        setBusy(`power-${action}`);
        try {
            const { data } = await axios.post(`${base}/power`, { action });
            if (data?.success) {
                setInstance(data.data as FeatherNestInstanceView);
                toast.success(t('serverDatabases.instance.powerSent'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.instance.powerFailed'));
        } finally {
            setBusy(null);
        }
    };

    const createBackup = async () => {
        setBusy('backup');
        try {
            const { data } = await axios.post(`${base}/backups`);
            if (data?.success) {
                toast.success(t('serverDatabases.instance.backupCreated'));
                await loadBackups();
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.instance.backupFailed'));
        } finally {
            setBusy(null);
        }
    };

    const downloadBackup = async (backup: FeatherNestBackup) => {
        setBusy(`download-${backup.id}`);
        try {
            const res = await axios.get(`${base}/backups/${encodeURIComponent(backup.id)}/download`, {
                responseType: 'blob',
            });
            const disposition = String(res.headers['content-disposition'] ?? '');
            const match = /filename="([^"]+)"/.exec(disposition);
            const url = URL.createObjectURL(res.data as Blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = match ? match[1] : `${backup.id}.gz`;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.instance.downloadFailed'));
        } finally {
            setBusy(null);
        }
    };

    const runConfirmed = async () => {
        if (!confirm) return;
        const pending = confirm;
        setConfirm(null);
        if (pending.kind === 'kill') {
            await runPower('kill');
            return;
        }
        if (pending.kind === 'rotate') {
            setBusy('rotate');
            try {
                const { data } = await axios.post(`${base}/rotate-password`);
                if (data?.success) {
                    setInstance(data.data.feathernest as FeatherNestInstanceView);
                    if (canViewPassword) {
                        setNewPassword(String(data.data.password ?? ''));
                    }
                    toast.success(t('serverDatabases.instance.passwordRotated'));
                }
            } catch (error) {
                toast.error(getApiErrorMessage(error, t, 'serverDatabases.instance.rotateFailed'));
            } finally {
                setBusy(null);
            }
            return;
        }
        const id = encodeURIComponent(pending.backup.id);
        if (pending.kind === 'restore') {
            setBusy(`restore-${pending.backup.id}`);
            try {
                const { data } = await axios.post(`${base}/backups/${id}/restore`);
                if (data?.success) {
                    setInstance(data.data as FeatherNestInstanceView);
                    toast.success(t('serverDatabases.instance.restoreDone'));
                }
            } catch (error) {
                toast.error(getApiErrorMessage(error, t, 'serverDatabases.instance.restoreFailed'));
            } finally {
                setBusy(null);
            }
            return;
        }
        setBusy(`delete-${pending.backup.id}`);
        try {
            const { data } = await axios.delete(`${base}/backups/${id}`);
            if (data?.success) {
                toast.success(t('serverDatabases.instance.backupDeleted'));
                await loadBackups();
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverDatabases.instance.backupDeleteFailed'));
        } finally {
            setBusy(null);
        }
    };

    if (permissionsLoading || loading) {
        return <PageLoading />;
    }

    if (!canRead) {
        return (
            <div className='flex flex-col items-center justify-center py-24 text-center'>
                <div className='mb-6 flex h-20 w-20 items-center justify-center rounded-xl bg-red-500/10'>
                    <Lock className='h-10 w-10 text-red-500' />
                </div>
                <h1 className='text-2xl font-semibold tracking-tight'>{t('common.accessDenied')}</h1>
                <p className='text-muted-foreground mt-2'>{t('common.noPermission')}</p>
            </div>
        );
    }

    const stats = instance?.stats ?? null;
    const running = instance?.state === 'running';
    const engineLabel = instance ? (ENGINE_LABELS[instance.engine] ?? instance.engine) : '';

    const confirmText = (() => {
        if (!confirm) return { title: '', body: '' };
        switch (confirm.kind) {
            case 'restore':
                return {
                    title: t('serverDatabases.instance.confirmRestoreTitle'),
                    body: t('serverDatabases.instance.confirmRestoreBody', { backup: confirm.backup.id }),
                };
            case 'deleteBackup':
                return {
                    title: t('serverDatabases.instance.confirmDeleteBackupTitle'),
                    body: t('serverDatabases.instance.confirmDeleteBackupBody', { backup: confirm.backup.id }),
                };
            case 'rotate':
                return {
                    title: t('serverDatabases.instance.confirmRotateTitle'),
                    body: t('serverDatabases.instance.confirmRotateBody'),
                };
            case 'kill':
                return {
                    title: t('serverDatabases.instance.confirmKillTitle'),
                    body: t('serverDatabases.instance.confirmKillBody'),
                };
        }
    })();

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={databaseName || t('serverDatabases.instance.title')}
                description={t('serverDatabases.instance.description')}
                crumbs={[{ label: t('serverDatabases.title'), href: `/server/${uuidShort}/databases` }]}
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto'>
                        <Button variant='glass' onClick={() => router.push(`/server/${uuidShort}/databases`)}>
                            <ArrowLeft className='mr-2 h-4 w-4' />
                            {t('common.goBack')}
                        </Button>
                        <Button
                            variant='glass'
                            onClick={() => {
                                void loadInstance();
                                void loadBackups();
                                void loadLogs();
                            }}
                        >
                            <RefreshCw className='mr-2 h-4 w-4' />
                            {t('serverDatabases.refresh')}
                        </Button>
                    </div>
                }
            />

            {loadError && (
                <div className='rounded-xl border border-red-500/20 bg-red-500/10 p-4 text-sm text-red-500'>
                    {loadError}
                </div>
            )}

            {instance && (
                <>
                    <div className='fp-surface space-y-5 rounded-lg border p-4 sm:p-6'>
                        <div className='flex flex-wrap items-center gap-3'>
                            <span
                                className={cn(
                                    'rounded-full border px-3 py-1 text-xs font-semibold',
                                    stateTone(instance.state),
                                )}
                            >
                                {t(`serverDatabases.instance.states.${instance.state ?? 'unknown'}`)}
                            </span>
                            <span className='text-sm font-semibold'>{engineLabel}</span>
                            {instance.image && (
                                <span className='text-muted-foreground font-mono text-xs'>{instance.image}</span>
                            )}
                            <span className='text-muted-foreground text-xs'>
                                {instance.exposure === 'private'
                                    ? t('serverDatabases.instance.exposurePrivate')
                                    : t('serverDatabases.instance.exposurePublic')}
                            </span>
                        </div>
                        {instance.state_reason && (
                            <p className='text-muted-foreground text-xs'>{instance.state_reason}</p>
                        )}

                        {canUpdate && (
                            <div className='flex flex-wrap gap-2'>
                                <Button
                                    size='sm'
                                    variant='outline'
                                    disabled={running || busy !== null}
                                    loading={busy === 'power-start'}
                                    onClick={() => runPower('start')}
                                >
                                    <Play className='mr-2 h-4 w-4' />
                                    {t('serverDatabases.instance.start')}
                                </Button>
                                <Button
                                    size='sm'
                                    variant='outline'
                                    disabled={busy !== null}
                                    loading={busy === 'power-restart'}
                                    onClick={() => runPower('restart')}
                                >
                                    <RotateCcw className='mr-2 h-4 w-4' />
                                    {t('serverDatabases.instance.restart')}
                                </Button>
                                <Button
                                    size='sm'
                                    variant='warning'
                                    disabled={!running || busy !== null}
                                    loading={busy === 'power-stop'}
                                    onClick={() => runPower('stop')}
                                >
                                    <Square className='mr-2 h-4 w-4' />
                                    {t('serverDatabases.instance.stop')}
                                </Button>
                                <Button
                                    size='sm'
                                    variant='destructive'
                                    disabled={busy !== null}
                                    loading={busy === 'power-kill'}
                                    onClick={() => setConfirm({ kind: 'kill' })}
                                >
                                    <Zap className='mr-2 h-4 w-4' />
                                    {t('serverDatabases.instance.kill')}
                                </Button>
                            </div>
                        )}

                        <div className='grid grid-cols-2 gap-3 md:grid-cols-4'>
                            {[
                                {
                                    label: t('serverDatabases.instance.cpu'),
                                    value: stats ? `${stats.cpu_percent.toFixed(1)}%` : '-',
                                    hint: instance.limits?.cpu
                                        ? t('serverDatabases.instance.cpuLimit', { limit: String(instance.limits.cpu) })
                                        : t('serverDatabases.instance.unlimited'),
                                },
                                {
                                    label: t('serverDatabases.instance.memory'),
                                    value: stats ? formatBytes(stats.memory_bytes) : '-',
                                    hint: instance.limits?.memory
                                        ? `${instance.limits.memory} MiB`
                                        : t('serverDatabases.instance.unlimited'),
                                },
                                {
                                    label: t('serverDatabases.instance.disk'),
                                    value: stats ? formatBytes(stats.disk_bytes) : '-',
                                    hint: instance.limits?.disk
                                        ? `${instance.limits.disk} MiB`
                                        : t('serverDatabases.instance.unlimited'),
                                },
                                {
                                    label: t('serverDatabases.instance.uptime'),
                                    value: stats && running ? formatUptime(stats.uptime_seconds) : '-',
                                    hint: stats?.health && stats.health !== 'none' ? stats.health : '',
                                },
                            ].map((item) => (
                                <div key={item.label} className='bg-card/60 rounded-xl border p-3'>
                                    <p className='text-muted-foreground text-[10px] font-medium uppercase'>
                                        {item.label}
                                    </p>
                                    <p className='mt-1 font-mono text-lg font-semibold'>{item.value}</p>
                                    <p className='text-muted-foreground text-xs'>{item.hint}</p>
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className='fp-surface space-y-4 rounded-lg border p-4 sm:p-6'>
                        <h2 className='flex items-center gap-2 font-semibold'>
                            <KeyRound className='text-primary h-4 w-4' />
                            {t('serverDatabases.instance.connection')}
                        </h2>
                        <div className='grid grid-cols-1 gap-3 sm:grid-cols-3'>
                            <div className='space-y-1'>
                                <p className='text-muted-foreground text-[10px] font-medium uppercase'>
                                    {t('serverDatabases.host')}
                                </p>
                                <p className='font-mono text-sm break-all'>
                                    <Sensitive>{instance.host}</Sensitive>
                                </p>
                            </div>
                            <div className='space-y-1'>
                                <p className='text-muted-foreground text-[10px] font-medium uppercase'>
                                    {t('serverDatabases.port')}
                                </p>
                                <p className='font-mono text-sm'>{instance.port}</p>
                            </div>
                            <div className='space-y-1'>
                                <p className='text-muted-foreground text-[10px] font-medium uppercase'>
                                    {t('serverDatabases.type')}
                                </p>
                                <p className='text-sm'>{engineLabel}</p>
                            </div>
                        </div>
                        <div className='space-y-1'>
                            <p className='text-muted-foreground text-[10px] font-medium uppercase'>
                                {t('serverDatabases.instance.connectionString')}
                            </p>
                            <div className='flex gap-2'>
                                <Input
                                    readOnly
                                    data-fp-sensitive=''
                                    value={instance.uri}
                                    className='bg-card font-mono text-xs'
                                />
                                <Button
                                    variant='glass'
                                    size='icon'
                                    onClick={() => copyToClipboard(instance.uri, t)}
                                    aria-label={t('common.copy')}
                                >
                                    <Copy className='h-4 w-4' />
                                </Button>
                            </div>
                            {!canViewPassword && (
                                <p className='text-muted-foreground text-xs'>
                                    {t('serverDatabases.instance.passwordHidden')}
                                </p>
                            )}
                            {instance.exposure === 'private' && (
                                <p className='text-muted-foreground text-xs'>
                                    {t('serverDatabases.instance.privateHelp')}
                                </p>
                            )}
                        </div>
                        <div className='flex flex-wrap gap-2'>
                            {instance.browsable && (
                                <Button
                                    size='sm'
                                    variant='outline'
                                    onClick={() => router.push(`/server/${uuidShort}/databases/${databaseId}/browse`)}
                                >
                                    <Table2 className='mr-2 h-4 w-4' />
                                    {t('serverDatabases.browse')}
                                </Button>
                            )}
                            {canUpdate && (
                                <Button
                                    size='sm'
                                    variant='outline'
                                    disabled={busy !== null}
                                    loading={busy === 'rotate'}
                                    onClick={() => setConfirm({ kind: 'rotate' })}
                                >
                                    <KeyRound className='mr-2 h-4 w-4' />
                                    {t('serverDatabases.instance.rotatePassword')}
                                </Button>
                            )}
                        </div>
                        {newPassword && (
                            <div className='space-y-1 rounded-xl border border-emerald-500/20 bg-emerald-500/10 p-3'>
                                <p className='text-xs font-semibold text-emerald-500'>
                                    {t('serverDatabases.instance.newPassword')}
                                </p>
                                <div className='flex gap-2'>
                                    <Input
                                        readOnly
                                        data-fp-sensitive=''
                                        value={newPassword}
                                        className='bg-card font-mono text-xs'
                                    />
                                    <Button
                                        variant='glass'
                                        size='icon'
                                        onClick={() => copyToClipboard(newPassword, t)}
                                        aria-label={t('common.copy')}
                                    >
                                        <Copy className='h-4 w-4' />
                                    </Button>
                                </div>
                            </div>
                        )}
                    </div>

                    <div className='fp-surface space-y-4 rounded-lg border p-4 sm:p-6'>
                        <div className='flex flex-wrap items-center justify-between gap-3'>
                            <h2 className='flex items-center gap-2 font-semibold'>
                                <HardDrive className='text-primary h-4 w-4' />
                                {t('serverDatabases.instance.backups')}
                            </h2>
                            {canUpdate && (
                                <Button
                                    size='sm'
                                    disabled={busy !== null}
                                    loading={busy === 'backup'}
                                    onClick={createBackup}
                                >
                                    <Plus className='mr-2 h-4 w-4' />
                                    {t('serverDatabases.instance.createBackup')}
                                </Button>
                            )}
                        </div>
                        {backups.length === 0 ? (
                            <p className='text-muted-foreground text-sm'>{t('serverDatabases.instance.noBackups')}</p>
                        ) : (
                            <div className='divide-border/40 divide-y rounded-xl border'>
                                {backups.map((backup) => (
                                    <div key={backup.id} className='flex flex-wrap items-center gap-3 p-3'>
                                        <div className='min-w-0 flex-1'>
                                            <p className='truncate font-mono text-sm'>{backup.id}</p>
                                            <p className='text-muted-foreground text-xs'>
                                                {new Date(backup.created_at).toLocaleString()} ·{' '}
                                                {formatBytes(backup.size)}
                                                {!backup.completed &&
                                                    ` · ${t('serverDatabases.instance.backupRunning')}`}
                                                {backup.error && ` · ${backup.error}`}
                                            </p>
                                        </div>
                                        {canUpdate && backup.completed && (
                                            <div className='flex gap-2'>
                                                <Button
                                                    size='sm'
                                                    variant='glass'
                                                    disabled={busy !== null}
                                                    loading={busy === `download-${backup.id}`}
                                                    onClick={() => downloadBackup(backup)}
                                                    aria-label={t('serverDatabases.instance.download')}
                                                >
                                                    <Download className='h-4 w-4' />
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='outline'
                                                    disabled={busy !== null}
                                                    loading={busy === `restore-${backup.id}`}
                                                    onClick={() => setConfirm({ kind: 'restore', backup })}
                                                >
                                                    <RotateCcw className='mr-2 h-4 w-4' />
                                                    {t('serverDatabases.instance.restore')}
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='destructive'
                                                    disabled={busy !== null}
                                                    loading={busy === `delete-${backup.id}`}
                                                    onClick={() => setConfirm({ kind: 'deleteBackup', backup })}
                                                    aria-label={t('common.delete')}
                                                >
                                                    <Trash2 className='h-4 w-4' />
                                                </Button>
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className='fp-surface space-y-4 rounded-lg border p-4 sm:p-6'>
                        <div className='flex flex-wrap items-center justify-between gap-3'>
                            <h2 className='flex items-center gap-2 font-semibold'>
                                <ScrollText className='text-primary h-4 w-4' />
                                {t('serverDatabases.instance.logs')}
                            </h2>
                            <Button size='sm' variant='glass' loading={logsLoading} onClick={loadLogs}>
                                <RefreshCw className='mr-2 h-4 w-4' />
                                {t('serverDatabases.refresh')}
                            </Button>
                        </div>
                        <pre className='bg-card/80 max-h-96 overflow-auto rounded-xl border p-3 font-mono text-xs leading-relaxed whitespace-pre-wrap'>
                            {logs.length === 0 ? t('serverDatabases.instance.noLogs') : logs.join('\n')}
                        </pre>
                    </div>
                </>
            )}

            <Dialog open={confirm !== null} onClose={() => setConfirm(null)} className='max-w-md'>
                <div className='space-y-6 p-2'>
                    <DialogHeader>
                        <DialogTitle className='text-xl font-bold'>{confirmText.title}</DialogTitle>
                        <DialogDescription className='text-sm opacity-70'>{confirmText.body}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter className='border-border/40 gap-3 border-t pt-4'>
                        <Button variant='glass' onClick={() => setConfirm(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            variant={confirm?.kind === 'rotate' ? 'default' : 'destructive'}
                            onClick={() => void runConfirmed()}
                        >
                            <Power className='mr-2 h-4 w-4' />
                            {t('common.confirm')}
                        </Button>
                    </DialogFooter>
                </div>
            </Dialog>
        </div>
    );
}
