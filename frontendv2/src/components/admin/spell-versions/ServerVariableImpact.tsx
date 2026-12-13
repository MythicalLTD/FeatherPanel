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

import { AlertTriangle } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Badge } from '@/components/ui/badge';
import type { RemovedVariablesMode, SpellVariablePlan } from './types';

interface Props {
    plan: SpellVariablePlan;
    removedMode: RemovedVariablesMode;
    onRemovedModeChange: (mode: RemovedVariablesMode) => void;
}

export function ServerVariableImpact({ plan, removedMode, onRemovedModeChange }: Props) {
    const { t } = useTranslation();
    const servers = plan.servers;

    return (
        <div className='space-y-3'>
            <h4 className='text-sm font-medium'>
                {t('admin.spells.versions.servers.title', { count: String(servers.length) })}
            </h4>
            <div className='flex flex-wrap gap-2 text-xs'>
                <Badge variant='outline'>
                    {t('admin.spells.versions.servers.unchanged', { count: String(plan.unchanged.length) })}
                </Badge>
                <Badge variant='outline' className='border-emerald-500/30 text-emerald-700 dark:text-emerald-300'>
                    {t('admin.spells.versions.servers.new_vars', { count: String(plan.added.length) })}
                </Badge>
                <Badge variant='outline' className='border-red-500/30 text-red-700 dark:text-red-300'>
                    {t('admin.spells.versions.servers.removed_vars', { count: String(plan.removed.length) })}
                </Badge>
                {plan.rules_changed.length > 0 && (
                    <Badge variant='outline' className='border-amber-500/30 text-amber-700 dark:text-amber-300'>
                        {t('admin.spells.versions.servers.rules_changed', { list: plan.rules_changed.join(', ') })}
                    </Badge>
                )}
            </div>

            {plan.invalid_count > 0 && (
                <div className='text-foreground flex gap-2 rounded-md border border-amber-500/30 bg-amber-500/[0.04] p-3 text-sm [&_svg]:text-amber-500'>
                    <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0' />
                    <div>
                        <p className='font-medium'>
                            {t('admin.spells.versions.servers.invalid_title', { count: String(plan.invalid_count) })}
                        </p>
                        <p className='text-xs'>{t('admin.spells.versions.servers.invalid_help')}</p>
                    </div>
                </div>
            )}

            {plan.removed.length > 0 && (
                <fieldset className='border-border/70 space-y-2 rounded-md border p-3'>
                    <legend className='px-1 text-sm font-medium'>
                        {t('admin.spells.versions.servers.removed_mode', { list: plan.removed.join(', ') })}
                    </legend>
                    <label className='flex items-start gap-2 text-sm'>
                        <input
                            type='radio'
                            name='removed-mode'
                            className='mt-1'
                            checked={removedMode === 'keep'}
                            onChange={() => onRemovedModeChange('keep')}
                        />
                        <span>
                            {t('admin.spells.versions.servers.keep_label')}
                            <span className='text-muted-foreground block text-xs'>
                                {t('admin.spells.versions.servers.keep_help')}
                            </span>
                        </span>
                    </label>
                    <label className='flex items-start gap-2 text-sm'>
                        <input
                            type='radio'
                            name='removed-mode'
                            className='mt-1'
                            checked={removedMode === 'delete'}
                            onChange={() => onRemovedModeChange('delete')}
                        />
                        <span>
                            {t('admin.spells.versions.servers.delete_label')}
                            <span className='text-muted-foreground block text-xs'>
                                {t('admin.spells.versions.servers.delete_help')}
                            </span>
                        </span>
                    </label>
                </fieldset>
            )}

            {servers.length === 0 ? (
                <p className='text-muted-foreground text-sm'>{t('admin.spells.versions.servers.none')}</p>
            ) : (
                <div className='border-border/70 max-h-72 overflow-auto rounded-md border'>
                    <table className='w-full min-w-[640px] text-left text-xs'>
                        <thead className='bg-muted/40 text-muted-foreground sticky top-0'>
                            <tr>
                                <th className='px-3 py-2 font-medium'>
                                    {t('admin.spells.versions.servers.col_server')}
                                </th>
                                <th className='px-3 py-2 font-medium'>{t('admin.spells.versions.servers.col_keep')}</th>
                                <th className='px-3 py-2 font-medium'>{t('admin.spells.versions.servers.col_add')}</th>
                                <th className='px-3 py-2 font-medium'>
                                    {removedMode === 'keep'
                                        ? t('admin.spells.versions.servers.col_removed_keep')
                                        : t('admin.spells.versions.servers.col_removed_delete')}
                                </th>
                            </tr>
                        </thead>
                        <tbody className='divide-border/70 divide-y'>
                            {servers.map((server) => {
                                const invalid = new Map(server.invalid.map((item) => [item.env_variable, item]));
                                return (
                                    <tr key={server.server_id} className='align-top'>
                                        <td className='px-3 py-2 font-medium'>{server.name}</td>
                                        <td className='px-3 py-2'>
                                            {Object.keys(server.keep).length === 0 ? (
                                                <span className='text-muted-foreground'>—</span>
                                            ) : (
                                                <ul className='space-y-1'>
                                                    {Object.entries(server.keep).map(([env, value]) => {
                                                        const bad = invalid.get(env);
                                                        return (
                                                            <li key={env} className='break-all'>
                                                                <code className='font-mono'>{env}</code>=
                                                                <span className='break-all'>
                                                                    {value === '' ? '""' : value}
                                                                </span>
                                                                {bad && (
                                                                    <span className='inline-flex items-center gap-1 text-amber-700 dark:text-amber-300'>
                                                                        <AlertTriangle className='h-3 w-3' />
                                                                        {t(
                                                                            'admin.spells.versions.servers.fails_rules',
                                                                            { rules: bad.rules },
                                                                        )}
                                                                    </span>
                                                                )}
                                                            </li>
                                                        );
                                                    })}
                                                </ul>
                                            )}
                                        </td>
                                        <td className='px-3 py-2 text-emerald-700 dark:text-emerald-300'>
                                            {Object.keys(server.add).length === 0 ? (
                                                <span className='text-muted-foreground'>—</span>
                                            ) : (
                                                <ul className='space-y-1'>
                                                    {Object.entries(server.add).map(([env, value]) => (
                                                        <li key={env}>
                                                            <code className='font-mono'>{env}</code>=
                                                            <span className='break-all'>
                                                                {value === '' ? '""' : value}
                                                            </span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </td>
                                        <td className='px-3 py-2 text-red-700 dark:text-red-300'>
                                            {Object.keys(server.removed).length === 0 ? (
                                                <span className='text-muted-foreground'>—</span>
                                            ) : (
                                                <ul className='space-y-1'>
                                                    {Object.entries(server.removed).map(([env, value]) => (
                                                        <li
                                                            key={env}
                                                            className={removedMode === 'delete' ? 'line-through' : ''}
                                                        >
                                                            <code className='font-mono'>{env}</code>=
                                                            <span className='break-all'>
                                                                {value === '' ? '""' : value}
                                                            </span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            )}
        </div>
    );
}
