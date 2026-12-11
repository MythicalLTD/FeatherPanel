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
import { useParams, useRouter } from 'next/navigation';
import axios, { AxiosError } from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { ListCheck, Plus, Lock } from 'lucide-react';

import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { FormSection } from '@/components/featherui/FormSection';
import { Label } from '@/components/ui/label';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { toast } from 'sonner';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { useSettings } from '@/contexts/SettingsContext';
import type { Database, Task, TaskCreateRequest } from '@/types/server';
import { safeBack } from '@/lib/safe-back';
import { BackupTaskFields } from '@/components/server/backup/BackupTaskFields';
import { buildBackupPayload, emptyBackupFields, type BackupFields } from '@/components/server/backup/backup-payload';
import { ContainerShellTaskFields } from '@/components/server/schedule/ContainerShellTaskFields';
import {
    CONTAINER_SHELL_ACTION,
    buildContainerShellPayload,
    emptyContainerShellFields,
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
    serializeStepPayload,
    validateStepPayload,
    variablesBefore,
    type StepPayload,
} from '@/components/server/schedule/schedule-steps';
import { PageLoading } from '@/components/featherui/PageLoading';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { UnsavedChangesBar } from '@/components/featherui/UnsavedChangesBar';
import { useFormBaseline } from '@/hooks/useFormBaseline';

