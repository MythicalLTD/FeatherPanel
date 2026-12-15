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
import {
    SimplePieChart,
    SimpleBarChart,
    TrendChart,
    ResourceTrendChart,
} from '@/components/admin/analytics/ServerCharts';
import { RankedList } from '@/components/admin/analytics/SharedCharts';
import { ResourceCard } from '@/components/featherui/ResourceCard';
import { PageHeader } from '@/components/featherui/PageHeader';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import {
    Server,
    HardDrive,
    Cpu,
    Archive,
    Users,
    Clock,
    Settings,
    ShieldAlert,
    Activity,
    MemoryStick,
    Infinity as InfinityIcon,
} from 'lucide-react';
import { ErrorState } from '@/components/featherui/ErrorState';

interface ServerOverview {
    total_servers: number;
    running: number;
    suspended: number;
    installing: number;
    percentage_running: number;
    percentage_suspended: number;
}

interface TrendData {
    date: string;
    count: number;
}

interface ResourceUsage {
    total_memory_mb: number;
    total_disk_mb: number;
    total_cpu_percent: number;
    avg_memory_mb: number;
    avg_disk_mb: number;
    avg_cpu_percent: number;
    servers_with_unlimited: number;
}

interface DatabaseUsage {
    servers_with_databases: number;
    avg_databases_per_server: number;
    max_databases_per_server: number;
    distribution: { db_count: number; server_count: number }[];
}

interface AllocationUsage {
    avg_allocations_per_server: number;
    max_allocations_per_server: number;
    top_servers: {
        server_id: number;
        server_name: string;
        allocation_limit: number | null;
        allocation_count: number;
    }[];
}

interface NamedCount {
    key: string;
    label: string;
    hint?: string;
    value: number;
}

/** Megabytes as a short human size: 512 MB, 2.5 GB, 1.2 TB. */
function formatMegabytes(mb: number): string {
    if (mb >= 1024 * 1024) return `${(mb / 1024 / 1024).toFixed(1)} TB`;
    if (mb >= 1024) return `${(mb / 1024).toFixed(1)} GB`;
    return `${Math.round(mb)} MB`;
}

interface ResourceTrendData {
    date: string;
    memory: number | null;
    disk: number | null;
    cpu: number | null;
}

interface DistributionData {
    name: string;
    value: number;
}

interface BackupStats {
    total_backups: number;
    servers_with_backups: number;
    servers_without_backups: number;
    avg_backups_per_server: number;
}

interface ScheduleStats {
    total_schedules: number;
    total_tasks: number;
    servers_with_schedules: number;
    avg_schedules_per_server: number;
}

interface SubuserStats {
    total_subusers: number;
    servers_with_subusers: number;
    avg_subusers_per_server: number;
}

interface InstallationStats {
    installed: number;
    not_installed: number;
    with_errors: number;
    avg_installation_time_minutes: number;
}

interface LimitStats {
    avg_database_limit: number;
    avg_backup_limit: number;
}

interface ConfigurationStats {
    skip_scripts_enabled: number;
    oom_disabled: number;
}

interface VariableStats {
    total_variables: number;
}

interface ServerActivityStats {
    total_activities: number;
}

