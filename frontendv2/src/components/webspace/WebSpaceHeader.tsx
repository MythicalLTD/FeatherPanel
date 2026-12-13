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

import { Button } from '@/components/featherui/Button';
import { StatusBadge } from '@/components/servers/StatusBadge';
import { Play, Square, RotateCw, Loader2, Server as ServerIcon, Globe } from 'lucide-react';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/contexts/TranslationContext';
import { useState } from 'react';
import { displayWebSpaceStatus } from '@/lib/webspace-utils';

interface WebSpaceHeaderProps {
    name: string;
    state?: string | null;
    status?: string | null;
    uuidShort?: string;
    uuid?: string;
    nodeName?: string | null;
    plateName?: string | null;
    dnsStatus?: string | null;
    canStart?: boolean;
    canStop?: boolean;
    canRestart?: boolean;
    busy?: string | null;
    connectionLive?: boolean;
    onStart?: () => void | Promise<void>;
    onStop?: () => void | Promise<void>;
    onRestart?: () => void | Promise<void>;
}

export function WebSpaceHeader({
    name,
    state,
    status,
    uuidShort,
    uuid,
    nodeName,
    plateName,
    dnsStatus,
    canStart = false,
    canStop = false,
    canRestart = false,
    busy = null,
    connectionLive = true,
    onStart,
    onStop,
    onRestart,
}: WebSpaceHeaderProps) {
    const { t } = useTranslation();
    const [actionLoading, setActionLoading] = useState<string | null>(null);
    const runtime = state || 'stopped';
    const loading = actionLoading || busy;
    const lifecycleActive = !!status && ['installing', 'reinstalling', 'failed', 'transferring'].includes(status);
    const headerStatus = displayWebSpaceStatus({
        status: status ?? undefined,
        state: runtime,
        suspended: status === 'suspended' ? 1 : 0,
    });
    const displayState = lifecycleActive ? status! : headerStatus;

    const run = async (key: string, cb?: () => void | Promise<void>) => {
        if (!cb) return;
        setActionLoading(key);
        try {
            await cb();
        } finally {
            setActionLoading(null);
        }
    };

    const isOfflineStatus = (value: string) => value === 'stopped' || value === 'offline';
    const isRunningStatus = (value: string) => value === 'running' || value === 'starting';

    const chipClass =
        'border-border inline-flex h-6 max-w-full min-w-0 items-center gap-1.5 rounded-md border px-2 text-xs';

    return (
        <div className='fp-surface overflow-hidden rounded-lg border'>
            <div className='flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5'>
                <div className='min-w-0 space-y-2'>
                    <h1 className='truncate text-lg font-semibold tracking-tight sm:text-xl'>{name}</h1>
                    <div className='text-muted-foreground flex flex-wrap items-center gap-2 text-xs'>
                        <StatusBadge status={displayState} t={t} liveConnected={connectionLive} />
                        {status && status !== displayState && status !== 'installed' && (
                            <span className={chipClass}>
                                <span className='truncate'>
                                    {t(`servers.status.${status}`, { defaultValue: status })}
                                </span>
                            </span>
                        )}
                        {plateName && (
                            <span className={chipClass}>
                                <span className='truncate'>{plateName}</span>
                            </span>
                        )}
                        {uuidShort && (
                            <span className={cn(chipClass, 'font-mono')} title={uuid ?? undefined}>
                                {uuidShort}
                            </span>
                        )}
                        {nodeName && (
                            <span className={chipClass} title={t('webSpaces.webNode')}>
                                <ServerIcon className='h-3.5 w-3.5 shrink-0' aria-hidden />
                                <span className='text-foreground truncate'>{nodeName}</span>
                            </span>
                        )}
                        {dnsStatus && dnsStatus !== 'dns_ok' && (
                            <span className={cn(chipClass, 'text-amber-700 dark:text-amber-400')}>
                                <Globe className='h-3.5 w-3.5 shrink-0' aria-hidden />
                                DNS: {dnsStatus}
                            </span>
                        )}
                    </div>
                </div>

                <div className='grid grid-cols-3 gap-2 sm:flex sm:flex-wrap sm:items-center'>
                    {canStart && (
                        <Button
                            variant='secondary'
                            size='sm'
                            disabled={!!loading || (connectionLive ? !isOfflineStatus(runtime) : false)}
                            onClick={() => void run('start', onStart)}
                            className='min-w-0 gap-2'
                        >
                            {loading === 'start' ? (
                                <Loader2 className='h-4 w-4 animate-spin' />
                            ) : (
                                <Play className='h-4 w-4' />
                            )}
                            <span>{t('webSpaces.power.start')}</span>
                        </Button>
                    )}
                    {canRestart && (
                        <Button
                            variant='secondary'
                            size='sm'
                            disabled={!!loading || (connectionLive ? !isRunningStatus(runtime) : false)}
                            onClick={() => void run('restart', onRestart)}
                            className='min-w-0 gap-2'
                        >
                            {loading === 'restart' ? (
                                <Loader2 className='h-4 w-4 animate-spin' />
                            ) : (
                                <RotateCw className='h-4 w-4' />
                            )}
                            <span>{t('webSpaces.power.restart')}</span>
                        </Button>
                    )}
                    {canStop && (
                        <Button
                            variant='destructive'
                            size='sm'
                            disabled={!!loading || (connectionLive ? !isRunningStatus(runtime) : false)}
                            onClick={() => void run('stop', onStop)}
                            className='min-w-0 gap-2'
                        >
                            {loading === 'stop' ? (
                                <Loader2 className='h-4 w-4 animate-spin' />
                            ) : (
                                <Square className='h-4 w-4' />
                            )}
                            <span>{t('webSpaces.power.stop')}</span>
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}
