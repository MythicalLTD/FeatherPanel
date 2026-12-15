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
import React, { useCallback, useEffect, useState } from 'react';
import { useParams } from 'next/navigation';
import axios from 'axios';
import {
    Activity,
    Archive,
    CalendarClock,
    Clock,
    Database,
    Edit,
    FileText,
    Mail,
    Pause,
    Play,
    RefreshCw,
    RotateCcw,
    Search,
    Server,
    Trash2,
    Users,
} from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { WebSpacePageHeader as PageHeader } from '@/components/webspace/WebSpacePageHeader';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ActivityFeed } from '@/components/featherui/ActivityFeed';
import { ListPagination } from '@/components/featherui/ListPagination';
import { Dialog, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz } from '@/lib/dateUtils';
import { cn } from '@/lib/utils';
import { COLOUR_TONE_TEXT, toneFromClasses } from '@/lib/status-tone';
import { WebSpacePageWidgets } from '@/components/webspace/WebSpacePageWidgets';

type ActivityMetadata = Record<string, unknown>;

interface ActivityItem {
    id: number;
    event: string;
    message?: string;
    metadata?: ActivityMetadata | string | null;
    ip?: string | null;
    timestamp?: string;
    user?: { username: string; avatar?: string | null; role?: string | null } | null;
}

function normalizeMetadata(m: unknown): ActivityMetadata | null {
    if (m == null) return null;
    if (typeof m === 'object' && !Array.isArray(m)) return m as ActivityMetadata;
    if (typeof m === 'string') {
        try {
            const parsed = JSON.parse(m) as unknown;
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) return parsed as ActivityMetadata;
        } catch {
            return { value: m };
        }
    }
    return null;
}

function formatEvent(event: string) {
    // Every event here belongs to this webspace, so its namespace adds nothing.
    const words = event
        .replace(/^web(space)?:/, '')
        .replace(/[_:.]/g, ' ')
        .split(' ')
        .filter(Boolean)
        .map((word) =>
            ['ssl', 'ftp', 'sftp', 'php', 'dns', 'ip', 'url', 'id'].includes(word) ? word.toUpperCase() : word,
        );
    const text = words.join(' ');
    return text.charAt(0).toUpperCase() + text.slice(1);
}

function getEventIcon(event: string) {
    const e = event.toLowerCase();
    if (e.includes('backup')) return Archive;
    if (['start', 'play'].some((x) => e.includes(x))) return Play;
    if (['stop', 'kill'].some((x) => e.includes(x))) return Pause;
    if (e.includes('restart')) return RotateCcw;
    if (e.includes('file') || e.includes('download') || e.includes('wordpress') || e.includes('app')) return FileText;
    if (e.includes('database')) return Database;
    if (e.includes('schedule')) return CalendarClock;
    if (e.includes('mail')) return Mail;
    if (['subuser', 'user'].some((x) => e.includes(x))) return Users;
    if (['setting', 'updated', 'update'].some((x) => e.includes(x))) return Edit;
    if (['delete', 'deleted'].some((x) => e.includes(x))) return Trash2;
    return Server;
}

function eventToneText(event: string) {
    const tone = toneFromClasses(getEventIconClass(event));
    return tone ? COLOUR_TONE_TEXT[tone] : undefined;
}

function getEventIconClass(event: string) {
    const e = event.toLowerCase();
    if (e.includes('backup')) return 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400';
    if (['start', 'play'].some((x) => e.includes(x)))
        return 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400';
    if (['stop', 'kill'].some((x) => e.includes(x)))
        return 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400';
    if (e.includes('restart')) return 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400';
    if (e.includes('file') || e.includes('wordpress') || e.includes('app'))
        return 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400';
    if (e.includes('database')) return 'text-primary bg-primary/10 border-primary/20';
    if (e.includes('schedule')) return 'text-primary bg-primary/10 border-primary/20';
    if (e.includes('mail')) return 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400';
    if (['subuser', 'user'].some((x) => e.includes(x))) return 'text-sky-500 bg-sky-500/10 border-sky-500/20';
    if (e.includes('delete')) return 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400';
    return 'text-primary bg-primary/10 border-primary/20';
}

function humanValue(value: unknown): string {
    if (value == null) return '';
    if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') return String(value);
    try {
        return JSON.stringify(value);
    } catch {
        return String(value);
    }
}

function displayMessage(item: ActivityItem): string {
    if (item.message) return item.message;
    const meta = normalizeMetadata(item.metadata);
    if (!meta) return formatEvent(item.event);

    const preferred = ['schedule_name', 'database_name', 'filename', 'path', 'directory', 'domain', 'email', 'name'];
    for (const key of preferred) {
        const value = meta[key];
        if (value != null && String(value).trim()) return String(value);
    }

    const skip = new Set(['schedule_id', 'database_id', 'user_id', 'id', 'uuid']);
    const bits = Object.entries(meta)
        .filter(([k, v]) => !skip.has(k) && v != null && typeof v !== 'object')
        .map(([k, v]) => `${k.replace(/_/g, ' ')}: ${v}`);
    return bits.length ? bits.join(' · ') : formatEvent(item.event);
}

