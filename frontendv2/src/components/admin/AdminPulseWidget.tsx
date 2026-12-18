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
import { ArrowRight } from 'lucide-react';
import api from '@/lib/api';
import { useTranslation } from '@/contexts/TranslationContext';
import { HeadlineBand, InsightGrid } from '@/components/admin/analytics/KpiOverview';
import { presetRange, type KpiOverview } from '@/lib/kpi-overview';

const PULSE_DAYS = 7;

/**
 * The week at a glance on the admin home: the same headline numbers and health
 * indicators as the analytics page, for the last 7 days. Hidden when the overview
 * can't be loaded (for example without analytics permission).
 */
export function AdminPulseWidget({ refreshKey = 0 }: { refreshKey?: number }) {
    const { t } = useTranslation();
    const [data, setData] = useState<KpiOverview | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        let cancelled = false;
        const range = presetRange(PULSE_DAYS);
        api.get('/admin/analytics/overview', { params: range })
            .then(({ data: res }) => {
                if (cancelled) return;
                setData(res.data as KpiOverview);
                setFailed(false);
            })
            .catch(() => {
                if (!cancelled) setFailed(true);
            });
        return () => {
            cancelled = true;
        };
    }, [refreshKey]);

    if (failed && !data) return null;

    return (
        <section className='space-y-3' aria-busy={!data}>
            <div className='flex flex-wrap items-end justify-between gap-2'>
                <div className='min-w-0'>
                    <h2 className='text-sm font-semibold sm:text-base'>{t('admin.pulse.title')}</h2>
                    <p className='text-muted-foreground text-xs sm:text-sm'>{t('admin.pulse.description')}</p>
                </div>
                <Link
                    href='/admin/analytics'
                    className='text-muted-foreground hover:text-foreground inline-flex min-h-9 items-center gap-1 text-xs font-medium transition-colors sm:text-sm'
                >
                    {t('admin.pulse.open_analytics')}
                    <ArrowRight className='h-3.5 w-3.5' />
                </Link>
            </div>
            {data ? (
                <>
                    <HeadlineBand data={data} />
                    <InsightGrid data={data} />
                </>
            ) : (
                <>
                    <div className='fp-surface h-[164px] animate-pulse rounded-lg border' />
                    <div className='grid grid-cols-2 gap-2 sm:grid-cols-3 sm:gap-3 xl:grid-cols-6'>
                        {Array.from({ length: 6 }).map((_, i) => (
                            <div key={i} className='fp-surface h-[104px] animate-pulse rounded-lg border' />
                        ))}
                    </div>
                    <span className='sr-only'>{t('common.loading')}</span>
                </>
            )}
        </section>
    );
}
