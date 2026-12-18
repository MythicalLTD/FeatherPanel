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

import { reportPanelInteraction } from '@/lib/panel-analytics';

import { useEffect, useRef, useState, useCallback } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { postServerPowerAction } from '@/lib/server-power';
import { parseFileOperationProgress } from '@/lib/server-files-extras-api';

interface WingsMessage {
    event: string;
    args?: unknown[];
}

interface WingsStats {
    uptime?: number;
    cpu_absolute?: number;
    memory_bytes?: number;
    memory_limit_bytes?: number;
    disk_bytes?: number;
    network_rx_bytes?: number;
    network_tx_bytes?: number;
    network?: {
        rx_bytes: number;
        tx_bytes: number;
    };
    disk_io?: {
        read_bytes: number;
        write_bytes: number;
    };
    state?: string;
}

interface WingsJWTResponse {
    success: boolean;
    message: string;
    data: {
        token: string;
        expires_at: number;
        server_uuid: string;
        user_uuid: string;
        permissions: string[];
        connection_string: string;
    };
    error: boolean;
    error_message: string | null;
    error_code: string | null;
}

export interface FileOperationEvent {
    event: string;
    operationId: string;
    args?: unknown[];
}

export interface CommandSuggestRequest {
    id: string;
    line: string;
    cursor: number;
}

export interface CommandSuggestResponse {
    id: string;
    line: string;
    cursor: number;
    start: number;
    end: number;
    suggestions: string[];
}

interface WingsWebSocketOptions {
    serverUuid: string;
    onMessage?: (data: WingsMessage) => void;
    onStats?: (stats: WingsStats) => void;
    onStatus?: (status: string) => void;
    onConsoleOutput?: (output: string) => void;
    onTokenExpiring?: () => void;
    onInstallOutput?: (output: string) => void;
    onInstallStarted?: () => void;
    onInstallCompleted?: () => void;
    onBackupComplete?: () => void;
    onTransferLogs?: (log: string) => void;
    onTransferStatus?: (status: string) => void;
    /** Calagopus file-op progress/completed/error/aborted events */
    onFileOperation?: (event: FileOperationEvent) => void;
    /** Wings console Tab-completion replies (`command suggestions`). */
    onCommandSuggestions?: (response: CommandSuggestResponse) => void;
    /** When set, file-operation progress toasts get a Cancel button that calls this. */
    onCancelFileOperation?: (operationId: string) => Promise<void> | void;
    connect?: boolean;
}

interface WingsWebSocketReturn {
    isConnected: boolean;
    connectionStatus: 'connecting' | 'connected' | 'disconnected' | 'error';
    ping: number | null;
    stats: WingsStats | null;
    sendCommand: (command: string) => void;
    suggestCommand: (request: CommandSuggestRequest) => void;
    sendPowerAction: (action: 'start' | 'stop' | 'restart' | 'kill') => Promise<void>;
    reconnect: () => void;
    requestStats: () => void;
    requestLogs: () => void;
    /** Send a raw websocket event; returns false when the socket is not open. */
    sendEvent: (event: string, args: string[]) => boolean;
}

const MAX_RECONNECT_ATTEMPTS = 12;
const RECONNECT_BASE_DELAY_MS = 3000;
const RECONNECT_MAX_DELAY_MS = 30000;
// How often a silent socket is probed with a stats request before it is considered dead.
const PROBE_INTERVAL_MS = 20000;

