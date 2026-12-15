/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studio
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

'use client';

import React, { useState, useEffect, useCallback } from 'react';
import { useParams, useRouter, usePathname } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions, useHideServerIps } from '@/contexts/PreferencesContext';
import { HIDDEN_IP_PLACEHOLDER, maskIpsInText } from '@/lib/ip-mask';
import { formatDateTimeInTz } from '@/lib/dateUtils';
import { ActivityFeed } from '@/components/featherui/ActivityFeed';
import { useVmInstance } from '@/contexts/VmInstanceContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { Dialog, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import {
    Activity,
    RefreshCw,
    Search,
    X,
    Play,
    Pause,
    RotateCcw,
    Trash2,
    Users,
    Server,
    Monitor,
    Copy,
    AlertTriangle,
    SlidersHorizontal,
    Check,
    Clock,
} from 'lucide-react';
import { toast } from 'sonner';
import { cn } from '@/lib/utils';
import { COLOUR_TONE_TEXT, toneFromClasses } from '@/lib/status-tone';

import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { VdsPageHeader } from '@/components/vds/VdsPageHeader';
import { VdsPageLoading } from '@/components/vds/VdsPageLoading';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { ListPagination } from '@/components/featherui/ListPagination';

interface VmActivityUser {
    username: string;
    avatar: string | null;
    role: string | null;
}

interface VmActivityItem {
    id: number;
    vm_instance_id: number;
    vm_node_id: number;
    user_id: number | null;
    event: string;
    metadata?: Record<string, unknown> | null;
    ip?: string | null;
    timestamp?: string;
    user?: VmActivityUser | null;
}

function formatEvent(event: string) {
    // Every event here belongs to this VDS, so the "vm:" namespace adds nothing.
    const words = event
        .replace(/^vm:/, '')
        .replace(/[_:.]/g, ' ')
        .split(' ')
        .filter(Boolean)
        .map((word) => (['iso', 'ip', 'qemu', 'vnc', 'id'].includes(word) ? word.toUpperCase() : word));
    const text = words.join(' ');
    return text.charAt(0).toUpperCase() + text.slice(1);
}

function getEventIcon(event: string) {
    const e = event.toLowerCase();
    if (e.includes('backup')) return Activity; // VM backups share the same page styling
    if (e.includes('reinstall') || e.includes('restore')) return RotateCcw;
    if (['start', 'play'].some((x) => e.includes(x))) return Play;
    if (['stop', 'kill'].some((x) => e.includes(x))) return Pause;
    if (e.includes('reboot') || e.includes('restart')) return RotateCcw;
    if (['subuser', 'user'].some((x) => e.includes(x))) return Users;
    if (e.includes('console') || e.includes('vnc')) return Monitor;
    if (['delete', 'deleted'].some((x) => e.includes(x))) return Trash2;
    if (e.includes('reinstall')) return RotateCcw;
    return Server;
}

function eventToneText(event: string) {
    const tone = toneFromClasses(getEventIconClass(event));
    return tone ? COLOUR_TONE_TEXT[tone] : undefined;
}

function getEventIconClass(event: string) {
    const e = event.toLowerCase();
    if (e.includes('backup')) return 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400';
    if (e.includes('reinstall') || e.includes('restore'))
        return 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400';
    if (['start', 'play'].some((x) => e.includes(x)))
        return 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400';
    if (['stop', 'kill'].some((x) => e.includes(x)))
        return 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400';
    if (e.includes('reboot') || e.includes('restart'))
        return 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400';
    if (['subuser', 'user'].some((x) => e.includes(x))) return 'text-sky-500 bg-sky-500/10 border-sky-500/20';
    if (e.includes('console') || e.includes('vnc')) return 'text-primary bg-primary/10 border-primary/20';
    if (['delete', 'deleted'].some((x) => e.includes(x)))
        return 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400';
    if (e.includes('reinstall')) return 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400';
    return 'text-primary bg-primary/10 border-primary/20';
}

