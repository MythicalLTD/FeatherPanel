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

import { AlertTriangle, Loader2, RotateCcw, Save, WifiOff } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import type { FileCollabStatus } from '@/hooks/useFileCollaboration';
import { collabColorFor, type CollabParticipant } from '@/lib/file-collab';
import { cn } from '@/lib/utils';

interface CollabPresenceBarProps {
    status: FileCollabStatus;
    participants: CollabParticipant[];
    dirty: boolean;
    conflict: boolean;
    canEdit: boolean;
    onForceSave: () => void;
    onReload: () => void;
}

const MAX_AVATARS = 6;

export function CollabPresenceBar({
    status,
    participants,
    dirty,
    conflict,
    canEdit,
    onForceSave,
    onReload,
}: CollabPresenceBarProps) {
    const { t } = useTranslation();
    const visible = participants.slice(0, MAX_AVATARS);
    const extra = participants.length - visible.length;
    const statusLabels: Record<FileCollabStatus, string> = {
        idle: t('files.collab.status_idle'),
        connecting: t('files.collab.status_connecting'),
        synced: t('files.collab.status_synced'),
        offline: t('files.collab.status_offline'),
        error: t('files.collab.status_error'),
    };
    const statusLabel = statusLabels[status];

    return (
        <div
            className='fp-surface-inset flex flex-wrap items-center justify-between gap-3 border-b px-4 py-2 text-xs'
            data-testid='collab-bar'
        >
            <div className='flex min-w-0 items-center gap-3'>
                <span className='flex items-center gap-1.5 font-medium'>
                    {status === 'synced' ? (
                        <span className='h-2 w-2 rounded-full bg-emerald-500' />
                    ) : status === 'connecting' ? (
                        <Loader2 className='h-3 w-3 animate-spin' />
                    ) : (
                        <WifiOff className='text-muted-foreground h-3 w-3' />
                    )}
                    {statusLabel}
                </span>
                {status === 'synced' && (
                    <span className='text-muted-foreground'>
                        {dirty ? t('files.collab.unsaved') : t('files.collab.all_saved')}
                    </span>
                )}
            </div>
            <div className='flex items-center gap-3'>
                {participants.length > 0 && (
                    <div className='flex items-center gap-2'>
                        <span className='text-muted-foreground hidden sm:inline'>
                            {t('files.collab.participants', { count: String(participants.length) })}
                        </span>
                        <div className='flex -space-x-2'>
                            {visible.map((p) => (
                                <span
                                    key={p.user}
                                    title={p.name}
                                    className={cn(
                                        'border-background flex h-6 w-6 items-center justify-center overflow-hidden rounded-full border-2 text-[10px] font-semibold text-white',
                                    )}
                                    style={{ backgroundColor: collabColorFor(p.user).color }}
                                >
                                    {p.avatar ? (
                                        // eslint-disable-next-line @next/next/no-img-element
                                        <img src={p.avatar} alt={p.name} className='h-full w-full object-cover' />
                                    ) : (
                                        (p.name || '?').slice(0, 1).toUpperCase()
                                    )}
                                </span>
                            ))}
                            {extra > 0 && (
                                <span className='border-background bg-muted flex h-6 w-6 items-center justify-center rounded-full border-2 text-[10px] font-semibold'>
                                    +{extra}
                                </span>
                            )}
                        </div>
                    </div>
                )}
            </div>
            {conflict && (
                <div className='text-foreground flex w-full flex-wrap items-center gap-2 rounded-lg border border-amber-500/40 bg-amber-500/[0.04] px-3 py-2 [&_svg]:text-amber-500'>
                    <AlertTriangle className='h-4 w-4 shrink-0' />
                    <span className='flex-1'>{t('files.collab.conflict')}</span>
                    <Button size='sm' variant='outline' className='gap-1.5' onClick={onReload}>
                        <RotateCcw className='h-3.5 w-3.5' />
                        {t('files.collab.reload')}
                    </Button>
                    {canEdit && (
                        <Button size='sm' variant='destructive' className='gap-1.5' onClick={onForceSave}>
                            <Save className='h-3.5 w-3.5' />
                            {t('files.collab.force_save')}
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}
