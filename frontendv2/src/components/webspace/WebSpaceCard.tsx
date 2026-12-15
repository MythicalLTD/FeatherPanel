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

import Link from 'next/link';
import { Globe, Star } from 'lucide-react';
import { cn } from '@/lib/utils';
import { formatDisk } from '@/lib/server-utils';
import { StatusBadge } from '@/components/servers/StatusBadge';
import { ResourceCell } from '@/components/servers/ResourceBar';
import { Checkbox } from '@/components/ui/checkbox';
import { OverflowText } from '@/components/featherui/OverflowText';
import { displayWebSpaceStatus, isWebSpaceAccessible } from '@/lib/webspace-utils';
import type { WebSpace } from '@/types/webspace';
import { TeamAccessBadge } from '@/components/teams/TeamAccessBadge';

export type DashboardWebSpace = WebSpace & {
    id?: number;
};

interface WebSpaceCardProps {
    webspace: DashboardWebSpace;
    layout: 'list' | 'grid';
    webspaceUrl: string;
    t: (key: string) => string;
    selectable?: boolean;
    selected?: boolean;
    onToggleSelect?: () => void;
    showFavoriteToggle?: boolean;
    isFavorite?: boolean;
    onToggleFavorite?: () => void;
}

export function WebSpaceCard({
    webspace,
    layout,
    webspaceUrl,
    t,
    selectable = false,
    selected = false,
    onToggleSelect,
    showFavoriteToggle = false,
    isFavorite = false,
    onToggleFavorite,
}: WebSpaceCardProps) {
    const accessible = isWebSpaceAccessible(webspace);
    const status = displayWebSpaceStatus(webspace);
    const isSuspended = webspace.suspended === 1 || webspace.status === 'suspended';
    const diskLimitBytes =
        webspace.disk_limit_bytes ?? (webspace.disk && webspace.disk > 0 ? webspace.disk * 1024 * 1024 : 0);
    const diskUsedBytes = webspace.disk_used_bytes ?? 0;

    const favoriteButton = showFavoriteToggle && onToggleFavorite && (
        <button
            type='button'
            onClick={(e) => {
                e.preventDefault();
                e.stopPropagation();
                onToggleFavorite();
            }}
            className={cn(
                'text-muted-foreground hover:text-primary shrink-0 rounded-lg p-2 transition-colors',
                isFavorite && 'text-primary',
            )}
            title={isFavorite ? t('webSpaces.favorite_remove') : t('webSpaces.favorite_add')}
            aria-label={isFavorite ? t('webSpaces.favorite_remove') : t('webSpaces.favorite_add')}
        >
            <Star className={cn('h-4 w-4', isFavorite && 'fill-current')} aria-hidden />
        </button>
    );

    if (layout === 'list') {
        return (
            <div
                className={cn(
                    'fp-surface-solid group relative flex flex-col items-stretch gap-4 rounded-lg border p-4 transition-all sm:flex-row sm:items-center sm:gap-6 sm:p-5 md:p-6',
                    accessible ? 'hover:border-primary' : 'opacity-60',
                )}
            >
                {selectable && (
                    <div className='self-start pt-1'>
                        <Checkbox
                            checked={selected}
                            onCheckedChange={() => onToggleSelect && onToggleSelect()}
                            className='h-4 w-4'
                        />
                    </div>
                )}

                <Link href={webspaceUrl} className='block w-full min-w-0 flex-1 cursor-pointer'>
                    <div className='mb-1 flex flex-col gap-2'>
                        <div className='flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1.5'>
                            <h3 className='w-full min-w-0 flex-1 text-base font-semibold sm:w-auto sm:max-w-[12rem] sm:text-lg md:max-w-none'>
                                <OverflowText>{webspace.name}</OverflowText>
                            </h3>
                            <div className='flex flex-wrap items-center gap-2'>
                                {isSuspended ? (
                                    <StatusBadge status='suspended' t={t} />
                                ) : (
                                    <StatusBadge status={status} t={t} />
                                )}
                                <TeamAccessBadge teams={webspace.team_access} />
                            </div>
                        </div>
                        {webspace.description ? (
                            <p className='text-muted-foreground line-clamp-2 text-xs wrap-break-word sm:text-sm'>
                                {webspace.description}
                            </p>
                        ) : null}
                    </div>
                </Link>

                <div className='mt-1 flex w-full flex-col gap-3 sm:mt-0 sm:w-auto sm:shrink-0 sm:flex-row sm:items-center sm:justify-between sm:gap-4'>
                    <Link
                        href={webspaceUrl}
                        className='flex min-w-0 cursor-pointer flex-wrap items-start gap-x-6 gap-y-2 text-sm'
                    >
                        <div className='min-w-0'>
                            <div className='text-muted-foreground text-xs sm:text-xs'>{t('webSpaces.webNode')}</div>
                            <div className='max-w-[10rem] text-xs font-medium sm:max-w-[14rem] sm:text-sm'>
                                <OverflowText>{webspace.web_node_name || '-'}</OverflowText>
                            </div>
                        </div>
                        <div className='min-w-0'>
                            <div className='text-muted-foreground text-xs sm:text-xs'>{t('webSpaces.webPlate')}</div>
                            <div className='max-w-[10rem] text-xs font-medium sm:max-w-[14rem] sm:text-sm'>
                                <OverflowText>{webspace.webplate_name || '-'}</OverflowText>
                            </div>
                        </div>
                    </Link>
                    {favoriteButton}
                </div>
            </div>
        );
    }

    const primaryDomain = webspace.domains?.[0] ?? null;

    return (
        <div
            className={cn(
                'fp-surface-solid fp-lift group relative flex h-full flex-col gap-3 rounded-lg border p-4',
                !accessible && 'opacity-60',
            )}
        >
            <div className='flex min-w-0 items-start gap-3'>
                <Link href={webspaceUrl} className='flex min-w-0 flex-1 cursor-pointer items-center gap-3'>
                    <span className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                        <Globe className='h-4 w-4' aria-hidden />
                    </span>
                    <span className='min-w-0 flex-1'>
                        <h3 className='text-[15px] font-semibold tracking-tight'>
                            <OverflowText>{webspace.name}</OverflowText>
                        </h3>
                        <p className='text-muted-foreground truncate text-xs'>
                            {primaryDomain ?? webspace.description ?? '-'}
                        </p>
                    </span>
                </Link>
                <div className='flex shrink-0 items-center gap-0.5'>
                    {selectable && (
                        <span className='inline-flex h-8 w-8 items-center justify-center'>
                            <Checkbox
                                checked={selected}
                                onCheckedChange={() => onToggleSelect && onToggleSelect()}
                                className='h-4 w-4'
                            />
                        </span>
                    )}
                    {favoriteButton}
                </div>
            </div>

            <Link
                href={webspaceUrl}
                className='flex min-w-0 cursor-pointer flex-wrap items-center gap-x-2 gap-y-1.5 text-xs'
            >
                {isSuspended ? <StatusBadge status='suspended' t={t} /> : <StatusBadge status={status} t={t} />}
                <span className='text-muted-foreground min-w-0 truncate'>
                    {[webspace.webplate_name, webspace.web_node_name].filter(Boolean).join(' · ')}
                </span>
                <TeamAccessBadge teams={webspace.team_access} />
            </Link>

            <Link
                href={webspaceUrl}
                className='fp-surface-inset mt-auto grid cursor-pointer grid-cols-2 divide-x divide-[var(--fp-surface-border)] rounded-md border'
            >
                <ResourceCell
                    label={t('webSpaces.diskShort')}
                    used={diskUsedBytes}
                    limit={diskLimitBytes}
                    formatter={formatDisk}
                />
                <div className='flex min-w-0 flex-col gap-1 px-3 py-2.5'>
                    <span className='text-muted-foreground truncate text-[11px] font-medium'>
                        {t('webSpaces.webPlate')}
                    </span>
                    <span className='truncate text-sm font-semibold'>{webspace.webplate_name || '-'}</span>
                    <span className='text-muted-foreground truncate text-[11px]'>{webspace.web_node_name || '-'}</span>
                </div>
            </Link>
        </div>
    );
}
