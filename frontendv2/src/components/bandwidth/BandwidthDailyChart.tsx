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

import { useMemo } from 'react';
import { Bar, BarChart, CartesianGrid, Legend, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useTranslation } from '@/contexts/TranslationContext';
import { formatBytes } from '@/lib/format';

export interface BandwidthDay {
    date: string;
    rx_bytes: number;
    tx_bytes: number;
}

interface BandwidthDailyChartProps {
    days: BandwidthDay[];
    /** First and last UTC day to draw; days without traffic are shown as zero. */
    from: string;
    to: string;
}

const RX_COLOR = '#3b82f6';
const TX_COLOR = '#10b981';

/** Every UTC day from `from` to `to`, inclusive (YYYY-MM-DD). */
export function utcDayRange(from: string, to: string): string[] {
    const out: string[] = [];
    const start = Date.parse(`${from}T00:00:00Z`);
    const end = Date.parse(`${to}T00:00:00Z`);
    if (!Number.isFinite(start) || !Number.isFinite(end)) return out;
    for (let ts = start; ts <= end && out.length < 400; ts += 86_400_000) {
        out.push(new Date(ts).toISOString().slice(0, 10));
    }
    return out;
}

/** Stacked daily bars: traffic in (received) and out (sent) per UTC day. */
export function BandwidthDailyChart({ days, from, to }: BandwidthDailyChartProps) {
    const { t, locale } = useTranslation();

    const rows = useMemo(() => {
        const byDate = new Map(days.map((d) => [d.date, d]));
        return utcDayRange(from, to).map((date) => ({
            date,
            rx: byDate.get(date)?.rx_bytes ?? 0,
            tx: byDate.get(date)?.tx_bytes ?? 0,
        }));
    }, [days, from, to]);

    const formatDay = (date: string) =>
        new Date(`${date}T00:00:00Z`).toLocaleDateString(locale, { month: 'short', day: 'numeric', timeZone: 'UTC' });

    if (rows.every((r) => r.rx === 0 && r.tx === 0)) {
        return <p className='text-muted-foreground py-10 text-center text-sm'>{t('bandwidth.chart.empty')}</p>;
    }

    return (
        <div className='h-64 w-full'>
            <ResponsiveContainer width='100%' height='100%'>
                <BarChart data={rows} margin={{ top: 8, right: 8, bottom: 0, left: 8 }}>
                    <CartesianGrid strokeDasharray='3 3' stroke='currentColor' strokeOpacity={0.08} vertical={false} />
                    <XAxis
                        dataKey='date'
                        tickFormatter={formatDay}
                        tick={{ fontSize: 11 }}
                        tickLine={false}
                        axisLine={false}
                        minTickGap={16}
                    />
                    <YAxis
                        tickFormatter={(v: number) => formatBytes(v, 0)}
                        tick={{ fontSize: 11 }}
                        tickLine={false}
                        axisLine={false}
                        width={72}
                    />
                    <Tooltip
                        cursor={{ fillOpacity: 0.06 }}
                        labelFormatter={(label) => formatDay(String(label))}
                        formatter={(value, name) => [
                            formatBytes(Number(value), 2),
                            name === 'rx' ? t('bandwidth.chart.in') : t('bandwidth.chart.out'),
                        ]}
                        contentStyle={{ borderRadius: 8, fontSize: 12 }}
                    />
                    <Legend
                        formatter={(value) => (value === 'rx' ? t('bandwidth.chart.in') : t('bandwidth.chart.out'))}
                        wrapperStyle={{ fontSize: 12 }}
                    />
                    <Bar dataKey='rx' stackId='traffic' fill={RX_COLOR} radius={[0, 0, 0, 0]} />
                    <Bar dataKey='tx' stackId='traffic' fill={TX_COLOR} radius={[3, 3, 0, 0]} />
                </BarChart>
            </ResponsiveContainer>
        </div>
    );
}
