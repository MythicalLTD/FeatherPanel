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

import { Layers, Settings2 } from 'lucide-react';
import { cn } from '@/lib/utils';
import type { ServerGroup } from '@/lib/server-groups';

interface ServerGroupsBarProps {
    groups: ServerGroup[];
    activeGroupId: number | null;
    onSelect: (groupId: number | null) => void;
    onManage: () => void;
    t: (key: string, params?: Record<string, string>) => string;
}

/** Filter chips for the dashboard server list, one per server group. */
export function ServerGroupsBar({ groups, activeGroupId, onSelect, onManage, t }: ServerGroupsBarProps) {
    const chip = (active: boolean) =>
        cn(
            'focus-visible:ring-ring/60 inline-flex min-h-8 shrink-0 items-center gap-2 rounded-md border px-2.5 py-1 text-[13px] font-medium transition-colors outline-none focus-visible:ring-2',
            active
                ? 'border-primary/40 bg-primary/10 text-primary'
                : 'border-border text-muted-foreground hover:text-foreground hover:bg-muted bg-transparent',
        );

    // With no groups yet the page shows a single "Groups" button instead of an empty bar.
    if (groups.length === 0) return null;

    return (
        <div className='flex items-center gap-2' data-testid='server-groups-bar'>
            <div className='flex min-w-0 flex-1 flex-wrap items-center gap-2'>
                <span className='text-muted-foreground hidden shrink-0 items-center gap-1.5 px-1 text-xs font-medium sm:inline-flex'>
                    <Layers className='h-3.5 w-3.5' />
                    {t('servers.groups.label')}
                </span>
                <button
                    type='button'
                    className={chip(activeGroupId === null)}
                    aria-pressed={activeGroupId === null}
                    onClick={() => onSelect(null)}
                >
                    {t('servers.groups.all')}
                </button>
                {groups.map((group) => (
                    <button
                        key={group.id}
                        type='button'
                        className={chip(activeGroupId === group.id)}
                        aria-pressed={activeGroupId === group.id}
                        onClick={() => onSelect(activeGroupId === group.id ? null : group.id)}
                        data-testid={`server-group-chip-${group.id}`}
                    >
                        <span
                            className='border-border h-2.5 w-2.5 shrink-0 rounded-full border'
                            style={{ backgroundColor: group.color ?? 'transparent' }}
                            aria-hidden
                        />
                        <span className='max-w-[12rem] truncate'>{group.name}</span>
                        <span className='bg-muted text-muted-foreground rounded-md px-1.5 text-xs tabular-nums'>
                            {group.server_uuids.length}
                        </span>
                    </button>
                ))}
            </div>
            <button
                type='button'
                onClick={onManage}
                className='text-muted-foreground hover:text-foreground hover:bg-muted focus-visible:ring-ring/60 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md transition-colors outline-none focus-visible:ring-2'
                data-testid='server-groups-manage'
                title={t('servers.groups.manage')}
                aria-label={t('servers.groups.manage')}
            >
                <Settings2 className='h-4 w-4' />
            </button>
        </div>
    );
}
