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
import { useTranslation } from '@/contexts/TranslationContext';
import { CheckboxField } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';
import { ConditionGroupEditor } from './ConditionGroupEditor';
import { CRON_PRESETS, emptyConditionGroup, type ConditionGroup, type CronPreset } from './schedule-steps';

interface CronValues {
    cron_minute: string;
    cron_hour: string;
    cron_day_of_month: string;
    cron_month: string;
    cron_day_of_week: string;
}

function matches(preset: CronPreset, v: CronValues): boolean {
    return (
        preset.minute === v.cron_minute.trim() &&
        preset.hour === v.cron_hour.trim() &&
        preset.dayOfMonth === v.cron_day_of_month.trim() &&
        preset.month === v.cron_month.trim() &&
        preset.dayOfWeek === v.cron_day_of_week.trim()
    );
}

/** Quick cron presets, including weekly ones. */
export function CronPresetButtons({
    values,
    onApply,
    disabled,
}: {
    values: CronValues;
    onApply: (values: CronValues) => void;
    disabled?: boolean;
}) {
    const { t } = useTranslation();
    return (
        <div className='space-y-2' data-testid='cron-presets'>
            <p className='text-muted-foreground ml-1 text-[9px] font-black tracking-[0.2em] uppercase'>
                {t('serverSchedules.presets.title')}
            </p>
            <div className='flex flex-wrap gap-2'>
                {CRON_PRESETS.map((preset) => {
                    const active = matches(preset, values);
                    return (
                        <button
                            key={preset.id}
                            type='button'
                            disabled={disabled}
                            data-preset={preset.id}
                            onClick={() =>
                                onApply({
                                    cron_minute: preset.minute,
                                    cron_hour: preset.hour,
                                    cron_day_of_month: preset.dayOfMonth,
                                    cron_month: preset.month,
                                    cron_day_of_week: preset.dayOfWeek,
                                })
                            }
                            className={cn(
                                'rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors disabled:opacity-50',
                                active
                                    ? 'border-primary/60 bg-primary/10 text-primary'
                                    : 'border-border/60 bg-muted/20 text-muted-foreground hover:bg-muted/50 hover:text-foreground',
                            )}
                        >
                            {t(`serverSchedules.presets.${preset.id}`)}
                        </button>
                    );
                })}
            </div>
            <p className='text-muted-foreground ml-1 text-xs'>{t('serverSchedules.presets.dayOfWeekHelp')}</p>
        </div>
    );
}

/** Optional run conditions on server state and CPU / memory / disk usage. */
export function ScheduleRunConditionsField({
    value,
    onChange,
    disabled,
}: {
    value: ConditionGroup | null;
    onChange: (value: ConditionGroup | null) => void;
    disabled?: boolean;
}) {
    const { t } = useTranslation();
    return (
        <div className='space-y-4' data-testid='schedule-conditions'>
            <CheckboxField
                checked={value !== null}
                onCheckedChange={(checked) => onChange(checked ? emptyConditionGroup('cpu_percent') : null)}
                label={t('serverSchedules.conditions.enable')}
                description={t('serverSchedules.conditions.help')}
                disabled={disabled}
            />
            {value !== null && (
                <ConditionGroupEditor value={value} onChange={onChange} allowVariables={false} disabled={disabled} />
            )}
        </div>
    );
}
