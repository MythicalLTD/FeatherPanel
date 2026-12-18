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

import React, { useCallback, useEffect, useState } from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import api from '@/lib/api';
import { PageHeader } from '@/components/featherui/PageHeader';
import { ResourceCard } from '@/components/featherui/ResourceCard';
import { ErrorState } from '@/components/featherui/ErrorState';
import { RankedList, SimplePieChart } from '@/components/admin/analytics/SharedCharts';
import { formatBucketLabel } from '@/lib/kpi-overview';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { CartesianGrid, Legend, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { Globe, Users, TrendingUp, Languages, UserPlus } from 'lucide-react';

interface LanguageStat {
    locale: string;
    name: string;
    user_count: number;
    percentage: number;
}

interface LanguageTrend {
    locale: string;
    name: string;
    month: string;
    count: number;
}

const LINE_COLORS = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6'];
const axisTick = { fontSize: 11, fill: 'hsl(var(--muted-foreground))' } as const;

/** The last 12 months as YYYY-MM, oldest first, so months without sign-ups still get a point. */
function lastTwelveMonths(): string[] {
    const now = new Date();
    return Array.from({ length: 12 }, (_, i) => {
        const d = new Date(now.getFullYear(), now.getMonth() - 11 + i, 1);
        return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
    });
}

export default function LanguageAnalyticsPage() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [languages, setLanguages] = useState<LanguageStat[]>([]);
    const [trends, setTrends] = useState<LanguageTrend[]>([]);
    const [totalUsers, setTotalUsers] = useState(0);

    const fetchData = useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const [statsRes, trendsRes] = await Promise.all([
                api.get('/admin/analytics/languages'),
                api.get('/admin/analytics/languages/trends'),
            ]);
            setLanguages(statsRes.data.data.languages || []);
            setTotalUsers(statsRes.data.data.total_users || 0);
            setTrends(trendsRes.data.data.trends || []);
        } catch (err) {
            console.error('Failed to fetch language analytics:', err);
            setError(getApiErrorMessage(err, t, 'admin.analytics.languages.messages.fetch_failed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        fetchData();
    }, [fetchData]);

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

    const trendLocales = languages.slice(0, LINE_COLORS.length);
    const trendData = lastTwelveMonths().map((month) => {
        const row: Record<string, string | number> = { month };
        for (const lang of trendLocales) {
            row[lang.locale] = trends.find((tr) => tr.month === month && tr.locale === lang.locale)?.count ?? 0;
        }
        return row;
    });
    const newInYear = trends.reduce((sum, tr) => sum + tr.count, 0);
    const top = languages[0];

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('admin.analytics.languages.title')}
                description={t('admin.analytics.languages.subtitle')}
                icon={Globe}
            />

            <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                <ResourceCard
                    title={totalUsers.toLocaleString()}
                    subtitle={t('admin.analytics.languages.total_users')}
                    description={t('admin.analytics.languages.total_users_desc')}
                    icon={Users}
                    className='fp-surface border'
                />
                <ResourceCard
                    title={String(languages.length)}
                    subtitle={t('admin.analytics.languages.total_languages')}
                    description={t('admin.analytics.languages.languages_desc')}
                    icon={Languages}
                    className='fp-surface border'
                />
                <ResourceCard
                    title={top?.name ?? '-'}
                    subtitle={t('admin.analytics.languages.top_language')}
                    description={t('admin.analytics.languages.top_language_share', {
                        percentage: String(top?.percentage ?? 0),
                    })}
                    icon={TrendingUp}
                    className='fp-surface border'
                />
                <ResourceCard
                    title={newInYear.toLocaleString()}
                    subtitle={t('admin.analytics.languages.new_12m')}
                    description={t('admin.analytics.languages.new_12m_desc')}
                    icon={UserPlus}
                    className='fp-surface border'
                />
            </div>

            <div className='grid gap-4 lg:grid-cols-2'>
                <SimplePieChart
                    title={t('admin.analytics.languages.distribution')}
                    description={t('admin.analytics.languages.distribution_desc')}
                    data={languages.map((l) => ({ name: l.name, value: l.user_count }))}
                />
                <RankedList
                    title={t('admin.analytics.languages.all_languages')}
                    description={t('admin.analytics.languages.all_languages_desc')}
                    empty={t('admin.analytics.languages.messages.fetch_failed')}
                    items={languages.map((l) => ({
                        key: l.locale,
                        label: l.name,
                        hint: `${l.locale} · ${l.percentage}%`,
                        value: l.user_count,
                    }))}
                />
            </div>

            <Card className='fp-surface min-w-0 border'>
                <CardHeader>
                    <CardTitle>{t('admin.analytics.languages.trends')}</CardTitle>
                    <CardDescription>{t('admin.analytics.languages.trends_desc')}</CardDescription>
                </CardHeader>
                <CardContent className='h-80'>
                    <ResponsiveContainer width='100%' height='100%'>
                        <LineChart data={trendData} margin={{ top: 4, right: 8, bottom: 0, left: -12 }}>
                            <CartesianGrid vertical={false} stroke='hsl(var(--border))' strokeOpacity={0.5} />
                            <XAxis
                                dataKey='month'
                                tick={axisTick}
                                tickLine={false}
                                axisLine={false}
                                tickFormatter={(v: string) => formatBucketLabel(`${v}-01`, 'month')}
                            />
                            <YAxis tick={axisTick} tickLine={false} axisLine={false} allowDecimals={false} width={44} />
                            <Tooltip
                                labelFormatter={(v) => formatBucketLabel(`${String(v)}-01`, 'month', true)}
                                contentStyle={{
                                    backgroundColor: 'hsl(var(--card))',
                                    borderColor: 'hsl(var(--border))',
                                    borderRadius: '0.5rem',
                                    color: 'hsl(var(--foreground))',
                                }}
                                itemStyle={{ color: 'hsl(var(--foreground))' }}
                                labelStyle={{ color: 'hsl(var(--muted-foreground))' }}
                            />
                            <Legend wrapperStyle={{ fontSize: 12 }} />
                            {trendLocales.map((lang, index) => (
                                <Line
                                    key={lang.locale}
                                    type='monotone'
                                    dataKey={lang.locale}
                                    name={lang.name}
                                    stroke={LINE_COLORS[index]}
                                    strokeWidth={2}
                                    dot={false}
                                />
                            ))}
                        </LineChart>
                    </ResponsiveContainer>
                </CardContent>
            </Card>
        </div>
    );
}