export function useWingsWebSocket({
    serverUuid,
    onMessage,
    onStats,
    onStatus,
    onConsoleOutput,
    onTokenExpiring,
    onInstallOutput,
    onInstallStarted,
    onInstallCompleted,
    onBackupComplete,
    onTransferLogs,
    onTransferStatus,
    onFileOperation,
    onCommandSuggestions,
    onCancelFileOperation,
    connect: shouldConnect = true,
}: WingsWebSocketOptions): WingsWebSocketReturn {
    const { t } = useTranslation();
    const tRef = useRef(t);
    useEffect(() => {
        tRef.current = t;
    }, [t]);

    const wsRef = useRef<WebSocket | null>(null);
    const jwtTokenRef = useRef<string>('');
    const [isConnected, setIsConnected] = useState(false);
    const [connectionStatus, setConnectionStatus] = useState<'connecting' | 'connected' | 'disconnected' | 'error'>(
        'connecting',
    );
    const [ping, setPing] = useState<number | null>(null);
    const [stats, setStats] = useState<WingsStats | null>(null);
    const reconnectTimeoutRef = useRef<NodeJS.Timeout | undefined>(undefined);
    const reconnectAttemptsRef = useRef(0);
    const connectionBlockedRef = useRef(false);
    const intentionalCloseRef = useRef(false);
    const isRefreshingTokenRef = useRef(false);
    const isConnectingRef = useRef(false);
    const lastStatsRequestTimeRef = useRef<number | null>(null);
    const consoleOutputQueueRef = useRef<string[]>([]);
    const consoleFlushRafRef = useRef<number | null>(null);
    const establishConnectionRef = useRef<(() => Promise<void>) | null>(null);
    // Tracks whether the current socket has completed its handshake. Wings can emit an event
    // (status push) before the JWT is registered on its side, which surfaces as
    // "jwt error: jwt: no jwt present" right after connecting. That is not a fatal error.
    const hasAuthSuccessRef = useRef(false);
    // Liveness tracking: Wings only pushes stats while the container runs, so a silent socket
    // has to be probed instead of being left to look "connected" forever with frozen charts.
    const lastActivityRef = useRef(0);
    const pendingProbeRef = useRef<number | null>(null);

    // Store callbacks in refs to avoid triggering useEffect on every render
    const onMessageRef = useRef(onMessage);
    const onCancelFileOperationRef = useRef(onCancelFileOperation);
    useEffect(() => {
        onCancelFileOperationRef.current = onCancelFileOperation;
    }, [onCancelFileOperation]);
    const onStatsRef = useRef(onStats);
    const onStatusRef = useRef(onStatus);
    const onConsoleOutputRef = useRef(onConsoleOutput);
    const onTokenExpiringRef = useRef(onTokenExpiring);
    const onInstallOutputRef = useRef(onInstallOutput);
    const onInstallStartedRef = useRef(onInstallStarted);
    const onInstallCompletedRef = useRef(onInstallCompleted);
    const onBackupCompleteRef = useRef(onBackupComplete);
    const onTransferLogsRef = useRef(onTransferLogs);
    const onTransferStatusRef = useRef(onTransferStatus);
    const onFileOperationRef = useRef(onFileOperation);
    const onCommandSuggestionsRef = useRef(onCommandSuggestions);
    // Tracks toast ids raised for in-flight file operations so they can be dismissed on
    // socket close / unmount instead of being left dangling (e.g. a "progress" toast whose
    // "completed"/"error"/"aborted" event never arrives because the socket dropped).
    const fileOpToastIdsRef = useRef<Set<string>>(new Set());
    const fileOpToastTimersRef = useRef<Map<string, ReturnType<typeof setTimeout>>>(new Map());

    // Update refs when callbacks change
    useEffect(() => {
        onMessageRef.current = onMessage;
        onStatsRef.current = onStats;
        onStatusRef.current = onStatus;
        onConsoleOutputRef.current = onConsoleOutput;
        onTokenExpiringRef.current = onTokenExpiring;
        onInstallOutputRef.current = onInstallOutput;
        onInstallStartedRef.current = onInstallStarted;
        onInstallCompletedRef.current = onInstallCompleted;
        onBackupCompleteRef.current = onBackupComplete;
        onTransferLogsRef.current = onTransferLogs;
        onTransferStatusRef.current = onTransferStatus;
        onFileOperationRef.current = onFileOperation;
        onCommandSuggestionsRef.current = onCommandSuggestions;
    }, [
        onMessage,
        onStats,
        onStatus,
        onConsoleOutput,
        onTokenExpiring,
        onInstallOutput,
        onInstallStarted,
        onInstallCompleted,
        onBackupComplete,
        onTransferLogs,
        onTransferStatus,
        onFileOperation,
        onCommandSuggestions,
    ]);

    const flushConsoleOutputQueue = useCallback(() => {
        consoleFlushRafRef.current = null;
        const batch = consoleOutputQueueRef.current;
        consoleOutputQueueRef.current = [];
        const handler = onConsoleOutputRef.current;
        if (!handler || batch.length === 0) {
            return;
        }
        for (const chunk of batch) {
            handler(chunk);
        }
    }, []);

    const enqueueConsoleOutput = useCallback(
        (output: string) => {
            consoleOutputQueueRef.current.push(output);
            if (consoleFlushRafRef.current !== null) {
                return;
            }
            consoleFlushRafRef.current = requestAnimationFrame(flushConsoleOutputQueue);
        },
        [flushConsoleOutputQueue],
    );

    const clearConsoleOutputQueue = useCallback(() => {
        if (consoleFlushRafRef.current !== null) {
            cancelAnimationFrame(consoleFlushRafRef.current);
            consoleFlushRafRef.current = null;
        }
        consoleOutputQueueRef.current = [];
    }, []);

    const clearReconnectTimer = useCallback(() => {
        if (reconnectTimeoutRef.current) {
            clearTimeout(reconnectTimeoutRef.current);
            reconnectTimeoutRef.current = undefined;
        }
    }, []);

    const closeSocketIntentionally = useCallback(() => {
        intentionalCloseRef.current = true;
        clearReconnectTimer();
        if (wsRef.current) {
            const ws = wsRef.current;
            wsRef.current = null;
            try {
                ws.close();
            } catch {
                // ignore
            }
        }
    }, [clearReconnectTimer]);

    const scheduleReconnect = useCallback(
        (establishConnection: () => void) => {
            if (connectionBlockedRef.current || reconnectAttemptsRef.current >= MAX_RECONNECT_ATTEMPTS) {
                setConnectionStatus('error');
                return;
            }

            clearReconnectTimer();
            reconnectAttemptsRef.current += 1;
            const delay = Math.min(RECONNECT_BASE_DELAY_MS * reconnectAttemptsRef.current, RECONNECT_MAX_DELAY_MS);

            reconnectTimeoutRef.current = setTimeout(() => {
                console.log('[Wings WS] Attempting reconnection...');
                establishConnection();
            }, delay);
        },
        [clearReconnectTimer],
    );

    const sendCommand = useCallback(
        (command: string) => {
            if (wsRef.current?.readyState === WebSocket.OPEN) {
                reportPanelInteraction('panel.console.command', 'sent');
                console.log(`[Wings WS] Sending command: ${command}`);
                wsRef.current.send(
                    JSON.stringify({
                        event: 'send command',
                        args: [command],
                    }),
                );
            } else {
                reportPanelInteraction('panel.console.command', 'blocked');
                console.error('[Wings WS] Cannot send command: WebSocket is not open', {
                    readyState: wsRef.current?.readyState,
                    status: connectionStatus,
                });
            }
        },
        [connectionStatus],
    );

    const suggestCommand = useCallback((request: CommandSuggestRequest) => {
        if (wsRef.current?.readyState === WebSocket.OPEN) {
            wsRef.current.send(
                JSON.stringify({
                    event: 'suggest command',
                    args: [JSON.stringify(request)],
                }),
            );
        }
    }, []);

    const sendPowerAction = useCallback(
        async (action: 'start' | 'stop' | 'restart' | 'kill') => {
            // Route power actions through panel API so lifecycle hooks execute.
            await postServerPowerAction(serverUuid, action);
        },
        [serverUuid],
    );

    /**
     * Do not re-auth on the same socket - close and reconnect with a fresh JWT
     * (matches useServersWebSocket / CHANGELOG guidance).
     */
    const refreshToken = useCallback(async () => {
        if (isRefreshingTokenRef.current || connectionBlockedRef.current) {
            return;
        }

        try {
            isRefreshingTokenRef.current = true;
            console.log('[Wings WS] Token refresh: closing socket and reconnecting...');
            setIsConnected(false);
            setConnectionStatus('connecting');
            closeSocketIntentionally();

            const establish = establishConnectionRef.current;
            if (establish) {
                await establish();
            }
            console.log('[Wings WS] Token refresh reconnect started');
        } catch (error) {
            console.error('[Wings WS] Failed to refresh token:', error);
            // Do not leave the console dead after a single failed refresh: retry with the
            // usual backoff instead of waiting for a manual page reload.
            const establish = establishConnectionRef.current;
            if (establish && !connectionBlockedRef.current) {
                setConnectionStatus('connecting');
                scheduleReconnect(() => {
                    void establish();
                });
            } else {
                setConnectionStatus('error');
            }
        } finally {
            isRefreshingTokenRef.current = false;
        }
    }, [closeSocketIntentionally, scheduleReconnect]);

    useEffect(() => {
        if (!serverUuid) return;

        let isCleanedUp = false;
        connectionBlockedRef.current = false;
        reconnectAttemptsRef.current = 0;
        intentionalCloseRef.current = false;
        isRefreshingTokenRef.current = false;
        isConnectingRef.current = false;

        const clearFileOpToastTimer = (id: string) => {
            const timer = fileOpToastTimersRef.current.get(id);
            if (timer !== undefined) {
                clearTimeout(timer);
                fileOpToastTimersRef.current.delete(id);
            }
        };
        const untrackFileOpToast = (id: string) => {
            clearFileOpToastTimer(id);
            fileOpToastIdsRef.current.delete(id);
        };
        const trackFileOpToast = (id: string) => {
            clearFileOpToastTimer(id);
            fileOpToastIdsRef.current.add(id);
            const timer = setTimeout(() => {
                fileOpToastIdsRef.current.delete(id);
                fileOpToastTimersRef.current.delete(id);
            }, 15000);
            fileOpToastTimersRef.current.set(id, timer);
        };
        const dismissAllFileOpToasts = () => {
            fileOpToastTimersRef.current.forEach((timer) => clearTimeout(timer));
            fileOpToastTimersRef.current.clear();
            fileOpToastIdsRef.current.forEach((id) => toast.dismiss(id));
            fileOpToastIdsRef.current.clear();
        };

        const establishConnection = async () => {
            // Don't connect if we've already cleaned up or connecting is disabled
            if (isCleanedUp || !shouldConnect || connectionBlockedRef.current) return;
            if (isConnectingRef.current) return;

            isConnectingRef.current = true;
            intentionalCloseRef.current = false;
            clearReconnectTimer();
            setConnectionStatus('connecting');

            try {
                // Get JWT token and connection string from API
                const response = await axios.post<WingsJWTResponse>(`/api/user/servers/${serverUuid}/jwt`);

                if (isCleanedUp || !shouldConnect || connectionBlockedRef.current) {
                    return;
                }

                if (!response.data.success) {
                    throw new Error(response.data.message || response.data.error_message || 'Failed to get JWT token');
                }

                const { token, connection_string } = response.data.data;
                jwtTokenRef.current = token;

                console.log('[Wings WS] Connecting to:', connection_string);

                // Close any existing connection before creating a new one
                if (wsRef.current) {
                    console.log('[Wings WS] Closing existing connection');
                    const existing = wsRef.current;
                    wsRef.current = null;
                    try {
                        existing.close();
                    } catch {
                        // ignore
                    }
                }

                // Connect to Wings WebSocket
                const ws = new WebSocket(connection_string);
                wsRef.current = ws;
                hasAuthSuccessRef.current = false;
                lastActivityRef.current = Date.now();
                pendingProbeRef.current = null;

                ws.onopen = () => {
                    if (isCleanedUp || ws !== wsRef.current) {
                        return;
                    }
                    console.log('[Wings WS] Connection opened, authenticating...');

                    // Send authentication with JWT token
                    ws.send(
                        JSON.stringify({
                            event: 'auth',
                            args: [jwtTokenRef.current],
                        }),
                    );
                };

                ws.onmessage = (event) => {
                    if (isCleanedUp || ws !== wsRef.current) {
                        return;
                    }

                    lastActivityRef.current = Date.now();

                    try {
                        const data = JSON.parse(event.data) as WingsMessage;

                        // Handle auth success
                        if (data.event === 'auth success') {
                            console.log('[Wings WS] Authenticated successfully');
                            hasAuthSuccessRef.current = true;
                            reconnectAttemptsRef.current = 0;
                            setIsConnected(true);
                            reportPanelInteraction('panel.console.connection', 'connected');
                            setConnectionStatus('connected');
                            return;
                        }

                        // Handle auth error
                        if (data.event === 'auth_error' || data.event === 'auth error') {
                            reportPanelInteraction('panel.console.connection', 'auth-failed');
                            console.error('[Wings WS] Authentication failed');
                            setConnectionStatus('error');
                            intentionalCloseRef.current = false;
                            ws.close();
                            return;
                        }

                        // Handle token expiring - full reconnect with new JWT (not in-place re-auth)
                        if (data.event === 'token expiring') {
                            console.log('[Wings WS] Token expiring, refreshing via reconnect...');
                            if (onTokenExpiringRef.current) {
                                onTokenExpiringRef.current();
                            }
                            void refreshToken();
                            return;
                        }

                        // Handle token expired
                        if (data.event === 'token expired') {
                            console.error('[Wings WS] Token expired');
                            setConnectionStatus('error');
                            intentionalCloseRef.current = false;
                            ws.close();
                            return;
                        }

                        // JWT errors are fatal once the socket authenticated, but a "jwt error"
                        // before "auth success" is just Wings racing the handshake (it pushes a
                        // status event before storing the token). Closing here caused an endless
                        // connect/close loop, so ignore that case and keep the socket open.
                        if (data.event === 'jwt error') {
                            const raw = (data.args?.[0] as string) || 'WebSocket authentication error.';
                            if (!hasAuthSuccessRef.current) {
                                console.warn('[Wings WS] JWT error during handshake ignored:', raw);
                                return;
                            }
                            console.error('[Wings WS] JWT error:', raw);
                            if (onConsoleOutputRef.current) {
                                enqueueConsoleOutput(`\u001b[31m[JWT] ${raw}\u001b[0m`);
                            }
                            setIsConnected(false);
                            setConnectionStatus('error');
                            intentionalCloseRef.current = false;
                            ws.close();
                            return;
                        }

                        // Handle console output (batched off the WebSocket thread to avoid UI freezes)
                        if (data.event === 'console output' && onConsoleOutputRef.current) {
                            enqueueConsoleOutput((data.args?.[0] as string) || '');
                            return;
                        }

                        // Console Tab-completion replies from Wings
                        if (data.event === 'command suggestions' && onCommandSuggestionsRef.current) {
                            try {
                                const raw = data.args?.[0];
                                const payload =
                                    typeof raw === 'string'
                                        ? (JSON.parse(raw) as CommandSuggestResponse)
                                        : (raw as CommandSuggestResponse);
                                if (payload && typeof payload === 'object') {
                                    onCommandSuggestionsRef.current({
                                        id: String(payload.id ?? ''),
                                        line: String(payload.line ?? ''),
                                        cursor: Number(payload.cursor ?? 0),
                                        start: Number(payload.start ?? 0),
                                        end: Number(payload.end ?? 0),
                                        suggestions: Array.isArray(payload.suggestions)
                                            ? payload.suggestions.map(String)
                                            : [],
                                    });
                                }
                            } catch (err) {
                                console.error('[Wings WS] Failed to parse command suggestions:', err);
                            }
                            return;
                        }

                        // Wings/FeatherWings: Docker/power failures and other inbound handler errors (SendErrorJson)
                        if (data.event === 'daemon error' && onConsoleOutputRef.current) {
                            const raw =
                                (data.args?.[0] as string) || 'An error occurred while handling a daemon request.';
                            enqueueConsoleOutput(`\u001b[31m${raw}\u001b[0m`);
                            return;
                        }

                        // Optional daemon notices published as events (same as stock Wings "daemon message")
                        if (data.event === 'daemon message' && onConsoleOutputRef.current) {
                            enqueueConsoleOutput((data.args?.[0] as string) || '');
                            return;
                        }

                        if (data.event === 'throttled' && onConsoleOutputRef.current) {
                            enqueueConsoleOutput(
                                '\u001b[33m[FeatherPanel] Console output is being rate-limited by the node.\u001b[0m',
                            );
                            return;
                        }

                        // Handle stats
                        if (data.event === 'stats') {
                            // data.args[0] is a JSON string, need to parse it
                            let statsData: WingsStats | null = null;
                            try {
                                const statsArg = data.args?.[0];
                                if (typeof statsArg === 'string') {
                                    statsData = JSON.parse(statsArg) as WingsStats;
                                } else {
                                    statsData = statsArg as WingsStats;
                                }
                            } catch (error) {
                                console.error('[Wings WS] Failed to parse stats:', error);
                                statsData = null;
                            }

                            setStats(statsData);

                            if (onStatsRef.current && statsData) {
                                onStatsRef.current(statsData);
                            }

                            // Calculate ping based on round-trip time
                            if (lastStatsRequestTimeRef.current !== null) {
                                const roundTripTime = Date.now() - lastStatsRequestTimeRef.current;
                                setPing(roundTripTime);
                                lastStatsRequestTimeRef.current = null;
                            }
                            return;
                        }

                        // Handle status
                        if (data.event === 'status' && onStatusRef.current) {
                            onStatusRef.current(data.args?.[0] as string);
                            return;
                        }

                        // Handle install output
                        if (data.event === 'install output' && onInstallOutputRef.current) {
                            onInstallOutputRef.current(data.args?.[0] as string);
                            return;
                        }

                        // Handle install started
                        if (data.event === 'install started' && onInstallStartedRef.current) {
                            onInstallStartedRef.current();
                            return;
                        }

                        // Handle install completed
                        if (data.event === 'install completed' && onInstallCompletedRef.current) {
                            onInstallCompletedRef.current();
                            return;
                        }

                        // Handle backup complete
                        if (data.event === 'backup complete' && onBackupCompleteRef.current) {
                            onBackupCompleteRef.current();
                            return;
                        }

                        // Handle transfer logs
                        if (data.event === 'transfer logs' && onTransferLogsRef.current) {
                            onTransferLogsRef.current(data.args?.[0] as string);
                            return;
                        }

                        // Handle transfer status
                        if (data.event === 'transfer status' && onTransferStatusRef.current) {
                            onTransferStatusRef.current(data.args?.[0] as string);
                            return;
                        }

                        // Calagopus file operation progress / completed / error / aborted
                        const FILE_OPERATION_EVENTS = new Set([
                            'operation progress',
                            'operation completed',
                            'operation error',
                            'operation aborted',
                        ]);
                        if (typeof data.event === 'string' && FILE_OPERATION_EVENTS.has(data.event)) {
                            const operationId = String(data.args?.[0] ?? '');
                            const payload: FileOperationEvent = {
                                event: data.event,
                                operationId,
                                args: data.args,
                            };
                            if (onFileOperationRef.current) {
                                onFileOperationRef.current(payload);
                            } else if (operationId) {
                                const toastId = `file-op-${operationId}`;
                                if (data.event === 'operation progress') {
                                    trackFileOpToast(toastId);
                                    const progress = parseFileOperationProgress(data.args?.[1]);
                                    const cancel = onCancelFileOperationRef.current;
                                    const title =
                                        progress && progress.percent !== null
                                            ? tRef.current('files.operations.progress_percent', {
                                                  percent: String(progress.percent),
                                              })
                                            : tRef.current('files.messages.file_operation_progress');
                                    toast.loading(title, {
                                        id: toastId,
                                        duration: 15000,
                                        description: progress?.path || undefined,
                                        action: cancel
                                            ? {
                                                  label: tRef.current('files.operations.cancel'),
                                                  onClick: () => {
                                                      void Promise.resolve(cancel(operationId)).catch(() => {
                                                          toast.error(tRef.current('files.operations.cancel_failed'), {
                                                              id: toastId,
                                                          });
                                                      });
                                                  },
                                              }
                                            : undefined,
                                    });
                                } else if (data.event === 'operation completed') {
                                    untrackFileOpToast(toastId);
                                    toast.success(tRef.current('files.messages.file_operation_completed'), {
                                        id: toastId,
                                    });
                                } else if (data.event === 'operation error') {
                                    untrackFileOpToast(toastId);
                                    const message =
                                        typeof data.args?.[1] === 'string' && data.args[1]
                                            ? data.args[1]
                                            : tRef.current('files.messages.file_operation_failed');
                                    toast.error(message, { id: toastId });
                                } else if (data.event === 'operation aborted') {
                                    untrackFileOpToast(toastId);
                                    toast.message(tRef.current('files.messages.file_operation_aborted'), {
                                        id: toastId,
                                    });
                                }
                            } else if (data.event === 'operation progress') {
                                // No stable operation id - fire an untracked toast so it
                                // cannot collide with or be bulk-dismissed by other ops.
                                toast.loading(tRef.current('files.messages.file_operation_progress'), {
                                    duration: 15000,
                                });
                            } else if (data.event === 'operation completed') {
                                toast.success(tRef.current('files.messages.file_operation_completed'));
                            } else if (data.event === 'operation error') {
                                const message =
                                    typeof data.args?.[1] === 'string' && data.args[1]
                                        ? data.args[1]
                                        : tRef.current('files.messages.file_operation_failed');
                                toast.error(message);
                            } else if (data.event === 'operation aborted') {
                                toast.message(tRef.current('files.messages.file_operation_aborted'));
                            }
                            return;
                        }

                        // Generic message handler
                        if (onMessageRef.current) {
                            onMessageRef.current(data);
                        }
                    } catch (err) {
                        console.error('[Wings WS] Failed to parse message:', err);
                    }
                };

                ws.onerror = () => {
                    // Browser WebSocket "error" events are opaque and commonly followed by onclose.
                    // Avoid noisy [object Event] logs and let onclose handle lifecycle/reconnect state.
                    if (isCleanedUp || ws !== wsRef.current) {
                        return;
                    }
                    if (ws.readyState === WebSocket.CLOSING || ws.readyState === WebSocket.CLOSED) {
                        return;
                    }
                    console.warn('[Wings WS] Socket error event while connection is active');
                };

                ws.onclose = () => {
                    // Ignore stale closes from sockets we already replaced or intentionally nulled
                    if (ws !== wsRef.current) {
                        return;
                    }

                    console.log('[Wings WS] Disconnected');
                    dismissAllFileOpToasts();
                    setIsConnected(false);
                    setPing(null);
                    setStats(null);
                    wsRef.current = null;

                    const wasIntentional = intentionalCloseRef.current;
                    intentionalCloseRef.current = false;

                    if (wasIntentional || isCleanedUp || !shouldConnect || isRefreshingTokenRef.current) {
                        if (!isRefreshingTokenRef.current && !isCleanedUp) {
                            setConnectionStatus('disconnected');
                        }
                        return;
                    }

                    reportPanelInteraction('panel.console.connection', 'disconnected');
                    setConnectionStatus('disconnected');
                    scheduleReconnect(establishConnection);
                };
            } catch (err) {
                console.error('[Wings WS] Connection failed:', err);

                if (axios.isAxiosError(err) && err.response?.status === 403) {
                    connectionBlockedRef.current = true;
                    setConnectionStatus('error');
                    return;
                }

                setConnectionStatus('error');

                if (!isCleanedUp && shouldConnect) {
                    scheduleReconnect(establishConnection);
                }
            } finally {
                isConnectingRef.current = false;
            }
        };

        establishConnectionRef.current = establishConnection;

        // Liveness probe. Wings only pushes stats while the container is running, so a socket
        // to an offline/crashed/installing server is silent even when it is perfectly healthy -
        // and browsers throttle background timers, which used to stop the page from asking for
        // stats at all. Probe every PROBE_INTERVAL_MS; if a probe stays unanswered the socket is
        // considered dead and is rebuilt with a fresh JWT instead of leaving stale charts.
        const probeTimer = setInterval(() => {
            if (isCleanedUp) return;
            const socket = wsRef.current;
            if (!socket || socket.readyState !== WebSocket.OPEN) return;

            const now = Date.now();
            if (pendingProbeRef.current !== null) {
                if (lastActivityRef.current >= pendingProbeRef.current) {
                    pendingProbeRef.current = null;
                    return;
                }
                pendingProbeRef.current = null;
                console.warn('[Wings WS] No answer to stats probe, reconnecting...');
                void refreshToken();
                return;
            }

            pendingProbeRef.current = now;
            try {
                socket.send(JSON.stringify({ event: 'send stats', args: [] }));
            } catch {
                pendingProbeRef.current = null;
            }
        }, PROBE_INTERVAL_MS);

        if (shouldConnect) {
            establishConnection();
        } else {
            setIsConnected(false);
            setConnectionStatus('disconnected');
        }

        return () => {
            console.log('[Wings WS] Cleaning up connection');
            isCleanedUp = true;
            establishConnectionRef.current = null;
            clearConsoleOutputQueue();
            clearReconnectTimer();
            clearInterval(probeTimer);
            pendingProbeRef.current = null;
            intentionalCloseRef.current = true;
            if (wsRef.current) {
                wsRef.current.close();
                wsRef.current = null;
            }
            // Dismiss any file-operation toasts still awaiting a completion/error/abort event
            // so a dropped connection doesn't leave a stuck "in progress" toast behind.
            dismissAllFileOpToasts();
        };
    }, [
        serverUuid,
        refreshToken,
        shouldConnect,
        enqueueConsoleOutput,
        clearConsoleOutputQueue,
        scheduleReconnect,
        clearReconnectTimer,
    ]);

    const reconnect = useCallback(() => {
        reportPanelInteraction('panel.console.connection', 'reconnect');
        reconnectAttemptsRef.current = 0;
        connectionBlockedRef.current = false;
        closeSocketIntentionally();
        setConnectionStatus('connecting');
        const establish = establishConnectionRef.current;
        if (establish) {
            void establish();
        }
    }, [closeSocketIntentionally]);

    const requestStats = useCallback(() => {
        if (wsRef.current?.readyState === WebSocket.OPEN) {
            lastStatsRequestTimeRef.current = Date.now();
            wsRef.current.send(
                JSON.stringify({
                    event: 'send stats',
                    args: [],
                }),
            );
        }
    }, []);

    const sendEvent = useCallback((event: string, args: string[]): boolean => {
        if (wsRef.current?.readyState !== WebSocket.OPEN) return false;
        wsRef.current.send(JSON.stringify({ event, args }));
        return true;
    }, []);

    const requestLogs = useCallback(() => {
        if (wsRef.current?.readyState === WebSocket.OPEN) {
            wsRef.current.send(
                JSON.stringify({
                    event: 'send logs',
                    args: [],
                }),
            );
        }
    }, []);

    return {
        isConnected,
        connectionStatus,
        ping,
        stats,
        sendCommand,
        suggestCommand,
        sendPowerAction,
        reconnect,
        requestStats,
        requestLogs,
        sendEvent,
    };
}
