/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
    10|by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

'use client';

import { createContext, useCallback, useContext, useEffect, useMemo, useRef, type ReactNode } from 'react';
import { useServer } from '@/contexts/ServerContext';
import { useWingsWebSocket } from '@/hooks/useWingsWebSocket';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import { fileOperationsApi } from '@/lib/server-files-extras-api';

export interface WingsSocketMessage {
    event: string;
    args?: unknown[];
}

type WingsMessageListener = (message: WingsSocketMessage) => void;

type WingsReachabilityStatus = 'connecting' | 'connected' | 'disconnected' | 'error' | 'idle';

interface ServerWingsReachabilityContextValue {
    connectionStatus: WingsReachabilityStatus;
    canConnect: boolean;
    isNodeUnreachable: boolean;
    /** Send a raw event on the shared server socket (collaborative editing). */
    sendEvent: (event: string, args: string[]) => boolean;
    /** Listen to socket events the console does not handle itself. Returns an unsubscribe function. */
    subscribe: (listener: WingsMessageListener) => () => void;
}

const ServerWingsReachabilityContext = createContext<ServerWingsReachabilityContextValue>({
    connectionStatus: 'idle',
    canConnect: false,
    isNodeUnreachable: false,
    sendEvent: () => false,
    subscribe: () => () => undefined,
});

export function useServerWingsReachability() {
    return useContext(ServerWingsReachabilityContext);
}

export function ServerWingsReachabilityProvider({ children }: { children: ReactNode }) {
    const { server, loading, hasPermission, setLiveStatus } = useServer();
    const isSuspended = server?.suspended === 1 || server?.status === 'suspended';
    const canConnect = Boolean(server && !loading && !isSuspended && hasPermission('websocket.connect'));

    // This socket is open on every server page, so it also keeps the live status in the server
    // context current (sidebar power controls, server switcher) outside the console page.
    const handleStatus = useCallback(
        (status: string) => {
            if (status) setLiveStatus(status);
        },
        [setLiveStatus],
    );
    const handleStats = useCallback(
        (stats: { state?: string }) => {
            if (stats.state) setLiveStatus(stats.state);
        },
        [setLiveStatus],
    );

    const listenersRef = useRef(new Set<WingsMessageListener>());
    const handleMessage = useCallback((message: WingsSocketMessage) => {
        for (const listener of listenersRef.current) {
            try {
                listener(message);
            } catch (error) {
                console.error('[Wings WS] listener failed', error);
            }
        }
    }, []);
    const subscribe = useCallback((listener: WingsMessageListener) => {
        listenersRef.current.add(listener);
        return () => {
            listenersRef.current.delete(listener);
        };
    }, []);

    const uuidShort = server?.uuidShort || '';
    const canCancelFileOperations =
        Boolean(uuidShort) &&
        hasPermission('file.update') &&
        supportsDaemonFeature(server?.node?.capabilities, 'file_op_progress', server?.node?.daemon_type);
    const cancelFileOperation = useCallback(
        (operationId: string) => fileOperationsApi.cancel(uuidShort, operationId),
        [uuidShort],
    );

    const { connectionStatus, requestStats, sendEvent } = useWingsWebSocket({
        serverUuid: uuidShort,
        connect: canConnect,
        onStatus: handleStatus,
        onStats: handleStats,
        onMessage: handleMessage,
        onCancelFileOperation: canCancelFileOperations ? cancelFileOperation : undefined,
    });

    // Ask once per connection for the current state; the daemon pushes changes afterwards.
    useEffect(() => {
        if (connectionStatus === 'connected') requestStats();
    }, [connectionStatus, requestStats]);

    const value = useMemo<ServerWingsReachabilityContextValue>(() => {
        const status: WingsReachabilityStatus = canConnect ? connectionStatus : 'idle';
        return {
            connectionStatus: status,
            canConnect,
            isNodeUnreachable: canConnect && (connectionStatus === 'disconnected' || connectionStatus === 'error'),
            sendEvent,
            subscribe,
        };
    }, [canConnect, connectionStatus, sendEvent, subscribe]);

    return <ServerWingsReachabilityContext.Provider value={value}>{children}</ServerWingsReachabilityContext.Provider>;
}
