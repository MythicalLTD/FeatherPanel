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

import { lazy, Suspense, useEffect, useState, useRef, useCallback, useMemo } from 'react';
import { useParams, useSearchParams } from 'next/navigation';
import axios from 'axios';
import { useWingsWebSocket, type CommandSuggestResponse } from '@/hooks/useWingsWebSocket';
import ServerHeader from '@/components/server/ServerHeader';
import { ServerQuickActions } from '@/components/server/ServerQuickActions';
import ServerConsoleStats from '@/components/server/ServerConsoleStats';
import type { ServerTerminalRef, ConsoleFilterRule } from '@/components/server/ServerTerminal';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { AlertTriangle, Wifi, WifiOff, Loader2, Copy } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import { useSettings } from '@/contexts/SettingsContext';
import { useFeatureDetector } from '@/hooks/useFeatureDetector';
import { EulaDialog } from '@/components/server/features/EulaDialog';
import { JavaVersionDialog } from '@/components/server/features/JavaVersionDialog';
import { PidLimitDialog } from '@/components/server/features/PidLimitDialog';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { PluginSlot } from '@/components/plugins/PluginSlot';
import PlayerStatusWidget from '@/components/server/PlayerStatusWidget';
import ServerBandwidthUsageCard from '@/components/server/ServerBandwidthUsageCard';
import { toast } from 'sonner';
import { cn, copyToClipboard, isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { useConsoleStatsLayout } from '@/hooks/useConsoleStatsLayout';
import { getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { resolveServerSpellBannerStyle } from '@/lib/server-spell-banner';
import { useServerResourceHistory } from '@/lib/resource-history';
import { ResourceTrendStrip } from '@/components/dashboard/ResourceTrends';
import { ServerCrashCard } from '@/components/server/ServerCrashCard';
import { CommandSnippetsBar } from '@/components/server/console/CommandSnippetsBar';
import { InstallAbortBanner } from '@/components/server/console/InstallAbortBanner';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import { emitServerPowerResult, POWER_OPTIMISTIC_STATUS, runServerPowerHooks } from '@/lib/server-power';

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

const formatUptime = (uptimeMs: number): string => {
    const seconds = Math.floor(uptimeMs / 1000);
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const secs = Math.floor(seconds % 60);

    const parts: string[] = [];
    if (days > 0) parts.push(`${days}d`);
    if (hours > 0) parts.push(`${hours}h`);
    if (minutes > 0) parts.push(`${minutes}m`);
    if (secs > 0 || parts.length === 0) parts.push(`${secs}s`);

    return parts.join(' ');
};

/** Swap upstream panel name in daemon/egg log lines for the configured panel display name. */
function replaceLegacyPanelNameInConsoleOutput(text: string, appDisplayName: string): string {
    const name = appDisplayName.trim();
    if (!name) return text;
    return text.replace(/Pterodactyl/gi, name);
}

// xterm and recharts are large: load them only when a console is actually shown, so prefetching the
// console link from other server pages does not pull them in.
const ServerTerminal = lazy(() => import('@/components/server/ServerTerminal'));
const ServerResourceGraphsLazy = lazy(() =>
    import('@/components/server/ServerResourceGraphs').then((m) => ({ default: m.ServerResourceGraphs })),
);
const MAX_PENDING_CONSOLE_LINES = 2000;

function ConsoleTerminalFallback() {
    return <div className='fp-surface h-full min-h-[22rem] w-full animate-pulse rounded-lg border' aria-hidden />;
}

export default function ServerConsolePage() {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const { statsLayout, setStatsLayout } = useConsoleStatsLayout();
    const consoleAppDisplayName = settings?.app_name?.trim() || 'Panel';
    const params = useParams();
    const searchParams = useSearchParams();
    const serverUuid = params.uuidShort as string;
    const { series: history } = useServerResourceHistory(serverUuid);
    const terminalRef = useRef<ServerTerminalRef | null>(null);
    // Output that arrives before the (lazy-loaded) terminal is ready is kept here and written once it mounts.
    const pendingConsoleLinesRef = useRef<string[]>([]);
    const writeConsoleLine = useCallback((line: string) => {
        const terminal = terminalRef.current;
        if (terminal) {
            terminal.writeln(line);
            return;
        }
        const pending = pendingConsoleLinesRef.current;
        pending.push(line);
        if (pending.length > MAX_PENDING_CONSOLE_LINES) {
            pending.splice(0, pending.length - MAX_PENDING_CONSOLE_LINES);
        }
    }, []);
    const attachTerminal = useCallback((terminal: ServerTerminalRef | null) => {
        terminalRef.current = terminal;
        if (terminal && pendingConsoleLinesRef.current.length > 0) {
            const lines = pendingConsoleLinesRef.current;
            pendingConsoleLinesRef.current = [];
            for (const line of lines) terminal.writeln(line);
        }
    }, []);
    const pendingActionResolveRef = useRef<(() => void) | null>(null);
    const hasRequestedLogsRef = useRef(false);

    const prevNetworkRef = useRef({ rx: 0, tx: 0, timestamp: 0 });
    const prevDiskIoRef = useRef({ read: 0, write: 0, timestamp: 0 });
    const smoothNetworkRef = useRef({ rx: 0, tx: 0 });
    const smoothDiskIoRef = useRef({ read: 0, write: 0 });

    const hasInitializedStatus = useRef(false);

    const { hasPermission, loading: permissionsLoading, server, setLiveStatus } = useServerPermissions(serverUuid);
    const { user: sessionUser, isLoading: sessionLoading, isSessionChecked } = useSession();
    const sessionReady = isSessionChecked && !sessionLoading && !!sessionUser;
    const [serverStatus, setServerStatus] = useState('unknown');
    const [wingsUptime, setWingsUptime] = useState<string>('');
    const [showLogDialog, setShowLogDialog] = useState(false);
    const [uploadedLogs, setUploadedLogs] = useState<{ id: string; url: string; raw: string } | null>(null);

    useEffect(() => {
        hasRequestedLogsRef.current = false;
        hasInitializedStatus.current = false;
        setServerStatus('unknown');
    }, [serverUuid]);

    useEffect(() => {
        if (hasInitializedStatus.current) return;
        const seed = server?.stats?.state || server?.status;
        if (!seed) return;
        const timer = setTimeout(() => {
            setServerStatus(seed);
            setLiveStatus(seed);
            hasInitializedStatus.current = true;
        }, 0);
        return () => clearTimeout(timer);
    }, [server?.stats?.state, server?.status, setLiveStatus]);

    const [cpuData, setCpuData] = useState<Array<{ timestamp: number; value: number }>>([]);
    const [memoryData, setMemoryData] = useState<Array<{ timestamp: number; value: number }>>([]);
    const [diskData, setDiskData] = useState<Array<{ timestamp: number; value: number }>>([]);
    const [networkData, setNetworkData] = useState<Array<{ timestamp: number; value: number; rx: number; tx: number }>>(
        [],
    );
    const [diskIoData, setDiskIoData] = useState<Array<{ timestamp: number; value: number }>>([]);
    const maxDataPoints = 60;

    const [currentCpu, setCurrentCpu] = useState(0);
    const [currentMemory, setCurrentMemory] = useState(0);
    const [currentDisk, setCurrentDisk] = useState(0);
    // Disk usage is known once either live stats or the resources endpoint reported it. The
    // daemon only streams stats while the server runs, so an offline server used to show 0.
    const [diskKnown, setDiskKnown] = useState(false);
    const lastLiveDiskAtRef = useRef(0);
    const [currentNetworkRx, setCurrentNetworkRx] = useState(0);
    const [currentNetworkTx, setCurrentNetworkTx] = useState(0);
    const [networkRxTotal, setNetworkRxTotal] = useState(0);
    const [networkTxTotal, setNetworkTxTotal] = useState(0);
    const [currentDiskIoRead, setCurrentDiskIoRead] = useState(0);
    const [currentDiskIoWrite, setCurrentDiskIoWrite] = useState(0);
    const [diskIoReadTotal, setDiskIoReadTotal] = useState(0);
    const [diskIoWriteTotal, setDiskIoWriteTotal] = useState(0);
    const [diskIoReported, setDiskIoReported] = useState(false);

    const [consoleFilters, setConsoleFilters] = useState<ConsoleFilterRule[]>([]);
    const hasLoadedFilters = useRef(false);

    const isPopout = searchParams?.get('consolePopout') === '1';

    useEffect(() => {
        if (!serverUuid) return;
        hasLoadedFilters.current = false;
        try {
            const stored = localStorage.getItem(`featherpanel_console_filters_${serverUuid}`);
            if (stored) {
                const parsed = JSON.parse(stored) as ConsoleFilterRule[];
                setConsoleFilters(parsed);
            } else {
                setConsoleFilters([]);
            }
        } catch {
            setConsoleFilters([]);
        } finally {
            hasLoadedFilters.current = true;
        }
    }, [serverUuid]);

    useEffect(() => {
        if (!serverUuid || !hasLoadedFilters.current) return;
        try {
            localStorage.setItem(`featherpanel_console_filters_${serverUuid}`, JSON.stringify(consoleFilters));
        } catch {}
    }, [serverUuid, consoleFilters]);

    const {
        processLog,
        eulaOpen,
        setEulaOpen,
        javaVersionOpen,
        setJavaVersionOpen,
        pidLimitOpen,
        setPidLimitOpen,
        detectedData,
    } = useFeatureDetector();

    const canConnect = hasPermission('websocket.connect');
    const isServerSuspended = server?.suspended === 1 || server?.status === 'suspended';
    const shouldConnectToWings = canConnect && !isServerSuspended;

    // Disk usage for stopped servers (no live stats): ask the daemon directly, then every minute
    // while live stats are not flowing.
    useEffect(() => {
        if (!shouldConnectToWings || !serverUuid) return;
        let cancelled = false;
        const load = async () => {
            if (Date.now() - lastLiveDiskAtRef.current < 60_000) return;
            try {
                const { data } = await axios.get<{
                    success: boolean;
                    data: { disk_bytes: number | null };
                }>(`/api/user/servers/${serverUuid}/resources`);
                if (cancelled || !data.success || data.data.disk_bytes == null) return;
                if (Date.now() - lastLiveDiskAtRef.current < 60_000) return;
                const diskMiB = Number(data.data.disk_bytes) / (1024 * 1024);
                setCurrentDisk(diskMiB);
                setDiskKnown(true);
                // The performance chart reads its current value from the history, so feed it too.
                setDiskData((prev) => [...prev, { timestamp: Date.now(), value: diskMiB }].slice(-maxDataPoints));
            } catch {
                // Node unreachable: keep the pending state.
            }
        };
        void load();
        const timer = window.setInterval(() => void load(), 60_000);
        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [shouldConnectToWings, serverUuid, maxDataPoints]);

    const { fetchWidgets, getWidgets } = usePluginWidgets('server-console');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const compiledConsoleFilters = useMemo(() => {
        return consoleFilters
            .filter((rule) => rule.enabled && rule.pattern)
            .map((rule) => {
                try {
                    return {
                        ...rule,
                        regex: new RegExp(rule.pattern, rule.flags || 'g'),
                    };
                } catch {
                    return null;
                }
            })
            .filter((rule): rule is ConsoleFilterRule & { regex: RegExp } => rule !== null);
    }, [consoleFilters]);

    const handleConsoleOutput = useCallback(
        (output: string) => {
            const applyFilters = (text: string): string => {
                if (!compiledConsoleFilters.length) return text;

                const colorToAnsi: Record<NonNullable<ConsoleFilterRule['color']>, string> = {
                    red: '\u001b[31m',
                    green: '\u001b[32m',
                    yellow: '\u001b[33m',
                    blue: '\u001b[34m',
                    magenta: '\u001b[35m',
                    cyan: '\u001b[36m',
                    gray: '\u001b[90m',
                };

                const resetAnsi = '\u001b[0m';

                return text
                    .split('\n')
                    .map((line) => {
                        let currentLine: string | null = line;

                        for (const rule of compiledConsoleFilters) {
                            if (currentLine === null) continue;

                            // Reset lastIndex for global regexes reused across lines
                            rule.regex.lastIndex = 0;

                            if (rule.type === 'hide') {
                                if (rule.regex.test(currentLine)) {
                                    currentLine = null;
                                    break;
                                }
                            } else if (rule.type === 'replace') {
                                currentLine = currentLine.replace(
                                    rule.regex,
                                    rule.replacement !== undefined ? rule.replacement : '',
                                );
                            } else if (rule.type === 'color') {
                                const color = rule.color || 'yellow';
                                const ansiColor = colorToAnsi[color];
                                currentLine = currentLine.replace(rule.regex, (match) => {
                                    return `${ansiColor}${match}${resetAnsi}`;
                                });
                            }
                        }

                        return currentLine;
                    })
                    .filter((line) => line !== null)
                    .join('\n');
            };

            const rebranded = replaceLegacyPanelNameInConsoleOutput(output, consoleAppDisplayName);
            const filtered = applyFilters(rebranded);
            if (!filtered) {
                return;
            }

            processLog(filtered);
            writeConsoleLine(filtered);
        },
        [processLog, compiledConsoleFilters, consoleAppDisplayName, writeConsoleLine],
    );

    const handleStatusUpdate = useCallback(
        (status: string) => {
            setServerStatus(status);
            setLiveStatus(status);
            if (pendingActionResolveRef.current) {
                pendingActionResolveRef.current();
                pendingActionResolveRef.current = null;
            }
        },
        [setLiveStatus],
    );

    const handleStatsUpdate = useCallback(
        (stats: WingsStats) => {
            const timestamp = new Date().getTime();
            // Light EMA so bursty Wings samples don't make rates / charts jump every tick.
            const smoothRate = (previous: number, next: number, alpha = 0.35) => previous * (1 - alpha) + next * alpha;

            if (stats.state) {
                setServerStatus(stats.state);
                setLiveStatus(stats.state);
            }

            if (stats.uptime) {
                setWingsUptime(formatUptime(stats.uptime));
            }

            if (stats.cpu_absolute !== undefined && stats.cpu_absolute !== null) {
                const cpuValue = Number(stats.cpu_absolute) || 0;
                setCurrentCpu(cpuValue);
                setCpuData((prev) => {
                    const newData = [...prev, { timestamp, value: cpuValue }];
                    return newData.slice(-maxDataPoints);
                });
            }

            if (stats.memory_bytes !== undefined && stats.memory_bytes !== null) {
                const memoryMiB = Number(stats.memory_bytes) / (1024 * 1024);
                setCurrentMemory(memoryMiB);
                setMemoryData((prev) => {
                    const newData = [...prev, { timestamp, value: memoryMiB }];
                    return newData.slice(-maxDataPoints);
                });
            }

            if (stats.disk_bytes !== undefined && stats.disk_bytes !== null) {
                const diskMiB = Number(stats.disk_bytes) / (1024 * 1024);
                lastLiveDiskAtRef.current = Date.now();
                setCurrentDisk(diskMiB);
                setDiskKnown(true);
                setDiskData((prev) => {
                    const newData = [...prev, { timestamp, value: diskMiB }];
                    return newData.slice(-maxDataPoints);
                });
            }

            if (stats.network && stats.network.rx_bytes !== undefined && stats.network.tx_bytes !== undefined) {
                const currentRxBytes = Number(stats.network.rx_bytes);
                const currentTxBytes = Number(stats.network.tx_bytes);
                const now = new Date().getTime();

                setNetworkRxTotal(Math.max(0, currentRxBytes));
                setNetworkTxTotal(Math.max(0, currentTxBytes));

                if (prevNetworkRef.current.timestamp > 0) {
                    const timeDiff = (now - prevNetworkRef.current.timestamp) / 1000;
                    if (timeDiff > 0) {
                        const rxRate = Math.max(0, currentRxBytes - prevNetworkRef.current.rx) / timeDiff;
                        const txRate = Math.max(0, currentTxBytes - prevNetworkRef.current.tx) / timeDiff;

                        smoothNetworkRef.current = {
                            rx: smoothRate(smoothNetworkRef.current.rx, rxRate),
                            tx: smoothRate(smoothNetworkRef.current.tx, txRate),
                        };

                        setCurrentNetworkRx(smoothNetworkRef.current.rx);
                        setCurrentNetworkTx(smoothNetworkRef.current.tx);

                        // Snapshot once so value, rx and tx of a point always match, even if another
                        // stats tick updates the ref before React runs the updater.
                        const { rx, tx } = smoothNetworkRef.current;
                        const totalRate = rx + tx;
                        setNetworkData((prev) => {
                            const newData = [
                                ...prev,
                                {
                                    timestamp,
                                    value: totalRate,
                                    rx,
                                    tx,
                                },
                            ];
                            return newData.slice(-maxDataPoints);
                        });
                    }
                }

                prevNetworkRef.current = {
                    rx: currentRxBytes,
                    tx: currentTxBytes,
                    timestamp: now,
                };
            }

            if (stats.disk_io?.read_bytes !== undefined && stats.disk_io?.write_bytes !== undefined) {
                const currentReadBytes = Number(stats.disk_io.read_bytes);
                const currentWriteBytes = Number(stats.disk_io.write_bytes);
                const now = new Date().getTime();

                setDiskIoReported(true);
                setDiskIoReadTotal(Math.max(0, currentReadBytes));
                setDiskIoWriteTotal(Math.max(0, currentWriteBytes));

                if (prevDiskIoRef.current.timestamp > 0) {
                    const timeDiff = (now - prevDiskIoRef.current.timestamp) / 1000;
                    if (timeDiff > 0) {
                        const readRate = Math.max(0, currentReadBytes - prevDiskIoRef.current.read) / timeDiff;
                        const writeRate = Math.max(0, currentWriteBytes - prevDiskIoRef.current.write) / timeDiff;

                        smoothDiskIoRef.current = {
                            read: smoothRate(smoothDiskIoRef.current.read, readRate),
                            write: smoothRate(smoothDiskIoRef.current.write, writeRate),
                        };

                        setCurrentDiskIoRead(smoothDiskIoRef.current.read);
                        setCurrentDiskIoWrite(smoothDiskIoRef.current.write);

                        const totalRate = smoothDiskIoRef.current.read + smoothDiskIoRef.current.write;
                        setDiskIoData((prev) => {
                            const newData = [...prev, { timestamp, value: totalRate }];
                            return newData.slice(-maxDataPoints);
                        });
                    }
                }

                prevDiskIoRef.current = {
                    read: currentReadBytes,
                    write: currentWriteBytes,
                    timestamp: now,
                };
            }
        },
        [setLiveStatus],
    );

    const handleInstallOutput = useCallback(
        (output: string) => {
            writeConsoleLine(replaceLegacyPanelNameInConsoleOutput(output, consoleAppDisplayName));
        },
        [consoleAppDisplayName, writeConsoleLine],
    );

    const handleInstallStarted = useCallback(() => {
        writeConsoleLine('\u001b[33m[FeatherPanel] Install started...\u001b[0m');
    }, [writeConsoleLine]);

    const handleInstallCompleted = useCallback(() => {
        writeConsoleLine('\u001b[32m[FeatherPanel] Install completed.\u001b[0m');
    }, [writeConsoleLine]);

    const handleCommandSuggestions = useCallback((response: CommandSuggestResponse) => {
        terminalRef.current?.applyCommandSuggestions(response);
    }, []);

    const { connectionStatus, sendCommand, suggestCommand, sendPowerAction, requestStats, requestLogs } =
        useWingsWebSocket({
            serverUuid,
            connect: shouldConnectToWings,
            onConsoleOutput: handleConsoleOutput,
            onStatus: handleStatusUpdate,
            onStats: handleStatsUpdate,
            onInstallOutput: handleInstallOutput,
            onInstallStarted: handleInstallStarted,
            onInstallCompleted: handleInstallCompleted,
            onCommandSuggestions: handleCommandSuggestions,
        });

    useEffect(() => {
        if (connectionStatus !== 'connected' || !requestStats) return;

        requestStats();

        if (!hasRequestedLogsRef.current) {
            hasRequestedLogsRef.current = true;
            requestLogs();
        }

        const interval = setInterval(() => {
            requestStats();
        }, 5000);

        // Browsers throttle timers in background tabs; ask once more as soon as the tab is
        // visible again so the charts do not stay frozen after switching back.
        const requestOnVisible = () => {
            if (document.visibilityState === 'visible') {
                requestStats();
            }
        };
        document.addEventListener('visibilitychange', requestOnVisible);
        window.addEventListener('focus', requestOnVisible);

        return () => {
            clearInterval(interval);
            document.removeEventListener('visibilitychange', requestOnVisible);
            window.removeEventListener('focus', requestOnVisible);
        };
    }, [connectionStatus, requestStats, requestLogs]);

    // Allow log history re-fetch after a full reconnect (token refresh / drop)
    useEffect(() => {
        if (connectionStatus === 'disconnected' || connectionStatus === 'error') {
            hasRequestedLogsRef.current = false;
        }
    }, [connectionStatus]);

    useEffect(() => {
        if (cpuData.length === 0) {
            const timer = setTimeout(() => {
                const timestamp = Date.now();
                setCpuData([{ timestamp, value: 0 }]);
                setMemoryData([{ timestamp, value: 0 }]);
                setDiskData([{ timestamp, value: 0 }]);
                setNetworkData([{ timestamp, value: 0, rx: 0, tx: 0 }]);
                setDiskIoData([{ timestamp, value: 0 }]);
            }, 0);
            return () => clearTimeout(timer);
        }
    }, [cpuData.length]);

    const handlePowerAction = useCallback(
        async (action: 'start' | 'stop' | 'restart' | 'kill') => {
            if (connectionStatus !== 'connected') {
                toast.error(t('servers.console.connection.disconnected_hint'));
                return;
            }

            const finalAction = await runServerPowerHooks(action, {
                uuid: serverUuid,
                uuidShort: server?.uuidShort ?? null,
                killMessage: t('ui.components.server.serverConsolePage.killServer'),
            });
            if (!finalAction) return;

            setServerStatus(POWER_OPTIMISTIC_STATUS[finalAction]);
            setLiveStatus(POWER_OPTIMISTIC_STATUS[finalAction]);

            return new Promise<void>((resolve) => {
                if (pendingActionResolveRef.current) {
                    pendingActionResolveRef.current();
                }
                pendingActionResolveRef.current = resolve;
                void sendPowerAction(finalAction)
                    .then(() => emitServerPowerResult(serverUuid, finalAction))
                    .catch((err: unknown) => emitServerPowerResult(serverUuid, finalAction, err ?? 'error'))
                    .finally(() => {
                        if (pendingActionResolveRef.current === resolve) {
                            pendingActionResolveRef.current();
                            pendingActionResolveRef.current = null;
                        }
                    });

                setTimeout(() => {
                    if (pendingActionResolveRef.current === resolve) {
                        pendingActionResolveRef.current();
                        pendingActionResolveRef.current = null;
                    }
                }, 2000);
            });
        },
        [connectionStatus, sendPowerAction, setLiveStatus, t, serverUuid, server?.uuidShort],
    );

    const handleUploadLogs = useCallback(() => {
        if (!serverUuid) {
            return;
        }

        const promise = axios
            .post<{
                success: boolean;
                data?: { id: string; url: string; raw: string };
                message?: string;
            }>(`/api/user/servers/${serverUuid}/logs/upload`)
            .then(({ data }) => {
                if (!data.success || !data.data) {
                    throw new Error(getApiErrorMessageFromPayload(data, t, 'servers.console.logs.upload_failed'));
                }
                return data;
            });

        toast.promise(promise, {
            loading: t('servers.console.logs.uploading'),
            success: (data) => {
                setUploadedLogs(data.data ?? null);
                setShowLogDialog(true);
                return t('servers.console.logs.upload_success');
            },
            error: (error) => {
                if (error instanceof Error) {
                    return error.message;
                }
                return t('servers.console.logs.upload_failed');
            },
        });
    }, [serverUuid, t]);

    useEffect(() => {
        if (!server) return;
        void import('@/lib/plugin-sdk/event-bus').then(({ pluginEventBus }) =>
            import('@/lib/plugin-sdk/ids').then(({ FP_EVENTS }) => {
                pluginEventBus.emit(FP_EVENTS.SERVER_CONSOLE_READY, {
                    uuid: server.uuid,
                    uuidShort: server.uuidShort ?? serverUuid,
                });
            }),
        );
    }, [server, serverUuid]);

    const getConnectionStatusInfo = () => {
        switch (connectionStatus) {
            case 'connecting':
                return {
                    icon: Loader2,
                    message: t('servers.console.connection.connecting'),
                    hint: t('servers.console.connection.info'),
                    color: 'text-blue-500',
                    bgColor: 'bg-blue-500/10 border-blue-500/20',
                    iconClass: 'animate-spin',
                };
            case 'connected':
                return {
                    icon: Wifi,
                    message: t('servers.console.connection.connected'),
                    hint: t('servers.console.connection.info'),
                    color: 'text-emerald-500',
                    bgColor: 'bg-emerald-500/10 border-emerald-500/20',
                    iconClass: '',
                };
            case 'error':
                return {
                    icon: AlertTriangle,
                    message: t('servers.console.connection.error'),
                    hint: t('servers.console.connection.error_hint'),
                    color: 'text-amber-600 dark:text-amber-400',
                    bgColor: 'bg-amber-500/10 border-amber-500/20',
                    iconClass: '',
                };
            default:
                return {
                    icon: WifiOff,
                    message: t('servers.console.connection.disconnected'),
                    hint: t('servers.console.connection.disconnected_hint'),
                    color: 'text-amber-600 dark:text-amber-400',
                    bgColor: 'bg-amber-500/10 border-amber-500/20',
                    iconClass: '',
                };
        }
    };

    if (permissionsLoading || !sessionReady) {
        return (
            <div className='flex min-h-screen items-center justify-center'>
                <div className='flex flex-col items-center gap-4'>
                    <Loader2 className='text-primary h-8 w-8 animate-spin' />
                    <p className='text-muted-foreground'>{t('servers.console.loading')}</p>
                </div>
            </div>
        );
    }

    if (!server) {
        return (
            <div className='flex min-h-screen items-center justify-center'>
                <div className='text-center'>
                    <AlertTriangle className='text-muted-foreground mx-auto mb-3 h-6 w-6' />
                    <h2 className='mb-2 text-lg font-semibold'>{t('servers.console.not_found.title')}</h2>
                    <p className='text-muted-foreground'>{t('servers.console.not_found.message')}</p>
                </div>
            </div>
        );
    }

    const connectionInfo = getConnectionStatusInfo();
    const serverHost =
        server.subdomain && server.subdomain.domain && server.subdomain.subdomain
            ? `${server.subdomain.subdomain}.${server.subdomain.domain}`
            : server.subdomain_requirement?.enforced
              ? ''
              : server.allocation?.ip_alias || server.allocation?.ip || '';

    if (isPopout) {
        return (
            <div className='bg-background min-h-screen p-4'>
                <div className='mx-auto flex h-full max-w-6xl flex-col'>
                    {shouldConnectToWings ? (
                        <Suspense fallback={<ConsoleTerminalFallback />}>
                            <ServerTerminal
                                ref={attachTerminal}
                                onSendCommand={sendCommand}
                                onSuggestCommand={suggestCommand}
                                canSendCommands={connectionStatus === 'connected' && hasPermission('control.console')}
                                serverStatus={serverStatus}
                                filters={consoleFilters}
                                onFiltersChange={setConsoleFilters}
                                fullHeight
                                showPopoutButton={false}
                                onUploadLogs={
                                    canConnect && hasPermission('activity.read') ? handleUploadLogs : undefined
                                }
                            />
                        </Suspense>
                    ) : (
                        <div
                            role='status'
                            className='fp-surface-inset mt-24 flex w-full max-w-lg items-center gap-2.5 self-center rounded-lg border px-3 py-2 text-sm'
                        >
                            <AlertTriangle className='h-4 w-4 shrink-0 text-amber-500' />
                            <span className='font-medium'>{t('serverConsole.subuserNoAccess')}</span>
                        </div>
                    )}
                </div>
            </div>
        );
    }

    const statsBeside = statsLayout === 'side';
    const statsPanel = shouldConnectToWings ? (
        <ServerConsoleStats
            orientation={statsBeside ? 'column' : 'band'}
            className={statsBeside ? 'xl:flex-1' : undefined}
            statsReady={connectionStatus === 'connected'}
            diskReady={diskKnown || connectionStatus === 'connected'}
            cpuUsage={currentCpu}
            memoryUsage={currentMemory}
            diskUsage={currentDisk}
            cpuLimit={server.cpu || 0}
            memoryLimit={server.memory || 0}
            diskLimit={server.disk || 0}
            networkRx={currentNetworkRx}
            networkTx={currentNetworkTx}
            networkRxTotal={networkRxTotal}
            networkTxTotal={networkTxTotal}
            cpuData={cpuData}
            memoryData={memoryData}
            diskData={diskData}
            networkData={networkData}
            diskIo={
                diskIoReported
                    ? {
                          read: currentDiskIoRead,
                          write: currentDiskIoWrite,
                          readTotal: diskIoReadTotal,
                          writeTotal: diskIoWriteTotal,
                          data: diskIoData,
                      }
                    : null
            }
        />
    ) : null;
    // Without a daemon connection there are no stats, so the page keeps the stacked layout.
    const sideLayout = statsBeside && statsPanel !== null;
    // Player list and bandwidth only render when the server has them; the wrapper collapses otherwise.
    const infoCards = (
        <>
            <PlayerStatusWidget uuidShort={serverUuid} />
            <ServerBandwidthUsageCard uuidShort={serverUuid} node={server.node} />
        </>
    );

    return (
        <div className='space-y-6 pb-12'>
            <WidgetRenderer widgets={getWidgets('server-console', 'top-of-page')} />

            <ServerHeader
                serverName={server.name}
                description={server.description}
                serverStatus={serverStatus}
                address={serverHost}
                port={server.allocation?.port || null}
                uptime={connectionStatus === 'connected' && serverStatus === 'running' ? wingsUptime : undefined}
                expiresAt={server.expires_at}
                nodeLocation={server.location?.name}
                nodeLocationFlag={server.location?.flag_code}
                nodeName={server.node?.name}
                bannerUrl={server.spell?.banner}
                spellName={server.spell?.name}
                bannerStyle={resolveServerSpellBannerStyle(settings)}
                canStart={hasPermission('control.start')}
                canStop={hasPermission('control.stop')}
                canRestart={hasPermission('control.restart')}
                canKill={hasPermission('control.stop')}
                connectionLive={connectionStatus === 'connected'}
                onStart={() => handlePowerAction('start')}
                onStop={() => handlePowerAction('stop')}
                onRestart={() => handlePowerAction('restart')}
                onKill={() => handlePowerAction('kill')}
                trend={
                    history ? (
                        <ResourceTrendStrip
                            cpu={history.cpu}
                            memory={history.memory}
                            cpuLimit={server.cpu || 0}
                            memoryLimit={(server.memory || 0) * 1024 * 1024}
                            size='header'
                        />
                    ) : null
                }
            />

            <ServerQuickActions uuidShort={serverUuid} />

            <PluginSlot id='toolbar.server-header' showActions className='w-full' />
            <PluginSlot id='toolbar.server-console' showActions className='w-full' />

            <WidgetRenderer widgets={getWidgets('server-console', 'after-header')} />

            {!statsBeside && statsPanel}

            {/*
              Side layout from xl up: console on the left across both rows, stats (growing) and the
              player / bandwidth cards stacked on the right. Below xl: stats, console, then the cards.
            */}
            <div
                className={cn(
                    sideLayout &&
                        'grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_18rem] xl:grid-rows-[1fr_auto] 2xl:grid-cols-[minmax(0,1fr)_20rem]',
                )}
            >
                {sideLayout && <div className='flex min-w-0 flex-col xl:col-start-2 xl:row-start-1'>{statsPanel}</div>}
                <div
                    className={cn(
                        'flex min-w-0 flex-col gap-4',
                        sideLayout && 'xl:col-start-1 xl:row-span-2 xl:row-start-1',
                    )}
                >
                    {/* Disconnected/error cable message lives in ServerNodeConnectionBanner (layout). */}
                    {shouldConnectToWings && connectionStatus === 'connecting' && (
                        <div
                            role='status'
                            className='border-border flex min-w-0 items-center gap-2.5 rounded-lg border px-3 py-2 text-sm'
                        >
                            <connectionInfo.icon
                                className={`h-4 w-4 shrink-0 ${connectionInfo.color} ${connectionInfo.iconClass}`}
                            />
                            <span className='text-foreground font-medium'>{connectionInfo.message}</span>
                            <span className='text-muted-foreground hidden truncate sm:inline'>
                                {connectionInfo.hint}
                            </span>
                        </div>
                    )}

                    <WidgetRenderer widgets={getWidgets('server-console', 'after-wings-status')} />

                    {!canConnect && (
                        <div
                            role='status'
                            className='fp-surface-inset flex items-center gap-2.5 rounded-lg border px-3 py-2 text-sm'
                        >
                            <AlertTriangle className='h-4 w-4 shrink-0 text-amber-500' />
                            <span className='font-medium'>{t('serverConsole.subuserNoAccess')}</span>
                        </div>
                    )}

                    <WidgetRenderer widgets={getWidgets('server-console', 'before-terminal')} />

                    {canConnect && isServerSuspended && (
                        <div
                            role='status'
                            className='fp-surface-inset flex items-center gap-2.5 rounded-lg border px-3 py-2 text-sm'
                        >
                            <AlertTriangle className='h-4 w-4 shrink-0 text-amber-500' />
                            <span className='font-medium'>{t('servers.status.suspended')}</span>
                            <span className='text-muted-foreground truncate'>
                                {t('servers.console.connection.disconnected')}
                            </span>
                        </div>
                    )}

                    {hasPermission('settings.reinstall') &&
                        (serverStatus === 'installing' || server.status === 'installing') &&
                        supportsDaemonFeature(server.node?.capabilities, 'install_abort', server.node?.daemon_type) && (
                            <InstallAbortBanner uuidShort={serverUuid} />
                        )}

                    {shouldConnectToWings &&
                        hasPermission('control.console') &&
                        isEnabledUnlessExplicitlyFalse(settings?.server_command_snippets_enabled) && (
                            <CommandSnippetsBar
                                spellUuid={server.spell?.uuid ?? null}
                                canRun={connectionStatus === 'connected'}
                                onRun={sendCommand}
                            />
                        )}

                    {shouldConnectToWings && (
                        // Tall enough to read logs without scrolling the page; with the stats beside it there is
                        // no band above, so it can take that height too.
                        <div
                            className={cn(
                                'flex h-[min(70dvh,40rem)] min-h-[22rem] flex-col',
                                statsBeside
                                    ? 'xl:h-[max(34rem,calc(100dvh-17rem))]'
                                    : 'xl:h-[max(34rem,calc(100dvh-24rem))]',
                            )}
                        >
                            <Suspense fallback={<ConsoleTerminalFallback />}>
                                <ServerTerminal
                                    ref={attachTerminal}
                                    onSendCommand={sendCommand}
                                    onSuggestCommand={suggestCommand}
                                    canSendCommands={
                                        connectionStatus === 'connected' && hasPermission('control.console')
                                    }
                                    serverStatus={serverStatus}
                                    filters={consoleFilters}
                                    onFiltersChange={setConsoleFilters}
                                    fillContainer
                                    onUploadLogs={
                                        canConnect && hasPermission('activity.read') ? handleUploadLogs : undefined
                                    }
                                    statsBeside={statsBeside}
                                    onStatsBesideChange={(beside) => setStatsLayout(beside ? 'side' : 'top')}
                                />
                            </Suspense>
                        </div>
                    )}

                    <WidgetRenderer widgets={getWidgets('server-console', 'after-terminal')} />
                </div>
                {sideLayout && (
                    <div className='flex min-w-0 flex-col gap-4 empty:hidden xl:col-start-2 xl:row-start-2'>
                        {infoCards}
                        <WidgetRenderer widgets={getWidgets('server-console', 'under-server-info-cards')} />
                    </div>
                )}
            </div>

            {!sideLayout && (
                <>
                    <div className='grid grid-cols-1 gap-4 empty:hidden lg:grid-cols-2'>{infoCards}</div>
                    <WidgetRenderer widgets={getWidgets('server-console', 'under-server-info-cards')} />
                </>
            )}

            {hasPermission('control.console') && (
                <ServerCrashCard
                    uuidShort={serverUuid}
                    status={serverStatus}
                    canToggle={hasPermission('control.restart')}
                />
            )}
            <WidgetRenderer widgets={getWidgets('server-console', 'before-performance')} />
            {shouldConnectToWings && (
                <Suspense fallback={null}>
                    <ServerResourceGraphsLazy
                        uuidShort={serverUuid}
                        cpuLimit={server.cpu || 0}
                        memoryLimit={server.memory || 0}
                        diskLimit={server.disk || 0}
                    />
                </Suspense>
            )}
            <WidgetRenderer widgets={getWidgets('server-console', 'after-performance')} />

            <WidgetRenderer widgets={getWidgets('server-console', 'bottom-of-page')} />

            <Dialog open={showLogDialog} onOpenChange={setShowLogDialog}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('servers.console.logs.uploaded_title')}</DialogTitle>
                        <DialogDescription>{t('servers.console.logs.uploaded_description')}</DialogDescription>
                    </DialogHeader>
                    {uploadedLogs && uploadedLogs.url && (
                        <div className='space-y-2 pt-4'>
                            <div className='flex gap-2'>
                                <Input value={uploadedLogs.url} readOnly />
                                <Button
                                    aria-label={t('common.copy')}
                                    size='icon'
                                    variant='outline'
                                    onClick={() => {
                                        if (uploadedLogs.url) {
                                            copyToClipboard(uploadedLogs.url);
                                            toast.success(t('servers.console.logs.url_copied'));
                                        }
                                    }}
                                >
                                    <Copy className='h-4 w-4' />
                                </Button>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {server && (
                <>
                    <EulaDialog
                        isOpen={eulaOpen}
                        onClose={() => setEulaOpen(false)}
                        server={server}
                        onAccepted={() => {}}
                    />
                    <JavaVersionDialog
                        isOpen={javaVersionOpen}
                        onClose={() => setJavaVersionOpen(false)}
                        server={server}
                        detectedIssue={
                            detectedData.javaVersion &&
                            (detectedData.javaVersion as { detectedVersion?: string }).detectedVersion
                                ? t('features.javaVersion.detectedVersion', {
                                      version:
                                          (detectedData.javaVersion as { detectedVersion?: string }).detectedVersion ||
                                          '',
                                  })
                                : undefined
                        }
                    />
                    <PidLimitDialog isOpen={pidLimitOpen} onClose={() => setPidLimitOpen(false)} server={server} />
                </>
            )}
        </div>
    );
}
