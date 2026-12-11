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
import { Plus, Trash2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';
import {
    CONDITION_SUBJECTS,
    MAX_CONDITION_RULES,
    SERVER_STATES,
    defaultRule,
    operatorNeedsValue,
    operatorsFor,
    type ConditionGroup,
    type ConditionOperator,
    type ConditionRule,
    type ConditionSubject,
} from './schedule-steps';

interface ConditionGroupEditorProps {
    value: ConditionGroup;
    onChange: (value: ConditionGroup) => void;
    /** Step conditions can test variables; schedule run conditions only see the server. */
    allowVariables: boolean;
    disabled?: boolean;
    /** Variable names offered as suggestions. */
    variables?: string[];
}

export function ConditionGroupEditor({
    value,
    onChange,
    allowVariables,
    disabled,
    variables = [],
}: ConditionGroupEditorProps) {
    const { t } = useTranslation();
    const listId = React.useId();
    const subjects = CONDITION_SUBJECTS.filter((s) => allowVariables || s !== 'variable');

    const updateRule = (index: number, patch: Partial<ConditionRule>) => {
        const rules = value.rules.map((r, i) => (i === index ? { ...r, ...patch } : r));
        onChange({ ...value, rules });
    };

    const changeSubject = (index: number, subject: ConditionSubject) => {
        const rules = value.rules.map((r, i) => (i === index ? defaultRule(subject) : r));
        onChange({ ...value, rules });
    };

    const changeOperator = (index: number, operator: ConditionOperator) => {
        updateRule(index, { operator, ...(operatorNeedsValue(operator) ? {} : { value: '' }) });
    };

    return (
        <div className='space-y-3' data-testid='condition-editor'>
            <div className='flex flex-wrap items-center gap-2 text-sm'>
                <span className='text-muted-foreground'>{t('serverTasks.steps.conditions.matchPrefix')}</span>
                <div className='w-44'>
                    <HeadlessSelect
                        value={value.match}
                        onChange={(v) => onChange({ ...value, match: v === 'any' ? 'any' : 'all' })}
                        options={[
                            { id: 'all', name: t('serverTasks.steps.conditions.matchAll') },
                            { id: 'any', name: t('serverTasks.steps.conditions.matchAny') },
                        ]}
                        disabled={disabled}
                    />
                </div>
                <span className='text-muted-foreground'>{t('serverTasks.steps.conditions.matchSuffix')}</span>
            </div>

            {variables.length > 0 && (
                <datalist id={listId}>
                    {variables.map((v) => (
                        <option key={v} value={v} />
                    ))}
                </datalist>
            )}

            <div className='space-y-2'>
                {value.rules.map((rule, index) => {
                    const ops = operatorsFor(rule.subject);
                    return (
                        <div
                            key={index}
                            className='border-border/60 bg-muted/20 flex flex-col gap-2 rounded-xl border p-3 lg:flex-row lg:items-center'
                            data-testid='condition-rule'
                        >
                            <span
                                className={cn(
                                    'text-muted-foreground w-12 shrink-0 text-[10px] font-bold tracking-widest uppercase',
                                    index === 0 && 'opacity-0',
                                )}
                            >
                                {value.match === 'any' ? t('serverTasks.steps.or') : t('serverTasks.steps.and')}
                            </span>
                            <div className='w-full lg:w-44'>
                                <HeadlessSelect
                                    value={rule.subject}
                                    onChange={(v) => changeSubject(index, String(v) as ConditionSubject)}
                                    options={subjects.map((s) => ({
                                        id: s,
                                        name: t(`serverTasks.steps.subjects.${s}`),
                                    }))}
                                    disabled={disabled}
                                />
                            </div>
                            {rule.subject === 'variable' && (
                                <Input
                                    value={rule.variable ?? ''}
                                    onChange={(e) => updateRule(index, { variable: e.target.value.trim() })}
                                    placeholder={t('serverTasks.steps.conditions.variablePlaceholder')}
                                    list={variables.length > 0 ? listId : undefined}
                                    className='font-mono lg:w-44'
                                    disabled={disabled}
                                    aria-label={t('serverTasks.steps.conditions.variable')}
                                />
                            )}
                            <div className='w-full lg:w-48'>
                                <HeadlessSelect
                                    value={rule.operator}
                                    onChange={(v) => changeOperator(index, String(v) as ConditionOperator)}
                                    options={ops.map((o) => ({ id: o, name: t(`serverTasks.steps.operators.${o}`) }))}
                                    disabled={disabled}
                                />
                            </div>
                            {operatorNeedsValue(rule.operator) &&
                                (rule.subject === 'state' ? (
                                    <div className='w-full lg:w-44'>
                                        <HeadlessSelect
                                            value={rule.value}
                                            onChange={(v) => updateRule(index, { value: String(v) })}
                                            options={SERVER_STATES.map((s) => ({
                                                id: s,
                                                name: t(`serverTasks.steps.states.${s}`),
                                            }))}
                                            disabled={disabled}
                                        />
                                    </div>
                                ) : (
                                    <Input
                                        value={rule.value}
                                        onChange={(e) => updateRule(index, { value: e.target.value })}
                                        placeholder={
                                            rule.subject === 'variable'
                                                ? rule.operator === 'matches' || rule.operator === 'not_matches'
                                                    ? t('serverTasks.steps.conditions.regexPlaceholder')
                                                    : t('serverTasks.steps.conditions.valuePlaceholder')
                                                : t('serverTasks.steps.conditions.percentPlaceholder')
                                        }
                                        type={rule.subject === 'variable' ? 'text' : 'number'}
                                        min={rule.subject === 'variable' ? undefined : 0}
                                        className='flex-1 font-mono'
                                        disabled={disabled}
                                        aria-label={t('serverTasks.steps.conditions.value')}
                                    />
                                ))}
                            {rule.subject === 'variable' && (
                                <label className='text-muted-foreground flex shrink-0 items-center gap-2 text-xs'>
                                    <Checkbox
                                        checked={!!rule.case_insensitive}
                                        onCheckedChange={(c) => updateRule(index, { case_insensitive: c || undefined })}
                                        disabled={disabled}
                                    />
                                    {t('serverTasks.steps.conditions.ignoreCase')}
                                </label>
                            )}
                            <Button
                                type='button'
                                size='sm'
                                variant='ghost'
                                className='h-8 w-8 shrink-0 p-0'
                                disabled={disabled || value.rules.length <= 1}
                                onClick={() => onChange({ ...value, rules: value.rules.filter((_, i) => i !== index) })}
                                aria-label={t('serverTasks.steps.conditions.removeRule')}
                            >
                                <Trash2 className='h-3.5 w-3.5' />
                            </Button>
                        </div>
                    );
                })}
            </div>

            <Button
                type='button'
                size='sm'
                variant='glass'
                disabled={disabled || value.rules.length >= MAX_CONDITION_RULES}
                onClick={() =>
                    onChange({
                        ...value,
                        rules: [...value.rules, defaultRule(allowVariables ? 'variable' : 'cpu_percent')],
                    })
                }
            >
                <Plus className='mr-1.5 h-3.5 w-3.5' />
                {t('serverTasks.steps.conditions.addRule')}
            </Button>
        </div>
    );
}
