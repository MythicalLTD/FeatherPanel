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

import { useCallback, useEffect, useMemo, useState } from 'react';
import { usePathname } from 'next/navigation';
import {
    Activity,
    BookOpen,
    Bug,
    CheckCircle2,
    Copy,
    Cpu,
    Database,
    ExternalLink,
    Gauge,
    HardDrive,
    Loader2,
    Network,
    Radio,
    Server,
    RefreshCw,
    Terminal,
    Trash2,
    Wrench,
    X,
    XCircle,
    Zap,
} from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Dialog } from '@/components/ui/dialog';
import { PanelDebugLogsSection } from '@/components/global-search/PanelDebugLogsSection';
import { PanelDebugApiSection } from '@/components/global-search/PanelDebugApiSection';
import { PanelDebugServerSection } from '@/components/global-search/PanelDebugServerSection';
import { usePanelDebug } from '@/contexts/PanelDebugContext';
import { useSession } from '@/contexts/SessionContext';
import { useSettings } from '@/contexts/SettingsContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDeveloperMode } from '@/hooks/useDeveloperMode';
import {
    runNetworkProbes,
    runPanelBenchmarkSuite,
    type BenchmarkResult,
    type NetworkProbe,
} from '@/lib/panel-debug-benchmarks';
import { buildPanelDebugSnapshot } from '@/lib/panel-debug-snapshot';
import Permissions from '@/lib/permissions';
import { copyToClipboard, cn } from '@/lib/utils';
import { toast } from 'sonner';

type DebugSection =
    'panel' | 'overview' | 'diagnostics' | 'benchmarks' | 'logs' | 'storage' | 'network' | 'api' | 'tools';

type StorageRow = { key: string; size: number; preview: string; store: 'local' | 'session' };

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function readStorageRows(store: Storage): StorageRow[] {
    const rows: StorageRow[] = [];
    for (let i = 0; i < store.length; i += 1) {
        const key = store.key(i);
        if (!key) continue;
        const value = store.getItem(key) ?? '';
        rows.push({
            key,
            size: new Blob([value]).size,
            preview: value.length > 160 ? `${value.slice(0, 160)}…` : value,
            store: store === localStorage ? 'local' : 'session',
        });
    }
    return rows.sort((a, b) => b.size - a.size);
}

type NavItem = { id: DebugSection; label: string; icon: typeof Bug; group: 'browser' | 'server' | 'tools' };

/** One fact about this session: a label over a monospace value that wraps instead of truncating. */
function Fact({ label, value, hint }: { label: string; value: string; hint?: string }) {
    return (
        <div className='min-w-0 px-4 py-3'>
            <dt className='text-muted-foreground text-xs'>{label}</dt>
            <dd className='text-foreground mt-1 font-mono text-[13px] break-all tabular-nums'>{value}</dd>
            {hint ? (
                <dd className='text-muted-foreground mt-0.5 truncate text-xs' title={hint}>
                    {hint}
                </dd>
            ) : null}
        </div>
    );
}

