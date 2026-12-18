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
import {
    PieChart,
    Pie,
    Cell,
    Tooltip,
    ResponsiveContainer,
    Legend,
    BarChart,
    Bar,
    XAxis,
    YAxis,
    CartesianGrid,
} from 'recharts';
import type { ValueType } from 'recharts/types/component/DefaultTooltipContent';
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@/components/ui/card';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

const COLORS = ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#6366f1'];

interface SimplePieChartProps {
    title: string;
    description: string;
    data: { name: string; value: number }[];
    /** Slices shown on their own; the rest are folded into one "Other" slice. */
    maxSlices?: number;
}

/** Drops empty slices, merges slices that share a label and folds the long tail into "Other". */
function toSlices(data: { name: string; value: number }[], maxSlices: number, otherLabel: string) {
    const merged = new Map<string, number>();
    for (const d of data) {
        const value = Number(d.value) || 0;
        if (value <= 0) continue;
        merged.set(d.name, (merged.get(d.name) ?? 0) + value);
    }
    const sorted = [...merged].map(([name, value]) => ({ name, value })).sort((a, b) => b.value - a.value);
    if (sorted.length <= maxSlices) return sorted;
    const head = sorted.slice(0, maxSlices - 1);
    const rest = sorted.slice(maxSlices - 1).reduce((sum, d) => sum + d.value, 0);
    return [...head, { name: otherLabel, value: rest }];
}

