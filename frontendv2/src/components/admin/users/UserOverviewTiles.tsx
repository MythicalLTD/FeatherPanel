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

import type { ComponentType } from 'react';
import {
    Activity,
    Bell,
    FileKey2,
    Globe,
    KeyRound,
    Mail,
    MonitorSmartphone,
    Server as ServerIcon,
    Fingerprint,
    LifeBuoy,
    Terminal,
    Users,
} from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';
import type { UserOverview } from './types';

export type UserTabTarget = 'servers' | 'vds' | 'webspaces' | 'activities' | 'potential-alts' | 'sessions' | 'mails';

interface Tile {
    key: string;
    label: string;
    icon: ComponentType<{ className?: string }>;
    value: number;
    shared?: number;
    target?: UserTabTarget;
}

/** Extra counters shown as one muted line, only when they are not zero. */
const EXTRA_COUNTERS = [
    { key: 'app_authorizations', label: 'admin.users.edit.overview.app_authorizations' },
    { key: 'storage_destinations', label: 'admin.users.edit.overview.storage_destinations' },
    { key: 'command_snippets', label: 'admin.users.edit.overview.command_snippets' },
    { key: 'chat_conversations', label: 'admin.users.edit.overview.chat_conversations' },
    { key: 'data_exports', label: 'admin.users.edit.overview.data_exports' },
    { key: 'push_subscriptions', label: 'admin.users.edit.overview.push_subscriptions' },
] as const;

interface UserOverviewTilesProps {
    overview?: UserOverview;
    onOpenTab: (tab: UserTabTarget) => void;
}

/** Compact resource counters for one user; tiles that have a tab open it. */
export function UserOverviewTiles({ overview, onOpenTab }: UserOverviewTilesProps) {
    const { t } = useTranslation();
    if (!overview) return null;

    const c = overview.counts;
    const n = (key: string) => c[key] ?? 0;

    const tiles: Tile[] = [
        {
            key: 'servers',
            label: t('admin.users.edit.overview.servers'),
            icon: ServerIcon,
            value: n('servers_owned'),
            shared: n('servers_subuser'),
            target: 'servers',
        },
        {
            key: 'vds',
            label: t('admin.users.edit.overview.vds'),
            icon: ServerIcon,
            value: n('vds_owned'),
            shared: n('vds_subuser'),
            target: 'vds',
        },
        {
            key: 'webspaces',
            label: t('admin.users.edit.overview.webspaces'),
            icon: Globe,
            value: n('webspaces_owned'),
            shared: n('webspaces_subuser'),
            target: 'webspaces',
        },
        {
            key: 'sessions',
            label: t('admin.users.edit.overview.sessions'),
            icon: MonitorSmartphone,
            value: n('sessions'),
            target: 'sessions',
        },
        {
            key: 'devices',
            label: t('admin.users.edit.overview.devices'),
            icon: Users,
            value: n('devices'),
            target: 'potential-alts',
        },
        {
            key: 'activities',
            label: t('admin.users.edit.overview.activities'),
            icon: Activity,
            value: n('activities'),
            target: 'activities',
        },
        { key: 'mails', label: t('admin.users.edit.overview.mails'), icon: Mail, value: n('mails'), target: 'mails' },
        { key: 'tickets', label: t('admin.users.edit.overview.tickets'), icon: LifeBuoy, value: n('tickets') },
        {
            key: 'ssh_keys',
            label: t('admin.users.edit.overview.ssh_keys'),
            icon: Terminal,
            value: n('ssh_keys') + n('vds_ssh_keys'),
        },
        { key: 'api_keys', label: t('admin.users.edit.overview.api_keys'), icon: KeyRound, value: n('api_keys') },
        { key: 'passkeys', label: t('admin.users.edit.overview.passkeys'), icon: Fingerprint, value: n('passkeys') },
        {
            key: 'notifications',
            label: t('admin.users.edit.overview.notifications_unread'),
            icon: Bell,
            value: n('notifications_unread'),
        },
    ];

    const extras = EXTRA_COUNTERS.filter((extra) => n(extra.key) > 0);

    return (
        <div className='space-y-2'>
            <div className='grid grid-cols-2 gap-2 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-6'>
                {tiles.map((tile) => {
                    const Icon = tile.icon;
                    const inner = (
                        <>
                            <div className='fp-icon-tile flex h-8 w-8 shrink-0 items-center justify-center rounded-lg'>
                                <Icon className='h-4 w-4' />
                            </div>
                            <div className='min-w-0 flex-1 text-left'>
                                <div className='flex items-baseline gap-1.5'>
                                    <span className='text-base leading-none font-semibold tabular-nums'>
                                        {tile.value}
                                    </span>
                                    {tile.shared ? (
                                        <span className='text-muted-foreground text-[11px] leading-none'>
                                            {t('admin.users.edit.overview.shared', { count: String(tile.shared) })}
                                        </span>
                                    ) : null}
                                </div>
                                <p className='text-muted-foreground mt-1 truncate text-xs leading-none'>{tile.label}</p>
                            </div>
                        </>
                    );
                    const className = cn(
                        'fp-surface-inset flex min-w-0 items-center gap-2.5 rounded-lg border px-2.5 py-2',
                        tile.target &&
                            'focus-visible:ring-primary/40 cursor-pointer transition-colors hover:border-[var(--fp-surface-border)] focus-visible:ring-2 focus-visible:outline-none',
                    );
                    return tile.target ? (
                        <button
                            key={tile.key}
                            type='button'
                            className={className}
                            onClick={() => onOpenTab(tile.target as UserTabTarget)}
                        >
                            {inner}
                        </button>
                    ) : (
                        <div key={tile.key} className={className}>
                            {inner}
                        </div>
                    );
                })}
            </div>
            {extras.length > 0 && (
                <p className='text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1 text-xs'>
                    <FileKey2 className='h-3.5 w-3.5' aria-hidden />
                    <span className='font-medium'>{t('admin.users.edit.overview.also')}</span>
                    {extras.map((extra) => (
                        <span key={extra.key}>{t(extra.label, { count: String(n(extra.key)) })}</span>
                    ))}
                </p>
            )}
        </div>
    );
}
