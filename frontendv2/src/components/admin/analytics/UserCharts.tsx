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

import React, { useId } from 'react';
import { AreaChart, Area, Tooltip, ResponsiveContainer, XAxis, YAxis, CartesianGrid } from 'recharts';
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@/components/ui/card';
import { formatBucketLabel } from '@/lib/kpi-overview';
import { cn } from '@/lib/utils';

export { SimplePieChart } from './SharedCharts';

const axisTick = { fontSize: 11, fill: 'hsl(var(--muted-foreground))' } as const;

interface TrendChartProps {
    title: string;
    description: string;
    data: { date: string; count: number }[];
    color?: string;
    className?: string;
}

export function TrendChart({ title, description, data, color = '#8b5cf6', className }: TrendChartProps) {
    const gradientId = `trend-${useId().replace(/:/g, '')}`;
    const points = data.map((d) => ({ date: d.date, count: Number(d.count) || 0 }));

    return (
        <Card className={cn('fp-surface col-span-1 min-w-0 border', className)}>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent className='h-[300px]'>
                <ResponsiveContainer width='100%' height='100%'>
                    <AreaChart data={points} margin={{ top: 4, right: 8, bottom: 0, left: -12 }}>
                        <defs>
                            <linearGradient id={gradientId} x1='0' y1='0' x2='0' y2='1'>
                                <stop offset='0%' stopColor={color} stopOpacity={0.35} />
                                <stop offset='100%' stopColor={color} stopOpacity={0} />
                            </linearGradient>
                        </defs>
                        <CartesianGrid vertical={false} stroke='hsl(var(--border))' strokeOpacity={0.5} />
                        <XAxis
                            dataKey='date'
                            tick={axisTick}
                            tickLine={false}
                            axisLine={false}
                            minTickGap={24}
                            tickFormatter={(v: string) => formatBucketLabel(v, 'day')}
                        />
                        <YAxis tick={axisTick} tickLine={false} axisLine={false} allowDecimals={false} width={44} />
                        <Tooltip
                            labelFormatter={(v) => formatBucketLabel(String(v), 'day', true)}
                            contentStyle={{
                                backgroundColor: 'hsl(var(--card))',
                                borderColor: 'hsl(var(--border))',
                                borderRadius: '0.5rem',
                                color: 'hsl(var(--foreground))',
                            }}
                            itemStyle={{ color: 'hsl(var(--foreground))' }}
                        />
                        <Area
                            type='monotone'
                            dataKey='count'
                            stroke={color}
                            strokeWidth={2}
                            fill={`url(#${gradientId})`}
                            activeDot={{ r: 5 }}
                        />
                    </AreaChart>
                </ResponsiveContainer>
            </CardContent>
        </Card>
    );
}
