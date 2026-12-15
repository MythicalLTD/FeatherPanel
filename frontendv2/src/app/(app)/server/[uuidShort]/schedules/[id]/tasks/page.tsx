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

import { BlockedState } from '@/components/featherui/BlockedState';
import * as React from 'react';
import { useParams, useRouter } from 'next/navigation';
import axios, { AxiosError } from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { ListCheck, Plus, Pencil, Trash2, ChevronUp, ChevronDown, AlertTriangle, History } from 'lucide-react';

import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Button } from '@/components/featherui/Button';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { Dialog, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { toast } from 'sonner';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { useSettings } from '@/contexts/SettingsContext';
import type { Task, Schedule, SchedulePagination, Database } from '@/types/server';
import { safeBack } from '@/lib/safe-back';
import { formatBackupPayloadDisplay, isBackupAction } from '@/components/server/backup/backup-payload';
import {
    CONTAINER_SHELL_ACTION,
    formatContainerShellDisplay,
    isContainerShellAction,
} from '@/components/server/schedule/container-shell-payload';
import { ScheduleRunsSheet } from '@/components/server/schedule/ScheduleRunsSheet';
import {
    computeStepDepths,
    conditionRuleCount,
    formatStepSummary,
    isControlFlowAction,
    isProgrammableAction,
    stepDefinition,
} from '@/components/server/schedule/schedule-steps';
import { PageLoading } from '@/components/featherui/PageLoading';
import { ErrorState } from '@/components/featherui/ErrorState';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { useQueryDialog } from '@/hooks/useQueryDialog';
import { TaskFormDialog } from './TaskFormDialog';

export default function ServerTasksPage() {
    const { uuidShort, id: scheduleId } = useParams() as { uuidShort: string; id: string };
    const router = useRouter();
    const { t } = useTranslation();
    const { loading: settingsLoading, settings } = useSettings();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);

    const canRead = hasPermission('schedule.read');
    const canUpdate = hasPermission('schedule.update');
    const canDelete = hasPermission('schedule.delete');
    const createDialog = useQueryDialog('create');
    const editDialog = useQueryDialog('edit');

    const [tasks, setTasks] = React.useState<Task[]>([]);
    const [schedule, setSchedule] = React.useState<Schedule | null>(null);
    const [databases, setDatabases] = React.useState<Database[]>([]);
    const [loading, setLoading] = React.useState(true);
    const [pagination, setPagination] = React.useState<SchedulePagination>({
        current_page: 1,
        per_page: 20,
        total: 0,
        last_page: 1,
        from: 0,
        to: 0,
    });

    const { getWidgets, fetchWidgets } = usePluginWidgets('server-tasks');
    const schedulesEnabled = isEnabledUnlessExplicitlyFalse(settings?.server_allow_schedules);

    const [isDeleteOpen, setIsDeleteOpen] = React.useState(false);
    const [selectedTask, setSelectedTask] = React.useState<Task | null>(null);
    const [deleting, setDeleting] = React.useState(false);

    const [runsOpen, setRunsOpen] = React.useState(false);
    const [tasksError, setTasksError] = React.useState<string | null>(null);

    const sortedTasks = React.useMemo(() => {
        return [...tasks].sort((a, b) => a.sequence_id - b.sequence_id);
    }, [tasks]);
    const depths = React.useMemo(() => computeStepDepths(sortedTasks), [sortedTasks]);

    const fetchSchedule = React.useCallback(async () => {
        try {
            const { data } = await axios.get<{ success: boolean; data: Schedule }>(
                `/api/user/servers/${uuidShort}/schedules/${scheduleId}`,
            );
            if (data?.success && data?.data) {
                setSchedule(data.data);
            }
        } catch (error) {
            console.error('Failed to fetch schedule:', error);
            toast.error(getApiErrorMessage(error, t, 'serverSchedules.loadFailed'));
        }
    }, [uuidShort, scheduleId, t]);

    const fetchDatabases = React.useCallback(async () => {
        if (!uuidShort) return;
        try {
            const { data } = await axios.get<{
                success: boolean;
                data: { data: Database[] };
            }>(`/api/user/servers/${uuidShort}/databases`, {
                params: { page: 1, per_page: 100 },
            });
            if (data?.success && data?.data) {
                setDatabases(data.data.data || []);
            }
        } catch (error) {
            console.error('Failed to fetch databases:', error);
        }
    }, [uuidShort]);

    const fetchTasks = React.useCallback(
        async (page = 1) => {
            if (!uuidShort || !scheduleId) return;
            setLoading(true);
            try {
                const { data } = await axios.get<{
                    success: boolean;
                    data: { data: Task[]; pagination: SchedulePagination };
                }>(`/api/user/servers/${uuidShort}/schedules/${scheduleId}/tasks`, {
                    params: { page, per_page: 100 },
                });
                if (data?.success && data?.data) {
                    setTasks(data.data.data || []);
                    setPagination(data.data.pagination);
                    setTasksError(null);
                }
            } catch (error) {
                console.error('Failed to fetch tasks:', error);
                setTasksError(getApiErrorMessage(error, t, 'serverTasks.failedToFetch'));
            } finally {
                setLoading(false);
            }
        },
        [uuidShort, scheduleId, t],
    );

    React.useEffect(() => {
        if (canRead && schedulesEnabled) {
            fetchSchedule();
            fetchTasks();
            fetchDatabases();
            fetchWidgets();
        } else if (!permissionsLoading && !canRead) {
            toast.error(t('serverTasks.noSchedulePermission'));
            router.push(`/server/${uuidShort}/schedules`);
        } else {
            setLoading(false);
        }
    }, [
        canRead,
        permissionsLoading,
        fetchTasks,
        fetchSchedule,
        fetchDatabases,
        router,
        uuidShort,
        t,
        schedulesEnabled,
        fetchWidgets,
    ]);

    const handleDelete = async () => {
        if (!selectedTask) return;
        setDeleting(true);
        try {
            const { data } = await axios.delete(
                `/api/user/servers/${uuidShort}/schedules/${scheduleId}/tasks/${selectedTask.id}`,
            );
            if (data?.success) {
                toast.success(t('serverTasks.deleteSuccess'));
                setIsDeleteOpen(false);
                fetchTasks(pagination.current_page);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverTasks.deleteFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            toast.error(getApiErrorMessage(axiosError, t, 'serverTasks.deleteFailed'));
        } finally {
            setDeleting(false);
        }
    };

    const handleMoveUp = async (task: Task) => {
        if (task.sequence_id <= 1) return;
        try {
            const { data } = await axios.put(
                `/api/user/servers/${uuidShort}/schedules/${scheduleId}/tasks/${task.id}/sequence`,
                { sequence_id: task.sequence_id - 1 },
            );
            if (data?.success) {
                toast.success(t('serverTasks.moveUpSuccess'));
                fetchTasks(pagination.current_page);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverTasks.moveUpFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            toast.error(getApiErrorMessage(axiosError, t, 'serverTasks.moveUpFailed'));
        }
    };

    const handleMoveDown = async (task: Task) => {
        if (task.sequence_id >= sortedTasks.length) return;
        try {
            const { data } = await axios.put(
                `/api/user/servers/${uuidShort}/schedules/${scheduleId}/tasks/${task.id}/sequence`,
                { sequence_id: task.sequence_id + 1 },
            );
            if (data?.success) {
                toast.success(t('serverTasks.moveDownSuccess'));
                fetchTasks(pagination.current_page);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverTasks.moveDownFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            toast.error(getApiErrorMessage(axiosError, t, 'serverTasks.moveDownFailed'));
        }
    };

    const getActionLabel = (action: string): string => {
        switch (action) {
            case 'power':
                return t('serverTasks.actionPower');
            case 'backup':
            case 'database_backup':
                return t('serverTasks.actionBackup');
            case 'command':
                return t('serverTasks.actionCommand');
            case CONTAINER_SHELL_ACTION:
                return t('serverTasks.actionContainerShell');
            default:
                return isProgrammableAction(action) ? t(`serverTasks.steps.actions.${action}.name`) : action;
        }
    };

    const formatTaskPayloadDisplay = (task: Task): string => {
        if (isBackupAction(task.action)) {
            return formatBackupPayloadDisplay(task.action, task.payload || '', databases, {
                files: t('serverTasks.backupTypeFiles'),
                databases: t('serverTasks.backupTypeDatabases'),
                full: t('serverTasks.backupTypeFull'),
                all: t('serverTasks.databaseScopeAll'),
                specific: t('serverTasks.databaseScopeSpecific'),
                noPayload: t('serverTasks.noPayload'),
            });
        }
        if (isContainerShellAction(task.action)) {
            return formatContainerShellDisplay(task.payload || '');
        }
        if (isProgrammableAction(task.action)) {
            return formatStepSummary(task.action, task.payload || '', t);
        }
        return task.payload || t('serverTasks.noPayload');
    };

    if (permissionsLoading || settingsLoading || loading) {
        return <PageLoading />;
    }

    if (!canRead) {
        return (
            <BlockedState
                title={t('common.accessDenied')}
                description={t('common.noPermission')}
                actionLabel={t('common.goBack')}
                onAction={() => safeBack(router)}
            />
        );
    }

    return (
        <div className='space-y-6 pb-12'>
            <WidgetRenderer widgets={getWidgets('server-tasks', 'top-of-page')} />

            <ServerPageHeader
                title={t('serverTasks.title')}
                description={t('serverTasks.description', { scheduleName: schedule?.name || '' })}
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto sm:flex-nowrap sm:items-center sm:gap-3'>
                        <Button
                            variant='glass'
                            size='default'
                            onClick={() => setRunsOpen(true)}
                            className='order-3 sm:order-2'
                            data-testid='open-run-history'
                        >
                            <History className='mr-2 h-4 w-4' />
                            {t('serverSchedules.runs.open')}
                        </Button>
                        {canUpdate && tasks.length > 0 && (
                            <Button
                                size='default'
                                variant='default'
                                onClick={() => createDialog.open()}
                                className='order-1 min-w-0 flex-1 sm:order-3 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverTasks.createTask')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={() => safeBack(router)}
                            disabled={loading}
                            className='order-2 sm:order-1'
                        >
                            {t('common.back')}
                        </Button>
                    </div>
                }
            />
            <WidgetRenderer widgets={getWidgets('server-tasks', 'after-header')} />

            {!schedulesEnabled && (
                <div className='fp-surface-inset flex items-center gap-3 rounded-lg border p-4'>
                    <AlertTriangle className='h-5 w-5 text-amber-600 dark:text-amber-400' />
                    <p className='text-foreground text-sm font-medium'>{t('serverSchedules.disabled')}</p>
                </div>
            )}

            <WidgetRenderer widgets={getWidgets('server-tasks', 'before-tasks-list')} />

            {tasksError && tasks.length === 0 ? (
                <ErrorState message={tasksError} onRetry={() => void fetchTasks()} />
            ) : tasks.length === 0 ? (
                <EmptyState
                    title={t('serverTasks.noTasks')}
                    description={t('serverTasks.noTasksDescription')}
                    icon={ListCheck}
                    action={
                        canUpdate ? (
                            <Button size='default' variant='default' onClick={() => createDialog.open()}>
                                <Plus className='mr-2 h-6 w-6' />
                                {t('serverTasks.createTask')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <ResourceTable>
                    {sortedTasks.map((task) => (
                        <ResourceCard
                            key={task.id}
                            icon={stepDefinition(task.action)?.icon ?? ListCheck}
                            style={{ marginLeft: `${Math.min(depths.get(task.id) ?? 0, 6) * 1.5}rem` }}
                            className={isControlFlowAction(task.action) ? 'border-dashed' : undefined}
                            iconWrapperClassName={
                                task.action === 'power'
                                    ? 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400'
                                    : isBackupAction(task.action)
                                      ? 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400'
                                      : isControlFlowAction(task.action)
                                        ? 'bg-violet-500/10 border-violet-500/20 text-violet-500'
                                        : isProgrammableAction(task.action)
                                          ? 'bg-primary/10 border-primary/20 text-primary'
                                          : 'bg-muted/40 border-border/60 text-muted-foreground'
                            }
                            title={getActionLabel(task.action)}
                            description={
                                <div className='flex flex-col gap-1'>
                                    {task.action !== 'else' && task.action !== 'end_if' && (
                                        <span className='text-muted-foreground border-border/60 bg-muted/60 w-fit max-w-full truncate rounded-md border px-2 py-1 font-mono text-xs dark:border-white/5 dark:bg-black/20'>
                                            {formatTaskPayloadDisplay(task) || t('serverTasks.noPayload')}
                                        </span>
                                    )}
                                    {(task.time_offset > 0 || task.continue_on_failure === 1) && (
                                        <div className='text-muted-foreground mt-1 flex items-center gap-3 text-xs font-medium'>
                                            {task.time_offset > 0 && (
                                                <span>
                                                    {t('serverTasks.waitsBefore', {
                                                        seconds: String(task.time_offset),
                                                    })}
                                                </span>
                                            )}
                                            {task.continue_on_failure === 1 && (
                                                <span>{t('serverTasks.continueOnFailure')}</span>
                                            )}
                                        </div>
                                    )}
                                </div>
                            }
                            badges={[
                                {
                                    label: `#${task.sequence_id}`,
                                    className: 'bg-muted/40 border-border/60 text-muted-foreground',
                                },
                                ...(conditionRuleCount(task) > 0
                                    ? [
                                          {
                                              label: t('serverTasks.steps.conditionBadge', {
                                                  count: String(conditionRuleCount(task)),
                                              }),
                                              className:
                                                  'bg-violet-500/10 text-violet-600 dark:text-violet-400 border-violet-500/20',
                                          },
                                      ]
                                    : []),
                                ...(task.is_queued === 1
                                    ? [
                                          {
                                              label: t('serverTasks.queued'),
                                              className:
                                                  'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
                                          },
                                      ]
                                    : []),
                            ]}
                            actions={
                                <div className='flex items-center gap-2'>
                                    {canUpdate && (
                                        <>
                                            <div className='mr-2 flex flex-col gap-1'>
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    className='hover:bg-muted/70 h-6 w-6 p-0'
                                                    aria-label={t('serverTasks.moveUp')}
                                                    disabled={task.sequence_id <= 1}
                                                    onClick={() => handleMoveUp(task)}
                                                >
                                                    <ChevronUp className='h-3 w-3' />
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    className='hover:bg-muted/70 h-6 w-6 p-0'
                                                    aria-label={t('serverTasks.moveDown')}
                                                    disabled={task.sequence_id >= sortedTasks.length}
                                                    onClick={() => handleMoveDown(task)}
                                                >
                                                    <ChevronDown className='h-3 w-3' />
                                                </Button>
                                            </div>
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                className='h-8 w-8 p-0'
                                                onClick={() => editDialog.open(String(task.id))}
                                                aria-label={t('common.edit')}
                                            >
                                                <Pencil className='h-3.5 w-3.5' />
                                            </Button>
                                        </>
                                    )}
                                    {canDelete && (
                                        <Button
                                            aria-label={t('common.delete')}
                                            size='sm'
                                            variant='ghost'
                                            className='hover:bg-destructive/10 hover:text-destructive h-8 w-8 p-0'
                                            onClick={() => {
                                                setSelectedTask(task);
                                                setIsDeleteOpen(true);
                                            }}
                                        >
                                            <Trash2 className='h-3.5 w-3.5' />
                                        </Button>
                                    )}
                                </div>
                            }
                        />
                    ))}
                </ResourceTable>
            )}

            <WidgetRenderer widgets={getWidgets('server-tasks', 'after-tasks-list')} />
            <WidgetRenderer widgets={getWidgets('server-tasks', 'bottom-of-page')} />
            {canUpdate && (
                <>
                    <TaskFormDialog
                        uuidShort={uuidShort}
                        scheduleId={scheduleId}
                        open={createDialog.isOpen}
                        onOpenChange={createDialog.onOpenChange}
                        onSaved={() => fetchTasks()}
                    />
                    <TaskFormDialog
                        uuidShort={uuidShort}
                        scheduleId={scheduleId}
                        taskId={editDialog.value}
                        open={editDialog.isOpen}
                        onOpenChange={editDialog.onOpenChange}
                        onSaved={() => fetchTasks()}
                    />
                </>
            )}

            <ScheduleRunsSheet
                open={runsOpen}
                onOpenChange={setRunsOpen}
                uuidShort={uuidShort}
                scheduleId={scheduleId}
                scheduleName={schedule?.name}
            />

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
                    <DialogTitle>{t('serverTasks.confirmDeleteTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('serverTasks.confirmDeleteDescription', {
                            action: selectedTask ? getActionLabel(selectedTask.action) : '',
                            payload: selectedTask ? formatTaskPayloadDisplay(selectedTask) : t('serverTasks.noPayload'),
                        })}
                    </DialogDescription>
                </DialogHeader>
                <div className='flex justify-end gap-2 pt-4'>
                    <Button variant='glass' onClick={() => setIsDeleteOpen(false)} disabled={deleting}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant='destructive' onClick={handleDelete} disabled={deleting} loading={deleting}>
                        {!deleting && <Trash2 className='mr-2 h-4 w-4' />}
                        {t('serverTasks.confirmDelete')}
                    </Button>
                </div>
            </Dialog>
        </div>
    );
}
