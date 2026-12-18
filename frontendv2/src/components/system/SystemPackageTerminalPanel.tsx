/*
This file is part of FeatherPanel.
 */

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

import { forwardRef, useCallback, useImperativeHandle, useRef } from 'react';
import { AlertTriangle, Loader2, Wifi, WifiOff } from 'lucide-react';
import ServerTerminal, { type ServerTerminalRef } from '@/components/server/ServerTerminal';
import { useSystemPackageWebSocket, appendPackageTerminalOutput } from '@/hooks/useSystemPackageWebSocket';
import { useTranslation } from '@/contexts/TranslationContext';
import { Button } from '@/components/featherui/Button';

export interface SystemPackageTerminalPanelRef {
    clear: () => void;
    ensureConnected: () => Promise<boolean>;
    writeln: (line: string) => void;
}

interface SystemPackageTerminalPanelProps {
    nodeId: string;
    enabled?: boolean;
    onCompleted?: (packageId: string) => void;
    onFailed?: (packageId: string, message: string) => void;
}

export const SystemPackageTerminalPanel = forwardRef<SystemPackageTerminalPanelRef, SystemPackageTerminalPanelProps>(
    function SystemPackageTerminalPanel({ nodeId, enabled = true, onCompleted, onFailed }, ref) {
        const { t } = useTranslation();
        const terminalRef = useRef<ServerTerminalRef>(null);

        const handleOutput = useCallback((_packageId: string, chunk: string) => {
            appendPackageTerminalOutput(terminalRef.current, chunk);
        }, []);

        const handleStarted = useCallback((packageId: string) => {
            terminalRef.current?.writeln(`\u001b[33m[FeatherPanel] ${packageId} started...\u001b[0m`);
        }, []);

        const handleCompleted = useCallback(
            (packageId: string) => {
                terminalRef.current?.writeln(`\u001b[32m[FeatherPanel] ${packageId} completed.\u001b[0m`);
                onCompleted?.(packageId);
            },
            [onCompleted],
        );

        const handleFailed = useCallback(
            (packageId: string, message: string) => {
                terminalRef.current?.writeln(`\u001b[31m[FeatherPanel] ${packageId} failed: ${message}\u001b[0m`);
                onFailed?.(packageId, message);
            },
            [onFailed],
        );

        const { connectionStatus, ensureConnected, disconnect } = useSystemPackageWebSocket({
            nodeId,
            enabled,
            onStarted: handleStarted,
            onOutput: handleOutput,
            onCompleted: handleCompleted,
            onFailed: handleFailed,
        });

        const reconnect = useCallback(async () => {
            disconnect();
            await ensureConnected();
        }, [disconnect, ensureConnected]);

        useImperativeHandle(
            ref,
            () => ({
                clear: () => terminalRef.current?.clear(),
                ensureConnected,
                writeln: (line: string) => terminalRef.current?.writeln(line),
            }),
            [ensureConnected],
        );

        const connectionInfo = (() => {
            switch (connectionStatus) {
                case 'connecting':
                    return {
                        icon: Loader2,
                        message: t('servers.console.connection.connecting'),
                        color: 'text-sky-500',
                        border: 'border-border',
                        iconClass: 'animate-spin',
                    };
                case 'connected':
                    return {
                        icon: Wifi,
                        message: t('servers.console.connection.connected'),
                        color: 'text-emerald-500',
                        border: 'border-border',
                        iconClass: '',
                    };
                case 'error':
                    return {
                        icon: AlertTriangle,
                        message: t('servers.console.connection.error'),
                        color: 'text-amber-600 dark:text-amber-400',
                        border: 'border-amber-500/30',
                        iconClass: '',
                    };
                default:
                    return {
                        icon: WifiOff,
                        message: t('servers.console.connection.disconnected'),
                        color: 'text-red-600 dark:text-red-400',
                        border: 'border-red-500/30',
                        iconClass: '',
                    };
            }
        })();

        return (
            <div className='space-y-4'>
                {enabled && connectionStatus !== 'connected' && connectionStatus !== 'idle' && (
                    <div
                        role='status'
                        className={`flex shrink-0 items-center gap-3 rounded-lg border px-3.5 py-2.5 text-sm ${connectionInfo.border}`}
                    >
                        <connectionInfo.icon
                            className={`h-4 w-4 shrink-0 ${connectionInfo.color} ${connectionInfo.iconClass}`}
                            aria-hidden
                        />
                        <p className='min-w-0 flex-1'>
                            <span className='text-foreground font-medium'>{connectionInfo.message}</span>{' '}
                            <span className='text-muted-foreground'>{t('servers.console.connection.info')}</span>
                        </p>
                        {connectionStatus === 'error' && (
                            <Button size='sm' variant='outline' onClick={() => void reconnect()}>
                                {t('common.retry')}
                            </Button>
                        )}
                    </div>
                )}

                <ServerTerminal
                    ref={terminalRef}
                    canSendCommands={false}
                    serverStatus='offline'
                    showPopoutButton={false}
                />
            </div>
        );
    },
);