function SectionNav({
    active,
    onChange,
    items,
    groupLabels,
}: {
    active: DebugSection;
    onChange: (section: DebugSection) => void;
    items: NavItem[];
    groupLabels: Record<NavItem['group'], string>;
}) {
    const groups = (['browser', 'server', 'tools'] as const)
        .map((group) => ({ group, items: items.filter((item) => item.group === group) }))
        .filter((g) => g.items.length > 0);

    return (
        <nav className='flex flex-col gap-4 p-3'>
            {groups.map(({ group, items: groupItems }) => (
                <div key={group}>
                    <p className='text-muted-foreground/80 mb-1 px-2.5 text-[11px] font-medium'>{groupLabels[group]}</p>
                    <ul className='flex flex-col gap-px'>
                        {groupItems.map((item) => {
                            const Icon = item.icon;
                            const selected = active === item.id;
                            const shortcut = items.indexOf(item) + 1;
                            return (
                                <li key={item.id}>
                                    <button
                                        type='button'
                                        onClick={() => onChange(item.id)}
                                        aria-current={selected ? 'page' : undefined}
                                        className={cn(
                                            'focus-visible:ring-ring flex w-full items-center gap-2.5 rounded-md px-2.5 py-1.5 text-left text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                            selected
                                                ? 'bg-muted text-foreground font-medium'
                                                : 'text-muted-foreground hover:bg-muted/50 hover:text-foreground',
                                        )}
                                    >
                                        <Icon
                                            className={cn('h-4 w-4 shrink-0', selected ? 'text-primary' : 'opacity-70')}
                                        />
                                        <span className='flex-1 truncate'>{item.label}</span>
                                        {shortcut <= 9 ? (
                                            <kbd className='text-muted-foreground/70 font-mono text-[11px]'>
                                                {shortcut}
                                            </kbd>
                                        ) : null}
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            ))}
        </nav>
    );
}

function ProbeStatusBadge({ ok }: { ok: boolean }) {
    const { t } = useTranslation();
    return ok ? (
        <span className='inline-flex items-center gap-1 text-xs font-medium text-emerald-600'>
            <CheckCircle2 className='h-3.5 w-3.5' />
            {t('ui.components.globalSearch.panelDebugConsole.oK')}
        </span>
    ) : (
        <span className='text-destructive inline-flex items-center gap-1 text-xs font-medium'>
            <XCircle className='h-3.5 w-3.5' />
            {t('ui.components.globalSearch.panelDebugConsole.fail')}
        </span>
    );
}

export default function PanelDebugConsole() {
    const pathname = usePathname();
    const { open, command, closeDebugConsole } = usePanelDebug();
    const { user, hasPermission } = useSession();
    const { settings } = useSettings();
    const { locale, t } = useTranslation();
    const { isDeveloperModeEnabled, loading: devLoading } = useDeveloperMode();

    const [section, setSection] = useState<DebugSection>('overview');
    const [storageRows, setStorageRows] = useState<StorageRow[]>([]);
    const [benchmarks, setBenchmarks] = useState<BenchmarkResult[]>([]);
    const [benchRunning, setBenchRunning] = useState(false);
    const [probes, setProbes] = useState<NetworkProbe[]>([]);
    const [probesRunning, setProbesRunning] = useState(false);

    const canAdminLogs = hasPermission(Permissions.ADMIN_ROOT);

    // Order matters: it is the sidebar order and the 1-9 keyboard shortcut order.
    const navItems = useMemo<NavItem[]>(
        () => [
            { id: 'overview', label: t('globalSearch.debug.tabs.overview'), icon: Bug, group: 'browser' },
            { id: 'diagnostics', label: t('globalSearch.debug.tabs.diagnostics'), icon: Cpu, group: 'browser' },
            { id: 'benchmarks', label: t('globalSearch.debug.tabs.benchmark'), icon: Gauge, group: 'browser' },
            { id: 'network', label: t('globalSearch.debug.tabs.network'), icon: Network, group: 'browser' },
            { id: 'api', label: t('globalSearch.debug.tabs.api'), icon: Radio, group: 'browser' },
            { id: 'storage', label: t('globalSearch.debug.tabs.storage'), icon: Database, group: 'browser' },
            { id: 'panel', label: t('globalSearch.debug.tabs.panel'), icon: Server, group: 'server' },
            { id: 'logs', label: t('globalSearch.debug.tabs.logs'), icon: Terminal, group: 'server' },
            { id: 'tools', label: t('globalSearch.debug.tabs.tools'), icon: Wrench, group: 'tools' },
        ],
        [t],
    );
    const groupLabels = useMemo(
        () => ({
            browser: t('globalSearch.debug.groups.browser'),
            server: t('globalSearch.debug.groups.server'),
            tools: t('globalSearch.debug.groups.tools'),
        }),
        [t],
    );
    const activeItem = navItems.find((item) => item.id === section) ?? navItems[0];

    const snapshot = useMemo(
        () =>
            buildPanelDebugSnapshot({
                pathname,
                locale,
                user,
                settings,
                storageKeys: storageRows.filter((r) => r.store === 'local').map((r) => r.key),
            }),
        [locale, pathname, settings, storageRows, user],
    );

    const refreshStorage = useCallback(() => {
        if (typeof window === 'undefined') return;
        setStorageRows([...readStorageRows(localStorage), ...readStorageRows(sessionStorage)]);
    }, []);

    useEffect(() => {
        if (!open) return;
        refreshStorage();
    }, [open, refreshStorage]);

    useEffect(() => {
        if (!open || !command.trim()) return;
        const q = command.trim().toLowerCase();
        const match = navItems.find((item) => item.id.includes(q) || item.label.toLowerCase().includes(q));
        if (match) setSection(match.id);
    }, [open, command, navItems]);

    const copySnapshot = useCallback(async () => {
        await copyToClipboard(JSON.stringify(snapshot, null, 2), t);
    }, [snapshot, t]);

    const copyText = useCallback(
        async (text: string) => {
            await copyToClipboard(text, t);
        },
        [t],
    );

    const runBenchmarks = useCallback(async () => {
        setBenchRunning(true);
        setBenchmarks([]);
        try {
            const results = await runPanelBenchmarkSuite(snapshot);
            setBenchmarks(results);
        } catch (error) {
            toast.error(error instanceof Error ? error.message : t('globalSearch.debug.benchmarkFailed'));
        } finally {
            setBenchRunning(false);
        }
    }, [snapshot, t]);

    const runProbes = useCallback(async () => {
        setProbesRunning(true);
        try {
            setProbes(await runNetworkProbes());
        } finally {
            setProbesRunning(false);
        }
    }, []);

    useEffect(() => {
        if (open && section === 'network' && probes.length === 0 && !probesRunning) {
            void runProbes();
        }
    }, [open, section, probes.length, probesRunning, runProbes]);

    const clearPanelStorage = useCallback(() => {
        if (typeof window === 'undefined') return;
        const keys = Object.keys(localStorage).filter((key) => key.startsWith('featherpanel'));
        keys.forEach((key) => localStorage.removeItem(key));
        refreshStorage();
        toast.success(t('globalSearch.debug.storageCleared', { count: String(keys.length) }));
    }, [refreshStorage, t]);

    const client = snapshot.client as {
        viewport?: { width: number; height: number; dpr: number } | null;
        timezone?: string;
        onLine?: boolean | null;
        connection?: { effectiveType?: string; rtt?: number } | null;
        memory?: { usedJSHeapSize?: number; jsHeapSizeLimit?: number } | null;
    };
    const snapshotJson = useMemo(() => JSON.stringify(snapshot, null, 2), [snapshot]);

    const runQuickProbe = useCallback(() => {
        setSection('network');
        void runProbes();
    }, [runProbes]);

    // 1-9 jump between sections, unless the user is typing in a field.
    useEffect(() => {
        if (!open || isDeveloperModeEnabled !== true) return;
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.altKey) return;
            const target = event.target as HTMLElement | null;
            if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) {
                return;
            }
            const index = Number(event.key) - 1;
            if (!Number.isInteger(index) || index < 0 || index >= navItems.length) return;
            event.preventDefault();
            setSection(navItems[index].id);
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [open, isDeveloperModeEnabled, navItems]);

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => !next && closeDebugConsole()}
            className='max-w-5xl p-0 pt-6 pb-[env(safe-area-inset-bottom)] sm:p-0'
        >
            <div className='flex h-[calc(100dvh-5rem)] flex-col sm:h-[min(88vh,52rem)]'>
                <header className='border-border/60 flex shrink-0 items-center gap-3 border-b px-4 py-3 sm:px-5'>
                    <div className='fp-icon-tile flex h-8 w-8 shrink-0 items-center justify-center rounded-md'>
                        <Terminal className='h-4 w-4' />
                    </div>
                    <div className='min-w-0 flex-1'>
                        <h2 className='text-foreground text-sm font-semibold'>{t('globalSearch.debug.title')}</h2>
                        <p className='text-muted-foreground truncate font-mono text-xs'>{pathname}</p>
                    </div>
                    <button
                        type='button'
                        onClick={closeDebugConsole}
                        className='text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:ring-ring rounded-md p-2 transition-colors focus-visible:ring-2 focus-visible:outline-none'
                        aria-label={t('common.close')}
                    >
                        <X className='h-4 w-4' />
                    </button>
                </header>

                {devLoading ? (
                    <div className='text-muted-foreground flex flex-1 items-center justify-center gap-2'>
                        <Loader2 className='h-4 w-4 animate-spin' />
                        <span className='text-sm'>{t('globalSearch.debug.loading')}</span>
                    </div>
                ) : isDeveloperModeEnabled !== true ? (
                    <div className='flex flex-1 flex-col items-center justify-center gap-2 px-8 text-center'>
                        <Bug className='text-muted-foreground mb-1 h-5 w-5' />
                        <p className='text-foreground font-medium'>{t('globalSearch.debug.disabledTitle')}</p>
                        <p className='text-muted-foreground max-w-md text-sm'>{t('globalSearch.debug.disabledHint')}</p>
                    </div>
                ) : (
                    <div className='grid min-h-0 flex-1 grid-cols-1 lg:grid-cols-[13rem_1fr]'>
                        <aside className='border-border/60 bg-muted/20 hidden min-h-0 overflow-y-auto border-r lg:block'>
                            <SectionNav
                                active={section}
                                onChange={setSection}
                                items={navItems}
                                groupLabels={groupLabels}
                            />
                        </aside>

                        <div className='flex min-h-0 flex-col'>
                            <div className='border-border/60 custom-scrollbar flex shrink-0 gap-1 overflow-x-auto border-b px-3 py-2 lg:hidden'>
                                {navItems.map((item) => (
                                    <button
                                        key={item.id}
                                        type='button'
                                        onClick={() => setSection(item.id)}
                                        className={cn(
                                            'shrink-0 rounded-md px-2.5 py-1.5 text-xs font-medium transition-colors',
                                            section === item.id
                                                ? 'bg-muted text-foreground'
                                                : 'text-muted-foreground hover:text-foreground',
                                        )}
                                    >
                                        {item.label}
                                    </button>
                                ))}
                            </div>

                            <div className='custom-scrollbar min-h-0 flex-1 overflow-y-auto p-4 sm:p-5'>
                                <h3 className='text-foreground mb-4 hidden text-base font-semibold lg:block'>
                                    {activeItem.label}
                                </h3>
                                <div key={section}>
                                    {section === 'panel' ? <PanelDebugServerSection enabled={canAdminLogs} /> : null}

                                    {section === 'overview' ? (
                                        <div className='space-y-4'>
                                            <dl className='border-border/60 [&>*]:border-border/60 grid grid-cols-1 divide-y rounded-lg border sm:grid-cols-2 sm:divide-y-0 xl:grid-cols-3 sm:[&>*]:border-b sm:[&>*:nth-last-child(-n+2)]:border-b-0 xl:[&>*:nth-last-child(-n+3)]:border-b-0'>
                                                <Fact
                                                    label={t('globalSearch.debug.fields.user')}
                                                    value={user?.username ?? '-'}
                                                    hint={user?.uuid}
                                                />
                                                <Fact
                                                    label={t('globalSearch.debug.fields.locale')}
                                                    value={locale}
                                                    hint={client.timezone}
                                                />
                                                <Fact
                                                    label={t('globalSearch.debug.fields.viewport')}
                                                    value={
                                                        client.viewport
                                                            ? `${client.viewport.width} × ${client.viewport.height} @${client.viewport.dpr}x`
                                                            : '-'
                                                    }
                                                />
                                                <Fact
                                                    label={t('globalSearch.debug.fields.connection')}
                                                    value={
                                                        client.connection?.effectiveType
                                                            ? `${client.connection.effectiveType}${client.connection.rtt != null ? ` · ${client.connection.rtt} ms` : ''}`
                                                            : '-'
                                                    }
                                                    hint={
                                                        client.onLine === false
                                                            ? t('globalSearch.debug.offline')
                                                            : t('globalSearch.debug.online')
                                                    }
                                                />
                                                <Fact
                                                    label={t('globalSearch.debug.fields.memory')}
                                                    value={
                                                        client.memory?.usedJSHeapSize
                                                            ? formatBytes(client.memory.usedJSHeapSize)
                                                            : '-'
                                                    }
                                                    hint={
                                                        client.memory?.jsHeapSizeLimit
                                                            ? t('globalSearch.debug.memoryLimit', {
                                                                  limit: formatBytes(client.memory.jsHeapSizeLimit),
                                                              })
                                                            : t('globalSearch.debug.memoryHint')
                                                    }
                                                />
                                                <Fact
                                                    label={t('globalSearch.debug.fields.storage')}
                                                    value={t('globalSearch.debug.storageCount', {
                                                        count: String(storageRows.length),
                                                    })}
                                                    hint={formatBytes(storageRows.reduce((sum, r) => sum + r.size, 0))}
                                                />
                                            </dl>

                                            <section className='border-border/60 overflow-hidden rounded-lg border'>
                                                <div className='border-border/60 bg-muted/20 flex items-center justify-between gap-2 border-b px-3 py-2'>
                                                    <p className='text-foreground text-xs font-medium'>
                                                        {t('globalSearch.debug.snapshotLabel')}
                                                    </p>
                                                    <div className='flex items-center gap-1'>
                                                        <Button
                                                            size='sm'
                                                            variant='ghost'
                                                            className='h-7 px-2 text-xs'
                                                            onClick={runQuickProbe}
                                                            disabled={probesRunning}
                                                        >
                                                            {probesRunning ? (
                                                                <Loader2 className='mr-1.5 h-3.5 w-3.5 animate-spin' />
                                                            ) : (
                                                                <Activity className='mr-1.5 h-3.5 w-3.5' />
                                                            )}
                                                            {t('globalSearch.debug.quickProbe')}
                                                        </Button>
                                                        <Button
                                                            size='sm'
                                                            variant='outline'
                                                            className='h-7 px-2 text-xs'
                                                            onClick={() => void copySnapshot()}
                                                        >
                                                            <Copy className='mr-1.5 h-3.5 w-3.5' />
                                                            {t('globalSearch.debug.copySnapshot')}
                                                        </Button>
                                                    </div>
                                                </div>
                                                <pre className='text-muted-foreground custom-scrollbar max-h-[26rem] overflow-auto p-3 font-mono text-xs leading-relaxed break-all whitespace-pre-wrap'>
                                                    {snapshotJson}
                                                </pre>
                                            </section>
                                        </div>
                                    ) : null}

                                    {section === 'diagnostics' ? (
                                        <div className='grid gap-3 sm:grid-cols-2'>
                                            {Object.entries(snapshot.client as Record<string, unknown>).map(
                                                ([key, value]) => (
                                                    <div key={key} className='fp-surface rounded-lg border p-3'>
                                                        <p className='text-muted-foreground text-xs font-medium'>
                                                            {key}
                                                        </p>
                                                        <pre className='text-foreground mt-2 font-mono text-xs break-words whitespace-pre-wrap'>
                                                            {typeof value === 'object'
                                                                ? JSON.stringify(value, null, 2)
                                                                : String(value ?? '-')}
                                                        </pre>
                                                        {typeof value === 'object' && value ? (
                                                            <Button
                                                                size='sm'
                                                                variant='ghost'
                                                                className='mt-2 h-7 px-2 text-xs'
                                                                onClick={() =>
                                                                    void copyText(JSON.stringify(value, null, 2))
                                                                }
                                                            >
                                                                <Copy className='mr-1 h-3 w-3' />
                                                                {t('common.copy')}
                                                            </Button>
                                                        ) : null}
                                                    </div>
                                                ),
                                            )}
                                        </div>
                                    ) : null}

                                    {section === 'benchmarks' ? (
                                        <div className='space-y-4'>
                                            <p className='text-muted-foreground text-sm'>
                                                {t('globalSearch.debug.benchmarkHint')}
                                            </p>
                                            <Button onClick={() => void runBenchmarks()} disabled={benchRunning}>
                                                {benchRunning ? (
                                                    <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                                ) : (
                                                    <Gauge className='mr-2 h-4 w-4' />
                                                )}
                                                {t('globalSearch.debug.runBenchmark')}
                                            </Button>
                                            <div className='border-border/60 overflow-hidden rounded-lg border'>
                                                <table className='w-full text-sm'>
                                                    <thead className='bg-muted/30 text-muted-foreground border-border/60 border-b text-left text-xs'>
                                                        <tr>
                                                            <th className='px-3 py-2 font-medium'>
                                                                {t('globalSearch.debug.benchmarkName')}
                                                            </th>
                                                            <th className='px-3 py-2 font-medium'>
                                                                {t('globalSearch.debug.benchmarkDetail')}
                                                            </th>
                                                            <th className='px-3 py-2 text-right font-medium'>
                                                                {t('globalSearch.debug.benchmarkTime')}
                                                            </th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {benchmarks.map((bench) => (
                                                            <tr
                                                                key={bench.id}
                                                                className='border-border/40 border-b last:border-0'
                                                            >
                                                                <td className='text-foreground px-3 py-2.5 font-medium'>
                                                                    {bench.name}
                                                                </td>
                                                                <td className='text-muted-foreground max-w-xs truncate px-3 py-2.5 text-xs'>
                                                                    {bench.detail}
                                                                </td>
                                                                <td className='text-foreground px-3 py-2.5 text-right tabular-nums'>
                                                                    {bench.durationMs !== null
                                                                        ? `${bench.durationMs} ms`
                                                                        : '-'}
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                                {!benchRunning && benchmarks.length === 0 ? (
                                                    <p className='text-muted-foreground px-3 py-6 text-center text-xs'>
                                                        {t('globalSearch.debug.benchmarkEmpty')}
                                                    </p>
                                                ) : null}
                                            </div>
                                        </div>
                                    ) : null}

                                    {section === 'network' ? (
                                        <div className='space-y-4'>
                                            <div className='flex flex-wrap items-center justify-between gap-2'>
                                                <p className='text-muted-foreground text-sm'>
                                                    {t('globalSearch.debug.networkHint')}
                                                </p>
                                                <Button
                                                    variant='outline'
                                                    size='sm'
                                                    onClick={() => void runProbes()}
                                                    disabled={probesRunning}
                                                >
                                                    {probesRunning ? (
                                                        <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                                    ) : (
                                                        <Network className='mr-2 h-4 w-4' />
                                                    )}
                                                    {t('globalSearch.debug.runProbes')}
                                                </Button>
                                            </div>
                                            <div className='border-border/60 overflow-hidden rounded-lg border'>
                                                <table className='w-full text-sm'>
                                                    <thead className='bg-muted/30 text-muted-foreground border-border/60 border-b text-left text-xs'>
                                                        <tr>
                                                            <th className='px-3 py-2 font-medium'>
                                                                {t('globalSearch.debug.probeStatus')}
                                                            </th>
                                                            <th className='px-3 py-2 font-medium'>
                                                                {t('globalSearch.debug.probeEndpoint')}
                                                            </th>
                                                            <th className='px-3 py-2 font-medium'>
                                                                {t('globalSearch.debug.probeDetail')}
                                                            </th>
                                                            <th className='px-3 py-2 text-right font-medium'>
                                                                {t('globalSearch.debug.probeTime')}
                                                            </th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {probesRunning && probes.length === 0 ? (
                                                            <tr>
                                                                <td
                                                                    colSpan={4}
                                                                    className='text-muted-foreground px-3 py-8 text-center text-xs'
                                                                >
                                                                    <Loader2 className='mr-2 inline h-4 w-4 animate-spin' />
                                                                    {t('globalSearch.debug.probesRunning')}
                                                                </td>
                                                            </tr>
                                                        ) : (
                                                            probes.map((probe) => (
                                                                <tr
                                                                    key={probe.id}
                                                                    className='border-border/40 border-b last:border-0'
                                                                >
                                                                    <td className='px-3 py-2.5'>
                                                                        <ProbeStatusBadge ok={probe.ok} />
                                                                    </td>
                                                                    <td className='px-3 py-2.5'>
                                                                        <p className='text-foreground font-medium'>
                                                                            {probe.label}
                                                                        </p>
                                                                        <p className='text-muted-foreground font-mono text-xs'>
                                                                            {probe.url}
                                                                        </p>
                                                                    </td>
                                                                    <td className='text-muted-foreground max-w-xs px-3 py-2.5 text-xs'>
                                                                        {probe.detail}
                                                                    </td>
                                                                    <td className='text-foreground px-3 py-2.5 text-right tabular-nums'>
                                                                        {probe.durationMs !== null
                                                                            ? `${probe.durationMs} ms`
                                                                            : '-'}
                                                                    </td>
                                                                </tr>
                                                            ))
                                                        )}
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    ) : null}

                                    {section === 'logs' ? <PanelDebugLogsSection enabled={canAdminLogs} /> : null}

                                    {section === 'api' ? <PanelDebugApiSection /> : null}

                                    {section === 'storage' ? (
                                        <div className='space-y-3'>
                                            <div className='flex flex-wrap items-center justify-between gap-2'>
                                                <p className='text-muted-foreground text-sm'>
                                                    {t('globalSearch.debug.storageCount', {
                                                        count: String(storageRows.length),
                                                    })}
                                                </p>
                                                <div className='flex gap-2'>
                                                    <Button size='sm' variant='outline' onClick={refreshStorage}>
                                                        <RefreshCw className='mr-2 h-4 w-4' />
                                                        {t('globalSearch.debug.refreshStorage')}
                                                    </Button>
                                                    <Button size='sm' variant='outline' onClick={clearPanelStorage}>
                                                        <Trash2 className='mr-2 h-4 w-4' />
                                                        {t('globalSearch.debug.clearPanelStorage')}
                                                    </Button>
                                                </div>
                                            </div>
                                            <ul className='space-y-2'>
                                                {storageRows.map((row) => (
                                                    <li
                                                        key={`${row.store}-${row.key}`}
                                                        className='fp-surface rounded-lg border px-3 py-2.5'
                                                    >
                                                        <div className='flex items-center justify-between gap-2'>
                                                            <div className='min-w-0'>
                                                                <p className='text-foreground truncate text-xs font-medium'>
                                                                    {row.key}
                                                                </p>
                                                                <p className='text-muted-foreground text-xs'>
                                                                    {row.store}
                                                                </p>
                                                            </div>
                                                            <div className='flex shrink-0 items-center gap-2'>
                                                                <span className='text-muted-foreground text-xs'>
                                                                    {formatBytes(row.size)}
                                                                </span>
                                                                <Button
                                                                    aria-label={t('common.copy')}
                                                                    size='sm'
                                                                    variant='ghost'
                                                                    className='h-7 px-2'
                                                                    onClick={() =>
                                                                        void copyText(
                                                                            row.store === 'local'
                                                                                ? (localStorage.getItem(row.key) ?? '')
                                                                                : (sessionStorage.getItem(row.key) ??
                                                                                      ''),
                                                                        )
                                                                    }
                                                                >
                                                                    <Copy className='h-3 w-3' />
                                                                </Button>
                                                            </div>
                                                        </div>
                                                        <p className='text-muted-foreground mt-1 truncate font-mono text-xs'>
                                                            {row.preview || '-'}
                                                        </p>
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    ) : null}

                                    {section === 'tools' ? (
                                        <div className='grid gap-2 sm:grid-cols-2'>
                                            <Button
                                                variant='outline'
                                                className='h-auto justify-start py-3'
                                                onClick={() => window.location.reload()}
                                            >
                                                <RefreshCw className='mr-2 h-4 w-4 shrink-0' />
                                                <span className='text-left'>{t('globalSearch.debug.hardReload')}</span>
                                            </Button>
                                            <Button
                                                variant='outline'
                                                className='h-auto justify-start py-3'
                                                onClick={() => void copySnapshot()}
                                            >
                                                <Copy className='mr-2 h-4 w-4 shrink-0' />
                                                <span className='text-left'>
                                                    {t('globalSearch.debug.copySnapshot')}
                                                </span>
                                            </Button>
                                            <Button
                                                variant='outline'
                                                className='h-auto justify-start py-3'
                                                onClick={() =>
                                                    window.open(
                                                        '/icanhasfeatherpanel/',
                                                        '_blank',
                                                        'noopener,noreferrer',
                                                    )
                                                }
                                            >
                                                <BookOpen className='mr-2 h-4 w-4 shrink-0' />
                                                <span className='flex-1 text-left'>
                                                    {t('globalSearch.debug.openDocs')}
                                                </span>
                                                <ExternalLink className='h-3.5 w-3.5 opacity-60' />
                                            </Button>
                                            <Button
                                                variant='outline'
                                                className='h-auto justify-start py-3'
                                                onClick={() =>
                                                    window.open('/admin/dev/plugins', '_blank', 'noopener,noreferrer')
                                                }
                                            >
                                                <Bug className='mr-2 h-4 w-4 shrink-0' />
                                                <span className='flex-1 text-left'>
                                                    {t('globalSearch.debug.openDevPlugins')}
                                                </span>
                                                <ExternalLink className='h-3.5 w-3.5 opacity-60' />
                                            </Button>
                                            {canAdminLogs ? (
                                                <Button
                                                    variant='outline'
                                                    className='h-auto justify-start py-3'
                                                    onClick={() =>
                                                        window.open('/admin/logs', '_blank', 'noopener,noreferrer')
                                                    }
                                                >
                                                    <HardDrive className='mr-2 h-4 w-4 shrink-0' />
                                                    <span className='flex-1 text-left'>
                                                        {t('globalSearch.debug.openLogViewer')}
                                                    </span>
                                                    <ExternalLink className='h-3.5 w-3.5 opacity-60' />
                                                </Button>
                                            ) : null}
                                            <Button
                                                variant='outline'
                                                className='h-auto justify-start py-3'
                                                onClick={() => {
                                                    closeDebugConsole();
                                                    window.dispatchEvent(
                                                        new KeyboardEvent('keydown', { ctrlKey: true, key: 'd' }),
                                                    );
                                                }}
                                            >
                                                <Zap className='mr-2 h-4 w-4 shrink-0' />
                                                <span className='text-left'>
                                                    {t('globalSearch.debug.backToSearch')}
                                                </span>
                                            </Button>
                                        </div>
                                    ) : null}
                                </div>
                            </div>
                        </div>
                    </div>
                )}

                <footer className='border-border/60 text-muted-foreground flex shrink-0 items-center justify-between gap-4 border-t px-4 py-2 text-xs sm:px-5'>
                    <span className='truncate'>{t('globalSearch.debug.footer')}</span>
                    <span className='hidden shrink-0 items-center gap-3 lg:flex'>
                        <span>
                            <kbd className='font-mono'>1</kbd>–<kbd className='font-mono'>9</kbd>{' '}
                            {t('globalSearch.debug.keysSwitch')}
                        </span>
                        <span>
                            <kbd className='font-mono'>Esc</kbd> {t('common.close')}
                        </span>
                    </span>
                </footer>
            </div>
        </Dialog>
    );
}
