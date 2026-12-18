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

import { useState, useEffect, useCallback } from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import { useLiveRefresh } from '@/hooks/useLiveRefresh';
import { realtimeTopics } from '@/lib/realtime';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Clock, RefreshCw } from 'lucide-react';
import axios from 'axios';
import { ActivityFeed } from '@/components/dashboard/ActivityFeed';
import { formatRelativeTime } from '@/lib/dateUtils';
import type { Activity } from '@/types/activity';
import { ListPagination } from '@/components/featherui/ListPagination';

interface PaginationInfo {
    current_page: number;
    per_page: number;
    total_records: number;
    total_pages: number;
    has_next: boolean;
    has_prev: boolean;
    from: number;
    to: number;
}

export default function ActivityTab() {
    const { t } = useTranslation();
    const { user } = useSession();
    const dateOpts = useDateFormatOptions();
    const [activities, setActivities] = useState<Activity[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [searchQuery, setSearchQuery] = useState('');
    const [pagination, setPagination] = useState<PaginationInfo | null>(null);
    const [currentPage, setCurrentPage] = useState(1);

    const fetchActivities = useCallback(
        async (page: number = 1, opts?: { silent?: boolean }) => {
            const silent = opts?.silent === true;
            if (!silent) setLoading(true);
            try {
                const params = new URLSearchParams({
                    page: page.toString(),
                    limit: '10',
                });
                if (searchQuery.trim()) {
                    params.append('search', searchQuery.trim());
                }

                const { data } = await axios.get(`/api/user/activities?${params.toString()}`);
                if (data.success && data.data) {
                    setActivities(data.data.activities || []);
                    setPagination(data.data.pagination);
                    setCurrentPage(page);
                    setLoadError(null);
                }
            } catch (error) {
                console.error('Error fetching activities:', error);
                if (!silent) setLoadError(t('account.activity.loadFailed'));
            } finally {
                if (!silent) setLoading(false);
            }
        },
        [searchQuery, t],
    );

    useEffect(() => {
        void fetchActivities();
    }, [fetchActivities]);

    const liveStatus = useLiveRefresh({
        topics: [user?.uuid && realtimeTopics.user(user.uuid)],
        types: ['activity.updated'],
        refresh: () => {
            // Keep the current page/search; only silent-refresh so the list updates in place.
            void fetchActivities(currentPage, { silent: true });
        },
        pollMs: 60_000,
        enabled: Boolean(user?.uuid),
    });

    useEffect(() => {
        const timeout = setTimeout(() => {
            if (searchQuery !== undefined) {
                fetchActivities(1);
            }
        }, 500);
        return () => clearTimeout(timeout);
    }, [searchQuery, fetchActivities]);

    const formatDate = (dateString: string): string => formatRelativeTime(dateString, dateOpts);

    const visiblePages = () => {
        if (!pagination) return [];
        const pages: number[] = [];
        const total = pagination.total_pages;
        const current = pagination.current_page;

        pages.push(1);
        for (let i = Math.max(2, current - 1); i <= Math.min(total - 1, current + 1); i++) {
            if (!pages.includes(i)) pages.push(i);
        }
        if (total > 1 && !pages.includes(total)) {
            pages.push(total);
        }
        return pages.sort((a, b) => a - b);
    };

    if (loading && activities.length === 0) {
        return (
            <div className='flex items-center justify-center py-12'>
                <div className='flex items-center gap-3'>
                    <div className='border-primary h-6 w-6 animate-spin rounded-full border-2 border-t-transparent'></div>
                    <span className='text-muted-foreground'>{t('account.activity.loading')}</span>
                </div>
            </div>
        );
    }

    return (
        <div className='space-y-5'>
            <div className='border-border border-b pb-4'>
                <div className='flex flex-wrap items-center gap-2'>
                    <h3 className='text-foreground text-base font-semibold'>{t('account.activity.title')}</h3>
                    {liveStatus === 'open' && (
                        <span className='inline-flex items-center gap-1 rounded-full bg-emerald-500/12 px-1.5 py-0.5 text-xs font-medium text-emerald-600 dark:text-emerald-400'>
                            <span className='h-1.5 w-1.5 rounded-full bg-emerald-500' aria-hidden />
                            {t('account.activity.live')}
                        </span>
                    )}
                </div>
                <p className='text-muted-foreground mt-1 text-sm'>{t('account.activity.description')}</p>
            </div>

            <div className='relative'>
                <Input
                    type='text'
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder={t('account.activity.searchPlaceholder')}
                />
            </div>

            <div className='flex items-center justify-between'>
                <p className='text-muted-foreground text-sm'>
                    {activities.length === 0 ? null : pagination ? (
                        <span>
                            {t('account.activity.showingActivities', {
                                from: pagination.from.toString(),
                                to: pagination.to.toString(),
                                total: pagination.total_records.toString(),
                            })}
                        </span>
                    ) : (
                        <span>{t('account.activity.totalActivities', { count: activities.length.toString() })}</span>
                    )}
                </p>
                <Button variant='outline' size='sm' onClick={() => fetchActivities(currentPage)}>
                    <RefreshCw className='mr-2 h-4 w-4' />
                    {t('account.activity.refresh')}
                </Button>
            </div>

            {pagination && pagination.total_pages > 1 && (
                <ListPagination
                    page={pagination.current_page}
                    totalPages={pagination.total_pages}
                    onPageChange={(nextPage) => fetchActivities(nextPage)}
                />
            )}

            {activities.length > 0 ? (
                <ActivityFeed activities={activities} formatDate={formatDate} />
            ) : loadError ? (
                <ErrorState message={loadError} onRetry={() => void fetchActivities(currentPage)} />
            ) : (
                <EmptyState
                    icon={Clock}
                    title={searchQuery ? t('account.activity.noSearchResults') : t('account.activity.noActivities')}
                    description={
                        searchQuery ? t('account.activity.tryDifferentSearch') : t('account.activity.emptyDescription')
                    }
                />
            )}

            {pagination && pagination.total_pages > 1 && (
                <div className='flex items-center justify-center gap-1'>
                    {visiblePages().map((page) => (
                        <Button
                            key={page}
                            variant={page === pagination.current_page ? 'selected' : 'outline'}
                            size='sm'
                            onClick={() => fetchActivities(page)}
                        >
                            {page}
                        </Button>
                    ))}
                </div>
            )}
        </div>
    );
}
