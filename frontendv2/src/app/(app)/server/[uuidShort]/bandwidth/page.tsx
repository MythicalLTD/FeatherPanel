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

import { lazy, Suspense } from 'react';
import * as React from 'react';
import { useParams, useRouter } from 'next/navigation';
import axios from 'axios';
import { Activity, AlertCircle, ArrowDownToLine, ArrowUpFromLine, Gauge, Info, Loader2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { PageCard } from '@/components/featherui/PageCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Button } from '@/components/featherui/Button';
import type { BandwidthDay } from '@/components/bandwidth/BandwidthDailyChart';
import { BandwidthPeriodSummary, type BandwidthReport } from '@/components/bandwidth/BandwidthPeriodSummary';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import { getApiErrorMessage } from '@/lib/api-errors';
import { isEnabledUnlessExplicitlyFalse, cn } from '@/lib/utils';
import { formatBytes } from '@/lib/format';
import { safeBack } from '@/lib/safe-back';

// Loaded on demand so recharts isn't pulled in when this page is only prefetched.
const BandwidthDailyChart = lazy(() =>
    import('@/components/bandwidth/BandwidthDailyChart').then((m) => ({ default: m.BandwidthDailyChart })),
);

const RANGES = [7, 30, 90] as const;

export default function ServerBandwidthPage() {
    const params = useParams();
    const router = useRouter();
    const uuidShort = params.uuidShort as string;
    const { t } = useTranslation();
    const { settings, loading: settingsLoading } = useSettings();
    const { loading: permissionsLoading, server } = useServerPermissions(uuidShort);

    const enabled =
        isEnabledUnlessExplicitlyFalse(settings?.server_bandwidth_enabled) &&
        supportsDaemonFeature(server?.node?.capabilities, 'bandwidth', server?.node?.daemon_type);

    const [range, setRange] = React.useState<(typeof RANGES)[number]>(30);
    const [report, setReport] = React.useState<BandwidthReport | null>(null);
    const [loading, setLoading] = React.useState(true);
    const [error, setError] = React.useState<string | null>(null);

    React.useEffect(() => {
        if (settingsLoading || permissionsLoading) return;
        if (!enabled) {
            setLoading(false);
            return;
        }
        let cancelled = false;
        // The previous range's report would show under the new range while it loads.
        setReport(null);
        setLoading(true);
        setError(null);
        axios
            .get(`/api/user/servers/${encodeURIComponent(uuidShort)}/bandwidth`, { params: { days: range } })
            .then(({ data }) => {
                if (!cancelled && data?.success) setReport(data.data as BandwidthReport);
            })
            .catch((err) => {
                if (!cancelled) setError(getApiErrorMessage(err, t, 'serverBandwidth.fetchError'));
            })
            .finally(() => {
                if (!cancelled) setLoading(false);
            });
        return () => {
            cancelled = true;
        };
    }, [uuidShort, range, enabled, settingsLoading, permissionsLoading, t]);

    if (settingsLoading || permissionsLoading) {
        return (
            <div className='flex flex-col items-center justify-center py-24'>
                <Loader2 className='text-primary h-8 w-8 animate-spin' />
                <span className='text-muted-foreground mt-4'>{t('common.loading')}</span>
            </div>
        );
    }

    if (!enabled) {
        return (
            <EmptyState
                title={t('serverBandwidth.featureDisabled')}
                description={t('serverBandwidth.featureDisabledDescription')}
                icon={Activity}
                action={
                    <Button variant='secondary' onClick={() => safeBack(router)}>
                        {t('common.goBack')}
                    </Button>
                }
            />
        );
    }

    const days: BandwidthDay[] = report?.days ?? [];

    return (
        <div className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('serverBandwidth.title')}
                description={t('serverBandwidth.description')}
                icon={Activity}
                actions={
                    <div className='bg-muted/40 flex rounded-lg p-0.5 text-xs font-medium'>
                        {RANGES.map((r) => (
                            <button
                                key={r}
                                type='button'
                                onClick={() => setRange(r)}
                                aria-pressed={range === r}
                                className={cn(
                                    'rounded-md px-3 py-1 transition-colors',
                                    range === r ? 'bg-background text-foreground shadow-sm' : 'text-muted-foreground',
                                )}
                            >
                                {t('bandwidth.range_days', { days: String(r) })}
                            </button>
                        ))}
                    </div>
                }
            />

            {error && (
                <div className='bg-destructive/10 border-destructive/20 flex items-center gap-2 rounded-lg border p-4'>
                    <AlertCircle className='text-destructive h-5 w-5' />
                    <p className='text-destructive text-sm font-medium'>{error}</p>
                </div>
            )}

            {loading && !report && !error && (
                <div className='flex flex-col items-center justify-center py-24' role='status'>
                    <Loader2 className='text-primary h-8 w-8 animate-spin' />
                    <span className='text-muted-foreground mt-4'>{t('common.loading')}</span>
                </div>
            )}

            {report && (
                <>
                    {report.node.state === 'unavailable' && (
                        <div className='fp-surface-inset flex items-start gap-3 rounded-lg border p-4'>
                            <Info className='mt-0.5 h-5 w-5 shrink-0 text-amber-500' />
                            <p className='text-muted-foreground text-sm'>{t('bandwidth.node_unavailable')}</p>
                        </div>
                    )}

                    <BandwidthPeriodSummary report={report} />

                    <PageCard
                        title={t('serverBandwidth.dailyTitle')}
                        description={t('bandwidth.utc_note')}
                        icon={Gauge}
                    >
                        <div className='mb-4 grid gap-3 sm:grid-cols-2'>
                            <div className='border-border/50 flex items-center gap-3 rounded-lg border p-3'>
                                <ArrowDownToLine className='h-5 w-5 text-blue-500' />
                                <div>
                                    <p className='text-muted-foreground text-xs'>{t('bandwidth.total_in')}</p>
                                    <p className='text-lg font-semibold'>{formatBytes(report.total.rx_bytes, 2)}</p>
                                </div>
                            </div>
                            <div className='border-border/50 flex items-center gap-3 rounded-lg border p-3'>
                                <ArrowUpFromLine className='h-5 w-5 text-emerald-500' />
                                <div>
                                    <p className='text-muted-foreground text-xs'>{t('bandwidth.total_out')}</p>
                                    <p className='text-lg font-semibold'>{formatBytes(report.total.tx_bytes, 2)}</p>
                                </div>
                            </div>
                        </div>
                        <Suspense fallback={null}>
                            <BandwidthDailyChart days={days} from={report.from} to={report.to} />
                        </Suspense>
                    </PageCard>
                </>
            )}
        </div>
    );
}
