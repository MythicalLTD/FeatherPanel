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
import { useParams } from 'next/navigation';
import axios from 'axios';
import { toast } from 'sonner';
import {
    Calendar,
    CalendarClock,
    ListChecks,
    Clock,
    Loader2,
    Lock,
    Pencil,
    Play,
    Plus,
    RefreshCw,
    Square,
    Trash2,
} from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { WebSpacePageWidgets } from '@/components/webspace/WebSpacePageWidgets';
import { ListPagination } from '@/components/featherui/ListPagination';
import { useClientPagination } from '@/hooks/useClientPagination';
import { WebSpacePageHeader as PageHeader } from '@/components/webspace/WebSpacePageHeader';
import { WebSpacePageTips } from '@/components/webspace/WebSpacePageTips';
import { Button } from '@/components/featherui/Button';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';
import { Switch } from '@/components/ui/switch';
import { describeCronParts } from '@/lib/cron-describe';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Dialog, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { formatDateTimeInTz, formatRelativeTime, parseApiDate } from '@/lib/dateUtils';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { isWebSpaceScheduleLocked } from '@/lib/webspace-schedules';
import { getApiErrorMessage } from '@/lib/api-errors';
import { cn } from '@/lib/utils';
import { WebSpaceScheduleCalendar } from '@/components/webspace/WebSpaceScheduleCalendar';
import { WebSpaceDeployHookButton } from '@/components/webspace/WebSpaceDeployHookButton';
import { useQueryDialog } from '@/hooks/useQueryDialog';
import { WebSpaceScheduleDialog } from './WebSpaceScheduleDialog';

interface WebSpaceSchedule {
    id: number;
    name: string;
    cron_minute: string;
    cron_hour: string;
    cron_day_of_month: string;
    cron_month: string;
    cron_day_of_week: string;
    timezone?: string;
    is_active: number | boolean;
    is_locked?: number | boolean | string;
    is_processing?: number | boolean;
    next_run_at?: string | null;
    has_deploy_hook?: boolean;
    tasks?: { id?: number; action?: string; payload?: string }[];
}

