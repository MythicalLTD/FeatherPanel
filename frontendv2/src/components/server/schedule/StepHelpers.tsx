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
import { toast } from 'sonner';
import { testRegex } from './schedule-steps';
import { Input } from '@/components/featherui/Input';
import { cn } from '@/lib/utils';

/** Clickable {{variable}} chips; clicking copies the placeholder. */
export function VariableHints({ variables, className }: { variables: string[]; className?: string }) {
    const { t } = useTranslation();
    if (variables.length === 0) return null;
    const copy = async (name: string) => {
        const placeholder = '{{' + name + '}}';
        try {
            await navigator.clipboard.writeText(placeholder);
            toast.success(t('serverTasks.steps.variables.copied', { name: placeholder }));
        } catch {
            toast.error(t('serverTasks.steps.variables.copyFailed'));
        }
    };
    return (
        <div className={cn('space-y-1.5', className)} data-testid='variable-hints'>
            <p className='text-muted-foreground text-[10px] font-bold tracking-widest uppercase'>
                {t('serverTasks.steps.variables.available')}
            </p>
            <div className='flex flex-wrap gap-1.5'>
                {variables.map((name) => (
                    <button
                        key={name}
                        type='button'
                        onClick={() => void copy(name)}
                        className='border-border/60 bg-muted/40 text-muted-foreground hover:text-foreground hover:bg-muted rounded-md border px-2 py-0.5 font-mono text-[11px] transition-colors'
                    >
                        {'{{' + name + '}}'}
                    </button>
                ))}
            </div>
        </div>
    );
}

/** Try a pattern against sample text and show the captures. */
export function RegexTester({ pattern, caseInsensitive }: { pattern: string; caseInsensitive?: boolean }) {
    const { t } = useTranslation();
    const [sample, setSample] = React.useState('');
    const result = React.useMemo(
        () => testRegex(pattern, sample, !!caseInsensitive),
        [pattern, sample, caseInsensitive],
    );

    return (
        <div className='border-border/60 bg-muted/20 space-y-2 rounded-xl border p-3' data-testid='regex-tester'>
            <p className='text-muted-foreground text-[10px] font-bold tracking-widest uppercase'>
                {t('serverTasks.steps.regex.tester')}
            </p>
            <Input
                value={sample}
                onChange={(e) => setSample(e.target.value)}
                placeholder={t('serverTasks.steps.regex.samplePlaceholder')}
                className='font-mono'
                aria-label={t('serverTasks.steps.regex.sample')}
            />
            {pattern !== '' && result.error !== null ? (
                <p className='text-xs text-amber-600 dark:text-amber-400'>
                    {t('serverTasks.steps.regex.browserError', { error: result.error })}
                </p>
            ) : sample === '' || pattern === '' ? (
                <p className='text-muted-foreground text-xs'>{t('serverTasks.steps.regex.hint')}</p>
            ) : result.matched ? (
                <div className='space-y-1'>
                    <p className='text-xs font-medium text-emerald-600 dark:text-emerald-400'>
                        {t('serverTasks.steps.regex.matched')}
                    </p>
                    <div className='flex flex-wrap gap-1.5'>
                        {result.groups.map((g) => (
                            <span
                                key={g.name}
                                className='border-border/60 bg-background rounded-md border px-2 py-0.5 font-mono text-[11px]'
                            >
                                {'{{' + g.name + '}}'} = {g.value}
                            </span>
                        ))}
                    </div>
                </div>
            ) : (
                <p className='text-xs text-red-600 dark:text-red-400'>{t('serverTasks.steps.regex.noMatch')}</p>
            )}
        </div>
    );
}
