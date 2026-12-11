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

import { CalendarClock, Gauge, Network, TriangleAlert } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageCard } from '@/components/featherui/PageCard';
import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { BandwidthDay } from './BandwidthDailyChart';

export interface BandwidthReport {
    enabled: boolean;
    timezone: string;
    from: string;
    to: string;
    days: BandwidthDay[];
    total: { rx_bytes: number; tx_bytes: number };
    period: {
        type: 'day' | 'month';
        start: string;
        rx_bytes: number;
        tx_bytes: number;
        count: 'both' | 'out' | 'in';
        counted_bytes: number;
        quota_bytes: number;
        percent: number | null;
        exceeded: boolean;
        action: 'notify' | 'throttle' | 'stop';
        warn_percent: number;
    };
    rate_limit: {
        mbit: number;
        throttle_mbit: number;
        active_mbit: number | null;
        throttled: boolean;
        supported_on_node: boolean | null;
    };
    node: { state: 'ok' | 'unavailable' | 'unsupported' | 'not_checked' };
}

/** Usage in the current quota period and the speed limit of one server. */
export function BandwidthPeriodSummary({ report }: { report: BandwidthReport }) {
    const { t } = useTranslation();
    const { period, rate_limit: rate } = report;
    const hasQuota = period.quota_bytes > 0;
    const percent = Math.min(100, Math.max(0, period.percent ?? 0));
    const warn = hasQuota && period.warn_percent > 0 && percent >= period.warn_percent;

    return (
        <div className='grid gap-6 lg:grid-cols-2'>
            <PageCard
                title={t(period.type === 'day' ? 'bandwidth.period.title_day' : 'bandwidth.period.title_month')}
                description={t('bandwidth.period.since', { date: period.start })}
                icon={CalendarClock}
            >
                <div className='space-y-4'>
                    <div className='flex items-baseline justify-between gap-2'>
                        <span className='text-2xl font-semibold'>{formatBytes(period.counted_bytes, 2)}</span>
                        <span className='text-muted-foreground text-sm'>
                            {hasQuota
                                ? t('bandwidth.period.of_quota', { quota: formatBytes(period.quota_bytes, 0) })
                                : t('bandwidth.period.no_quota')}
                        </span>
                    </div>
                    {hasQuota && (
                        <div className='bg-muted/50 h-2.5 w-full overflow-hidden rounded-full'>
                            <div
                                className={cn(
                                    'h-full rounded-full transition-all',
                                    period.exceeded ? 'bg-red-500' : warn ? 'bg-amber-500' : 'bg-primary',
                                )}
                                style={{ width: `${percent}%` }}
                            />
                        </div>
                    )}
                    <p className='text-muted-foreground text-xs'>
                        {t(`bandwidth.count.${period.count}`)}
                        {hasQuota && ` · ${t(`bandwidth.action.${period.action}`)}`}
                    </p>
                    {period.exceeded && (
                        <div className='flex items-start gap-2 rounded-lg border border-red-500/20 bg-red-500/5 p-3'>
                            <TriangleAlert className='mt-0.5 h-4 w-4 shrink-0 text-red-500' />
                            <p className='text-sm text-red-600 dark:text-red-400'>
                                {t(`bandwidth.exceeded.${period.action}`)}
                            </p>
                        </div>
                    )}
                </div>
            </PageCard>

            <PageCard title={t('bandwidth.rate.title')} description={t('bandwidth.rate.description')} icon={Gauge}>
                <div className='space-y-3'>
                    <div className='flex items-center gap-3'>
                        <Network className='text-primary h-5 w-5' />
                        <span className='text-2xl font-semibold'>
                            {rate.active_mbit && rate.active_mbit > 0
                                ? t('bandwidth.rate.mbit', { value: String(rate.active_mbit) })
                                : rate.mbit > 0
                                  ? t('bandwidth.rate.mbit', { value: String(rate.mbit) })
                                  : t('bandwidth.rate.unlimited')}
                        </span>
                    </div>
                    {rate.throttled && (
                        <p className='text-sm text-amber-600 dark:text-amber-400'>
                            {t('bandwidth.rate.throttled', { value: String(rate.throttle_mbit) })}
                        </p>
                    )}
                    {rate.supported_on_node === false && (rate.mbit > 0 || period.action === 'throttle') && (
                        <p className='text-muted-foreground text-xs'>{t('bandwidth.rate.unsupported_on_node')}</p>
                    )}
                </div>
            </PageCard>
        </div>
    );
}
