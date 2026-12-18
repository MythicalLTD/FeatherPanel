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
import { useTranslation } from '@/contexts/TranslationContext';
import { SimplePieChart } from './SharedCharts';
import { TrendChart } from './UserCharts';

interface ActivityTrendChartProps {
    data: { date: string; count: number }[];
}

export function ActivityTrendChart({ data }: ActivityTrendChartProps) {
    const { t } = useTranslation();
    return (
        <TrendChart
            title={t('admin.analytics.activity.trend_title')}
            description={t('admin.analytics.activity.trend_desc')}
            data={data || []}
            color='#3b82f6'
            className='lg:col-span-2'
        />
    );
}

interface ActivityBreakdownChartProps {
    data: { activity_type: string; count: number }[];
}

export function ActivityBreakdownChart({ data }: ActivityBreakdownChartProps) {
    const { t } = useTranslation();
    return (
        <SimplePieChart
            title={t('admin.analytics.activity.breakdown_title')}
            description={t('admin.analytics.activity.breakdown_desc')}
            data={(data || []).map((d) => ({ name: d.activity_type, value: d.count }))}
        />
    );
}
