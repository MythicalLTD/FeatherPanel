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
import { cn } from '@/lib/utils';
import { STEP_CATEGORIES, STEP_DEFINITIONS } from './schedule-steps';

interface StepActionPickerProps {
    value: string;
    onChange: (action: string) => void;
    /** Actions that may be offered (the page removes the ones the user cannot use). */
    available: string[];
    disabled?: boolean;
}

/** Categorized grid of step types. */
export function StepActionPicker({ value, onChange, available, disabled }: StepActionPickerProps) {
    const { t } = useTranslation();
    const normalized = value === 'database_backup' ? 'backup' : value;

    return (
        <div className='space-y-5' role='radiogroup' aria-label={t('serverTasks.action')} data-testid='step-picker'>
            {STEP_CATEGORIES.map((category) => {
                const items = STEP_DEFINITIONS.filter((d) => d.category === category && available.includes(d.action));
                if (items.length === 0) return null;
                return (
                    <div key={category} className='space-y-2'>
                        <p className='text-muted-foreground ml-1 text-[10px] font-black tracking-[0.2em] uppercase'>
                            {t(`serverTasks.steps.categories.${category}`)}
                        </p>
                        <div className='grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3'>
                            {items.map((item) => {
                                const Icon = item.icon;
                                const selected = normalized === item.action;
                                return (
                                    <button
                                        key={item.action}
                                        type='button'
                                        role='radio'
                                        aria-checked={selected}
                                        disabled={disabled}
                                        data-action={item.action}
                                        onClick={() => onChange(item.action)}
                                        className={cn(
                                            'flex items-start gap-3 rounded-xl border p-3 text-left transition-colors disabled:cursor-not-allowed disabled:opacity-50',
                                            selected
                                                ? 'border-primary/60 bg-primary/10'
                                                : 'border-border/60 bg-muted/20 hover:bg-muted/50 hover:border-border',
                                        )}
                                    >
                                        <span
                                            className={cn(
                                                'flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border',
                                                selected
                                                    ? 'border-primary/30 bg-primary/15 text-primary'
                                                    : 'border-border/60 bg-background text-muted-foreground',
                                            )}
                                        >
                                            <Icon className='h-4 w-4' />
                                        </span>
                                        <span className='min-w-0'>
                                            <span className='text-foreground block text-sm font-semibold'>
                                                {t(`serverTasks.steps.actions.${item.action}.name`)}
                                            </span>
                                            <span className='text-muted-foreground block text-xs leading-snug'>
                                                {t(`serverTasks.steps.actions.${item.action}.description`)}
                                            </span>
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