export function SimplePieChart({ title, description, data, maxSlices = 6 }: SimplePieChartProps) {
    const { t } = useTranslation();
    const slices = toSlices(data, maxSlices, t('admin.analytics.charts.other'));
    const total = slices.reduce((sum, d) => sum + d.value, 0);

    return (
        <Card className='fp-surface col-span-1 flex min-w-0 flex-col border'>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent className='flex min-w-0 flex-1 flex-col gap-4'>
                {slices.length === 0 ? (
                    <div className='text-muted-foreground flex min-h-48 flex-1 items-center justify-center rounded-lg border border-dashed text-sm'>
                        {t('admin.analytics.charts.empty')}
                    </div>
                ) : (
                    <>
                        <div className='h-48 shrink-0'>
                            <ResponsiveContainer width='100%' height='100%'>
                                <PieChart>
                                    <Pie
                                        data={slices}
                                        cx='50%'
                                        cy='50%'
                                        innerRadius={56}
                                        outerRadius={80}
                                        paddingAngle={slices.length > 1 ? 3 : 0}
                                        dataKey='value'
                                        nameKey='name'
                                    >
                                        {slices.map((entry, index) => (
                                            <Cell
                                                key={entry.name}
                                                fill={COLORS[index % COLORS.length]}
                                                stroke='hsl(var(--card))'
                                                strokeWidth={2}
                                            />
                                        ))}
                                    </Pie>
                                    <Tooltip
                                        contentStyle={{
                                            backgroundColor: 'hsl(var(--card))',
                                            borderColor: 'hsl(var(--border))',
                                            borderRadius: '0.5rem',
                                            color: 'hsl(var(--foreground))',
                                        }}
                                        itemStyle={{ color: 'hsl(var(--foreground))' }}
                                        labelStyle={{ color: 'hsl(var(--muted-foreground))' }}
                                    />
                                </PieChart>
                            </ResponsiveContainer>
                        </div>
                        <ul className='grid min-w-0 gap-1.5 text-sm'>
                            {slices.map((entry, index) => (
                                <li key={entry.name} className='flex min-w-0 items-center gap-2'>
                                    <span
                                        className='h-2.5 w-2.5 shrink-0 rounded-sm'
                                        style={{ backgroundColor: COLORS[index % COLORS.length] }}
                                        aria-hidden
                                    />
                                    <span className='text-muted-foreground min-w-0 flex-1 truncate' title={entry.name}>
                                        {entry.name}
                                    </span>
                                    <span className='shrink-0 font-medium tabular-nums'>
                                        {entry.value.toLocaleString()}
                                    </span>
                                    <span className='text-muted-foreground w-10 shrink-0 text-right text-xs tabular-nums'>
                                        {`${total > 0 ? Math.round((entry.value / total) * 100) : 0}%`}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </CardContent>
        </Card>
    );
}

interface NodeResourceChartProps {
    title: string;
    description: string;
    data: { name: string; memory_usage: number; disk_usage: number }[];
    /** Only the busiest nodes are drawn, so the bars stay readable on large fleets. */
    limit?: number;
}

export function NodeResourceChart({ title, description, data, limit = 12 }: NodeResourceChartProps) {
    const { t } = useTranslation();
    const rows = [...data]
        .sort((a, b) => Math.max(b.memory_usage, b.disk_usage) - Math.max(a.memory_usage, a.disk_usage))
        .slice(0, limit);
    const axisTick = { fontSize: 11, fill: 'hsl(var(--muted-foreground))' } as const;
    return (
        <Card className='fp-surface col-span-1 min-w-0 border'>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent className='h-80'>
                <ResponsiveContainer width='100%' height='100%'>
                    <BarChart data={rows} margin={{ top: 4, right: 8, bottom: 0, left: -8 }} barGap={2}>
                        <CartesianGrid vertical={false} stroke='hsl(var(--border))' strokeOpacity={0.5} />
                        <XAxis dataKey='name' tick={axisTick} tickLine={false} axisLine={false} minTickGap={8} />
                        <YAxis
                            tick={axisTick}
                            tickLine={false}
                            axisLine={false}
                            width={48}
                            tickFormatter={(val) => `${val}%`}
                        />
                        <Tooltip
                            cursor={{ fill: 'hsl(var(--muted))', opacity: 0.3 }}
                            contentStyle={{
                                backgroundColor: 'hsl(var(--card))',
                                borderColor: 'hsl(var(--border))',
                                borderRadius: '0.5rem',
                                color: 'hsl(var(--foreground))',
                            }}
                            itemStyle={{ color: 'hsl(var(--foreground))' }}
                            labelStyle={{ color: 'hsl(var(--muted-foreground))' }}
                            formatter={(value: ValueType | undefined, name) => [
                                typeof value === 'number' ? `${value.toFixed(1)}%` : String(value ?? ''),
                                String(name ?? ''),
                            ]}
                        />
                        <Legend wrapperStyle={{ fontSize: 12 }} />
                        <Bar
                            dataKey='memory_usage'
                            name={t('admin.analytics.infrastructure.memory_usage')}
                            fill='#3b82f6'
                            radius={[4, 4, 0, 0]}
                            maxBarSize={32}
                        />
                        <Bar
                            dataKey='disk_usage'
                            name={t('admin.analytics.infrastructure.disk_usage')}
                            fill='#10b981'
                            radius={[4, 4, 0, 0]}
                            maxBarSize={32}
                        />
                    </BarChart>
                </ResponsiveContainer>
            </CardContent>
        </Card>
    );
}

interface SimpleBarChartProps {
    title: string;
    description: string;
    data: { name: string; value: number }[];
    color?: string;
    className?: string;
}

const barAxisTick = { fontSize: 11, fill: 'hsl(var(--muted-foreground))' } as const;

export function SimpleBarChart({ title, description, data, color = '#3b82f6', className }: SimpleBarChartProps) {
    return (
        <Card className={cn('fp-surface col-span-1 min-w-0 border', className)}>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent className='h-72'>
                <ResponsiveContainer width='100%' height='100%'>
                    <BarChart data={data} margin={{ top: 4, right: 8, bottom: 0, left: -12 }}>
                        <CartesianGrid vertical={false} stroke='hsl(var(--border))' strokeOpacity={0.5} />
                        <XAxis dataKey='name' tick={barAxisTick} tickLine={false} axisLine={false} minTickGap={8} />
                        <YAxis tick={barAxisTick} tickLine={false} axisLine={false} allowDecimals={false} width={44} />
                        <Tooltip
                            cursor={{ fill: 'hsl(var(--muted))', opacity: 0.3 }}
                            contentStyle={{
                                backgroundColor: 'hsl(var(--card))',
                                borderColor: 'hsl(var(--border))',
                                borderRadius: '0.5rem',
                                color: 'hsl(var(--foreground))',
                            }}
                            itemStyle={{ color: 'hsl(var(--foreground))' }}
                            labelStyle={{ color: 'hsl(var(--muted-foreground))' }}
                        />
                        <Bar dataKey='value' fill={color} radius={[4, 4, 0, 0]} maxBarSize={48} />
                    </BarChart>
                </ResponsiveContainer>
            </CardContent>
        </Card>
    );
}

interface RankedListProps {
    title: string;
    description?: string;
    items: { key: string | number; label: React.ReactNode; value: number; hint?: React.ReactNode; title?: string }[];
    empty: string;
    className?: string;
    /** Formats the number on the right, e.g. as a percentage or size. */
    format?: (value: number) => string;
}

/** A top-N list with a proportional bar behind each row. */
export function RankedList({ title, description, items, empty, className, format }: RankedListProps) {
    const max = Math.max(1, ...items.map((i) => i.value));
    return (
        <Card className={cn('fp-surface col-span-1 min-w-0 border', className)}>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                {description ? <CardDescription>{description}</CardDescription> : null}
            </CardHeader>
            <CardContent>
                {items.length === 0 ? (
                    <div className='text-muted-foreground flex min-h-32 items-center justify-center rounded-lg border border-dashed text-sm'>
                        {empty}
                    </div>
                ) : (
                    <ol className='space-y-1.5'>
                        {items.map((item, index) => (
                            <li key={item.key} className='relative overflow-hidden rounded-md px-2.5 py-1.5 text-sm'>
                                <span
                                    className='bg-primary/10 absolute inset-y-0 left-0 rounded-md'
                                    style={{ width: `${(item.value / max) * 100}%` }}
                                    aria-hidden
                                />
                                <span className='relative flex min-w-0 items-center gap-2'>
                                    <span className='text-muted-foreground w-5 shrink-0 text-xs tabular-nums'>
                                        {index + 1}
                                    </span>
                                    <span className='min-w-0 flex-1'>
                                        <span className='block truncate' title={item.title}>
                                            {item.label}
                                        </span>
                                        {item.hint ? (
                                            <span className='text-muted-foreground block truncate text-xs'>
                                                {item.hint}
                                            </span>
                                        ) : null}
                                    </span>
                                    <span className='shrink-0 font-semibold tabular-nums'>
                                        {format ? format(item.value) : item.value.toLocaleString()}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ol>
                )}
            </CardContent>
        </Card>
    );
}
