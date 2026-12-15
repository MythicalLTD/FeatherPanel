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
import axios from 'axios';
import { Users, Ban, MailCheck, ShieldCheck } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';

interface UsersOverview {
    total: number;
    banned: number;
    verified: number;
    unverified: number;
    two_fa_enabled: number;
    percentage_verified: number;
    percentage_two_fa: number;
}

interface UsersGrowth {
    last_30_days: number;
}

interface Props {
    /** Bump to load the numbers again, e.g. after a user was deleted. */
    refreshKey?: number;
    bannedFilter: string;
    emailVerifiedFilter: string;
    onFilter: (patch: { bannedFilter?: string; emailVerifiedFilter?: '' | 'true' | 'false' }) => void;
}

/** Headline numbers for the admin users list. Banned and unverified cells filter the list. */
export function AdminUsersStatBand({ refreshKey = 0, bannedFilter, emailVerifiedFilter, onFilter }: Props) {
    const { t } = useTranslation();
    const [overview, setOverview] = useState<UsersOverview | null>(null);
    const [growth, setGrowth] = useState<UsersGrowth | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        void Promise.allSettled([
            axios.get('/api/admin/analytics/users/overview', { signal: controller.signal }),
            axios.get('/api/admin/analytics/users/growth', { signal: controller.signal }),
        ]).then(([o, g]) => {
            if (controller.signal.aborted) return;
            if (o.status === 'fulfilled' && o.value.data?.success) setOverview(o.value.data.data as UsersOverview);
            if (g.status === 'fulfilled' && g.value.data?.success) setGrowth(g.value.data.data as UsersGrowth);
        });
        return () => controller.abort();
    }, [refreshKey]);

    // The numbers are a nice-to-have: without them (no analytics access, older backend) the list stands alone.
    if (!overview || !overview.total) return null;

    const pct = (value: number) => `${Math.round(value)}%`;
    const items: StatBandItem[] = [
        {
            key: 'total',
            label: t('admin.users.stats.total'),
            icon: Users,
            value: overview.total.toLocaleString(),
            sub:
                growth && growth.last_30_days > 0
                    ? t('admin.users.stats.new_30d', { count: growth.last_30_days.toLocaleString() })
                    : t('admin.users.stats.no_new_30d'),
        },
        {
            key: 'banned',
            label: t('admin.users.stats.banned'),
            icon: Ban,
            value: overview.banned.toLocaleString(),
            sub: bannedFilter === 'true' ? t('admin.users.stats.showing_only') : t('admin.users.stats.banned_hint'),
            tone: overview.banned > 0 ? 'warning' : 'default',
            onClick: () => onFilter({ bannedFilter: bannedFilter === 'true' ? '' : 'true' }),
            active: bannedFilter === 'true',
        },
        {
            key: 'verified',
            label: t('admin.users.stats.verified'),
            icon: MailCheck,
            value: pct(overview.percentage_verified),
            meter: overview.percentage_verified,
            meterKind: 'coverage',
            sub:
                emailVerifiedFilter === 'false'
                    ? t('admin.users.stats.showing_only')
                    : t('admin.users.stats.unverified_count', { count: overview.unverified.toLocaleString() }),
            onClick: () => onFilter({ emailVerifiedFilter: emailVerifiedFilter === 'false' ? '' : 'false' }),
            active: emailVerifiedFilter === 'false',
        },
        {
            key: 'twofa',
            label: t('admin.users.stats.two_fa'),
            icon: ShieldCheck,
            value: pct(overview.percentage_two_fa),
            meter: overview.percentage_two_fa,
            meterKind: 'coverage',
            sub: t('admin.users.stats.two_fa_count', { count: overview.two_fa_enabled.toLocaleString() }),
        },
    ];

    return <StatBand items={items} />;
}
