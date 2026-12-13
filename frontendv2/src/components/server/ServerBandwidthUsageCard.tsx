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

import { useEffect, useState } from 'react';
import Link from 'next/link';
import axios from 'axios';
import { Activity, ArrowDown, ArrowUp, ChevronRight } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { bandwidthRates, exceededAction, type BandwidthReport } from '@/components/bandwidth/BandwidthPeriodSummary';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import { formatBytes } from '@/lib/format';
import { cn, isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import type { ServerNode } from '@/types/server';

interface ServerBandwidthUsageCardProps {
    uuidShort: string;
    node?: ServerNode | null;
    /** How often the usage is read again, in ms. The panel collects it every 15 minutes. */
    pollingInterval?: number;
}

/**
 * Traffic of the current quota period on the console page: how much is used, the
 * quota and the speed limit, with a link to the full bandwidth page. Hidden when the
 * feature is off, the node cannot count traffic or the usage cannot be read.
 */
export default function ServerBandwidthUsageCard({
    uuidShort,
    node,
    pollingInterval = 5 * 60 * 1000,
}: ServerBandwidthUsageCardProps) {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const [report, setReport] = useState<BandwidthReport | null>(null);

    const enabled =
        isEnabledUnlessExplicitlyFalse(settings?.server_bandwidth_enabled) &&
        supportsDaemonFeature(node?.capabilities, 'bandwidth', node?.daemon_type);

    useEffect(() => {
        if (!enabled) return;
        let cancelled = false;
        const load = () => {
            axios
                .get(`/api/user/servers/${encodeURIComponent(uuidShort)}/bandwidth`, { params: { days: 1 } })
                .then(({ data }) => {
                    if (!cancelled && data?.success) setReport(data.data as BandwidthReport);
                })
                .catch(() => {
                    if (!cancelled) setReport(null);
                });
        };
        load();
        const timer = setInterval(load, pollingInterval);
        return () => {
            cancelled = true;
            clearInterval(timer);
        };
    }, [uuidShort, enabled, pollingInterval]);

    if (!enabled || !report || !report.enabled) {
        return null;
    }

    const { period } = report;
    const hasQuota = period.quota_bytes > 0;
    const percent = Math.min(100, Math.max(0, period.percent ?? 0));
    const warn = hasQuota && period.warn_percent > 0 && percent >= period.warn_percent;
    const rates = bandwidthRates(report.rate_limit);
    const speed = (mbit: number) =>
        mbit > 0 ? t('bandwidth.rate.mbit', { value: String(mbit) }) : t('bandwidth.rate.unlimited');

    return (
        <div className='fp-surface rounded-lg border p-6'>
            <div className='mb-4 flex items-center justify-between gap-2'>
                <h3 className='text-muted-foreground flex items-center gap-2 text-sm font-medium'>
                    <Activity className='h-4 w-4' />
                    {t(period.type === 'day' ? 'bandwidth.period.title_day' : 'bandwidth.period.title_month')}
                </h3>
                <Link
                    href={`/server/${uuidShort}/bandwidth`}
                    className='text-muted-foreground hover:text-foreground flex items-center gap-0.5 text-xs'
                >
                    {t('bandwidth.console.details')}
                    <ChevronRight className='h-3.5 w-3.5' />
                </Link>
            </div>

            <div className='space-y-2'>
                <div className='flex items-baseline justify-between gap-2'>
                    <span className='text-2xl font-semibold tabular-nums'>{formatBytes(period.counted_bytes, 2)}</span>
                    <span className='text-muted-foreground text-xs'>
                        {hasQuota
                            ? t('bandwidth.period.of_quota', { quota: formatBytes(period.quota_bytes, 0) })
                            : t('bandwidth.period.no_quota')}
                    </span>
                </div>
                {hasQuota && (
                    <div className='bg-muted/50 h-2 w-full overflow-hidden rounded-full'>
                        <div
                            className={cn(
                                'h-full rounded-full transition-all',
                                period.exceeded ? 'bg-red-500' : warn ? 'bg-amber-500' : 'bg-primary',
                            )}
                            style={{ width: `${percent}%` }}
                        />
                    </div>
                )}
                {period.exceeded && (
                    <p className='text-xs text-red-600 dark:text-red-400'>
                        {t(`bandwidth.exceeded.${exceededAction(period.action, report.rate_limit.throttled)}`)}
                    </p>
                )}
            </div>

            <div className='text-muted-foreground mt-4 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs'>
                <span className='flex items-center gap-1'>
                    <ArrowDown className='h-3.5 w-3.5' />
                    {t('bandwidth.console.received', { value: formatBytes(period.rx_bytes, 1) })}
                </span>
                <span className='flex items-center gap-1'>
                    <ArrowUp className='h-3.5 w-3.5' />
                    {t('bandwidth.console.sent', { value: formatBytes(period.tx_bytes, 1) })}
                </span>
                {(rates.down > 0 || rates.up > 0) && (
                    <span>
                        {rates.down === rates.up
                            ? t('bandwidth.console.speed', { value: speed(rates.down) })
                            : t('bandwidth.console.speed_split', { down: speed(rates.down), up: speed(rates.up) })}
                    </span>
                )}
            </div>
        </div>
    );
}