export default function WebSpaceActivitiesPage() {
    const params = useParams();
    const uuidShort = String(params.uuidShort || '');
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const [items, setItems] = useState<ActivityItem[]>([]);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [pagination, setPagination] = useState({
        current_page: 1,
        last_page: 1,
        total: 0,
        per_page: 10,
        from: 0,
        to: 0,
    });
    const [detailsOpen, setDetailsOpen] = useState(false);
    const [selectedItem, setSelectedItem] = useState<ActivityItem | null>(null);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get(`/api/user/webspaces/${uuidShort}/activities`, {
                params: { page, per_page: 10, search: search.trim() || undefined },
            });
            const body = data.data || data;
            setItems(body.activities || []);
            const p = body.pagination || {};
            setPagination({
                current_page: p.current_page || page,
                last_page: p.last_page || 1,
                total: p.total || 0,
                per_page: p.per_page || 10,
                from: p.from || 0,
                to: p.to || 0,
            });
        } catch {
            setItems([]);
        } finally {
            setLoading(false);
        }
    }, [uuidShort, page, search]);

    useEffect(() => {
        void load();
    }, [load]);

    const selectedMeta = selectedItem ? normalizeMetadata(selectedItem.metadata) : null;
    const detailsPairs = selectedMeta
        ? Object.entries(selectedMeta).map(([key, value]) => ({ key, value: humanValue(value) }))
        : [];

    if (loading && items.length === 0) {
        return <PageLoading />;
    }

    return (
        <WebSpacePageWidgets pageId='webspace-activities'>
            <div className='space-y-8 pb-12'>
                <PageHeader
                    title={t('webSpaces.activities.title')}
                    description={t('webSpaces.activities.description')}
                    actions={
                        <Button
                            variant='glass'
                            onClick={() => void load()}
                            disabled={loading}
                            aria-label={t('common.refresh')}
                        >
                            <RefreshCw className={cn('h-4 w-4 sm:mr-2', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('common.refresh')}</span>
                        </Button>
                    }
                />

                <div className='group relative'>
                    <Search className='text-muted-foreground/80 group-focus-within:text-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors' />
                    <Input
                        placeholder={t('webSpaces.activities.searchPlaceholder')}
                        variant='surface'
                        className='pl-9'
                        value={search}
                        onChange={(e) => {
                            setPage(1);
                            setSearch(e.target.value);
                        }}
                    />
                </div>

                {items.length === 0 ? (
                    <EmptyState
                        icon={Activity}
                        title={t('webSpaces.activities.empty')}
                        description={
                            search
                                ? t('serverActivities.noActivitiesSearchDescription')
                                : t('webSpaces.activities.emptyHelp')
                        }
                    />
                ) : (
                    <ActivityFeed
                        total={pagination.total}
                        loading={loading}
                        onOpen={(rowId) => {
                            const found = items.find((item) => item.id === rowId);
                            if (!found) return;
                            setSelectedItem(found);
                            setDetailsOpen(true);
                        }}
                        rows={items.map((item) => {
                            const message = displayMessage(item);
                            const title = formatEvent(item.event);
                            return {
                                id: item.id,
                                title,
                                summary: message !== title ? message : undefined,
                                icon: getEventIcon(item.event),
                                iconClassName: getEventIconClass(item.event),
                                who: item.user?.username || t('webSpaces.activities.system'),
                                avatar: item.user?.avatar,
                                timestamp: item.timestamp,
                            };
                        })}
                    />
                )}

                {pagination.last_page > 1 && (
                    <ListPagination
                        page={page}
                        totalPages={pagination.last_page}
                        disabled={loading}
                        onPageChange={setPage}
                    />
                )}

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
                                        <DialogTitle>{formatEvent(selectedItem.event)}</DialogTitle>
                                        <DialogDescription>{displayMessage(selectedItem)}</DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>

                            <div className='fp-surface-inset space-y-4 rounded-lg border p-5'>
                                <dl className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
                                    <div className='space-y-1.5'>
                                        <dt className='text-muted-foreground text-xs font-semibold'>
                                            {t('serverActivities.details.executingUser')}
                                        </dt>
                                        <dd className='text-sm font-semibold'>
                                            {selectedItem.user?.username || t('webSpaces.activities.system')}
                                        </dd>
                                    </div>
                                    <div className='space-y-1.5'>
                                        <dt className='text-muted-foreground text-xs font-semibold'>
                                            {t('serverActivities.details.timestamp')}
                                        </dt>
                                        <dd className='flex items-center gap-2 text-sm font-semibold'>
                                            <Clock className='text-muted-foreground h-4 w-4 shrink-0' />
                                            {selectedItem.timestamp
                                                ? formatDateTimeInTz(selectedItem.timestamp, dateOpts)
                                                : '-'}
                                        </dd>
                                    </div>
                                </dl>
                            </div>

                            {detailsPairs.length > 0 && (
                                <div className='fp-surface-inset space-y-3 rounded-lg border p-5'>
                                    <h3 className='text-muted-foreground text-xs font-semibold'>
                                        {t('serverActivities.details.metadataPayload')}
                                    </h3>
                                    <dl className='space-y-4'>
                                        {detailsPairs.map((pair) => (
                                            <div
                                                key={pair.key}
                                                className='border-border/30 space-y-1.5 border-b pb-4 last:border-0 last:pb-0'
                                            >
                                                <dt className='text-muted-foreground text-xs font-semibold'>
                                                    {pair.key.replace(/_/g, ' ')}
                                                </dt>
                                                <dd className='text-foreground font-mono text-sm break-all'>
                                                    {pair.value}
                                                </dd>
                                            </div>
                                        ))}
                                    </dl>
                                </div>
                            )}
                        </div>
                    )}
                </Dialog>
            </div>
        </WebSpacePageWidgets>
    );
}
