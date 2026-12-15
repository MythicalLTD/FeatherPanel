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
import api from '@/lib/api';
import { useTranslation } from '@/contexts/TranslationContext';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { ResourceCard } from '@/components/featherui/ResourceCard';
import { PageHeader } from '@/components/featherui/PageHeader';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { RankedList, SimpleBarChart, SimplePieChart } from '@/components/admin/analytics/SharedCharts';
import { TrendChart } from '@/components/admin/analytics/UserCharts';
import { Boxes, Server, Archive, Activity, LayoutTemplate, ListTodo, Users, Network } from 'lucide-react';
import { ErrorState } from '@/components/featherui/ErrorState';

interface NamedCount {
    name: string;
    count: number;
}

interface DashboardData {
    vds: Record<string, number>;
    instances_by_status?: NamedCount[];
    instances_by_type?: NamedCount[];
    instances_by_node?: NamedCount[];
    instances_by_template?: NamedCount[];
    instances_trend_30d?: { date: string; count: number }[];
    totals: {
        vds_objects: number;
    };
}

export default function VdsAnalyticsPage() {
    const { t } = useTranslation();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-analytics-vds');
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [dashboard, setDashboard] = useState<DashboardData | null>(null);

    const fetchData = React.useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const res = await api.get('/admin/analytics/vds/dashboard');
            setDashboard(res.data.data);
        } catch (err) {
            console.error('Failed to fetch VDS analytics:', err);
            setError(getApiErrorMessage(err, t, 'admin.analytics.vds.error'));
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

    if (!dashboard) return null;

    const vds = dashboard.vds;
    const running = dashboard.instances_by_status?.find((r) => r.name === 'running')?.count ?? 0;
    const toSlices = (rows: NamedCount[] | undefined) => (rows ?? []).map((r) => ({ name: r.name, value: r.count }));
    const cards = [
        {
            key: 'instances',
            title: vds.instances,
            subtitle: t('admin.analytics.vds.vds_instances'),
            description: t('admin.analytics.vds.running_count', { count: String(running) }),
            icon: Boxes,
        },
        {
            key: 'nodes',
            title: vds.nodes,
            subtitle: t('admin.analytics.vds.vds_nodes'),
            description: t('admin.analytics.vds.nodes_desc'),
            icon: Server,
        },
        {
            key: 'templates',
            title: vds.templates,
            subtitle: t('admin.analytics.vds.templates'),
            description: t('admin.analytics.vds.templates_desc'),
            icon: LayoutTemplate,
        },
        {
            key: 'backups',
            title: vds.instance_backups,
            subtitle: t('admin.analytics.vds.instance_backups'),
            description: t('admin.analytics.vds.backups_desc'),
            icon: Archive,
        },
        {
            key: 'tasks',
            title: vds.tasks,
            subtitle: t('admin.analytics.vds.tasks'),
            description: t('admin.analytics.vds.tasks_desc'),
            icon: ListTodo,
        },
        {
            key: 'subusers',
            title: vds.subusers,
            subtitle: t('admin.analytics.vds.subusers'),
            description: t('admin.analytics.vds.subusers_desc'),
            icon: Users,
        },
        {
            key: 'ips',
            title: vds.instance_ips,
            subtitle: t('admin.analytics.vds.instance_ips'),
            description: t('admin.analytics.vds.ips_desc'),
            icon: Network,
        },
        {
            key: 'activities',
            title: vds.instance_activities,
            subtitle: t('admin.analytics.vds.instance_activities'),
            description: t('admin.analytics.vds.activities_desc'),
            icon: Activity,
        },
    ];

    return (
        <>
            <WidgetRenderer widgets={getWidgets('admin-analytics-vds', 'top-of-page')} />
            <div className='space-y-6'>
                <PageHeader
                    title={t('admin.analytics.vds.title')}
                    description={t('admin.analytics.vds.subtitle')}
                    icon={Boxes}
                />

                <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                    {cards.map((card) => (
                        <ResourceCard
                            key={card.key}
                            title={String(card.title ?? 0)}
                            subtitle={card.subtitle}
                            description={card.description}
                            icon={card.icon}
                            className='fp-surface border'
                        />
                    ))}
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <SimplePieChart
                        title={t('admin.analytics.vds.by_status')}
                        description={t('admin.analytics.vds.by_status_desc')}
                        data={toSlices(dashboard.instances_by_status)}
                    />
                    <SimplePieChart
                        title={t('admin.analytics.vds.by_type')}
                        description={t('admin.analytics.vds.by_type_desc')}
                        data={toSlices(dashboard.instances_by_type)}
                    />
                </div>

                <div className='grid grid-cols-1 gap-4 lg:grid-cols-3'>
                    <TrendChart
                        className='lg:col-span-2'
                        title={t('admin.analytics.vds.trend')}
                        description={t('admin.analytics.vds.trend_desc')}
                        data={dashboard.instances_trend_30d ?? []}
                        color='#6366f1'
                    />
                    <SimpleBarChart
                        title={t('admin.analytics.vds.runtime_breakdown')}
                        description={t('admin.analytics.vds.runtime_breakdown_desc')}
                        data={[
                            { name: t('admin.analytics.vds.subusers'), value: vds.subusers ?? 0 },
                            { name: t('admin.analytics.vds.instance_ips'), value: vds.instance_ips ?? 0 },
                            { name: t('admin.analytics.vds.backups'), value: vds.instance_backups ?? 0 },
                            { name: t('admin.analytics.vds.tasks'), value: vds.tasks ?? 0 },
                        ]}
                        color='#22c55e'
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <RankedList
                        title={t('admin.analytics.vds.by_node')}
                        description={t('admin.analytics.vds.by_node_desc')}
                        empty={t('admin.analytics.vds.empty')}
                        items={(dashboard.instances_by_node ?? []).map((r) => ({
                            key: r.name,
                            label: r.name,
                            value: r.count,
                        }))}
                    />
                    <RankedList
                        title={t('admin.analytics.vds.by_template')}
                        description={t('admin.analytics.vds.by_template_desc')}
                        empty={t('admin.analytics.vds.empty')}
                        items={(dashboard.instances_by_template ?? []).map((r) => ({
                            key: r.name,
                            label: r.name,
                            value: r.count,
                        }))}
                    />
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('admin-analytics-vds', 'bottom-of-page')} />
        </>
    );
}
