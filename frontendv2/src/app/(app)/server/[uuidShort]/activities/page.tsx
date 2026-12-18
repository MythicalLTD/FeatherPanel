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

import { PageLoading } from '@/components/featherui/PageLoading';
import React, { useState, useEffect, useCallback, useRef } from 'react';
import { useParams, useRouter } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions, useHideServerIps } from '@/contexts/PreferencesContext';
import { HIDDEN_IP_PLACEHOLDER, maskIpsInText } from '@/lib/ip-mask';
import { formatDateTimeInTz } from '@/lib/dateUtils';
import { ActivityFeed } from '@/components/featherui/ActivityFeed';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { Dialog, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import {
    Activity,
    Archive,
    CalendarClock,
    Clock,
    Copy,
    Database,
    Download,
    Edit,
    FileText,
    Globe,
    HardDrive,
    ListTodo,
    Loader2,
    Lock,
    Network,
    Pause,
    Play,
    PlayCircle,
    Power,
    RefreshCw,
    RotateCcw,
    Search,
    Server,
    Settings,
    SquareTerminal,
    Trash2,
    Unlock,
    Users,
    X,
    type LucideIcon,
} from 'lucide-react';
import { toast } from 'sonner';
import { cn } from '@/lib/utils';
import { COLOUR_TONE_TEXT, toneFromClasses } from '@/lib/status-tone';

import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ListPagination } from '@/components/featherui/ListPagination';
import { ServerPageHeader, ServerPageToolbar } from '@/components/server/ServerPageHeader';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';

type ActivityMetadata = {
    message?: string;
    command?: string;
    files?: string[];
    action?: string;
    exit_code?: number | string;
    backup_name?: string;
    backup_uuid?: string;
    adapter?: string;
    truncate_directory?: boolean;
    allocation_ip?: string;
    allocation_port?: number;
    server_uuid?: string;
    path?: string;
    filename?: string;
    file_size?: number;
    content_type?: string;
    content_length?: number;
    file_exists?: boolean;
    root?: string;
    file_count?: number;
    database_id?: number;
    database_name?: string;
    username?: string;
    database_host_name?: string;
    schedule_id?: number;
    schedule_name?: string;
    new_status?: string;
    updated_fields?: string[];
    task_id?: number;
    sequence_id?: number;
    subuser_id?: number;
    subusers?: unknown[];
    schedules?: unknown[];
    [key: string]: unknown;
};

type ActivityUser = {
    username: string;
    avatar: string | null;
    role: string | null;
};

type ActivityItem = {
    id: number;
    server_id: number;
    node_id: number;
    user_id: number | null;
    event: string;
    message?: string;
    metadata?: ActivityMetadata | null;
    ip?: string | null;
    timestamp?: string;
    created_at?: string;
    updated_at?: string;
    user?: ActivityUser | null;
};

function shouldBlurIpMetadata(key: string, value: string): boolean {
    const k = key.toLowerCase();
    if (k === 'ip' || k.endsWith('_ip') || k.includes('ip_address')) return true;
    const v = value.trim();
    if (/^(?:\d{1,3}\.){3}\d{1,3}$/.test(v)) return true;
    if (v.includes(':') && /^[0-9a-f:]+$/i.test(v.replace(/^\[|\]$/g, ''))) return true;
    return false;
}

function BlurredIp({ ip, className }: { ip: string; className?: string }) {
    const hideIps = useHideServerIps();

    // Hard mask for users who switched on "hide IP addresses": no hover reveal,
    // so a screen recording cannot pick the value up again.
    if (hideIps) {
        return (
            <span className={cn('text-muted-foreground font-mono text-xs font-semibold opacity-70', className)}>
                {HIDDEN_IP_PLACEHOLDER}
            </span>
        );
    }

    return (
        <span
            className={cn(
                'font-mono font-semibold blur-sm transition-all duration-200 hover:blur-none',
                'text-xs opacity-60',
                className,
            )}
        >
            {ip}
        </span>
    );
}
const PAGE_SIZE = 20;

