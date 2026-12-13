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

import * as React from 'react';
import { useParams, useRouter, usePathname } from 'next/navigation';
import axios, { AxiosError } from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import {
    Calendar,
    Plus,
    RefreshCw,
    Pencil,
    Trash2,
    Power,
    ListTodo,
    Clock,
    CalendarClock,
    ChevronLeft,
    ChevronRight,
    Lock,
    Loader2,
    Play,
    Download,
    Upload,
    History,
    Filter,
} from 'lucide-react';

import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { ServerPageTips } from '@/components/server/ServerPageTips';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Button } from '@/components/featherui/Button';
import { Dialog, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { toast } from 'sonner';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { formatDateTimeInTz } from '@/lib/dateUtils';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { useSettings } from '@/contexts/SettingsContext';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { cn, isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import type { Schedule, SchedulePagination } from '@/types/server';
import { safeBack } from '@/lib/safe-back';
import { PageLoading } from '@/components/featherui/PageLoading';
import { ScheduleRunsSheet } from '@/components/server/schedule/ScheduleRunsSheet';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { ListPagination } from '@/components/featherui/ListPagination';
import { useQueryDialog } from '@/hooks/useQueryDialog';
import { ScheduleFormDialog } from './ScheduleFormDialog';

function scheduleBadge(schedule: { is_active?: unknown; is_processing?: unknown }): string {
    return schedule.is_active
        ? 'bg-emerald-500/10 text-emerald-500 border-emerald-500/20'
        : schedule.is_processing
          ? 'bg-blue-500/10 text-blue-500 border-blue-500/20'
          : 'bg-destructive/10 text-destructive border-destructive/20';
}

export default function ServerSchedulesPage() {
    const { uuidShort } = useParams() as { uuidShort: string };
    const router = useRouter();
    const pathname = usePathname();
    const { settings } = useSettings();
    const { t } = useTranslation();
    const { loading: settingsLoading } = useSettings();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);

    const canRead = hasPermission('schedule.read');
    const canCreate = hasPermission('schedule.create');
    const canUpdate = hasPermission('schedule.update');
    const createDialog = useQueryDialog('create');
    const editDialog = useQueryDialog('edit');
    const canDelete = hasPermission('schedule.delete');
    const dateOpts = useDateFormatOptions();

    const [schedules, setSchedules] = React.useState<Schedule[]>([]);
    const [loading, setLoading] = React.useState(true);

    const { getWidgets, fetchWidgets } = usePluginWidgets('server-schedules');
    const [pagination, setPagination] = React.useState<SchedulePagination>({
        current_page: 1,
        per_page: 20,
        total: 0,
        last_page: 1,
        from: 0,
        to: 0,
    });

    const [isDeleteOpen, setIsDeleteOpen] = React.useState(false);
    const [selectedSchedule, setSelectedSchedule] = React.useState<Schedule | null>(null);
    const [deleting, setDeleting] = React.useState(false);

    const [runningNow, setRunningNow] = React.useState<number | null>(null);
    const [exporting, setExporting] = React.useState<number | null>(null);
    const [isImportOpen, setIsImportOpen] = React.useState(false);
    const [runsSchedule, setRunsSchedule] = React.useState<Schedule | null>(null);
    const [importJson, setImportJson] = React.useState('');
    const [importing, setImporting] = React.useState(false);
    const importFileRef = React.useRef<HTMLInputElement>(null);

    const fetchData = React.useCallback(
        async (page = 1) => {
            if (!uuidShort || !isEnabledUnlessExplicitlyFalse(settings?.server_allow_schedules)) return;
            setLoading(true);
            try {
                const { data } = await axios.get<{
                    success: boolean;
                    data: { data: Schedule[]; pagination: SchedulePagination };
                }>(`/api/user/servers/${uuidShort}/schedules`, {
                    params: { page, per_page: 20 },
                });
                if (data?.success && data?.data) {
                    setSchedules(data.data.data || []);
                    setPagination(data.data.pagination);
                }
            } catch (error) {
                console.error('Failed to fetch schedules:', error);
                toast.error(getApiErrorMessage(error, t, 'serverSchedules.failedToFetch'));
            } finally {
                setLoading(false);
            }
        },
        [uuidShort, settings?.server_allow_schedules, t],
    );

    React.useEffect(() => {
        const schedulesEnabled = isEnabledUnlessExplicitlyFalse(settings?.server_allow_schedules);
        if (canRead && schedulesEnabled) {
            fetchData();
            fetchWidgets();
        } else if (!permissionsLoading && !canRead) {
            toast.error(t('serverSchedules.noSchedulePermission'));
            router.push(`/server/${uuidShort}`);
        } else {
            setLoading(false);
        }
    }, [canRead, permissionsLoading, fetchData, fetchWidgets, router, uuidShort, t, settings?.server_allow_schedules]);

    const handleDelete = async () => {
        if (!selectedSchedule) return;
        setDeleting(true);
        try {
            const { data } = await axios.delete(`/api/user/servers/${uuidShort}/schedules/${selectedSchedule.id}`);
            if (data?.success) {
                toast.success(t('serverSchedules.deleteSuccess'));
                setIsDeleteOpen(false);
                fetchData(pagination.current_page);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverSchedules.deleteFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            const msg = getApiErrorMessage(axiosError, t, 'serverSchedules.deleteFailed');
            toast.error(msg);
        } finally {
            setDeleting(false);
        }
    };

    const handleToggle = async (schedule: Schedule) => {
        try {
            const { data } = await axios.post(`/api/user/servers/${uuidShort}/schedules/${schedule.id}/toggle`);
            if (data?.success) {
                toast.success(t('serverSchedules.toggleSuccess'));
                fetchData(pagination.current_page);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverSchedules.toggleFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            const msg = getApiErrorMessage(axiosError, t, 'serverSchedules.toggleFailed');
            toast.error(msg);
        }
    };

    const handleRunNow = async (schedule: Schedule) => {
        setRunningNow(schedule.id);
        try {
            const { data } = await axios.post(`/api/user/servers/${uuidShort}/schedules/${schedule.id}/run`);
            if (data?.success) {
                toast.success(t('serverSchedules.runQueued'));
                fetchData(pagination.current_page);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverSchedules.runFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            toast.error(getApiErrorMessage(axiosError, t, 'serverSchedules.runFailed'));
        } finally {
            setRunningNow(null);
        }
    };

    const handleExport = async (schedule: Schedule) => {
        setExporting(schedule.id);
        try {
            const { data } = await axios.get(`/api/user/servers/${uuidShort}/schedules/${schedule.id}/export`);
            if (data?.success) {
                const blob = new Blob([JSON.stringify(data.data, null, 2)], { type: 'application/json' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `schedule-${schedule.name.replace(/\s+/g, '-').toLowerCase()}.json`;
                a.click();
                URL.revokeObjectURL(url);
                toast.success(t('serverSchedules.exportSuccess'));
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverSchedules.exportFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            toast.error(getApiErrorMessage(axiosError, t, 'serverSchedules.exportFailed'));
        } finally {
            setExporting(null);
        }
    };

    const handleImportFileChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = (ev) => setImportJson(ev.target?.result as string);
        reader.readAsText(file);
    };

    const handleImport = async () => {
        if (!importJson.trim()) {
            toast.error(t('serverSchedules.importEmptyPayload'));
            return;
        }
        let parsed: unknown;
        try {
            parsed = JSON.parse(importJson);
        } catch {
            toast.error(t('errors.codes.INVALID_JSON'));
            return;
        }
        setImporting(true);
        try {
            const { data } = await axios.post(`/api/user/servers/${uuidShort}/schedules/import`, parsed);
            if (data?.success) {
                toast.success(t('serverSchedules.importSuccess', { count: String(data.data.tasks_imported) }));
                setIsImportOpen(false);
                setImportJson('');
                fetchData(1);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverSchedules.importFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            toast.error(getApiErrorMessage(axiosError, t, 'serverSchedules.importFailed'));
        } finally {
            setImporting(false);
        }
    };

    const formatCronExpression = (schedule: Schedule): string => {
        return `${schedule.cron_minute} ${schedule.cron_hour} ${schedule.cron_day_of_month} ${schedule.cron_month} ${schedule.cron_day_of_week}`;
    };

    const getStatusText = (schedule: Schedule): string => {
        if (schedule.is_processing) return t('serverSchedules.statusProcessing');
        if (schedule.is_active) return t('serverSchedules.statusActive');
        return t('serverSchedules.statusInactive');
    };
    const showHeaderCreateAction = canCreate && schedules.length > 0;

    if (permissionsLoading || settingsLoading) {
        return <PageLoading />;
    }

    if (!isEnabledUnlessExplicitlyFalse(settings?.server_allow_schedules)) {
        return (
            <div className='fp-surface flex flex-col items-center justify-center space-y-8 rounded-xl border py-24 text-center'>
                <div className='relative flex h-32 w-32 items-center justify-center rounded-xl border-2 border-red-500/20 bg-red-500/10'>
                    <Lock className='h-16 w-16 text-red-500' />
                </div>
                <div className='max-w-md space-y-3 px-4'>
                    <h2 className='text-3xl font-semibold tracking-tight'>{t('serverSchedules.featureDisabled')}</h2>
                    <p className='text-muted-foreground text-lg leading-relaxed font-medium'>
                        {t('serverSchedules.featureDisabledDescription')}
                    </p>
                </div>
                <Button
                    variant='outline'
                    size='default'
                    className='mt-8 h-14 rounded-xl px-10'
                    onClick={() => router.push(`/server/${uuidShort}`)}
                >
                    {t('common.goBack')}
                </Button>
            </div>
        );
    }

    if (loading && schedules.length === 0) {
        return (
            <div key={pathname} className='flex flex-col items-center justify-center py-24'>
                <Loader2 className='text-primary h-12 w-12 animate-spin opacity-50' />
                <p className='text-muted-foreground mt-4 animate-pulse font-medium'>{t('common.loading')}</p>
            </div>
        );
    }

    if (!canRead) {
        return (
            <div className='flex flex-col items-center justify-center py-24 text-center'>
                <div className='mb-6 flex h-20 w-20 items-center justify-center rounded-xl bg-red-500/10'>
                    <Lock className='h-10 w-10 text-red-500' />
                </div>
                <h1 className='text-2xl font-semibold tracking-tight'>{t('common.accessDenied')}</h1>
                <p className='text-muted-foreground mt-2'>{t('common.noPermission')}</p>
                <Button variant='outline' className='mt-8' onClick={() => safeBack(router)}>
                    {t('common.goBack')}
                </Button>
            </div>
        );
    }

    return (
        <div key={pathname} className='space-y-6 pb-12'>
            <WidgetRenderer widgets={getWidgets('server-schedules', 'top-of-page')} />

            <ServerPageHeader
                title={t('serverSchedules.title')}
                description={t('serverSchedules.description')}
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto sm:flex-nowrap sm:items-center sm:gap-3'>
                        {showHeaderCreateAction && (
                            <Button
                                size='default'
                                variant='default'
                                onClick={() => createDialog.open()}
                                disabled={loading}
                                className='order-1 min-w-0 flex-1 sm:order-3 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverSchedules.createSchedule')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={() => fetchData(pagination.current_page)}
                            disabled={loading}
                            className='order-2 sm:order-1'
                            aria-label={t('common.refresh')}
                        >
                            <RefreshCw className={cn('h-5 w-5 sm:mr-2', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('common.refresh')}</span>
                        </Button>
                        {canCreate && (
                            <Button
                                size='default'
                                variant='glass'
                                onClick={() => {
                                    setImportJson('');
                                    setIsImportOpen(true);
                                }}
                                disabled={loading}
                                className='order-2 sm:order-2'
                                aria-label={t('serverSchedules.import')}
                            >
                                <Upload className='h-5 w-5 sm:mr-2' />
                                <span className='hidden sm:inline'>{t('serverSchedules.import')}</span>
                            </Button>
                        )}
                    </div>
                }
            />
            <WidgetRenderer widgets={getWidgets('server-schedules', 'after-header')} />

            {schedules.length === 0 ? (
                <EmptyState
                    title={t('serverSchedules.noSchedules')}
                    description={t('serverSchedules.noSchedulesDescription')}
                    icon={Calendar}
                    action={
                        canCreate ? (
                            <Button size='default' variant='default' onClick={() => createDialog.open()}>
                                <Plus className='mr-2 h-6 w-6' />
                                {t('serverSchedules.createSchedule')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <>
                    {pagination.total > pagination.per_page && (
                        <ListPagination
                            page={pagination.current_page}
                            totalPages={pagination.last_page}
                            disabled={loading}
                            onPageChange={(nextPage) => fetchData(nextPage)}
                            className='mb-4'
                        />
                    )}
                    <DataTable
                        rows={schedules}
                        rowKey={(schedule) => schedule.id}
                        columns={[
                            {
                                key: 'name',
                                header: t('serverSchedules.name'),
                                cell: (schedule) => (
                                    <div className='flex min-w-0 items-center gap-3'>
                                        <span className='fp-icon-tile text-primary flex h-9 w-9 shrink-0 items-center justify-center rounded-xl'>
                                            <Calendar className='h-4 w-4' />
                                        </span>
                                        <p className='truncate font-medium'>{schedule.name}</p>
                                        {schedule.conditions && (
                                            <span
                                                className='text-muted-foreground border-border/60 bg-muted/40 inline-flex shrink-0 items-center gap-1 rounded-md border px-1.5 py-0.5 text-[10px]'
                                                title={t('serverSchedules.conditions.badgeHelp')}
                                            >
                                                <Filter className='h-3 w-3' />
                                                {t('serverSchedules.conditions.badge')}
                                            </span>
                                        )}
                                    </div>
                                ),
                            },
                            {
                                key: 'cron',
                                header: t('serverSchedules.cron'),
                                className: 'font-mono text-xs',
                                cell: (schedule) => (
                                    <span>
                                        {formatCronExpression(schedule)}
                                        {schedule.timezone && (
                                            <span className='text-muted-foreground ml-2'>{schedule.timezone}</span>
                                        )}
                                    </span>
                                ),
                            },
                            {
                                key: 'next',
                                header: t('serverSchedules.nextRunHeader'),
                                className: 'text-muted-foreground whitespace-nowrap text-xs',
                                cell: (schedule) =>
                                    schedule.next_run_at ? formatDateTimeInTz(schedule.next_run_at, dateOpts) : '-',
                            },
                            {
                                key: 'status',
                                header: t('common.status'),
                                cell: (schedule) => (
                                    <span
                                        className={cn(
                                            'rounded-full border px-2.5 py-0.5 text-xs',
                                            scheduleBadge(schedule),
                                        )}
                                    >
                                        {getStatusText(schedule)}
                                    </span>
                                ),
                            },
                        ]}
                        mobileCard={(schedule) => (
                            <div className='min-w-0 space-y-1.5'>
                                <div className='flex items-center justify-between gap-2'>
                                    <p className='truncate font-medium'>{schedule.name}</p>
                                    <span
                                        className={cn(
                                            'shrink-0 rounded-full border px-2.5 py-0.5 text-xs',
                                            scheduleBadge(schedule),
                                        )}
                                    >
                                        {getStatusText(schedule)}
                                    </span>
                                </div>
                                <p className='text-muted-foreground flex items-center gap-1.5 font-mono text-xs'>
                                    <Clock className='h-3 w-3' />
                                    {formatCronExpression(schedule)}
                                </p>
                                {schedule.next_run_at && (
                                    <p className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                                        <CalendarClock className='h-3 w-3' />
                                        {t('serverSchedules.nextRun')}{' '}
                                        {formatDateTimeInTz(schedule.next_run_at, dateOpts)}
                                    </p>
                                )}
                            </div>
                        )}
                        actions={(schedule) => (
                            <RowActionsMenu
                                items={[
                                    {
                                        label: t('common.edit'),
                                        icon: Pencil,
                                        hidden: !canUpdate,
                                        onClick: () => editDialog.open(String(schedule.id)),
                                    },
                                    {
                                        label: t('serverSchedules.tasks'),
                                        icon: ListTodo,
                                        onClick: () =>
                                            router.push(`/server/${uuidShort}/schedules/${schedule.id}/tasks`),
                                    },
                                    {
                                        label: t('serverSchedules.runs.open'),
                                        icon: History,
                                        onClick: () => setRunsSchedule(schedule),
                                    },
                                    {
                                        label: t('serverSchedules.runNow'),
                                        icon: runningNow === schedule.id ? Loader2 : Play,
                                        hidden: !canUpdate,
                                        disabled: runningNow === schedule.id || !!schedule.is_processing,
                                        onClick: () => handleRunNow(schedule),
                                    },
                                    {
                                        label: t('serverSchedules.export'),
                                        icon: exporting === schedule.id ? Loader2 : Download,
                                        disabled: exporting === schedule.id,
                                        onClick: () => handleExport(schedule),
                                    },
                                    {
                                        label: schedule.is_active ? t('common.disable') : t('common.enable'),
                                        icon: Power,
                                        hidden: !canUpdate,
                                        separated: true,
                                        onClick: () => handleToggle(schedule),
                                    },
                                    {
                                        label: t('common.delete'),
                                        icon: Trash2,
                                        destructive: true,
                                        hidden: !canDelete,
                                        onClick: () => {
                                            setSelectedSchedule(schedule);
                                            setIsDeleteOpen(true);
                                        },
                                    },
                                ]}
                            />
                        )}
                    />
                    {pagination.total > pagination.per_page && (
                        <div className='border-border/50 flex items-center justify-between gap-3 border-t pt-4'>
                            <div className='text-muted-foreground text-xs'>
                                {t('serverSchedules.showing', {
                                    from: String(pagination.from),
                                    to: String(pagination.to),
                                    total: String(pagination.total),
                                })}
                            </div>
                            <div className='flex items-center gap-2'>
                                <Button
                                    variant='outline'
                                    size='sm'
                                    disabled={pagination.current_page <= 1 || loading}
                                    onClick={() => fetchData(pagination.current_page - 1)}
                                >
                                    <ChevronLeft className='h-4 w-4' />
                                </Button>
                                <div className='px-2 text-sm'>
                                    {pagination.current_page} / {pagination.last_page}
                                </div>
                                <Button
                                    variant='outline'
                                    size='sm'
                                    disabled={pagination.current_page >= pagination.last_page || loading}
                                    onClick={() => fetchData(pagination.current_page + 1)}
                                >
                                    <ChevronRight className='h-4 w-4' />
                                </Button>
                            </div>
                        </div>
                    )}
                </>
            )}

            <WidgetRenderer widgets={getWidgets('server-schedules', 'after-schedules-list')} />
            {canCreate && (
                <ScheduleFormDialog
                    uuidShort={uuidShort}
                    open={createDialog.isOpen}
                    onOpenChange={createDialog.onOpenChange}
                    onSaved={() => fetchData()}
                />
            )}
            {canUpdate && (
                <ScheduleFormDialog
                    uuidShort={uuidShort}
                    scheduleId={editDialog.value}
                    open={editDialog.isOpen}
                    onOpenChange={editDialog.onOpenChange}
                    onSaved={() => fetchData()}
                />
            )}
            <WidgetRenderer widgets={getWidgets('server-schedules', 'bottom-of-page')} />

            <Dialog
                open={isDeleteOpen}
                onClose={() => setIsDeleteOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsDeleteOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('serverSchedules.confirmDeleteTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('serverSchedules.confirmDeleteDescription', {
                            scheduleName: selectedSchedule?.name || '',
                        })}
                    </DialogDescription>
                </DialogHeader>
                <div className='flex justify-end gap-2 pt-4'>
                    <Button variant='outline' onClick={() => setIsDeleteOpen(false)} disabled={deleting}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant='destructive' onClick={handleDelete} disabled={deleting}>
                        {deleting ? (
                            <RefreshCw className='mr-2 h-4 w-4 animate-spin' />
                        ) : (
                            <Trash2 className='mr-2 h-4 w-4' />
                        )}
                        {t('common.delete')}
                    </Button>
                </div>
            </Dialog>

            <Dialog
                open={isImportOpen}
                onClose={() => {
                    if (!importing) {
                        setIsImportOpen(false);
                        setImportJson('');
                    }
                }}
                onOpenChange={(open) => {
                    if (!open) {
                        if (!importing) {
                            setIsImportOpen(false);
                            setImportJson('');
                        }
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('serverSchedules.importScheduleTitle')}</DialogTitle>
                    <DialogDescription>{t('serverSchedules.importScheduleDescription')}</DialogDescription>
                </DialogHeader>
                <div className='flex flex-col gap-4 pt-2'>
                    <div
                        className='border-border/60 bg-muted/40 hover:border-border flex cursor-pointer flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed p-6 transition-colors'
                        onClick={() => importFileRef.current?.click()}
                    >
                        <Upload className='text-muted-foreground h-8 w-8' />
                        <p className='text-muted-foreground text-sm'>{t('serverSchedules.clickToUploadJson')}</p>
                        <input
                            ref={importFileRef}
                            type='file'
                            accept='application/json,.json'
                            className='hidden'
                            onChange={handleImportFileChange}
                        />
                    </div>
                    <div className='text-muted-foreground flex items-center gap-3 text-xs'>
                        <div className='bg-border h-px flex-1' />
                        <span>{t('serverSchedules.orPasteJson')}</span>
                        <div className='bg-border h-px flex-1' />
                    </div>
                    <textarea
                        className='text-foreground placeholder:text-muted-foreground focus:ring-primary border-border/60 bg-muted/40 min-h-40 w-full resize-none rounded-xl border p-3 font-mono text-xs focus:ring-1 focus:outline-none'
                        placeholder='{"name": "My Schedule", "cron_minute": "0", ...}'
                        value={importJson}
                        onChange={(e) => setImportJson(e.target.value)}
                        disabled={importing}
                    />
                    <div className='flex justify-end gap-2'>
                        <Button
                            variant='outline'
                            onClick={() => {
                                setIsImportOpen(false);
                                setImportJson('');
                            }}
                            disabled={importing}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button variant='default' onClick={handleImport} disabled={importing || !importJson.trim()}>
                            {importing ? (
                                <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                            ) : (
                                <Upload className='mr-2 h-4 w-4' />
                            )}
                            {t('serverSchedules.importScheduleButton')}
                        </Button>
                    </div>
                </div>
            </Dialog>
            <ServerPageTips page='schedules' />
            {runsSchedule && (
                <ScheduleRunsSheet
                    open={!!runsSchedule}
                    onOpenChange={(open) => {
                        if (!open) setRunsSchedule(null);
                    }}
                    uuidShort={uuidShort}
                    scheduleId={runsSchedule.id}
                    scheduleName={runsSchedule.name}
                />
            )}
        </div>
    );
}