export default function CreateTaskPage() {
    const { uuidShort, id: scheduleId } = useParams() as { uuidShort: string; id: string };
    const router = useRouter();
    const { t } = useTranslation();
    const { loading: settingsLoading, settings } = useSettings();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const canUpdate = hasPermission('schedule.update');
    const schedulesEnabled = isEnabledUnlessExplicitlyFalse(settings?.server_allow_schedules);

    const [saving, setSaving] = React.useState(false);
    const [databases, setDatabases] = React.useState<Database[]>([]);
    const [form, setForm] = React.useState<TaskCreateRequest>({
        action: 'backup',
        payload: '',
        time_offset: 0,
        continue_on_failure: 0,
    });
    const [backup, setBackup] = React.useState<BackupFields>(emptyBackupFields());
    const [containerShell, setContainerShell] = React.useState<ContainerShellFields>(emptyContainerShellFields());
    const [stepPayload, setStepPayload] = React.useState<StepPayload>({});
    const [existingTasks, setExistingTasks] = React.useState<Task[]>([]);
    const { dirty: unsaved, restore: restoreSaved } = useFormBaseline(
        { form, backup, containerShell, stepPayload },
        { trackFromStart: true },
    );
    const { getWidgets, fetchWidgets } = usePluginWidgets('server-tasks-new');

    // Container Shell runs arbitrary commands in the container: it needs the admin switch and console access.
    const containerShellAvailable =
        settings?.server_lifecycle_hooks_container_shell_enabled === 'true' && hasPermission('control.console');
    const availableActions = React.useMemo(
        () =>
            STEP_DEFINITIONS.map((d) => d.action).filter(
                (action) => action !== CONTAINER_SHELL_ACTION || containerShellAvailable,
            ),
        [containerShellAvailable],
    );
    const availableVariables = React.useMemo(
        () => [...new Set([...ALWAYS_AVAILABLE_VARIABLES, ...variablesBefore(existingTasks, null)])],
        [existingTasks],
    );
    const programmable = isProgrammableAction(form.action);

    React.useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    React.useEffect(() => {
        if (!settingsLoading && !schedulesEnabled) {
            router.push(`/server/${uuidShort}/schedules`);
            toast.error(t('serverSchedules.disabled'));
        }
    }, [uuidShort, schedulesEnabled, t, router, settingsLoading]);

    React.useEffect(() => {
        const loadDatabases = async () => {
            if (!uuidShort) return;
            try {
                const { data } = await axios.get<{ success: boolean; data: { data: Database[] } }>(
                    `/api/user/servers/${uuidShort}/databases`,
                    { params: { page: 1, per_page: 100 } },
                );
                if (data?.success && data?.data) {
                    setDatabases(data.data.data || []);
                }
            } catch (error) {
                console.error('Failed to fetch databases:', error);
            }
        };
        loadDatabases();
    }, [uuidShort]);

    React.useEffect(() => {
        const loadTasks = async () => {
            if (!uuidShort || !scheduleId) return;
            try {
                const { data } = await axios.get<{ success: boolean; data: { data: Task[] } }>(
                    `/api/user/servers/${uuidShort}/schedules/${scheduleId}/tasks`,
                    { params: { page: 1, per_page: 100 } },
                );
                if (data?.success && data?.data) {
                    setExistingTasks(data.data.data || []);
                }
            } catch (error) {
                console.error('Failed to fetch tasks:', error);
            }
        };
        loadTasks();
    }, [uuidShort, scheduleId]);

    const handleCreate = async (e?: React.FormEvent) => {
        e?.preventDefault();
        let payload = form.payload;
        if (form.action === 'backup') {
            const built = buildBackupPayload(backup);
            if (built === null) {
                toast.error(t('serverTasks.selectAtLeastOneDatabase'));
                return;
            }
            payload = built;
        }
        if (form.action === CONTAINER_SHELL_ACTION) {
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
        if (programmable) {
            const stepError = validateStepPayload(form.action, stepPayload);
            if (stepError) {
                toast.error(t(stepError));
                return;
            }
            payload = serializeStepPayload(form.action, stepPayload);
        }
        setSaving(true);
        try {
            const { data } = await axios.post(`/api/user/servers/${uuidShort}/schedules/${scheduleId}/tasks`, {
                ...form,
                payload,
            });
            if (data?.success) {
                toast.success(t('serverTasks.createSuccess'));
                router.push(`/server/${uuidShort}/schedules/${scheduleId}/tasks`);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverTasks.createFailed'));
            }
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            toast.error(getApiErrorMessage(axiosError, t, 'serverTasks.createFailed'));
        } finally {
            setSaving(false);
        }
    };

    if (permissionsLoading || settingsLoading) {
        return <PageLoading />;
    }

    if (!canUpdate) {
        return (
            <div className='flex flex-col items-center justify-center py-24 text-center'>
                <div className='mb-6 flex h-20 w-20 items-center justify-center rounded-3xl bg-red-500/10'>
                    <Lock className='h-10 w-10 text-red-500' />
                </div>
                <h1 className='text-2xl font-black tracking-tight uppercase'>{t('common.accessDenied')}</h1>
                <p className='text-muted-foreground mt-2'>{t('common.noPermission')}</p>
                <Button variant='outline' className='mt-8' onClick={() => safeBack(router)}>
                    {t('common.goBack')}
                </Button>
            </div>
        );
    }

    return (
        <div className='space-y-6 pb-12'>
            <WidgetRenderer widgets={getWidgets('server-tasks-new', 'top-of-page')} />
            <ServerPageHeader
                title={t('serverTasks.createTask')}
                description={t('serverTasks.createTaskDescription')}
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto sm:flex-nowrap sm:items-center sm:gap-3'>
                        <Button
                            variant='glass'
                            size='default'
                            onClick={() => safeBack(router)}
                            disabled={saving}
                            className='order-2 sm:order-1'
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button
                            size='default'
                            variant='default'
                            onClick={() => handleCreate()}
                            disabled={saving}
                            loading={saving}
                            className='order-1 min-w-0 flex-1 sm:order-2 sm:flex-none'
                        >
                            <Plus className='mr-2 h-4 w-4' />
                            {t('serverTasks.create')}
                        </Button>
                    </div>
                }
            />
            <WidgetRenderer widgets={getWidgets('server-tasks-new', 'after-header')} />

            <form onSubmit={handleCreate} className='space-y-8' data-fp-save-shortcut>
                <FormSection>
                    <div className='border-border/10 flex items-center gap-4 border-b pb-6'>
                        <div className='bg-primary/10 border-primary/20 flex h-10 w-10 items-center justify-center rounded-xl border'>
                            <ListCheck className='text-primary h-5 w-5' />
                        </div>
                        <div className='space-y-0.5'>
                            <h2 className='text-xl font-black tracking-tight uppercase italic'>
                                {t('serverTasks.action')}
                            </h2>
                            <p className='text-muted-foreground text-[9px] font-bold tracking-widest uppercase opacity-50'>
                                {t('serverTasks.actionHelp')}
                            </p>
                        </div>
                    </div>

                    <div className='space-y-2.5'>
                        <Label className='text-muted-foreground ml-1 text-[9px] font-black tracking-[0.2em] uppercase'>
                            {t('serverTasks.action')} <span className='text-primary'>*</span>
                        </Label>
                        <StepActionPicker
                            value={form.action}
                            onChange={(action) => {
                                setForm({ ...form, action, payload: '' });
                                setBackup(emptyBackupFields());
                                setStepPayload(defaultStepPayload(action));
                            }}
                            available={availableActions}
                            disabled={saving}
                        />
                    </div>
                </FormSection>

                <FormSection>
                    <div className='border-border/10 flex items-center gap-4 border-b pb-6'>
                        <div className='bg-primary/10 border-primary/20 flex h-10 w-10 items-center justify-center rounded-xl border'>
                            <ListCheck className='text-primary h-5 w-5' />
                        </div>
                        <div className='space-y-0.5'>
                            <h2 className='text-xl font-black tracking-tight uppercase italic'>
                                {form.action === 'backup'
                                    ? t('serverTasks.backupSettings')
                                    : programmable
                                      ? t(`serverTasks.steps.actions.${form.action}.name`)
                                      : t('serverTasks.payload')}
                            </h2>
                            <p className='text-muted-foreground text-[9px] font-bold tracking-widest uppercase opacity-50'>
                                {t('ui.server.schedules.tasks.new.configuration')}
                            </p>
                        </div>
                    </div>

                    {programmable ? (
                        <StepPayloadFields
                            action={form.action}
                            value={stepPayload}
                            onChange={setStepPayload}
                            variables={availableVariables}
                            disabled={saving}
                        />
                    ) : form.action === 'power' ? (
                        <div className='space-y-2.5'>
                            <Label className='text-muted-foreground ml-1 text-[9px] font-black tracking-[0.2em] uppercase'>
                                {t('serverTasks.payload')} <span className='text-primary'>*</span>
                            </Label>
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
                                disabled={saving}
                            />
                            <p className='text-muted-foreground ml-1 text-xs'>
                                {t('serverTasks.selectPowerActionHelp')}
                            </p>
                        </div>
                    ) : form.action === 'backup' ? (
                        <BackupTaskFields
                            fields={backup}
                            setFields={setBackup}
                            databases={databases}
                            disabled={saving}
                        />
                    ) : form.action === CONTAINER_SHELL_ACTION ? (
                        <ContainerShellTaskFields
                            fields={containerShell}
                            setFields={setContainerShell}
                            disabled={saving}
                        />
                    ) : (
                        <div className='space-y-2.5'>
                            <Label className='text-muted-foreground ml-1 text-[9px] font-black tracking-[0.2em] uppercase'>
                                {t('serverTasks.payload')}
                                {form.action === 'command' && <span className='text-primary'> *</span>}
                            </Label>
                            <Input
                                value={form.payload}
                                onChange={(e) => setForm({ ...form, payload: e.target.value })}
                                placeholder={
                                    form.action === 'command'
                                        ? t('serverTasks.enterCommand')
                                        : t('serverTasks.payloadValue')
                                }
                                required={form.action === 'command'}
                                disabled={saving}
                            />
                            <p className='text-muted-foreground ml-1 text-xs'>
                                {form.action === 'command'
                                    ? t('serverTasks.commandHelp')
                                    : t('serverTasks.additionalDataHelp')}
                            </p>
                            {form.action === 'command' && (
                                <VariableHints variables={availableVariables} className='pt-2' />
                            )}
                        </div>
                    )}
                </FormSection>

                <FormSection>
                    <div className='border-border/10 flex items-center gap-4 border-b pb-6'>
                        <div className='bg-primary/10 border-primary/20 flex h-10 w-10 items-center justify-center rounded-xl border'>
                            <ListCheck className='text-primary h-5 w-5' />
                        </div>
                        <div className='space-y-0.5'>
                            <h2 className='text-xl font-black tracking-tight uppercase italic'>
                                {t('ui.server.schedules.tasks.new.options')}
                            </h2>
                            <p className='text-muted-foreground text-[9px] font-bold tracking-widest uppercase opacity-50'>
                                {t('ui.server.schedules.tasks.new.execution')}
                            </p>
                        </div>
                    </div>

                    <div className='grid gap-6 sm:grid-cols-2'>
                        <div className='space-y-2.5'>
                            <Label className='text-muted-foreground ml-1 text-[9px] font-black tracking-[0.2em] uppercase'>
                                {t('serverTasks.timeOffset')}
                            </Label>
                            <Input
                                type='number'
                                min='0'
                                value={form.time_offset}
                                onChange={(e) => setForm({ ...form, time_offset: Number(e.target.value) })}
                                disabled={saving}
                            />
                            <p className='text-muted-foreground ml-1 text-xs'>{t('serverTasks.timeOffsetHelp')}</p>
                        </div>
                        <div className='space-y-2.5'>
                            <Label className='text-muted-foreground ml-1 text-[9px] font-black tracking-[0.2em] uppercase'>
                                {t('serverTasks.continueOnFailure')}
                            </Label>
                            <HeadlessSelect
                                value={String(form.continue_on_failure)}
                                onChange={(val) => setForm({ ...form, continue_on_failure: Number(val) })}
                                options={[
                                    { id: '0', name: t('serverTasks.stopOnFailure') },
                                    { id: '1', name: t('serverTasks.continueOnFailure') },
                                ]}
                                disabled={saving}
                            />
                            <p className='text-muted-foreground ml-1 text-xs'>
                                {t('serverTasks.continueOnFailureHelp')}
                            </p>
                        </div>
                    </div>
                </FormSection>
            </form>
            <WidgetRenderer widgets={getWidgets('server-tasks-new', 'bottom-of-page')} />

            <UnsavedChangesBar
                dirty={unsaved}
                saving={saving}
                onSave={() => void handleCreate()}
                onDiscard={() => {
                    const saved = restoreSaved();
                    if (!saved) return;
                    setForm(saved.form);
                    setBackup(saved.backup);
                    setContainerShell(saved.containerShell);
                    setStepPayload(saved.stepPayload);
                }}
                saveLabel={t('common.create')}
            />
        </div>
    );
}