const CATEGORIES: { id: string; icon: LucideIcon }[] = [
    { id: 'console', icon: SquareTerminal },
    { id: 'power', icon: Power },
    { id: 'files', icon: FileText },
    { id: 'sftp', icon: HardDrive },
    { id: 'backups', icon: Archive },
    { id: 'databases', icon: Database },
    { id: 'schedules', icon: CalendarClock },
    { id: 'tasks', icon: ListTodo },
    { id: 'users', icon: Users },
    { id: 'network', icon: Network },
    { id: 'startup', icon: PlayCircle },
    { id: 'settings', icon: Settings },
    { id: 'reinstall', icon: RotateCcw },
];

/** Metadata keys worth surfacing on the row itself, in priority order. */
const SUMMARY_KEYS = [
    'command',
    'files',
    'file',
    'path',
    'filename',
    'backup_name',
    'name',
    'database_name',
    'database',
    'schedule_name',
    'email',
    'subdomain',
    'variable',
    'allocation_port',
    'port',
] as const;

function summarizeMetadata(metadata?: ActivityMetadata | null): string {
    if (!metadata) return '';
    for (const key of SUMMARY_KEYS) {
        const value = metadata[key];
        if (value === undefined || value === null || value === '') continue;
        if (Array.isArray(value)) {
            const strings = value.filter((v): v is string => typeof v === 'string');
            if (strings.length) return strings.join(', ');
            continue;
        }
        if (typeof value === 'string' || typeof value === 'number') return String(value);
    }
    return '';
}

type ActorOption = { id: number; username: string; avatar: string | null };

const fieldClass =
    'border-border/60 bg-background/60 focus-visible:ring-primary/40 h-10 rounded-lg border px-3 text-sm outline-none transition-colors focus-visible:ring-2';

