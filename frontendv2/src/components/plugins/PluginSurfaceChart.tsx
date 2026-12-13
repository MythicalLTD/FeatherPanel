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

import {
    Bar,
    BarChart,
    CartesianGrid,
    Line,
    LineChart,
    Pie,
    PieChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';

export interface PluginSurfaceChartRow {
    label: string;
    value: number;
}

/**
 * Chart block of a native plugin surface. Kept in its own module so recharts is only
 * downloaded when a plugin actually renders a chart, instead of on every page that
 * can show plugin widgets.
 */
export default function PluginSurfaceChart({ kind, rows }: { kind: string; rows: PluginSurfaceChartRow[] }) {
    return (
        <ResponsiveContainer width='100%' height='100%'>
            {kind === 'line' ? (
                <LineChart data={rows}>
                    <CartesianGrid strokeDasharray='3 3' className='stroke-border' />
                    <XAxis dataKey='label' />
                    <YAxis />
                    <Tooltip />
                    <Line type='monotone' dataKey='value' stroke='currentColor' dot={false} />
                </LineChart>
            ) : kind === 'pie' ? (
                <PieChart>
                    <Tooltip />
                    <Pie data={rows} dataKey='value' nameKey='label' innerRadius={40} outerRadius={70} />
                </PieChart>
            ) : (
                <BarChart data={rows}>
                    <CartesianGrid strokeDasharray='3 3' className='stroke-border' />
                    <XAxis dataKey='label' />
                    <YAxis />
                    <Tooltip />
                    <Bar dataKey='value' fill='currentColor' radius={[4, 4, 0, 0]} />
                </BarChart>
            )}
        </ResponsiveContainer>
    );
}