export default function VdsActivitiesPage() {
    const { id } = useParams() as { id: string };
    const router = useRouter();
    const pathname = usePathname();
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const hideIps = useHideServerIps();
    const { instance, loading: instanceLoading, hasPermission } = useVmInstance();
    const { fetchWidgets, getWidgets } = usePluginWidgets('vds-activities');

    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [activities, setActivities] = useState<VmActivityItem[]>([]);
    const [searchQuery, setSearchQuery] = useState('');
    const [selectedEventFilter, setSelectedEventFilter] = useState<
        'all' | 'power' | 'subuser' | 'console' | 'reinstall'
    >('all');
    const [pagination, setPagination] = useState({
        current_page: 1,
        per_page: 10,
        total_records: 0,
        total_pages: 1,
        has_next: false,
        has_prev: false,
        from: 0,
        to: 0,
    });

    const [detailsOpen, setDetailsOpen] = useState(false);
    const [selectedItem, setSelectedItem] = useState<VmActivityItem | null>(null);
    const [filterDialogOpen, setFilterDialogOpen] = useState(false);
    const [pendingFilter, setPendingFilter] = useState<'all' | 'power' | 'subuser' | 'console' | 'reinstall'>('all');

    const normalizeMetadata = (m: unknown): Record<string, unknown> | undefined => {
        if (m == null) return undefined;
        if (typeof m === 'object') return m as Record<string, unknown>;
        if (typeof m === 'string') {
            try {
                return JSON.parse(m) as Record<string, unknown>;
            } catch {
                return undefined;
            }
        }
        return undefined;
    };

    const fetchActivities = useCallback(
        async (page = 1) => {
            if (!id) return;
            try {
                setLoading(true);
                const params: Record<string, string | number> = {
                    page,
                    per_page: 10,
                };
                if (searchQuery.trim()) {
                    params.search = searchQuery.trim();
                }

                const { data } = await axios.get(`/api/user/vm-instances/${id}/activities`, { params });
                if (!data.success) {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'vds.activities.fetch_failed'));
                    return;
                }

                let items: VmActivityItem[] = (data.data.activities || []).map((item: VmActivityItem) => ({
                    ...item,
                    metadata: normalizeMetadata(item.metadata),
                }));

                if (selectedEventFilter !== 'all') {
                    items = items.filter((a) => {
                        const e = a.event.toLowerCase();
                        switch (selectedEventFilter) {
                            case 'power':
                                return ['power', 'start', 'stop', 'reboot', 'restart', 'kill'].some((x) =>
                                    e.includes(x),
                                );
                            case 'subuser':
                                return ['subuser', 'user'].some((x) => e.includes(x));
                            case 'console':
                                return e.includes('console') || e.includes('vnc');
                            case 'reinstall':
                                return e.includes('reinstall');
                            default:
                                return true;
                        }
                    });
                }

                setActivities(items);

                const p = data.data.pagination || {};
                const totalPages = p.total_pages || p.last_page || 1;
                const currentPage = p.current_page || 1;
                setPagination({
                    current_page: currentPage,
                    per_page: p.per_page || 10,
                    total_records: p.total || p.total_records || 0,
                    total_pages: totalPages,
                    has_next: currentPage < totalPages,
                    has_prev: currentPage > 1,
                    from: p.from || 0,
                    to: p.to || 0,
                });
                setLoadError(null);
            } catch (err) {
                setLoadError(getApiErrorMessage(err, t, 'vds.activities.fetch_failed'));
            } finally {
                setLoading(false);
            }
        },
        [id, searchQuery, selectedEventFilter, t],
    );

    useEffect(() => {
        if (!instanceLoading) {
            if (!hasPermission('activity.read')) {
                toast.error(t('vds.activities.permission_denied'));
                router.push(`/vds/${id}`);
                return;
            }
            fetchActivities(1);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [instanceLoading]);

    useEffect(() => {
        const timer = setTimeout(() => fetchActivities(1), 500);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [searchQuery, selectedEventFilter]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const changePage = (newPage: number) => {
        if (newPage >= 1 && newPage <= pagination.total_pages) {
            setPagination((p) => ({ ...p, current_page: newPage }));
            fetchActivities(newPage);
        }
    };

    const rawJson = selectedItem?.metadata ? JSON.stringify(selectedItem.metadata, null, 2) : '';
    const displayRawJson = maskIpsInText(rawJson, hideIps);

    const filterOptions = [
        { id: 'all', name: t('serverActivities.allEvents') },
        { id: 'power', name: t('serverActivities.filterNames.power') },
        { id: 'subuser', name: t('serverActivities.filterNames.subuser') },
        { id: 'console', name: t('serverActivities.filterNames.file') },
        { id: 'reinstall', name: t('vds.activities.filter.reinstall') },
    ] as const;

    const selectedFilterLabel =
        filterOptions.find((o) => o.id === selectedEventFilter)?.name ?? t('serverActivities.allEvents');

    const openFilterDialog = () => {
        setPendingFilter(selectedEventFilter);
        setFilterDialogOpen(true);
    };

    const applyFilter = () => {
        setSelectedEventFilter(pendingFilter);
        setFilterDialogOpen(false);
        setTimeout(() => fetchActivities(1), 0);
    };

    const clearFilterInDialog = () => {
        setPendingFilter('all');
        setSelectedEventFilter('all');
        setFilterDialogOpen(false);
        setTimeout(() => fetchActivities(1), 0);
    };

    if (instanceLoading || (loading && activities.length === 0)) {
        return <VdsPageLoading label={t('common.loading')} />;
    }

    if (!instance) {
        return (
            <div className='flex flex-col items-center justify-center py-24 text-center'>
                <AlertTriangle className='text-destructive mb-4 h-12 w-12' />
                <h2 className='text-xl font-semibold'>{t('vds.console.not_found_title')}</h2>
            </div>
        );
    }

    return (
        <div key={pathname} className='space-y-8 pb-12'>
            <WidgetRenderer widgets={getWidgets('vds-activities', 'top-of-page')} />

            <VdsPageHeader
                title={t('navigation.items.activities')}
                description={t('vds.activities.description')}
                actions={
                    <div className='flex w-full items-center gap-2 sm:w-auto sm:gap-3'>
                        <Button
                            variant='glass'
                            size='default'
                            onClick={() => fetchActivities()}
                            disabled={loading}
                            aria-label={t('common.refresh')}
                        >
                            <RefreshCw className={cn('h-4 w-4 sm:mr-2', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('common.refresh')}</span>
                        </Button>
                    </div>
                }
            />

            <div className='flex flex-col gap-4 md:flex-row'>
                <div className='group relative w-full min-w-0 flex-1'>
                    <Search className='text-muted-foreground/80 group-focus-within:text-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors' />
                    <Input
                        placeholder={t('serverActivities.searchPlaceholder')}
                        variant='surface'
                        className='pl-9'
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                    />
                </div>
                <div className='flex w-full gap-2 md:w-auto'>
                    <Button
                        variant='outline'
                        size='default'
                        onClick={openFilterDialog}
                        className='h-9 min-w-0 flex-1 justify-start gap-2 px-3 md:w-56 md:flex-none'
                    >
                        <SlidersHorizontal className='text-muted-foreground h-4 w-4 shrink-0' />
                        <span className='truncate'>{selectedFilterLabel}</span>
                        {(selectedEventFilter !== 'all' || searchQuery) && (
                            <span className='bg-primary ml-auto h-2 w-2 shrink-0 rounded-full' aria-hidden />
                        )}
                    </Button>
                    {(searchQuery || selectedEventFilter !== 'all') && (
                        <Button
                            variant='glass'
                            size='icon'
                            className='h-9 w-9 shrink-0'
                            aria-label={t('common.clear')}
                            onClick={() => {
                                setSearchQuery('');
                                setSelectedEventFilter('all');
                                setTimeout(() => fetchActivities(1), 0);
                            }}
                        >
                            <X className='h-4 w-4' />
                        </Button>
                    )}
                </div>
            </div>

            {loadError && activities.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void fetchActivities(1)} />
            ) : activities.length === 0 ? (
                <EmptyState
                    title={t('serverActivities.noActivitiesFound')}
                    description={
                        searchQuery || selectedEventFilter !== 'all'
                            ? t('serverActivities.noActivitiesSearchDescription')
                            : t('serverActivities.noActivitiesDescription')
                    }
                    icon={Activity}
                    action={
                        searchQuery || selectedEventFilter !== 'all' ? (
                            <Button
                                variant='glass'
                                size='default'
                                onClick={() => {
                                    setSearchQuery('');
                                    setSelectedEventFilter('all');
                                    setTimeout(() => fetchActivities(1), 0);
                                }}
                                className='h-9 rounded-md px-4 text-sm'
                            >
                                {t('common.clear')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <ActivityFeed
                    total={pagination.total_records}
                    loading={loading}
                    onOpen={(rowId) => {
                        const found = activities.find((a) => a.id === rowId);
                        if (!found) return;
                        setSelectedItem(found);
                        setDetailsOpen(true);
                    }}
                    rows={activities.map((activity) => ({
                        id: activity.id,
                        title: formatEvent(activity.event),
                        icon: getEventIcon(activity.event),
                        iconClassName: getEventIconClass(activity.event),
                        who: activity.user?.username || t('serverActivities.details.system'),
                        avatar: activity.user?.avatar,
                        ip: activity.ip ? (hideIps ? HIDDEN_IP_PLACEHOLDER : activity.ip) : undefined,
                        timestamp: activity.timestamp,
                    }))}
                />
            )}

            {pagination.total_records > pagination.per_page && (
                <ListPagination
                    page={pagination.current_page}
                    totalPages={pagination.total_pages}
                    disabled={loading}
                    onPageChange={(nextPage) => changePage(nextPage)}
                />
            )}

            <WidgetRenderer widgets={getWidgets('vds-activities', 'bottom-of-page')} />

            {/* Filter & view options dialog */}
            <Dialog open={filterDialogOpen} onClose={() => setFilterDialogOpen(false)} className='max-w-md'>
                <DialogHeader>
                    <DialogTitle>{t('serverActivities.filterDialog.title')}</DialogTitle>
                    <DialogDescription>{t('serverActivities.filterDialog.whatToShow')}</DialogDescription>
                </DialogHeader>
                <div className='custom-scrollbar mt-6 max-h-[min(60vh,400px)] space-y-2 overflow-y-auto pr-1'>
                    {filterOptions.map((option) => (
                        <button
                            key={option.id}
                            type='button'
                            onClick={() => setPendingFilter(option.id)}
                            className={cn(
                                'flex w-full items-center justify-between gap-4 rounded-lg border px-4 py-3.5 text-left font-medium transition-all',
                                pendingFilter === option.id
                                    ? 'bg-primary/15 border-primary/40 text-primary'
                                    : 'bg-muted/20 border-border/30 text-foreground hover:bg-muted/40 hover:border-border/50',
                            )}
                        >
                            <span>{option.name}</span>
                            {pendingFilter === option.id && <Check className='text-primary h-5 w-5 shrink-0' />}
                        </button>
                    ))}
                </div>
                <DialogFooter className='flex-wrap gap-2 sm:gap-3'>
                    <Button variant='glass' size='default' onClick={clearFilterInDialog} className='order-2 sm:order-1'>
                        {t('common.clear')}
                    </Button>
                    <Button
                        variant='glass'
                        size='default'
                        onClick={() => setFilterDialogOpen(false)}
                        className='order-3'
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button size='default' onClick={applyFilter} className='order-1 px-8 font-semibold sm:order-3'>
                        {t('serverActivities.filterDialog.apply')}
                    </Button>
                </DialogFooter>
            </Dialog>

            {/* Detail dialog */}
            <Dialog open={detailsOpen} onClose={() => setDetailsOpen(false)} className='max-w-3xl'>
                {selectedItem && (
                    <div className='space-y-6 p-2'>
                        <DialogHeader className='mb-0'>
                            <div className='flex items-start gap-4'>
                                <div className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                                    {React.createElement(getEventIcon(selectedItem.event), {
                                        className: cn('h-5 w-5', eventToneText(selectedItem.event)),
                                    })}
                                </div>
                                <div className='min-w-0 flex-1 space-y-1'>
                                    <div className='flex flex-wrap items-baseline gap-x-2 gap-y-1'>
                                        <DialogTitle>{formatEvent(selectedItem.event)}</DialogTitle>
                                        <span className='text-muted-foreground text-xs font-medium tabular-nums'>
                                            #{selectedItem.id}
                                        </span>
                                    </div>
                                    <DialogDescription>{t('ui.vds.activities.vDSActivity')}</DialogDescription>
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
                                            {t('ui.vds.activities.user')}
                                        </dt>
                                        <dd className='truncate text-sm font-semibold'>
                                            {selectedItem.user?.username || t('serverActivities.details.system')}
                                        </dd>
                                    </div>
                                    <div className='space-y-1.5'>
                                        <dt className='text-muted-foreground text-xs font-semibold'>
                                            {t('ui.vds.activities.timestamp')}
                                        </dt>
                                        <dd className='flex items-center gap-2 text-sm font-semibold'>
                                            <Clock className='text-muted-foreground h-4 w-4 shrink-0' />
                                            {selectedItem.timestamp
                                                ? formatDateTimeInTz(selectedItem.timestamp, dateOpts)
                                                : '-'}
                                        </dd>
                                    </div>
                                    {selectedItem.ip ? (
                                        <div className='space-y-1.5 sm:col-span-2'>
                                            <dt className='text-muted-foreground text-xs font-semibold'>
                                                {t('ui.vds.activities.iPAddress')}
                                            </dt>
                                            <dd className='font-mono text-sm'>
                                                {hideIps ? HIDDEN_IP_PLACEHOLDER : selectedItem.ip}
                                            </dd>
                                        </div>
                                    ) : null}
                                </dl>
                            </div>

                            {selectedItem.metadata && Object.keys(selectedItem.metadata).length > 0 ? (
                                <div className='fp-surface-inset space-y-3 rounded-lg border p-5'>
                                    <h3 className='text-muted-foreground text-xs font-semibold'>
                                        {t('ui.vds.activities.metadata')}
                                    </h3>
                                    <dl className='space-y-4'>
                                        {Object.entries(selectedItem.metadata).map(([k, v]) => (
                                            <div
                                                key={k}
                                                className='border-border/30 space-y-1.5 border-b pb-4 last:border-0 last:pb-0'
                                            >
                                                <dt className='text-muted-foreground text-xs font-semibold wrap-break-word'>
                                                    {k}
                                                </dt>
                                                <dd className='text-foreground font-mono text-sm break-all'>
                                                    {maskIpsInText(
                                                        typeof v === 'object' ? JSON.stringify(v) : String(v),
                                                        hideIps,
                                                    )}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </div>
                            ) : null}

                            <div className='fp-surface-inset space-y-3 rounded-lg border p-4'>
                                <div className='flex items-center justify-between gap-2'>
                                    <h3 className='text-muted-foreground text-xs font-semibold'>
                                        {t('ui.vds.activities.rawPayload')}
                                    </h3>
                                    <Button
                                        type='button'
                                        variant='ghost'
                                        size='sm'
                                        className='h-8 shrink-0'
                                        onClick={() => {
                                            navigator.clipboard.writeText(rawJson);
                                            toast.success(t('vds.activities.payload_copied'));
                                        }}
                                    >
                                        <Copy className='mr-2 h-3.5 w-3.5' />
                                        {t('common.copy')}
                                    </Button>
                                </div>
                                <pre className='border-border/40 bg-background/80 text-muted-foreground custom-scrollbar max-h-56 overflow-auto rounded-lg border px-3 py-3 font-mono text-xs leading-relaxed'>
                                    {displayRawJson || t('serverActivities.details.noMetadata')}
                                </pre>
                            </div>
                        </div>

                        <DialogFooter className='mt-2'>
                            <Button type='button' variant='ghost' onClick={() => setDetailsOpen(false)}>
                                {t('common.close')}
                            </Button>
                        </DialogFooter>
                    </div>
                )}
            </Dialog>
        </div>
    );
}
