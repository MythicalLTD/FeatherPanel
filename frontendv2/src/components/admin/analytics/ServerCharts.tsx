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

import React from 'react';
import { LineChart, Line, Tooltip, ResponsiveContainer, Legend, XAxis, YAxis, CartesianGrid } from 'recharts';
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@/components/ui/card';
import { useTranslation } from '@/contexts/TranslationContext';
import { formatBucketLabel } from '@/lib/kpi-overview';

export { SimplePieChart, SimpleBarChart } from './SharedCharts';
export { TrendChart } from './UserCharts';

interface ResourceTrendChartProps {
    title: string;
    description: string;
    data: { date: string; memory: number | null; disk: number | null; cpu: number | null }[];
}

export function ResourceTrendChart({ title, description, data }: ResourceTrendChartProps) {
    const { t } = useTranslation();
    return (
        <Card className='fp-surface col-span-1 min-w-0 border'>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent className='h-87.5'>
                <ResponsiveContainer width='100%' height='100%'>
                    <LineChart data={data}>
                        <CartesianGrid strokeDasharray='3 3' className='stroke-muted' />
                        <XAxis
                            dataKey='date'
                            className='text-xs'
                            minTickGap={24}
                            tickFormatter={(v: string) => formatBucketLabel(v, 'day')}
                        />
                        <YAxis className='text-xs' />
                        <Tooltip
                            contentStyle={{
                                backgroundColor: 'hsl(var(--card))',
                                borderColor: 'hsl(var(--border))',
                                borderRadius: '0.5rem',
                                color: 'hsl(var(--foreground))',
                            }}
                            itemStyle={{ color: 'hsl(var(--foreground))' }}
                        />
                        <Legend />
                        <Line
                            type='monotone'
                            dataKey='memory'
                            name={t('servers.memory')}
                            stroke='#3b82f6'
                            strokeWidth={2}
                            dot={false}
                            connectNulls
                        />
                        <Line
                            type='monotone'
                            dataKey='disk'
                            name={t('servers.disk')}
                            stroke='#10b981'
                            strokeWidth={2}
                            dot={false}
                            connectNulls
                        />
                        <Line
                            type='monotone'
                            dataKey='cpu'
                            name={t('servers.cpu')}
                            stroke='#ef4444'
                            strokeWidth={2}
                            dot={false}
                            connectNulls
                        />
                    </LineChart>
                </ResponsiveContainer>
            </CardContent>
        </Card>
    );
}