function csvCell(value: unknown): string {
    const text =
        value === null || value === undefined ? '' : typeof value === 'object' ? JSON.stringify(value) : String(value);
    return /[",\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

export default function ServerActivityPage() {
    const params = useParams();
    const uuidShort = params.uuidShort as string;
    const router = useRouter();
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const hideIps = useHideServerIps();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);

    const [loading, setLoading] = useState(true);
    const [exporting, setExporting] = useState(false);
    const [activities, setActivities] = useState<ActivityItem[]>([]);
    const [searchQuery, setSearchQuery] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [category, setCategory] = useState('');
    const [actor, setActor] = useState('');
    const [fromDate, setFromDate] = useState('');
    const [toDate, setToDate] = useState('');
    const [page, setPage] = useState(1);
    const [actors, setActors] = useState<{ users: ActorOption[]; has_system: boolean }>({
        users: [],
        has_system: false,
    });
    const [pagination, setPagination] = useState({ total: 0, totalPages: 1 });
    const actorsLoaded = useRef(false);

    const { fetchWidgets, getWidgets } = usePluginWidgets('server-activities');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const [detailsOpen, setDetailsOpen] = useState(false);
    const [selectedItem, setSelectedItem] = useState<ActivityItem | null>(null);

    useEffect(() => {
        const timer = setTimeout(() => setDebouncedSearch(searchQuery.trim()), 400);
        return () => clearTimeout(timer);
    }, [searchQuery]);

    const hasFilters = Boolean(debouncedSearch || category || actor || fromDate || toDate);

    const buildQuery = useCallback(
        (targetPage: number, perPage: number) => {
            const query: Record<string, string | number> = { page: targetPage, per_page: perPage };
            if (debouncedSearch) query.search = debouncedSearch;
            if (category) query.category = category;
            if (actor) query.user = actor;
            if (fromDate) query.from = fromDate;
            if (toDate) query.to = toDate;
            return query;
        },
        [debouncedSearch, category, actor, fromDate, toDate],
    );

    const [loadError, setLoadError] = useState<string | null>(null);

    const fetchActivities = useCallback(
        async (targetPage: number) => {
            try {
                setLoading(true);
                const query = buildQuery(targetPage, PAGE_SIZE);
                if (!actorsLoaded.current) query.include_actors = 1;
                const { data } = await axios.get(`/api/user/servers/${uuidShort}/activities`, { params: query });

                if (!data.success) {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'serverActivities.failedToFetch'));
                    return;
                }
                setLoadError(null);

                setActivities(
                    (data.data.activities.data || data.data.activities || []).map((item: ActivityItem) => ({
                        ...item,
                        metadata: normalizeMetadata(item.metadata),
                    })),
                );
                if (data.data.actors) {
                    actorsLoaded.current = true;
                    setActors(data.data.actors);
                }
                const p = data.data.pagination || {};
                setPagination({
                    total: p.total || p.total_records || 0,
                    totalPages: p.total_pages || p.last_page || 1,
                });
            } catch (error) {
                console.error(error);
                setLoadError(getApiErrorMessage(error, t, 'serverActivities.failedToFetch'));
            } finally {
                setLoading(false);
            }
        },
        [uuidShort, buildQuery, t],
    );

    useEffect(() => {
        if (permissionsLoading) return;
        if (!hasPermission('activity.read')) {
            toast.error(t('serverActivities.noActivityPermission'));
            router.push(`/server/${uuidShort}`);
            return;
        }
        fetchActivities(page);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [permissionsLoading, fetchActivities, page]);

    // Any filter change starts again from the first page.
    useEffect(() => {
        setPage(1);
    }, [debouncedSearch, category, actor, fromDate, toDate]);

    const clearFilters = () => {
        setSearchQuery('');
        setDebouncedSearch('');
        setCategory('');
        setActor('');
        setFromDate('');
        setToDate('');
    };

    const exportCsv = async () => {
        try {
            setExporting(true);
            const rows: ActivityItem[] = [];
            // Up to 1000 rows with the current filters, newest first.
            for (let p = 1; p <= 10; p++) {
                const { data } = await axios.get(`/api/user/servers/${uuidShort}/activities`, {
                    params: buildQuery(p, 100),
                });
                if (!data.success) break;
                const items: ActivityItem[] = data.data.activities.data || [];
                rows.push(...items);
                if (p >= (data.data.pagination?.total_pages || 1)) break;
            }
            const header = ['id', 'timestamp', 'event', 'user', 'ip', 'metadata'];
            const lines = rows.map((row) =>
                [
                    row.id,
                    row.timestamp,
                    row.event,
                    row.user?.username ?? t('serverActivities.details.system'),
                    hideIps ? '' : row.ip,
                    hideIps
                        ? maskIpsInText(JSON.stringify(normalizeMetadata(row.metadata) ?? {}), true)
                        : normalizeMetadata(row.metadata),
                ]
                    .map(csvCell)
                    .join(','),
            );
            const blob = new Blob([[header.join(','), ...lines].join('\n')], { type: 'text/csv;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = `activity-${uuidShort}.csv`;
            link.click();
            URL.revokeObjectURL(url);
            toast.success(t('serverActivities.exported', { count: String(rows.length) }));
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'serverActivities.failedToFetch'));
        } finally {
            setExporting(false);
        }
    };

    function normalizeMetadata(m: unknown): ActivityMetadata | undefined {
        if (m == null) return undefined;
        if (typeof m === 'object') return m as ActivityMetadata;
        if (typeof m === 'string') {
            try {
                return JSON.parse(m) as ActivityMetadata;
            } catch {
                return undefined;
            }
        }
        return undefined;
    }

    function formatEvent(event: string) {
        if (event === 'server:power.autostart') {
            return t('serverActivities.autostartEvent');
        }
        // Every event here belongs to this server, so the "server:" namespace adds nothing.
        const words = event
            .replace(/^server:/, '')
            .replace(/[_:.]/g, ' ')
            .split(' ')
            .filter(Boolean)
            .map((word) => (['sftp', 'ip', 'url', 'id'].includes(word) ? word.toUpperCase() : word));
        const text = words.join(' ');
        return text.charAt(0).toUpperCase() + text.slice(1);
    }

    function getEventIcon(event: string): LucideIcon {
        const e = event.toLowerCase();
        if (e.includes('console') || e === 'command_sent') return SquareTerminal;
        if (e.includes('sftp')) return HardDrive;
        if (e.includes('backup')) return Archive;
        if (e.includes('restart') || e.includes('reinstall')) return RotateCcw;
        if (['stop', 'kill'].some((x) => e.includes(x))) return Pause;
        if (e.includes('power') || (e.includes('start') && !e.includes('startup'))) return Play;
        if (e.includes('file') || e.includes('download') || e.includes('director') || e.includes('archive'))
            return FileText;
        if (e.includes('database')) return Database;
        if (e.includes('schedule')) return CalendarClock;
        if (e.includes('task')) return ListTodo;
        if (e.includes('user')) return Users;
        if (['allocation', 'subdomain', 'proxy', 'firewall'].some((x) => e.includes(x))) return Network;
        if (e.includes('variable') || e.includes('startup')) return PlayCircle;
        if (e.includes('delete')) return Trash2;
        if (e.includes('unlock')) return Unlock;
        if (e.includes('lock')) return Lock;
        if (e.includes('update') || e.includes('setting')) return Edit;
        return Server;
    }

    function getEventTone(event: string) {
        const e = event.toLowerCase();
        if (['stop', 'kill', 'delete', 'abort', 'wipe'].some((x) => e.includes(x)))
            return 'bg-red-500/10 text-red-700 dark:text-red-400';
        if (e.includes('restart') || e.includes('reinstall'))
            return 'bg-amber-500/10 text-amber-700 dark:text-amber-400';
        if (
            e.includes('power') ||
            (e.includes('start') && !e.includes('startup')) ||
            e.includes('created') ||
            e.includes('restored')
        )
            return 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400';
        if (e.includes('backup')) return 'bg-sky-500/10 text-sky-700 dark:text-sky-400';
        if (e.includes('console') || e === 'command_sent') return 'text-violet-500 bg-violet-500/10';
        return 'text-primary bg-primary/10';
    }

    const detailsPairs =
        selectedItem && selectedItem.metadata
            ? Object.entries(selectedItem.metadata).map(([k, v]) => ({
                  key: k,
                  value: typeof v === 'object' ? JSON.stringify(v) : String(v),
              }))
            : [];

    const rawJson = selectedItem?.metadata ? JSON.stringify(selectedItem.metadata, null, 2) : '';
    // Raw payload is shown in a <pre>: mask embedded addresses so the block
    // cannot be read off a recording either.
    const displayRawJson = maskIpsInText(rawJson, hideIps);
    const today = new Date().toISOString().slice(0, 10);

    if (permissionsLoading) {
        return <PageLoading />;
    }

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('serverActivities.title')}
                description={t('serverActivities.description')}
                actions={
                    <>
                        <Button variant='glass' size='sm' onClick={() => fetchActivities(page)} disabled={loading}>
                            <RefreshCw className={cn('mr-2 h-4 w-4', loading && 'animate-spin')} />
                            {t('common.refresh')}
                        </Button>
                        <Button
                            variant='glass'
                            size='sm'
                            onClick={exportCsv}
                            disabled={exporting || pagination.total === 0}
                        >
                            {exporting ? (
                                <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                            ) : (
                                <Download className='mr-2 h-4 w-4' />
                            )}
                            {t('serverActivities.export')}
                        </Button>
                    </>
                }
            />

            <WidgetRenderer widgets={getWidgets('server-activities', 'activity-top')} />

            <ServerPageToolbar>
                <div className='grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_11rem_11rem_auto]'>
                    <div className='relative min-w-0 sm:col-span-2 lg:col-span-1'>
                        <Search className='text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                        <Input
                            placeholder={t('serverActivities.searchPlaceholder')}
                            aria-label={t('serverActivities.searchPlaceholder')}
                            className='pl-9 text-sm'
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                        />
                    </div>
                    <select
                        aria-label={t('serverActivities.filters.user')}
                        className={cn(fieldClass, 'min-w-0')}
                        value={actor}
                        onChange={(e) => setActor(e.target.value)}
                    >
                        <option value=''>{t('serverActivities.filters.allUsers')}</option>
                        {actors.has_system && <option value='system'>{t('serverActivities.details.system')}</option>}
                        {actors.users.map((u) => (
                            <option key={u.id} value={String(u.id)}>
                                {u.username}
                            </option>
                        ))}
                    </select>
                    <select
                        aria-label={t('serverActivities.filters.category')}
                        className={cn(fieldClass, 'min-w-0 flex-1')}
                        value={category}
                        onChange={(e) => setCategory(e.target.value)}
                    >
                        <option value=''>{t('serverActivities.allEvents')}</option>
                        {CATEGORIES.map(({ id }) => (
                            <option key={id} value={id}>
                                {t(`serverActivities.categories.${id}`)}
                            </option>
                        ))}
                    </select>
                    <div className='flex min-w-0 items-center gap-2 sm:col-span-2 lg:col-span-1'>
                        <input
                            type='date'
                            aria-label={t('serverActivities.filters.from')}
                            className={cn(fieldClass, 'min-w-0 flex-1 lg:w-36 lg:flex-none')}
                            value={fromDate}
                            max={toDate || today}
                            onChange={(e) => setFromDate(e.target.value)}
                        />
                        <span className='text-muted-foreground text-xs'>{t('serverActivities.filters.to')}</span>
                        <input
                            type='date'
                            aria-label={t('serverActivities.filters.until')}
                            className={cn(fieldClass, 'min-w-0 flex-1 lg:w-36 lg:flex-none')}
                            value={toDate}
                            min={fromDate || undefined}
                            max={today}
                            onChange={(e) => setToDate(e.target.value)}
                        />
                    </div>
                </div>
                {hasFilters && (
                    <Button variant='ghost' size='sm' className='self-start' onClick={clearFilters}>
                        <X className='mr-1 h-4 w-4' />
                        {t('common.clear')}
                    </Button>
                )}
            </ServerPageToolbar>

            {!loading && loadError && activities.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => fetchActivities(page)} />
            ) : !loading && activities.length === 0 ? (
                <EmptyState
                    title={t('serverActivities.noActivitiesFound')}
                    description={
                        hasFilters
                            ? t('serverActivities.noActivitiesSearchDescription')
                            : t('serverActivities.noActivitiesDescription')
                    }
                    icon={Activity}
                    action={
                        hasFilters ? (
                            <Button variant='glass' onClick={clearFilters}>
                                {t('common.clear')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <ActivityFeed
                    total={pagination.total}
                    loading={loading}
                    onOpen={(rowId) => {
                        const found = activities.find((a) => a.id === rowId);
                        if (!found) return;
                        setSelectedItem(found);
                        setDetailsOpen(true);
                    }}
                    rows={activities.map((activity) => {
                        const summary = activity.message || summarizeMetadata(activity.metadata);
                        return {
                            id: activity.id,
                            title: formatEvent(activity.event),
                            summary: summary ? maskIpsInText(summary, hideIps) : undefined,
                            icon: getEventIcon(activity.event),
                            iconClassName: cn('border-transparent', getEventTone(activity.event)),
                            who: activity.user?.username || t('serverActivities.details.system'),
                            avatar: activity.user?.avatar,
                            ip: activity.ip ? <BlurredIp ip={activity.ip} /> : undefined,
                            timestamp: activity.timestamp,
                        };
                    })}
                />
            )}

            {pagination.totalPages > 1 && (
                <ListPagination
                    page={page}
                    totalPages={pagination.totalPages}
                    totalItems={pagination.total}
                    pageSize={PAGE_SIZE}
                    disabled={loading}
                    onPageChange={setPage}
                />
            )}

            <WidgetRenderer widgets={getWidgets('server-activities', 'activity-bottom')} />

            <Dialog open={detailsOpen} onClose={() => setDetailsOpen(false)} className='max-w-3xl'>
                {selectedItem && (
                    <div className='space-y-6 p-2'>
                        <DialogHeader className='mb-0'>
                            <div className='flex items-start gap-4'>
                                <div className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                                    {React.createElement(getEventIcon(selectedItem.event), {
                                        className: cn(
                                            'h-5 w-5',
                                            (() => {
                                                const tone = toneFromClasses(getEventTone(selectedItem.event));
                                                return tone ? COLOUR_TONE_TEXT[tone] : undefined;
                                            })(),
                                        ),
                                    })}
                                </div>
                                <div className='min-w-0 flex-1 space-y-1'>
                                    <div className='flex flex-wrap items-baseline gap-x-2 gap-y-1'>
                                        <DialogTitle>{formatEvent(selectedItem.event)}</DialogTitle>
                                        <span className='text-muted-foreground text-xs font-medium tabular-nums'>
                                            #{selectedItem.id}
                                        </span>
                                    </div>
                                    <DialogDescription>
                                        {selectedItem.message || t('serverActivities.details.description')}
                                    </DialogDescription>
                                </div>
                            </div>
                        </DialogHeader>

                        <div className='space-y-4 px-1'>
                            <div className='fp-surface-inset space-y-4 rounded-lg border p-5'>
                                <h3 className='text-muted-foreground text-xs font-semibold'>
                                    {t('serverActivities.details.eventSummary')}
                                </h3>
                                <dl className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
                                    <div className='space-y-1.5'>
                                        <dt className='text-muted-foreground text-xs font-semibold'>
                                            {t('serverActivities.details.executingUser')}
                                        </dt>
                                        <dd className='flex items-center gap-2 text-sm font-semibold'>
                                            <div className='fp-icon-tile flex h-8 w-8 items-center justify-center rounded-lg border text-xs font-semibold'>
                                                {selectedItem.user?.username?.substring(0, 2).toUpperCase() || 'S'}
                                            </div>
                                            <span className='truncate'>
                                                {selectedItem.user?.username || t('serverActivities.details.system')}
                                            </span>
                                        </dd>
                                    </div>
                                    <div className='space-y-1.5'>
                                        <dt className='text-muted-foreground text-xs font-semibold'>
                                            {t('serverActivities.details.timestamp')}
                                        </dt>
                                        <dd className='flex items-center gap-2 text-sm font-semibold'>
                                            <Clock className='text-muted-foreground h-4 w-4 shrink-0' />
                                            <span>
                                                {selectedItem.timestamp
                                                    ? formatDateTimeInTz(selectedItem.timestamp, dateOpts)
                                                    : '-'}
                                            </span>
                                        </dd>
                                    </div>
                                    {selectedItem.ip ? (
                                        <div className='space-y-1.5 sm:col-span-2'>
                                            <dt className='text-muted-foreground text-xs font-semibold'>
                                                {t('serverActivities.details.ipAddress')}
                                            </dt>
                                            <dd className='flex items-center gap-2 text-sm'>
                                                <Globe className='text-muted-foreground h-4 w-4 shrink-0' />
                                                <BlurredIp ip={selectedItem.ip} className='text-sm opacity-90' />
                                            </dd>
                                        </div>
                                    ) : null}
                                </dl>
                            </div>

                            {detailsPairs.length > 0 ? (
                                <div className='fp-surface-inset space-y-3 rounded-lg border p-5'>
                                    <div className='flex items-center justify-between gap-2'>
                                        <h3 className='text-muted-foreground text-xs font-semibold'>
                                            {t('serverActivities.details.metadataPayload')}
                                        </h3>
                                        <span className='text-muted-foreground text-xs tabular-nums'>
                                            {t('serverActivities.details.fieldsCount', {
                                                count: String(detailsPairs.length),
                                            })}
                                        </span>
                                    </div>
                                    <dl className='space-y-4'>
                                        {detailsPairs.map((pair) => (
                                            <div
                                                key={pair.key}
                                                className='border-border/30 space-y-1.5 border-b pb-4 last:border-0 last:pb-0'
                                            >
                                                <dt className='text-muted-foreground text-xs font-semibold wrap-break-word'>
                                                    {pair.key}
                                                </dt>
                                                <dd
                                                    className={cn(
                                                        'text-foreground font-mono text-sm break-all',
                                                        !hideIps &&
                                                            shouldBlurIpMetadata(pair.key, pair.value) &&
                                                            'blur-sm transition-all duration-200 hover:blur-none',
                                                    )}
                                                >
                                                    {hideIps ? maskIpsInText(pair.value, true) : pair.value}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </div>
                            ) : null}

                            <div className='fp-surface-inset space-y-3 rounded-lg border p-4'>
                                <div className='flex items-center justify-between gap-2'>
                                    <h3 className='text-muted-foreground text-xs font-semibold'>
                                        {t('serverActivities.details.diagnosticOutput')}
                                    </h3>
                                    <Button
                                        type='button'
                                        variant='glass'
                                        size='sm'
                                        className='h-8 shrink-0 font-medium'
                                        onClick={() => {
                                            navigator.clipboard.writeText(rawJson || '');
                                            toast.success(t('serverActivities.details.payloadCopied'));
                                        }}
                                    >
                                        <Copy className='mr-2 h-3.5 w-3.5' />
                                        {t('serverActivities.details.copyPayload')}
                                    </Button>
                                </div>
                                <pre className='border-border/40 bg-background/80 text-muted-foreground custom-scrollbar max-h-56 overflow-auto rounded-lg border px-3 py-3 font-mono text-xs leading-relaxed'>
                                    {displayRawJson || t('serverActivities.details.noMetadata')}
                                </pre>
                            </div>
                        </div>

                        <DialogFooter className='mt-2'>
                            <Button
                                type='button'
                                variant='ghost'

                                onClick={() => setDetailsOpen(false)}
                            >
                                {t('common.close')}
                            </Button>
                        </DialogFooter>
                    </div>
                )}
            </Dialog>
        </div>
    );
}