export default function WebSpaceSchedulesPage() {
    const params = useParams();
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const uuidShort = String(params.uuidShort || '');

    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [schedules, setSchedules] = useState<WebSpaceSchedule[]>([]);
    const [busy, setBusy] = useState<number | 'abort' | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<WebSpaceSchedule | null>(null);
    const createDialog = useQueryDialog('create');
    const editDialog = useQueryDialog('edit');

    const load = useCallback(async () => {
        try {
            const { data } = await axios.get(`/api/user/webspaces/${uuidShort}/schedules`);
            const list = (data.data?.schedules || []) as WebSpaceSchedule[];
            setLoadError(null);
            setSchedules(Array.isArray(list) ? list : []);
        } catch (err) {
            setLoadError(getApiErrorMessage(err, t, 'serverSchedules.failedToFetch'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, t]);

    useEffect(() => {
        void load();
    }, [load]);

    const formatCron = (schedule: WebSpaceSchedule) =>
        `${schedule.cron_minute} ${schedule.cron_hour} ${schedule.cron_day_of_month} ${schedule.cron_month} ${schedule.cron_day_of_week}`;

    const handleToggle = async (schedule: WebSpaceSchedule) => {
        setBusy(schedule.id);
        try {
            await axios.post(`/api/user/webspaces/${uuidShort}/schedules/${schedule.id}/toggle`);
            toast.success(t('serverSchedules.toggleSuccess'));
            await load();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'serverSchedules.toggleFailed'));
        } finally {
            setBusy(null);
        }
    };

    const handleExecute = async (schedule: WebSpaceSchedule) => {
        setBusy(schedule.id);
        try {
            await axios.post(`/api/user/webspaces/${uuidShort}/schedules/${schedule.id}/execute`);
            toast.success(t('serverSchedules.runQueued'));
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'serverSchedules.runFailed'));
        } finally {
            setBusy(null);
        }
    };

    const handleAbort = async () => {
        setBusy('abort');
        try {
            await axios.post(`/api/user/webspaces/${uuidShort}/schedules/abort`);
            toast.success(t('webSpaces.schedules.abortSuccess'));
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'webSpaces.schedules.abortFailed'));
        } finally {
            setBusy(null);
        }
    };

    const handleDelete = async () => {
        if (!deleteTarget) return;
        setBusy(deleteTarget.id);
        try {
            await axios.delete(`/api/user/webspaces/${uuidShort}/schedules/${deleteTarget.id}`);
            toast.success(t('serverSchedules.deleteSuccess'));
            setDeleteTarget(null);
            await load();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'serverSchedules.deleteFailed'));
        } finally {
            setBusy(null);
        }
    };

    const pageSchedules = useClientPagination(schedules);
    const activeCount = schedules.filter((x) => Boolean(x.is_active)).length;
    const lockedCount = schedules.filter((x) => isWebSpaceScheduleLocked(x)).length;
    const taskCount = schedules.reduce((sum, x) => sum + (x.tasks?.length ?? 0), 0);
    const nextUp = schedules
        .filter((x) => Boolean(x.is_active) && x.next_run_at)
        .sort(
            (a, b) =>
                (parseApiDate(a.next_run_at ?? undefined)?.getTime() ?? 0) -
                (parseApiDate(b.next_run_at ?? undefined)?.getTime() ?? 0),
        )[0];
    const statItems: StatBandItem[] = [
        {
            key: 'active',
            label: t('serverSchedules.stats.active'),
            icon: CalendarClock,
            value: String(activeCount),
            segments: { filled: activeCount, total: schedules.length },
            sub: t('serverSchedules.stats.of_total', { total: String(schedules.length) }),
        },
        {
            key: 'next',
            label: t('serverSchedules.stats.next'),
            icon: Clock,
            value: nextUp?.next_run_at
                ? formatRelativeTime(nextUp.next_run_at, dateOpts)
                : t('serverSchedules.stats.none'),
            sub: nextUp?.name,
        },
        {
            key: 'tasks',
            label: t('webSpaces.schedules.stats.tasks'),
            icon: ListChecks,
            value: String(taskCount),
            sub: t('webSpaces.schedules.stats.tasks_hint'),
        },
        {
            key: 'locked',
            label: t('webSpaces.schedules.locked'),
            icon: Lock,
            value: String(lockedCount),
            sub: t('webSpaces.schedules.stats.locked_hint'),
        },
    ];
    if (loading) {
        return <TableSkeleton count={4} />;
    }

    return (
        <WebSpacePageWidgets pageId='webspace-schedules'>
            <div className='space-y-6'>
                <PageHeader
                    title={t('serverSchedules.title')}
                    description={t('serverSchedules.description')}
                    actions={
                        <div className='flex flex-wrap gap-2'>
                            <Button variant='glass' onClick={() => void load()} disabled={busy !== null}>
                                <RefreshCw className='mr-2 h-4 w-4' />
                                {t('common.refresh')}
                            </Button>
                            <Button variant='glass' onClick={() => void handleAbort()} disabled={busy !== null}>
                                <Square className='mr-2 h-4 w-4' />
                                {t('webSpaces.schedules.abortRun')}
                            </Button>
                            <Button onClick={() => createDialog.open()}>
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverSchedules.createSchedule')}
                            </Button>
                        </div>
                    }
                />
                <WebSpacePageTips page='schedules' />
                {schedules.length > 0 && <StatBand items={statItems} />}
                {schedules.length > 0 && <WebSpaceScheduleCalendar schedules={schedules} />}

                {loadError && schedules.length === 0 ? (
                    <ErrorState message={loadError} onRetry={() => void load()} />
                ) : schedules.length === 0 ? (
                    <EmptyState
                        icon={Calendar}
                        title={t('serverSchedules.noSchedules')}
                        description={t('serverSchedules.noSchedulesDescription')}
                        action={
                            <Button onClick={() => createDialog.open()}>
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverSchedules.createSchedule')}
                            </Button>
                        }
                    />
                ) : (
                    <>
                        <div className='fp-surface divide-border/60 divide-y overflow-hidden rounded-lg border'>
                            {pageSchedules.paged.map((schedule) => {
                                const active = Boolean(schedule.is_active);
                                const processing = Boolean(schedule.is_processing);
                                const locked = isWebSpaceScheduleLocked(schedule);
                                const human = describeCronParts(schedule, t);
                                const taskLabels = (schedule.tasks || []).map((task) => {
                                    const action = String(task.action || '');
                                    const actionKey = `webSpaces.schedules.actions.${action}`;
                                    const actionLabel = t(actionKey);
                                    return actionLabel === actionKey ? action : actionLabel;
                                });
                                return (
                                    <div
                                        key={schedule.id}
                                        className={cn(
                                            'flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 lg:flex-nowrap',
                                            !active && 'opacity-75',
                                        )}
                                    >
                                        <span className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border'>
                                            {processing ? (
                                                <Loader2 className='h-4 w-4 animate-spin' />
                                            ) : (
                                                <Calendar className='h-4 w-4' />
                                            )}
                                        </span>
                                        <div className='min-w-0 flex-1'>
                                            <div className='flex min-w-0 items-center gap-2'>
                                                <span className='truncate text-sm font-medium'>{schedule.name}</span>
                                                {processing && (
                                                    <span className='border-border text-foreground/80 inline-flex shrink-0 items-center gap-1.5 rounded-md border px-2 py-0.5 text-[11px] font-medium'>
                                                        {t('serverSchedules.statusProcessing')}
                                                    </span>
                                                )}
                                                {locked && (
                                                    <span
                                                        className='border-border text-foreground/80 inline-flex shrink-0 items-center gap-1.5 rounded-md border px-2 py-0.5 text-[11px] font-medium'
                                                        title={t('webSpaces.schedules.lockedHelp')}
                                                    >
                                                        <Lock className='h-3 w-3 text-amber-600 dark:text-amber-400' />
                                                        {t('webSpaces.schedules.locked')}
                                                    </span>
                                                )}
                                            </div>
                                            <p className='text-muted-foreground truncate text-xs'>
                                                {human ?? <span className='font-mono'>{formatCron(schedule)}</span>}
                                                {taskLabels.length > 0 && ` · ${taskLabels.slice(0, 3).join(', ')}`}
                                                {taskLabels.length > 3 && ` +${taskLabels.length - 3}`}
                                            </p>
                                        </div>
                                        <div className='text-muted-foreground order-last w-full text-xs lg:order-none lg:w-40 lg:text-right'>
                                            <span className='lg:block'>{t('serverSchedules.nextRun')}</span>{' '}
                                            <span
                                                className='text-foreground font-medium'
                                                title={
                                                    schedule.next_run_at
                                                        ? formatDateTimeInTz(schedule.next_run_at, dateOpts)
                                                        : undefined
                                                }
                                            >
                                                {active && schedule.next_run_at
                                                    ? formatRelativeTime(schedule.next_run_at, dateOpts)
                                                    : t('serverSchedules.statusInactive')}
                                            </span>
                                        </div>
                                        <div className='ml-auto flex shrink-0 items-center gap-1'>
                                            <WebSpaceDeployHookButton
                                                uuidShort={uuidShort}
                                                scheduleId={schedule.id}
                                                enabled={!!schedule.has_deploy_hook}
                                                onChanged={() => void load()}
                                            />
                                            <Button
                                                variant='outline'
                                                size='sm'
                                                disabled={busy === schedule.id}
                                                onClick={() => void handleExecute(schedule)}
                                            >
                                                {busy === schedule.id ? (
                                                    <Loader2 className='mr-1.5 h-3.5 w-3.5 animate-spin' />
                                                ) : (
                                                    <Play className='mr-1.5 h-3.5 w-3.5' />
                                                )}
                                                {t('serverSchedules.runNow')}
                                            </Button>
                                            {!locked && (
                                                <>
                                                    <Switch
                                                        className='ml-1'
                                                        checked={active}
                                                        disabled={busy === schedule.id}
                                                        onCheckedChange={() => void handleToggle(schedule)}
                                                        aria-label={active ? t('common.disable') : t('common.enable')}
                                                    />
                                                    <Button
                                                        variant='ghost'
                                                        size='icon'
                                                        className='h-8 w-8'
                                                        onClick={() => editDialog.open(String(schedule.id))}
                                                        aria-label={t('common.edit')}
                                                        title={t('common.edit')}
                                                    >
                                                        <Pencil className='h-4 w-4' />
                                                    </Button>
                                                    <Button
                                                        variant='ghost'
                                                        size='icon'
                                                        className='hover:bg-destructive/10 hover:text-destructive h-8 w-8'
                                                        onClick={() => setDeleteTarget(schedule)}
                                                        aria-label={t('common.delete')}
                                                        title={t('common.delete')}
                                                    >
                                                        <Trash2 className='h-4 w-4' />
                                                    </Button>
                                                </>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                        <ListPagination
                            page={pageSchedules.page}
                            totalPages={pageSchedules.totalPages}
                            totalItems={pageSchedules.totalItems}
                            pageSize={pageSchedules.pageSize}
                            onPageChange={pageSchedules.setPage}
                        />
                    </>
                )}

                <Dialog
                    open={deleteTarget !== null}
                    onClose={() => setDeleteTarget(null)}
                    onOpenChange={(open) => {
                        if (!open) {
                            setDeleteTarget(null);
                        }
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{t('serverSchedules.confirmDeleteTitle')}</DialogTitle>
                        <DialogDescription>
                            {t('serverSchedules.confirmDeleteDescription', { scheduleName: deleteTarget?.name || '' })}
                        </DialogDescription>
                    </DialogHeader>
                    <div className='flex justify-end gap-2 pt-4'>
                        <Button variant='outline' onClick={() => setDeleteTarget(null)} disabled={busy !== null}>
                            {t('common.cancel')}
                        </Button>
                        <Button variant='destructive' onClick={() => void handleDelete()} disabled={busy !== null}>
                            {t('common.delete')}
                        </Button>
                    </div>
                </Dialog>
                <WebSpaceScheduleDialog
                    uuidShort={uuidShort}
                    open={createDialog.isOpen}
                    onOpenChange={createDialog.onOpenChange}
                    onSaved={() => void load()}
                />
                <WebSpaceScheduleDialog
                    uuidShort={uuidShort}
                    scheduleId={editDialog.value}
                    open={editDialog.isOpen}
                    onOpenChange={editDialog.onOpenChange}
                    onSaved={() => void load()}
                />
            </div>
        </WebSpacePageWidgets>
    );
}
