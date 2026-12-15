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

import { getApiErrorMessage } from '@/lib/api-errors';
import React, { useEffect, useState } from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import api from '@/lib/api';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { SimplePieChart, SimpleBarChart } from '@/components/admin/analytics/SharedCharts';
import { ResourceCard } from '@/components/featherui/ResourceCard';
import { PageHeader } from '@/components/featherui/PageHeader';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Box, Layers, Image as ImageIcon, ExternalLink, ShieldAlert, Mail, Variable, GitBranch } from 'lucide-react';
import { ErrorState } from '@/components/featherui/ErrorState';

interface ContentDashboard {
    realms: { total_realms: number; with_spells: number; with_servers: number; empty_realms: number };
    spells: {
        total_spells: number;
        in_use: number;
        unused: number;
        with_variables: number;
        privileged_scripts: number;
        using_config_inheritance: number;
        percentage_in_use: number;
    };
    spells_by_realm: { realms: { realm_name: string; spell_count: number }[] };
    spell_variables: {
        total_variables: number;
        user_viewable: number;
        user_editable: number;
        avg_per_spell: number;
        by_field_type: { field_type: string; count: number }[];
    };
    images: { total_images: number };
    redirect_links: {
        total_links: number;
        recent_links: { name: string; slug: string; url: string; created_at: string }[];
    };
    mail_templates: { total_templates: number };
}

export default function ContentAnalyticsPage() {
    const { t } = useTranslation();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-analytics-content');
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [data, setData] = useState<ContentDashboard | null>(null);

    const fetchData = React.useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const res = await api.get('/admin/analytics/content/dashboard');
            setData(res.data.data);
        } catch (err) {
            console.error('Failed to fetch content analytics:', err);
            setError(getApiErrorMessage(err, t, 'admin.analytics.content.error'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        fetchData();
    }, [fetchData]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    if (loading) {
        return (
            <div className='flex min-h-[400px] items-center justify-center'>
                <div className='border-primary h-8 w-8 animate-spin rounded-full border-b-2'></div>
            </div>
        );
    }

    if (error || !data) {
        return (
            <ErrorState
                message={error ?? t('admin.analytics.content.error')}
                onRetry={fetchData}
                retryLabel={t('admin.analytics.activity.retry')}
            />
        );
    }

    const { realms, spells, spell_variables: variables, redirect_links: redirects } = data;

    return (
        <>
            <WidgetRenderer widgets={getWidgets('admin-analytics-content', 'top-of-page')} />
            <div className='space-y-6'>
                <PageHeader
                    title={t('admin.analytics.content.title')}
                    description={t('admin.analytics.content.subtitle')}
                    icon={Box}
                />

                <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                    <ResourceCard
                        title={String(realms.total_realms)}
                        subtitle={t('admin.analytics.content.realms')}
                        description={t('admin.analytics.content.with_spells', { count: String(realms.with_spells) })}
                        icon={Box}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(spells.total_spells)}
                        subtitle={t('admin.analytics.content.spells')}
                        description={t('admin.analytics.content.in_use_unused', {
                            percentage: String(spells.percentage_in_use),
                            unused: String(spells.unused),
                        })}
                        icon={Layers}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(spells.with_variables)}
                        subtitle={t('admin.analytics.content.spells_with_variables')}
                        description={t('admin.analytics.content.privileged_scripts', {
                            count: String(spells.privileged_scripts),
                        })}
                        icon={ShieldAlert}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(spells.using_config_inheritance)}
                        subtitle={t('admin.analytics.content.config_inheritance')}
                        description={t('admin.analytics.content.config_inheritance_desc')}
                        icon={GitBranch}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(variables.total_variables)}
                        subtitle={t('admin.analytics.content.spell_variables')}
                        description={t('admin.analytics.content.variables_avg', {
                            avg: String(variables.avg_per_spell),
                        })}
                        icon={Variable}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(data.images.total_images)}
                        subtitle={t('admin.analytics.content.images')}
                        description={t('admin.analytics.content.library')}
                        icon={ImageIcon}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(redirects.total_links)}
                        subtitle={t('admin.analytics.content.redirects')}
                        description={t('admin.analytics.content.active_links')}
                        icon={ExternalLink}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(data.mail_templates.total_templates)}
                        subtitle={t('admin.analytics.content.mail_templates')}
                        description={t('admin.analytics.content.notification_templates')}
                        icon={Mail}
                        className='fp-surface border'
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <SimplePieChart
                        title={t('admin.analytics.content.spells_by_realm')}
                        description={t('admin.analytics.content.spells_by_realm_desc')}
                        data={data.spells_by_realm.realms.map((r) => ({ name: r.realm_name, value: r.spell_count }))}
                    />
                    <SimplePieChart
                        title={t('admin.analytics.content.variable_types')}
                        description={t('admin.analytics.content.variable_types_desc')}
                        data={variables.by_field_type.map((v) => ({ name: v.field_type, value: v.count }))}
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <SimpleBarChart
                        title={t('admin.analytics.content.realm_details')}
                        description={t('admin.analytics.content.realm_details_desc')}
                        data={[
                            { name: t('admin.analytics.content.total_realms'), value: realms.total_realms },
                            {
                                name: t('admin.analytics.content.with_spells', { count: '' }).trim(),
                                value: realms.with_spells,
                            },
                            { name: t('admin.analytics.content.with_servers'), value: realms.with_servers },
                            { name: t('admin.analytics.content.empty_realms'), value: realms.empty_realms },
                        ]}
                        color='#ec4899'
                    />
                    <SimpleBarChart
                        title={t('admin.analytics.content.variables_visibility')}
                        description={t('admin.analytics.content.variables_visibility_desc')}
                        data={[
                            { name: t('admin.analytics.content.total_variables'), value: variables.total_variables },
                            { name: t('admin.analytics.content.user_viewable'), value: variables.user_viewable },
                            { name: t('admin.analytics.content.user_editable'), value: variables.user_editable },
                        ]}
                        color='#10b981'
                    />
                </div>

                <Card className='fp-surface border'>
                    <CardHeader>
                        <CardTitle>{t('admin.analytics.content.recent_links')}</CardTitle>
                        <CardDescription>{t('admin.analytics.content.recent_links_desc')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        {redirects.recent_links.length > 0 ? (
                            <ul className='grid gap-2 sm:grid-cols-2 xl:grid-cols-3'>
                                {redirects.recent_links.map((link) => (
                                    <li
                                        key={link.slug}
                                        className='fp-surface-inset flex min-w-0 items-center gap-3 rounded-lg border px-3 py-2'
                                    >
                                        <ExternalLink className='text-muted-foreground h-4 w-4 shrink-0' aria-hidden />
                                        <span className='min-w-0 flex-1'>
                                            <span className='block truncate text-sm font-medium'>{link.name}</span>
                                            <span
                                                className='text-muted-foreground block truncate text-xs'
                                                title={link.url}
                                            >
                                                /{link.slug} → {link.url}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <div className='text-muted-foreground flex justify-center py-8 text-sm'>
                                {t('admin.analytics.content.no_links')}
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
            <WidgetRenderer widgets={getWidgets('admin-analytics-content', 'bottom-of-page')} />
        </>
    );
}
