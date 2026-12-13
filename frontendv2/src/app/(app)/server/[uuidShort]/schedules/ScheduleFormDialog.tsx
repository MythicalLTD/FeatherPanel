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
import { Calendar, ExternalLink, Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { useUserTimezone } from '@/contexts/PreferencesContext';
import { FormDialog, FormField } from '@/components/featherui/FormDialog';
import { Input } from '@/components/featherui/Input';
import { Switch } from '@/components/ui/switch';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { listSupportedTimezones } from '@/lib/dateUtils';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { CronPresetButtons, ScheduleRunConditionsField } from '@/components/server/schedule/ScheduleFormExtras';
import {
    parseConditionGroup,
    validateConditionGroup,
    type ConditionGroup,
} from '@/components/server/schedule/schedule-steps';
import type { Schedule, ScheduleCreateRequest } from '@/types/server';

interface ScheduleFormDialogProps {
    uuidShort: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Set to edit that schedule; leave out to create a new one. */
    scheduleId?: string | null;
    onSaved: () => void;
}

const CRON_FIELDS = [
    { key: 'cron_minute', label: 'serverSchedules.minute', placeholder: '*/5' },
    { key: 'cron_hour', label: 'serverSchedules.hour', placeholder: '*' },
    { key: 'cron_day_of_month', label: 'serverSchedules.dayOfMonth', placeholder: '*' },
    { key: 'cron_month', label: 'serverSchedules.month', placeholder: '*' },
    { key: 'cron_day_of_week', label: 'serverSchedules.dayOfWeek', placeholder: '*' },
] as const;

function emptyForm(timezone: string): ScheduleCreateRequest {
    return {
        name: '',
        cron_minute: '*/5',
        cron_hour: '*',
        cron_day_of_month: '*',
        cron_month: '*',
        cron_day_of_week: '*',
        timezone,
        only_when_online: 0,
        is_active: 1,
        conditions: null,
    };
}

/** Create or edit a schedule on top of the list (both were full pages). */
export function ScheduleFormDialog({ uuidShort, open, onOpenChange, scheduleId, onSaved }: ScheduleFormDialogProps) {
    const { t } = useTranslation();
    const userTimezone = useUserTimezone() || 'UTC';
    const isEdit = Boolean(scheduleId);
    const widgetPage = isEdit ? 'server-schedules-edit' : 'server-schedules-new';
    const { getWidgets, fetchWidgets } = usePluginWidgets(widgetPage);
    const [form, setForm] = React.useState<ScheduleCreateRequest>(() => emptyForm(userTimezone));
    const [loading, setLoading] = React.useState(false);
    const [saving, setSaving] = React.useState(false);
    const timezoneOptions = React.useMemo(() => listSupportedTimezones().map((tz) => ({ id: tz, name: tz })), []);

    React.useEffect(() => {
        if (!open) return;
        fetchWidgets();
        if (!scheduleId) {
            setForm(emptyForm(userTimezone));
            return;
        }
        let cancelled = false;
        setLoading(true);
        axios
            .get<{ success: boolean; data: Schedule }>(`/api/user/servers/${uuidShort}/schedules/${scheduleId}`)
            .then(({ data }) => {
                if (cancelled || !data?.success || !data.data) return;
                const s = data.data;
                setForm({
                    name: s.name,
                    cron_minute: s.cron_minute,
                    cron_hour: s.cron_hour,
                    cron_day_of_month: s.cron_day_of_month,
                    cron_month: s.cron_month,
                    cron_day_of_week: s.cron_day_of_week,
                    timezone: s.timezone || 'UTC',
                    only_when_online: s.only_when_online,
                    is_active: s.is_active,
                    conditions: parseConditionGroup(s.conditions ?? null),
                });
            })
            .catch((error) => {
                if (cancelled) return;
                toast.error(getApiErrorMessage(error, t, 'serverSchedules.loadFailed'));
                onOpenChange(false);
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
        // userTimezone only seeds a new form; a late preference must not reset what was typed.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, scheduleId, uuidShort]);

    const handleSubmit = async () => {
        if (!form.name.trim()) {
            toast.error(t('serverSchedules.nameRequired'));
            return;
        }
        if (form.conditions) {
            const conditionError = validateConditionGroup(form.conditions as ConditionGroup, false);
            if (conditionError) {
                toast.error(t(conditionError));
                return;
            }
        }
        const failedKey = isEdit ? 'serverSchedules.updateFailed' : 'serverSchedules.createFailed';
        setSaving(true);
        try {
            const { data } = isEdit
                ? await axios.put(`/api/user/servers/${uuidShort}/schedules/${scheduleId}`, form)
                : await axios.post(`/api/user/servers/${uuidShort}/schedules`, form);
            if (data?.success) {
                toast.success(t(isEdit ? 'serverSchedules.updateSuccess' : 'serverSchedules.createSuccess'));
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

    return (
        <FormDialog
            open={open}
            onOpenChange={onOpenChange}
            icon={Calendar}
            size='xl'
            title={t(isEdit ? 'serverSchedules.editSchedule' : 'serverSchedules.createSchedule')}
            description={t(
                isEdit ? 'serverSchedules.editScheduleDescription' : 'serverSchedules.createScheduleDescription',
            )}
            submitLabel={t(isEdit ? 'serverSchedules.update' : 'serverSchedules.create')}
            onSubmit={handleSubmit}
            submitting={saving}
            submitDisabled={loading}
        >
            <WidgetRenderer widgets={getWidgets(widgetPage, 'after-header')} />
            {loading ? (
                <div className='text-muted-foreground flex items-center gap-2 py-8 text-sm'>
                    <Loader2 className='h-4 w-4 animate-spin' />
                    {t('common.loading')}
                </div>
            ) : (
                <>
                    <FormField
                        label={t('serverSchedules.name')}
                        required
                        htmlFor='schedule-name'
                        hint={t('serverSchedules.nameHelp')}
                    >
                        <Input
                            id='schedule-name'
                            autoFocus
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            placeholder={t('serverSchedules.namePlaceholder')}
                            disabled={disabled}
                        />
                    </FormField>

                    <div className='space-y-3 rounded-lg border border-[var(--fp-surface-border)] p-3 sm:p-4'>
                        <div className='flex items-center justify-between gap-2'>
                            <span className='text-sm font-medium'>{t('serverSchedules.cronExpression')}</span>
                            <a
                                href='https://cron.help/'
                                target='_blank'
                                rel='noopener noreferrer'
                                className='text-primary flex items-center gap-1 text-xs hover:underline'
                            >
                                <ExternalLink className='h-3 w-3' />
                                {t('serverSchedules.cronHelper')}
                            </a>
                        </div>
                        <CronPresetButtons
                            values={form}
                            onApply={(values) => setForm({ ...form, ...values })}
                            disabled={disabled}
                        />
                        <div className='grid grid-cols-5 gap-2'>
                            {CRON_FIELDS.map((field) => (
                                <div key={field.key} className='min-w-0 space-y-1'>
                                    <label
                                        htmlFor={`cron-${field.key}`}
                                        className='text-muted-foreground block truncate text-xs'
                                    >
                                        {t(field.label)}
                                    </label>
                                    <Input
                                        id={`cron-${field.key}`}
                                        value={form[field.key]}
                                        onChange={(e) => setForm({ ...form, [field.key]: e.target.value })}
                                        placeholder={field.placeholder}
                                        className='h-9 px-2 text-center font-mono'
                                        disabled={disabled}
                                    />
                                </div>
                            ))}
                        </div>
                        <p className='text-muted-foreground text-xs'>{t('serverSchedules.cronHelp')}</p>
                        <FormField label={t('serverSchedules.timezone')} hint={t('serverSchedules.timezoneHelp')}>
                            <HeadlessSelect
                                value={form.timezone}
                                onChange={(val) => setForm({ ...form, timezone: String(val) })}
                                options={timezoneOptions}
                                disabled={disabled}
                                buttonClassName='h-10 rounded-lg text-sm'
                            />
                        </FormField>
                    </div>

                    <ToggleRow
                        id='schedule-enabled'
                        label={t('serverSchedules.scheduleEnabled')}
                        hint={t('serverSchedules.scheduleEnabledHelp')}
                        checked={form.is_active === 1}
                        onChange={(checked) => setForm({ ...form, is_active: checked ? 1 : 0 })}
                        disabled={disabled}
                    />
                    <ToggleRow
                        id='schedule-online'
                        label={t('serverSchedules.runOnlyOnline')}
                        hint={t('serverSchedules.onlyWhenOnlineHelp')}
                        checked={form.only_when_online === 1}
                        onChange={(checked) => setForm({ ...form, only_when_online: checked ? 1 : 0 })}
                        disabled={disabled}
                    />
                    <ScheduleRunConditionsField
                        value={(form.conditions as ConditionGroup | null | undefined) ?? null}
                        onChange={(conditions) => setForm({ ...form, conditions })}
                        disabled={disabled}
                    />
                </>
            )}
        </FormDialog>
    );
}

function ToggleRow({
    id,
    label,
    hint,
    checked,
    onChange,
    disabled,
}: {
    id: string;
    label: string;
    hint?: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
    disabled?: boolean;
}) {
    return (
        <div className='flex items-start justify-between gap-4'>
            <label htmlFor={id} className='min-w-0 cursor-pointer'>
                <span className='block text-sm font-medium'>{label}</span>
                {hint && <span className='text-muted-foreground mt-0.5 block text-xs'>{hint}</span>}
            </label>
            <Switch id={id} checked={checked} onCheckedChange={onChange} disabled={disabled} className='mt-0.5' />
        </div>
    );
}
