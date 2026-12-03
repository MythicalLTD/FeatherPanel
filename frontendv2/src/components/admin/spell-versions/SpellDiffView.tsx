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

import { useState } from 'react';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Badge } from '@/components/ui/badge';
import { LineDiff } from './LineDiff';
import { spellFieldLabel, variableFieldLabel } from './labels';
import type { SpellDiff } from './types';

const LONG_FIELDS = new Set([
    'startup',
    'script_install',
    'config_files',
    'config_startup',
    'config_logs',
    'description',
]);

function short(value: unknown): string {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'boolean') return value ? 'true' : 'false';
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}

export function SpellDiffView({
    diff,
    beforeLabel,
    afterLabel,
}: {
    diff: SpellDiff;
    beforeLabel?: string;
    afterLabel?: string;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState<Record<string, boolean>>({});
    const { fields, variables } = diff;
    const empty =
        fields.length === 0 &&
        variables.added.length === 0 &&
        variables.removed.length === 0 &&
        variables.changed.length === 0;

    if (empty) {
        return (
            <p className='text-muted-foreground border-border/70 rounded-md border px-4 py-3 text-sm'>
                {t('admin.spells.versions.diff.no_changes')}
            </p>
        );
    }

    return (
        <div className='space-y-4'>
            {(beforeLabel || afterLabel) && (
                <p className='text-muted-foreground text-xs'>
                    {t('admin.spells.versions.diff.compare', { before: beforeLabel ?? '', after: afterLabel ?? '' })}
                </p>
            )}
            {fields.length > 0 && (
                <div className='space-y-2'>
                    <h4 className='text-sm font-medium'>{t('admin.spells.versions.diff.fields')}</h4>
                    <div className='divide-border/70 border-border/70 divide-y rounded-md border'>
                        {fields.map((field) => {
                            const isOpen = open[field.field] ?? LONG_FIELDS.has(field.field);
                            return (
                                <div key={field.field} className='p-3'>
                                    <button
                                        type='button'
                                        className='flex w-full items-center gap-2 text-left text-sm'
                                        onClick={() => setOpen((prev) => ({ ...prev, [field.field]: !isOpen }))}
                                    >
                                        {isOpen ? (
                                            <ChevronDown className='h-4 w-4' />
                                        ) : (
                                            <ChevronRight className='h-4 w-4' />
                                        )}
                                        <span className='font-medium'>{spellFieldLabel(t, field.field)}</span>
                                    </button>
                                    {isOpen && (
                                        <div className='mt-2'>
                                            <LineDiff
                                                before={field.before}
                                                after={field.after}
                                                emptyLabel={t('admin.spells.versions.diff.empty')}
                                            />
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}

            {(variables.added.length > 0 || variables.removed.length > 0 || variables.changed.length > 0) && (
                <div className='space-y-2'>
                    <h4 className='text-sm font-medium'>{t('admin.spells.versions.diff.variables')}</h4>
                    <div className='divide-border/70 border-border/70 divide-y rounded-md border'>
                        {variables.added.map((variable) => (
                            <div
                                key={'a-' + variable.env_variable}
                                className='flex flex-wrap items-center gap-2 p-3 text-sm'
                            >
                                <Badge
                                    variant='outline'
                                    className='border-emerald-500/30 text-emerald-700 dark:text-emerald-300'
                                >
                                    {t('admin.spells.versions.diff.added')}
                                </Badge>
                                <code className='font-mono text-xs'>{variable.env_variable}</code>
                                <span className='text-muted-foreground text-xs'>
                                    {t('admin.spells.versions.diff.default', { value: short(variable.default_value) })}
                                </span>
                                {variable.rules && (
                                    <span className='text-muted-foreground text-xs'>
                                        {t('admin.spells.versions.diff.rules', { rules: variable.rules })}
                                    </span>
                                )}
                            </div>
                        ))}
                        {variables.removed.map((variable) => (
                            <div
                                key={'r-' + variable.env_variable}
                                className='flex flex-wrap items-center gap-2 p-3 text-sm'
                            >
                                <Badge variant='outline' className='border-red-500/30 text-red-700 dark:text-red-300'>
                                    {t('admin.spells.versions.diff.removed')}
                                </Badge>
                                <code className='font-mono text-xs'>{variable.env_variable}</code>
                            </div>
                        ))}
                        {variables.changed.map((variable) => (
                            <div key={'c-' + variable.env_variable} className='space-y-2 p-3 text-sm'>
                                <div className='flex flex-wrap items-center gap-2'>
                                    <Badge
                                        variant='outline'
                                        className='border-amber-500/30 text-amber-700 dark:text-amber-300'
                                    >
                                        {t('admin.spells.versions.diff.changed')}
                                    </Badge>
                                    <code className='font-mono text-xs'>{variable.env_variable}</code>
                                </div>
                                {Object.entries(variable.changes).map(([field, change]) =>
                                    field === 'description' ? (
                                        <LineDiff
                                            key={field}
                                            before={change.before}
                                            after={change.after}
                                            emptyLabel={t('admin.spells.versions.diff.empty')}
                                        />
                                    ) : (
                                        <div
                                            key={field}
                                            className='text-muted-foreground ml-1 flex flex-wrap gap-1 text-xs'
                                        >
                                            <span className='text-foreground'>{variableFieldLabel(t, field)}:</span>
                                            <span className='line-through'>{short(change.before)}</span>
                                            <span>→</span>
                                            <span className='text-foreground'>{short(change.after)}</span>
                                        </div>
                                    ),
                                )}
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}
