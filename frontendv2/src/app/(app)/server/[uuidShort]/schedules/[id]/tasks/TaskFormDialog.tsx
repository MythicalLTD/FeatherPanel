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

import * as React from 'react';
import axios from 'axios';
import { ListCheck, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { FormDialog, FormField } from '@/components/featherui/FormDialog';
import { Input } from '@/components/featherui/Input';
import { Switch } from '@/components/ui/switch';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { BackupTaskFields } from '@/components/server/backup/BackupTaskFields';
import {
    buildBackupPayload,
    emptyBackupFields,
    parseBackupFields,
    type BackupFields,
} from '@/components/server/backup/backup-payload';
import { ContainerShellTaskFields } from '@/components/server/schedule/ContainerShellTaskFields';
import {
    CONTAINER_SHELL_ACTION,
    buildContainerShellPayload,
    emptyContainerShellFields,
    parseContainerShellFields,
    validateContainerShellFields,
    type ContainerShellFields,
} from '@/components/server/schedule/container-shell-payload';
import { StepActionPicker } from '@/components/server/schedule/StepActionPicker';
import { StepPayloadFields } from '@/components/server/schedule/StepPayloadFields';
import { VariableHints } from '@/components/server/schedule/StepHelpers';
import {
    ALWAYS_AVAILABLE_VARIABLES,
    STEP_DEFINITIONS,
    defaultStepPayload,
    isProgrammableAction,
    parseStepPayload,
    serializeStepPayload,
    validateStepPayload,
    variablesBefore,
    type StepPayload,
} from '@/components/server/schedule/schedule-steps';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import type { Database, Task } from '@/types/server';

interface TaskFormDialogProps {
    uuidShort: string;
    scheduleId: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Set to edit that task; leave out to add a new one. */
    taskId?: string | null;
    onSaved: () => void;
}

interface TaskForm {
    action: string;
    payload: string;
    time_offset: number;
    continue_on_failure: number;
    sequence_id: number;
}

const EMPTY_FORM: TaskForm = { action: 'backup', payload: '', time_offset: 0, continue_on_failure: 0, sequence_id: 1 };

/** Add or edit a schedule step on top of the task list (both were full pages). */
export function TaskFormDialog({ uuidShort, scheduleId, open, onOpenChange, taskId, onSaved }: TaskFormDialogProps) {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const { hasPermission } = useServerPermissions(uuidShort);
    const isEdit = Boolean(taskId);
    const widgetPage = isEdit ? 'server-tasks-edit' : 'server-tasks-new';
    const { getWidgets, fetchWidgets } = usePluginWidgets(widgetPage);

    const [loading, setLoading] = React.useState(false);
    const [saving, setSaving] = React.useState(false);
    const [databases, setDatabases] = React.useState<Database[]>([]);
    const [allTasks, setAllTasks] = React.useState<Task[]>([]);
    const [form, setForm] = React.useState<TaskForm>(EMPTY_FORM);
    const [backup, setBackup] = React.useState<BackupFields>(emptyBackupFields());
    const [containerShell, setContainerShell] = React.useState<ContainerShellFields>(emptyContainerShellFields());
    const [stepPayload, setStepPayload] = React.useState<StepPayload>({});

    // Container Shell runs arbitrary commands in the container: it needs the admin switch and console access.
    const containerShellAvailable =
        settings?.server_lifecycle_hooks_container_shell_enabled === 'true' && hasPermission('control.console');
    const availableActions = React.useMemo(
        () =>
            STEP_DEFINITIONS.map((d) => d.action).filter(
                (action) =>
                    action !== CONTAINER_SHELL_ACTION ||
                    containerShellAvailable ||
                    (isEdit && form.action === CONTAINER_SHELL_ACTION),
            ),
        [containerShellAvailable, isEdit, form.action],
    );
    const availableVariables = React.useMemo(
        () => [
            ...new Set([...ALWAYS_AVAILABLE_VARIABLES, ...variablesBefore(allTasks, isEdit ? form.sequence_id : null)]),
        ],
        [allTasks, isEdit, form.sequence_id],
    );
    const programmable = isProgrammableAction(form.action);

    React.useEffect(() => {
        if (!open) return;
        fetchWidgets();
        let cancelled = false;
        setLoading(true);
        if (!taskId) {
            setForm(EMPTY_FORM);
            setBackup(emptyBackupFields());
            setContainerShell(emptyContainerShellFields());
            setStepPayload({});
        }
        const base = `/api/user/servers/${uuidShort}`;
        Promise.all([
            taskId
                ? axios.get<{ success: boolean; data: Task }>(`${base}/schedules/${scheduleId}/tasks/${taskId}`)
                : null,
            axios.get<{ success: boolean; data: { data: Task[] } }>(`${base}/schedules/${scheduleId}/tasks`, {
                params: { page: 1, per_page: 100 },
            }),
            axios
                .get<{ success: boolean; data: { data: Database[] } }>(`${base}/databases`, {
                    params: { page: 1, per_page: 100 },
                })
                .catch(() => null),
        ])
            .then(([taskRes, tasksRes, databasesRes]) => {
                if (cancelled) return;
                setAllTasks(tasksRes.data?.data?.data || []);
                setDatabases(databasesRes?.data?.data?.data || []);
                if (!taskRes) return;
                if (!taskRes.data?.success || !taskRes.data.data) {
                    toast.error(t('serverTasks.failedToFetch'));
                    onOpenChange(false);
                    return;
                }
                const task = taskRes.data.data;
                setForm({
                    action: task.action === 'database_backup' ? 'backup' : task.action,
                    payload: task.payload || '',
                    time_offset: task.time_offset,
                    continue_on_failure: task.continue_on_failure,
                    sequence_id: task.sequence_id,
                });
                setBackup(parseBackupFields(task.action, task.payload || ''));
                setContainerShell(parseContainerShellFields(task.payload || ''));
                setStepPayload(isProgrammableAction(task.action) ? parseStepPayload(task.action, task.payload) : {});
            })
            .catch((error) => {
                if (cancelled) return;
                toast.error(getApiErrorMessage(error, t, 'serverTasks.failedToFetch'));
                if (taskId) onOpenChange(false);
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
        // Load once per opening; t and onOpenChange are stable enough for this.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, taskId, scheduleId, uuidShort]);

    const handleSubmit = async () => {
        let payload = form.payload;
        const action = form.action;
        if (action === 'backup') {
            const built = buildBackupPayload(backup);
            if (built === null) {
                toast.error(t('serverTasks.selectAtLeastOneDatabase'));
                return;
            }
            payload = built;
        }
        if (action === CONTAINER_SHELL_ACTION) {
            const validation = validateContainerShellFields(containerShell);
            if (validation !== 'ok') {
                toast.error(
                    validation === 'command_required'
                        ? t('serverTasks.containerShellErrorCommandRequired')
                        : validation === 'command_too_long'
                          ? t('serverTasks.containerShellErrorCommandTooLong')
                          : t('serverTasks.containerShellErrorTimeout'),
                );
                return;
            }
            payload = buildContainerShellPayload(containerShell);
        }
        if (isProgrammableAction(action)) {
            const stepError = validateStepPayload(action, stepPayload);
            if (stepError) {
                toast.error(t(stepError));
                return;
            }
            payload = serializeStepPayload(action, stepPayload);
        }
        const failedKey = isEdit ? 'serverTasks.updateFailed' : 'serverTasks.createFailed';
        const base = `/api/user/servers/${uuidShort}/schedules/${scheduleId}/tasks`;
        setSaving(true);
        try {
            const { data } = isEdit
                ? await axios.put(`${base}/${taskId}`, { ...form, action, payload })
                : await axios.post(base, {
                      action,
                      payload,
                      time_offset: form.time_offset,
                      continue_on_failure: form.continue_on_failure,
                  });
            if (data?.success) {
                toast.success(t(isEdit ? 'serverTasks.updateSuccess' : 'serverTasks.createSuccess'));
                onOpenChange(false);
                onSaved();
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, failedKey));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, failedKey));
        } finally {
            setSaving(false);
        }
    };

    const disabled = saving || loading;
    const taskCount = Math.max(allTasks.length, 1);

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={ListCheck}
            size='xl'
            title={t(isEdit ? 'serverTasks.editTask' : 'serverTasks.createTask')}
            description={t(isEdit ? 'serverTasks.editTaskDescription' : 'serverTasks.createTaskDescription')}
            submitLabel={t(isEdit ? 'serverTasks.update' : 'serverTasks.create')}
            onSubmit={handleSubmit}
            submitting={saving}
            submitDisabled={loading}
        >
            <WidgetRenderer widgets={getWidgets(widgetPage, 'top-of-page')} />
            <WidgetRenderer widgets={getWidgets(widgetPage, 'after-header')} />
            {loading && isEdit ? (
                <div className='text-muted-foreground flex items-center gap-2 py-8 text-sm'>
                    <Loader2 className='h-4 w-4 animate-spin' />
                    {t('common.loading')}
                </div>
            ) : (
                <>
                    <FormField label={t('serverTasks.action')} required hint={t('serverTasks.actionHelp')}>
                        <StepActionPicker
                            value={form.action}
                            onChange={(action) => {
                                setForm({ ...form, action, payload: '' });
                                setBackup(emptyBackupFields());
                                setStepPayload(defaultStepPayload(action));
                            }}
                            available={availableActions}
                            disabled={disabled}
                        />
                    </FormField>

                    <div className='space-y-3 rounded-lg border border-[var(--fp-surface-border)] p-3 sm:p-4'>
                        <span className='block text-sm font-medium'>
                            {form.action === 'backup'
                                ? t('serverTasks.backupSettings')
                                : programmable
                                  ? t(`serverTasks.steps.actions.${form.action}.name`)
                                  : t('serverTasks.payload')}
                        </span>
                        {programmable ? (
                            <StepPayloadFields
                                action={form.action}
                                value={stepPayload}
                                onChange={setStepPayload}
                                variables={availableVariables}
                                disabled={disabled}
                            />
                        ) : form.action === 'power' ? (
                            <FormField
                                label={t('serverTasks.payload')}
                                required
                                hint={t('serverTasks.selectPowerActionHelp')}
                            >
                                <HeadlessSelect
                                    value={form.payload}
                                    onChange={(val) => setForm({ ...form, payload: String(val) })}
                                    options={[
                                        { id: 'start', name: t('serverTasks.startServer') },
                                        { id: 'stop', name: t('serverTasks.stopServer') },
                                        { id: 'restart', name: t('serverTasks.restartServer') },
                                        { id: 'kill', name: t('serverTasks.killServer') },
                                    ]}
                                    placeholder={t('serverTasks.selectPowerAction')}
                                    disabled={disabled}
                                    buttonClassName='h-10 rounded-lg text-sm'
                                />
                            </FormField>
                        ) : form.action === 'backup' ? (
                            <BackupTaskFields
                                fields={backup}
                                setFields={setBackup}
                                databases={databases}
                                disabled={disabled}
                            />
                        ) : form.action === CONTAINER_SHELL_ACTION ? (
                            <ContainerShellTaskFields
                                fields={containerShell}
                                setFields={setContainerShell}
                                disabled={disabled}
                            />
                        ) : (
                            <FormField
                                label={t('serverTasks.payload')}
                                required={form.action === 'command'}
                                hint={
                                    form.action === 'command'
                                        ? t('serverTasks.commandHelp')
                                        : t('serverTasks.additionalDataHelp')
                                }
                            >
                                <Input
                                    value={form.payload}
                                    onChange={(e) => setForm({ ...form, payload: e.target.value })}
                                    placeholder={
                                        form.action === 'command'
                                            ? t('serverTasks.enterCommand')
                                            : t('serverTasks.payloadValue')
                                    }
                                    disabled={disabled}
                                />
                                {form.action === 'command' && (
                                    <VariableHints variables={availableVariables} className='pt-2' />
                                )}
                            </FormField>
                        )}
                    </div>

                    <div className={isEdit ? 'grid gap-4 sm:grid-cols-2' : ''}>
                        <FormField
                            label={t('serverTasks.timeOffset')}
                            hint={t('serverTasks.timeOffsetHelp')}
                            htmlFor='task-offset'
                        >
                            <Input
                                id='task-offset'
                                type='number'
                                min='0'
                                value={form.time_offset}
                                onChange={(e) => setForm({ ...form, time_offset: Number(e.target.value) })}
                                disabled={disabled}
                            />
                        </FormField>
                        {isEdit && (
                            <FormField
                                label={t('serverTasks.sequenceId')}
                                hint={t('serverTasks.sequenceIdHelp')}
                                htmlFor='task-sequence'
                            >
                                <Input
                                    id='task-sequence'
                                    type='number'
                                    min='1'
                                    max={Math.max(taskCount, form.sequence_id)}
                                    value={form.sequence_id}
                                    onChange={(e) => setForm({ ...form, sequence_id: Number(e.target.value) })}
                                    disabled={disabled}
                                />
                            </FormField>
                        )}
                    </div>

                    <div className='flex items-start justify-between gap-4'>
                        <label htmlFor='task-continue' className='min-w-0 cursor-pointer'>
                            <span className='block text-sm font-medium'>{t('serverTasks.continueOnFailure')}</span>
                            <span className='text-muted-foreground mt-0.5 block text-xs'>
                                {t('serverTasks.continueOnFailureHelp')}
                            </span>
                        </label>
                        <Switch
                            id='task-continue'
                            checked={form.continue_on_failure === 1}
                            onCheckedChange={(checked) => setForm({ ...form, continue_on_failure: checked ? 1 : 0 })}
                            disabled={disabled}
                            className='mt-0.5'
                        />
                    </div>
                </>
            )}
            <WidgetRenderer widgets={getWidgets(widgetPage, 'bottom-of-page')} />
        </FormDialog>
    );
}