export default function ServerAnalyticsPage() {
    const { t } = useTranslation();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-analytics-servers');
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    const [overview, setOverview] = useState<ServerOverview | null>(null);
    const [creationTrend, setCreationTrend] = useState<TrendData[]>([]);
    const [resourceTrends, setResourceTrends] = useState<ResourceTrendData[]>([]);
    const [resourceUsage, setResourceUsage] = useState<ResourceUsage | null>(null);
    const [databaseUsage, setDatabaseUsage] = useState<DatabaseUsage | null>(null);
    const [allocationUsage, setAllocationUsage] = useState<AllocationUsage | null>(null);
    const [topSpells, setTopSpells] = useState<NamedCount[]>([]);
    const [topImages, setTopImages] = useState<NamedCount[]>([]);
    const [serversByRealm, setServersByRealm] = useState<DistributionData[]>([]);
    const [statusDistribution, setStatusDistribution] = useState<DistributionData[]>([]);
    const [memoryDistribution, setMemoryDistribution] = useState<DistributionData[]>([]);
    const [diskDistribution, setDiskDistribution] = useState<DistributionData[]>([]);
    const [serverAgeDistribution, setServerAgeDistribution] = useState<DistributionData[]>([]);
    const [backupStats, setBackupStats] = useState<BackupStats | null>(null);
    const [scheduleStats, setScheduleStats] = useState<ScheduleStats | null>(null);
    const [subuserStats, setSubuserStats] = useState<SubuserStats | null>(null);
    const [installationStats, setInstallationStats] = useState<InstallationStats | null>(null);
    const [limitStats, setLimitStats] = useState<LimitStats | null>(null);
    const [configurationStats, setConfigurationStats] = useState<ConfigurationStats | null>(null);
    const [variableStats, setVariableStats] = useState<VariableStats | null>(null);
    const [serverActivityStats, setServerActivityStats] = useState<ServerActivityStats | null>(null);

    const fetchData = React.useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const [
                overviewRes,
                creationTrendRes,
                resourceTrendsRes,
                serversByRealmRes,
                statusDistributionRes,
                resourceDistRes,
                ageDistRes,
                backupUsageRes,
                scheduleUsageRes,
                subuserStatsRes,
                installationStatsRes,
                limitsRes,
                configurationRes,
                variablesRes,
                serverActivitiesRes,
                resourcesRes,
                databaseUsageRes,
                allocationUsageRes,
                bySpellRes,
                imagesRes,
            ] = await Promise.all([
                api.get('/admin/analytics/servers/overview'),
                api.get('/admin/analytics/servers/creation-trend'),
                api.get('/admin/analytics/servers/resource-trends'),
                api.get('/admin/analytics/servers/by-realm'),
                api.get('/admin/analytics/servers/status'),
                api.get('/admin/analytics/servers/resource-distribution'),
                api.get('/admin/analytics/servers/age-distribution'),
                api.get('/admin/analytics/servers/backups'),
                api.get('/admin/analytics/servers/schedules'),
                api.get('/admin/analytics/servers/subusers'),
                api.get('/admin/analytics/servers/installation'),
                api.get('/admin/analytics/servers/limits'),
                api.get('/admin/analytics/servers/configuration'),
                api.get('/admin/analytics/servers/variables'),
                api.get('/admin/analytics/servers/server-activities'),
                api.get('/admin/analytics/servers/resources'),
                api.get('/admin/analytics/servers/database-usage'),
                api.get('/admin/analytics/servers/allocation-usage'),
                api.get('/admin/analytics/servers/by-spell'),
                api.get('/admin/analytics/servers/images?limit=10'),
            ]);

            setOverview(overviewRes.data.data);
            setCreationTrend(creationTrendRes.data.data.data || []);
            setResourceTrends(
                (resourceTrendsRes.data.data.data || []).map(
                    (r: {
                        date: string;
                        avg_memory: number | null;
                        avg_disk: number | null;
                        avg_cpu: number | null;
                    }) => ({
                        date: r.date,
                        memory: r.avg_memory,
                        disk: r.avg_disk,
                        cpu: r.avg_cpu,
                    }),
                ),
            );
            setResourceUsage(resourcesRes.data.data);
            setDatabaseUsage(databaseUsageRes.data.data);
            setAllocationUsage(allocationUsageRes.data.data);
            setTopSpells(
                (bySpellRes.data.data.spells || [])
                    .filter((sp: { server_count: number }) => sp.server_count > 0)
                    .slice(0, 10)
                    .map(
                        (sp: {
                            spell_id: number;
                            spell_name: string;
                            realm_name: string | null;
                            server_count: number;
                        }) => ({
                            key: String(sp.spell_id),
                            label: sp.spell_name,
                            hint: sp.realm_name ?? undefined,
                            value: sp.server_count,
                        }),
                    ),
            );
            setTopImages(
                (imagesRes.data.data.images || []).map((img: { image: string; count: number }) => ({
                    key: img.image,
                    label: img.image,
                    value: img.count,
                })),
            );
            setServersByRealm(
                (serversByRealmRes.data.data.realms || []).map((r: { realm_name: string; server_count: number }) => ({
                    name: r.realm_name,
                    value: r.server_count,
                })),
            );

            const statusData = statusDistributionRes.data.data.statuses || statusDistributionRes.data.data || [];
            setStatusDistribution(
                statusData.map((s: { status: string; count: number; name?: string; value?: number }) => ({
                    name: s.status || s.name || t('admin.analytics.servers.unknown'),
                    value: s.count || s.value || 0,
                })),
            );

            const resDist = resourceDistRes.data.data;

            setMemoryDistribution(
                (resDist.memory || []).map(
                    (m: {
                        range?: string;
                        label?: string;
                        name?: string;
                        memory_range?: string;
                        count?: number;
                        value?: number;
                    }) => ({
                        name: m.memory_range || m.range || m.label || m.name || t('admin.analytics.servers.unknown'),
                        value: m.count || m.value || 0,
                    }),
                ),
            );
            setDiskDistribution(
                (resDist.disk || []).map(
                    (d: {
                        range?: string;
                        label?: string;
                        name?: string;
                        disk_range?: string;
                        count?: number;
                        value?: number;
                    }) => ({
                        name: d.disk_range || d.range || d.label || d.name || t('admin.analytics.servers.unknown'),
                        value: d.count || d.value || 0,
                    }),
                ),
            );
            setServerAgeDistribution(
                (ageDistRes.data.data.distribution || []).map(
                    (a: { range?: string; label?: string; age_range?: string; age_group?: string; count: number }) => ({
                        name: a.age_group || a.range || a.label || a.age_range || t('admin.analytics.servers.unknown'),
                        value: a.count,
                    }),
                ),
            );

            setBackupStats(backupUsageRes.data.data);
            setScheduleStats(scheduleUsageRes.data.data);
            setSubuserStats(subuserStatsRes.data.data);
            setInstallationStats(installationStatsRes.data.data);
            setLimitStats(limitsRes.data.data);
            setConfigurationStats(configurationRes.data.data);
            setVariableStats(variablesRes.data.data);
            setServerActivityStats(serverActivitiesRes.data.data);
        } catch (err) {
            console.error('Failed to fetch server analytics:', err);
            setError(getApiErrorMessage(err, t, 'admin.analytics.servers.error'));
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

    if (error) {
        return <ErrorState message={error} onRetry={fetchData} retryLabel={t('admin.analytics.activity.retry')} />;
    }

    return (
        <>
            <WidgetRenderer widgets={getWidgets('admin-analytics-servers', 'top-of-page')} />
            <div className='space-y-6'>
                <PageHeader
                    title={t('admin.analytics.servers.title')}
                    description={t('admin.analytics.servers.subtitle')}
                    icon={Server}
                />

                {overview && (
                    <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                        <ResourceCard
                            title={overview.total_servers.toString()}
                            subtitle={t('admin.analytics.servers.total')}
                            description={t('admin.analytics.servers.active_servers')}
                            icon={Server}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={overview.running.toString()}
                            subtitle={t('admin.analytics.servers.running')}
                            description={t('admin.analytics.servers.running_pct', {
                                percentage: String(overview.percentage_running),
                            })}
                            icon={Cpu}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={overview.suspended.toString()}
                            subtitle={t('admin.analytics.servers.suspended')}
                            description={t('admin.analytics.servers.suspended_pct', {
                                percentage: String(overview.percentage_suspended),
                            })}
                            icon={Archive}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={overview.installing.toString()}
                            subtitle={t('admin.analytics.servers.installing')}
                            description={t('admin.analytics.servers.being_installed')}
                            icon={HardDrive}
                            className='fp-surface border'
                        />
                    </div>
                )}

                {(backupStats || scheduleStats || subuserStats || installationStats) && (
                    <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                        {backupStats && (
                            <ResourceCard
                                title={backupStats.total_backups.toString()}
                                subtitle={t('admin.analytics.servers.total_backups')}
                                description={t('admin.analytics.servers.avg_backups', {
                                    count: String(backupStats.avg_backups_per_server),
                                })}
                                icon={Archive}
                                className='fp-surface border'
                            />
                        )}
                        {scheduleStats && (
                            <ResourceCard
                                title={scheduleStats.total_schedules.toString()}
                                subtitle={t('admin.analytics.servers.total_schedules')}
                                description={t('admin.analytics.servers.avg_schedules', {
                                    count: String(scheduleStats.avg_schedules_per_server),
                                })}
                                icon={Clock}
                                className='fp-surface border'
                            />
                        )}
                        {subuserStats && (
                            <ResourceCard
                                title={subuserStats.total_subusers.toString()}
                                subtitle={t('admin.analytics.servers.total_subusers')}
                                description={t('admin.analytics.servers.avg_subusers', {
                                    count: String(subuserStats.avg_subusers_per_server),
                                })}
                                icon={Users}
                                className='fp-surface border'
                            />
                        )}
                        {installationStats && (
                            <ResourceCard
                                title={installationStats.installed.toString()}
                                subtitle={t('admin.analytics.servers.installed_servers')}
                                description={t('admin.analytics.servers.avg_install_time', {
                                    minutes: String(installationStats.avg_installation_time_minutes),
                                })}
                                icon={Clock}
                                className='fp-surface border'
                            />
                        )}
                    </div>
                )}

                {(limitStats || configurationStats || variableStats || serverActivityStats) && (
                    <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                        {limitStats && (
                            <ResourceCard
                                title={String(limitStats.avg_database_limit)}
                                subtitle={t('admin.analytics.servers.avg_db_limit')}
                                description={t('admin.analytics.servers.avg_backup_limit', {
                                    count: String(limitStats.avg_backup_limit),
                                })}
                                icon={HardDrive}
                                className='fp-surface border'
                            />
                        )}
                        {configurationStats && (
                            <ResourceCard
                                title={String(configurationStats.skip_scripts_enabled)}
                                subtitle={t('admin.analytics.servers.skip_scripts_enabled')}
                                description={t('admin.analytics.servers.oom_disabled', {
                                    count: String(configurationStats.oom_disabled),
                                })}
                                icon={Settings}
                                className='fp-surface border'
                            />
                        )}
                        {variableStats && (
                            <ResourceCard
                                title={String(variableStats.total_variables)}
                                subtitle={t('admin.analytics.servers.server_variables')}
                                description={t('admin.analytics.servers.custom_runtime_variables')}
                                icon={ShieldAlert}
                                className='fp-surface border'
                            />
                        )}
                        {serverActivityStats && (
                            <ResourceCard
                                title={String(serverActivityStats.total_activities)}
                                subtitle={t('admin.analytics.servers.server_activity_events')}
                                description={t('admin.analytics.servers.operational_events')}
                                icon={Activity}
                                className='fp-surface border'
                            />
                        )}
                    </div>
                )}

                {resourceUsage && (
                    <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                        <ResourceCard
                            title={formatMegabytes(resourceUsage.total_memory_mb)}
                            subtitle={t('admin.analytics.servers.allocated_memory')}
                            description={t('admin.analytics.servers.avg_per_server', {
                                value: formatMegabytes(resourceUsage.avg_memory_mb),
                            })}
                            icon={MemoryStick}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={formatMegabytes(resourceUsage.total_disk_mb)}
                            subtitle={t('admin.analytics.servers.allocated_disk')}
                            description={t('admin.analytics.servers.avg_per_server', {
                                value: formatMegabytes(resourceUsage.avg_disk_mb),
                            })}
                            icon={HardDrive}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={`${resourceUsage.total_cpu_percent}%`}
                            subtitle={t('admin.analytics.servers.allocated_cpu')}
                            description={t('admin.analytics.servers.avg_per_server', {
                                value: `${resourceUsage.avg_cpu_percent}%`,
                            })}
                            icon={Cpu}
                            className='fp-surface border'
                        />
                        <ResourceCard
                            title={String(resourceUsage.servers_with_unlimited)}
                            subtitle={t('admin.analytics.servers.unlimited_servers')}
                            description={t('admin.analytics.servers.unlimited_desc')}
                            icon={InfinityIcon}
                            className='fp-surface border'
                        />
                    </div>
                )}

                <div className='grid gap-4 md:grid-cols-2'>
                    <TrendChart
                        title={t('admin.analytics.servers.creation_trend')}
                        description={t('admin.analytics.servers.creation_trend_desc')}
                        data={creationTrend}
                    />
                    <ResourceTrendChart
                        title={t('admin.analytics.servers.resource_trends')}
                        description={t('admin.analytics.servers.resource_trends_desc')}
                        data={resourceTrends}
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <SimplePieChart
                        title={t('admin.analytics.servers.by_realm')}
                        description={t('admin.analytics.servers.by_realm_desc')}
                        data={serversByRealm}
                    />
                    <SimplePieChart
                        title={t('admin.analytics.servers.status_dist')}
                        description={t('admin.analytics.servers.status_dist_desc')}
                        data={statusDistribution}
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-3'>
                    <SimpleBarChart
                        title={t('admin.analytics.servers.memory_dist')}
                        description={t('admin.analytics.servers.memory_dist_desc')}
                        data={memoryDistribution}
                        color='#3b82f6'
                    />
                    <SimpleBarChart
                        title={t('admin.analytics.servers.disk_dist')}
                        description={t('admin.analytics.servers.disk_dist_desc')}
                        data={diskDistribution}
                        color='#10b981'
                    />
                    <SimpleBarChart
                        title={t('admin.analytics.servers.age_dist')}
                        description={t('admin.analytics.servers.age_dist_desc')}
                        data={serverAgeDistribution}
                        color='#8b5cf6'
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <RankedList
                        title={t('admin.analytics.servers.top_spells')}
                        description={t('admin.analytics.servers.top_spells_desc')}
                        empty={t('admin.analytics.servers.empty')}
                        items={topSpells}
                    />
                    <RankedList
                        title={t('admin.analytics.servers.top_images')}
                        description={t('admin.analytics.servers.top_images_desc')}
                        empty={t('admin.analytics.servers.empty')}
                        items={topImages.map((img) => ({
                            ...img,
                            title: img.label,
                            label: <span className='font-mono text-xs'>{img.label}</span>,
                        }))}
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <SimpleBarChart
                        title={t('admin.analytics.servers.db_per_server')}
                        description={t('admin.analytics.servers.db_per_server_desc', {
                            with: String(databaseUsage?.servers_with_databases ?? 0),
                            avg: String(databaseUsage?.avg_databases_per_server ?? 0),
                            max: String(databaseUsage?.max_databases_per_server ?? 0),
                        })}
                        data={(databaseUsage?.distribution ?? []).map((d) => ({
                            name: t('admin.analytics.servers.db_count_label', { count: String(d.db_count) }),
                            value: d.server_count,
                        }))}
                        color='#f59e0b'
                    />
                    <RankedList
                        title={t('admin.analytics.servers.alloc_per_server')}
                        description={t('admin.analytics.servers.alloc_per_server_desc', {
                            avg: String(allocationUsage?.avg_allocations_per_server ?? 0),
                            max: String(allocationUsage?.max_allocations_per_server ?? 0),
                        })}
                        empty={t('admin.analytics.servers.empty')}
                        items={(allocationUsage?.top_servers ?? []).slice(0, 10).map((srv) => ({
                            key: srv.server_id,
                            label: srv.server_name,
                            value: srv.allocation_count,
                            hint:
                                srv.allocation_limit === null
                                    ? t('admin.analytics.servers.no_limit')
                                    : t('admin.analytics.servers.alloc_limit', { limit: String(srv.allocation_limit) }),
                        }))}
                    />
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('admin-analytics-servers', 'bottom-of-page')} />
        </>
    );
}
