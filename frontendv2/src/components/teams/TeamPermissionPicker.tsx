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

import { Check, Lock } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';
import { permissionDescription, permissionGroupName, permissionName } from '@/lib/teams';

/**
 * Grouped permission checklist for team roles and custom member permissions.
 * Nodes the current member cannot grant are shown locked (kept if already selected).
 */
export function TeamPermissionPicker({
    groups,
    selected,
    grantable,
    onChange,
}: {
    groups: Record<string, { permissions: string[] }>;
    selected: string[];
    grantable: string[];
    onChange: (next: string[]) => void;
}) {
    const { t } = useTranslation();

    const toggle = (permission: string) => {
        if (!grantable.includes(permission)) return;
        onChange(selected.includes(permission) ? selected.filter((p) => p !== permission) : [...selected, permission]);
    };

    const toggleGroup = (permissions: string[]) => {
        const allowed = permissions.filter((p) => grantable.includes(p));
        const allOn = allowed.every((p) => selected.includes(p));
        onChange(allOn ? selected.filter((p) => !allowed.includes(p)) : Array.from(new Set([...selected, ...allowed])));
    };

    return (
        <div className='custom-scrollbar max-h-[45vh] space-y-4 overflow-y-auto pr-1'>
            {Object.entries(groups).map(([group, data]) => {
                const allowed = data.permissions.filter((p) => grantable.includes(p));
                const allOn = allowed.length > 0 && allowed.every((p) => selected.includes(p));
                return (
                    <div key={group} className='space-y-2'>
                        <div className='flex items-center justify-between gap-2'>
                            <h4 className='text-sm font-semibold'>{permissionGroupName(t, group)}</h4>
                            {allowed.length > 0 && (
                                <button
                                    type='button'
                                    className='text-primary text-xs font-medium hover:underline'
                                    onClick={() => toggleGroup(data.permissions)}
                                >
                                    {allOn ? t('serverSubusers.deselectAll') : t('serverSubusers.selectAll')}
                                </button>
                            )}
                        </div>
                        <div className='grid gap-2 sm:grid-cols-2 lg:grid-cols-3'>
                            {data.permissions.map((permission) => {
                                const on = selected.includes(permission);
                                const locked = !grantable.includes(permission);
                                return (
                                    <button
                                        key={permission}
                                        type='button'
                                        role='checkbox'
                                        aria-checked={on}
                                        aria-disabled={locked}
                                        data-permission={permission}
                                        onClick={() => toggle(permission)}
                                        title={
                                            locked ? t('teams.permissionLocked') : permissionDescription(t, permission)
                                        }
                                        className={cn(
                                            'flex items-start gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors',
                                            on ? 'border-primary/30 bg-primary/5' : 'border-border/60 bg-muted/10',
                                            locked ? 'cursor-not-allowed opacity-60' : 'hover:border-primary/30',
                                        )}
                                    >
                                        <span
                                            className={cn(
                                                'mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded border',
                                                on
                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                    : 'border-border',
                                            )}
                                        >
                                            {on && <Check className='h-3 w-3' />}
                                        </span>
                                        <span className='min-w-0'>
                                            <span className='flex items-center gap-1 text-xs font-semibold'>
                                                {permissionName(t, permission)}
                                                {locked && <Lock className='text-muted-foreground h-3 w-3' />}
                                            </span>
                                            <span className='text-muted-foreground block font-mono text-xs'>
                                                {permission}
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
