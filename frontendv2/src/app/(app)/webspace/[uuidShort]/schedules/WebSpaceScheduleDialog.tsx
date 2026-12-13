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

import { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { Calendar, Loader2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useUserTimezone } from '@/contexts/PreferencesContext';
import { FormDialog, FormField } from '@/components/featherui/FormDialog';
import { Input } from '@/components/featherui/Input';
import { Switch } from '@/components/ui/switch';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { CronEditor } from '@/components/common/CronEditor';
import { WebSpaceScheduleTasksEditor } from '@/components/webspace/WebSpaceScheduleTasksEditor';
import { listSupportedTimezones } from '@/lib/dateUtils';
import { getApiErrorMessage } from '@/lib/api-errors';
import {
    SCHEDULE_PRESETS,
    emptyScheduleDraft,
    emptyScheduleTask,
    isWebSpaceScheduleLocked,
    needsCommandPayload,
    type WebSpaceScheduleDraft,
    type WebSpaceScheduleTaskDraft,
} from '@/lib/webspace-schedules';

interface ScheduleTask {
    id?: number;
    action: string;
    payload?: string;
    sequence_id?: number;
    time_offset?: number;
    continue_on_failure?: boolean | number;
}

interface WebSpaceScheduleDialogProps {
    uuidShort: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Set to edit that schedule; leave out to create one. */
    scheduleId?: string | null;
    onSaved: () => void;
}

/** Create or edit a webspace schedule on top of the list (both were full pages). */
export function WebSpaceScheduleDialog({
    uuidShort,
    open,
    onOpenChange,
    scheduleId,
    onSaved,
}: WebSpaceScheduleDialogProps) {
    const { t } = useTranslation();
    const userTimezone = useUserTimezone() || 'UTC';
    const isEdit = Boolean(scheduleId);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [form, setForm] = useState<WebSpaceScheduleDraft>(() => emptyScheduleDraft(userTimezone));

    const timezoneOptions = useMemo(() => listSupportedTimezones().map((tz) => ({ id: tz, name: tz })), []);
    const presetOptions = useMemo(
        () => [
            { id: '', name: t('webSpaces.schedules.presets.pick') },
            ...SCHEDULE_PRESETS.map((preset) => ({
                id: preset.id,
                name: t(`webSpaces.schedules.presets.${preset.id}`),
            })),
        ],
        [t],
    );

    useEffect(() => {
        if (!open) return;
        if (!scheduleId) {
            setForm(emptyScheduleDraft(userTimezone));
            return;
        }
        let cancelled = false;
        setLoading(true);
        axios
            .get(`/api/user/webspaces/${uuidShort}/schedules/${scheduleId}`)
            .then(({ data }) => {
                if (cancelled) return;
                const schedule = data.data?.schedule;
                if (!schedule) throw new Error('Schedule not found');
                if (isWebSpaceScheduleLocked(schedule)) {
                    toast.error(t('webSpaces.schedules.lockedCannotChange'));
                    onOpenChange(false);
                    return;
                }
                const tasks = ((schedule.tasks || []) as ScheduleTask[]).map(
                    (task, index): WebSpaceScheduleTaskDraft => ({
                        action: task.action || 'restart',
                        payload: task.payload || '',
                        sequence_id: task.sequence_id ?? index + 1,
                        time_offset: task.time_offset ?? 0,
                        continue_on_failure: !!task.continue_on_failure,
                    }),
                );
                setForm({
                    name: schedule.name || '',
                    cron_minute: schedule.cron_minute || '*',
                    cron_hour: schedule.cron_hour || '*',
                    cron_day_of_month: schedule.cron_day_of_month || '*',
                    cron_month: schedule.cron_month || '*',
                    cron_day_of_week: schedule.cron_day_of_week || '*',
                    timezone: schedule.timezone || 'UTC',
                    is_active: !!schedule.is_active,
                    tasks: tasks.length > 0 ? tasks : [emptyScheduleTask(1)],
                });
            })
            .catch((err) => {
                if (cancelled) return;
                toast.error(getApiErrorMessage(err, t, 'serverSchedules.loadFailed'));
                onOpenChange(false);
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
        // Load once per opening; a late time zone preference must not reset the form.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, scheduleId, uuidShort]);

    const applyPreset = (presetId: string) => {
        const preset = SCHEDULE_PRESETS.find((p) => p.id === presetId);
        if (preset) setForm(preset.apply(form.timezone || userTimezone));
    };

    const handleSubmit = async () => {
        if (!form.name.trim()) {
            toast.error(t('serverSchedules.nameRequired'));
            return;
        }
        for (const task of form.tasks) {
            if (needsCommandPayload(String(task.action)) && !task.payload.trim()) {
                toast.error(t('webSpaces.schedules.commandRequired'));
                return;
            }
        }
        const body = {
            name: form.name.trim(),
            cron_minute: form.cron_minute,
            cron_hour: form.cron_hour,
            cron_day_of_month: form.cron_day_of_month,
            cron_month: form.cron_month,
            cron_day_of_week: form.cron_day_of_week,
            timezone: form.timezone,
            is_active: form.is_active ? 1 : 0,
            tasks: form.tasks.map((task, index) => ({
                action: task.action,
                payload: task.payload ?? '',
                sequence_id: index + 1,
                time_offset: task.time_offset ?? 0,
                continue_on_failure: !!task.continue_on_failure,
            })),
        };
        setSaving(true);
        try {
            if (isEdit) {
                await axios.put(`/api/user/webspaces/${uuidShort}/schedules/${scheduleId}`, body);
            } else {
                await axios.post(`/api/user/webspaces/${uuidShort}/schedules`, body);
            }
            toast.success(t(isEdit ? 'serverSchedules.updateSuccess' : 'serverSchedules.createSuccess'));
            onOpenChange(false);
            onSaved();
        } catch (err) {
            toast.error(
                getApiErrorMessage(err, t, isEdit ? 'serverSchedules.updateFailed' : 'serverSchedules.createFailed'),
            );
        } finally {
            setSaving(false);
        }
    };

    const disabled = saving || loading;

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={Calendar}
            size='xl'
            title={t(isEdit ? 'serverSchedules.editSchedule' : 'serverSchedules.createSchedule')}
            description={t(isEdit ? 'webSpaces.schedules.editDescription' : 'webSpaces.schedules.createDescription')}
            submitLabel={t(isEdit ? 'serverSchedules.update' : 'serverSchedules.create')}
            onSubmit={handleSubmit}
            submitting={saving}
            submitDisabled={loading}
        >
            {loading ? (
                <div className='text-muted-foreground flex items-center gap-2 py-8 text-sm'>
                    <Loader2 className='h-4 w-4 animate-spin' />
                    {t('common.loading')}
                </div>
            ) : (
                <>
                    {!isEdit && (
                        <FormField
                            label={t('webSpaces.schedules.presets.label')}
                            hint={t('webSpaces.schedules.presets.help')}
                        >
                            <HeadlessSelect
                                value=''
                                onChange={(val) => applyPreset(String(val))}
                                options={presetOptions}
                                disabled={disabled}
                                buttonClassName='h-10 rounded-lg text-sm'
                            />
                        </FormField>
                    )}
                    <FormField label={t('serverSchedules.name')} required htmlFor='ws-schedule-name'>
                        <Input
                            id='ws-schedule-name'
                            autoFocus
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            placeholder={t('serverSchedules.namePlaceholder')}
                            disabled={disabled}
                        />
                    </FormField>
                    <CronEditor
                        value={{
                            cron_minute: form.cron_minute,
                            cron_hour: form.cron_hour,
                            cron_day_of_month: form.cron_day_of_month,
                            cron_month: form.cron_month,
                            cron_day_of_week: form.cron_day_of_week,
                        }}
                        onChange={(cron) => setForm({ ...form, ...cron })}
                        labels={{
                            minute: t('serverSchedules.minute'),
                            hour: t('serverSchedules.hour'),
                            dayOfMonth: t('serverSchedules.dayOfMonth'),
                            month: t('serverSchedules.month'),
                            dayOfWeek: t('serverSchedules.dayOfWeek'),
                            help: t('serverSchedules.cronHelp'),
                        }}
                    />
                    <FormField label={t('serverSchedules.timezone')}>
                        <HeadlessSelect
                            value={form.timezone}
                            onChange={(val) => setForm({ ...form, timezone: String(val) })}
                            options={timezoneOptions}
                            disabled={disabled}
                            buttonClassName='h-10 rounded-lg text-sm'
                        />
                    </FormField>
                    <WebSpaceScheduleTasksEditor
                        tasks={form.tasks}
                        onChange={(tasks) => setForm({ ...form, tasks })}
                        disabled={disabled}
                    />
                    <div className='flex items-center justify-between gap-4'>
                        <label htmlFor='ws-schedule-enabled' className='cursor-pointer text-sm font-medium'>
                            {t('serverSchedules.scheduleEnabled')}
                        </label>
                        <Switch
                            id='ws-schedule-enabled'
                            checked={form.is_active}
                            onCheckedChange={(checked) => setForm({ ...form, is_active: checked })}
                            disabled={disabled}
                        />
                    </div>
                </>
            )}
        </FormDialog>
    );
}
