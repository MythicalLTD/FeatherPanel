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

import { getApiErrorMessage } from '@/lib/api-errors';
import React, { useEffect, useState } from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import api from '@/lib/api';
import { activityLabel } from '@/lib/activity-labels';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { ActivityTrendChart, ActivityBreakdownChart } from '@/components/admin/analytics/ActivityCharts';
import { RankedList, SimpleBarChart } from '@/components/admin/analytics/SharedCharts';
import { ResourceCard } from '@/components/featherui/ResourceCard';
import { PageHeader } from '@/components/featherui/PageHeader';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { Activity, Clock, Calendar, TrendingUp, List } from 'lucide-react';
import { ErrorState } from '@/components/featherui/ErrorState';

interface ActivityStats {
    total: number;
    today: number;
    this_week: number;
    this_month: number;
    active_users_today: number;
    peak_hour: number;
}

interface ActivityTrend {
    date: string;
    count: number;
}

interface ActivityBreakdown {
    activity_type: string;
    count: number;
}

interface TopActivity {
    name: string;
    count: number;
}

export default function ActivityAnalyticsPage() {
    const { t } = useTranslation();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-analytics-activity');
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    const [stats, setStats] = useState<ActivityStats | null>(null);
    const [trend, setTrend] = useState<ActivityTrend[]>([]);
    const [breakdown, setBreakdown] = useState<ActivityBreakdown[]>([]);
    const [topActivities, setTopActivities] = useState<TopActivity[]>([]);
    const [hourly, setHourly] = useState<{ label: string; count: number }[]>([]);

    const fetchData = React.useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const [statsRes, trendRes, breakdownRes, topRes, hourlyRes] = await Promise.all([
                api.get('/admin/analytics/activity/stats'),
                api.get('/admin/analytics/activity/trend'),
                api.get('/admin/analytics/activity/breakdown'),
                api.get('/admin/analytics/activity/top?limit=10'),
                api.get('/admin/analytics/activity/hourly'),
            ]);

            setStats(statsRes.data.data);
            setTrend(trendRes.data.data.data || []);

            setBreakdown(
                (breakdownRes.data.data.activities || []).map((a: { name: string; count: number }) => ({
                    activity_type: activityLabel(a.name, t),
                    count: a.count,
                })),
            );
            setTopActivities(topRes.data.data.activities || []);
            setHourly(hourlyRes.data.data.data || []);
        } catch (err) {
            console.error('Failed to fetch activity analytics:', err);
            setError(getApiErrorMessage(err, t, 'admin.analytics.activity.error'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        fetchData();
    }, [fetchData]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    if (loading) {
        return (
            <div className='flex min-h-[400px] items-center justify-center'>
                <div className='border-primary h-8 w-8 animate-spin rounded-full border-b-2'></div>
            </div>
        );
    }

    if (error) {
        return <ErrorState message={error} onRetry={fetchData} retryLabel={t('admin.analytics.activity.retry')} />;
    }

    return (
        <>
            <WidgetRenderer widgets={getWidgets('admin-analytics-activity', 'top-of-page')} />
            <div className='space-y-6'>
                <PageHeader
                    title={t('admin.analytics.activity.title')}
                    description={t('admin.analytics.activity.subtitle')}
                    icon={Activity}
                />

                {stats && (
                    <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                        <ResourceCard
                            title={stats.today.toString()}
                            subtitle={t('admin.analytics.activity.today')}
                            description={t('admin.analytics.activity.active_users', {
                                count: String(stats.active_users_today),
                            })}
                            icon={Activity}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={stats.this_week.toString()}
                            subtitle={t('admin.analytics.activity.this_week')}
                            description={t('admin.analytics.activity.last_7_days')}
                            icon={Calendar}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={stats.this_month.toString()}
                            subtitle={t('admin.analytics.activity.this_month')}
                            description={t('admin.analytics.activity.last_30_days')}
                            icon={Calendar}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={`${stats.peak_hour}:00`}
                            subtitle={t('admin.analytics.activity.peak_hour')}
                            description={t('admin.analytics.activity.most_active_time')}
                            icon={Clock}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={stats.total.toString()}
                            subtitle={t('admin.analytics.activity.total_activities')}
                            description={t('admin.analytics.activity.all_time_activity_events')}
                            icon={TrendingUp}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={(topActivities[0]?.count ?? 0).toString()}
                            subtitle={t('admin.analytics.activity.top_activity_type')}
                            description={
                                topActivities[0]
                                    ? activityLabel(topActivities[0].name, t)
                                    : t('admin.analytics.activity.no_activity_data')
                            }
                            icon={List}
                            className='fp-surface border'
                        />
                    </div>
                )}

                <div className='grid gap-4 md:grid-cols-1 lg:grid-cols-3'>
                    <ActivityTrendChart data={trend} />
                    <ActivityBreakdownChart data={breakdown} />
                </div>

                <div className='grid gap-4 lg:grid-cols-3'>
                    <SimpleBarChart
                        title={t('admin.analytics.activity.hourly_title')}
                        description={t('admin.analytics.activity.hourly_desc')}
                        data={hourly.map((h) => ({ name: h.label, value: h.count }))}
                        color='#8b5cf6'
                        className='lg:col-span-2'
                    />
                    <RankedList
                        title={t('admin.analytics.activity.top_title')}
                        description={t('admin.analytics.activity.top_desc')}
                        empty={t('admin.analytics.activity.no_activity_data')}
                        items={topActivities.map((a) => ({
                            key: a.name,
                            label: activityLabel(a.name, t),
                            title: a.name,
                            value: a.count,
                        }))}
                    />
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('admin-analytics-activity', 'bottom-of-page')} />
        </>
    );
}
