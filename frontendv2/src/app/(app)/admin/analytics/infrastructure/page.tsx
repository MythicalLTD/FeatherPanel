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
    NodeResourceChart,
    RankedList,
    SimpleBarChart,
    SimplePieChart,
} from '@/components/admin/analytics/SharedCharts';
import { ResourceCard } from '@/components/featherui/ResourceCard';
import { PageHeader } from '@/components/featherui/PageHeader';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { MapPin, Server, Network, Database, EthernetPort, Globe, Wrench, Unplug } from 'lucide-react';
import { ErrorState } from '@/components/featherui/ErrorState';

interface InfrastructureDashboard {
    locations: { total_locations: number; with_nodes: number; empty_locations: number };
    nodes: {
        total_nodes: number;
        public_nodes: number;
        private_nodes: number;
        maintenance_nodes: number;
        proxy_nodes: number;
        percentage_public: number;
    };
    allocations: { total_allocations: number; assigned: number; available: number; percentage_used: number };
    databases: {
        total_databases: number;
        by_type: { database_type: string; count: number }[];
        by_node: { node_name: string; count: number }[];
    };
    nodes_by_location: { locations: { location_name: string; node_count: number }[] };
    servers_by_node: {
        nodes: { node_id: number; node_name: string; location_name: string | null; server_count: number }[];
    };
    allocations_by_node: {
        nodes: {
            node_id: number;
            node_name: string;
            total_allocations: number;
            assigned_allocations: number;
            usage_percentage: number;
        }[];
    };
    node_resources: { nodes: { name: string; memory_usage_percentage: number; disk_usage_percentage: number }[] };
}

interface PortUsage {
    port: number;
    count: number;
    assigned: number;
    available: number;
}

interface IpUsage {
    ip: string;
    total_ports: number;
    assigned_ports: number;
    usage_percentage: number;
}

const TOP = 10;

export default function InfrastructureAnalyticsPage() {
    const { t } = useTranslation();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-analytics-infrastructure');
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [data, setData] = useState<InfrastructureDashboard | null>(null);
    const [ports, setPorts] = useState<PortUsage[]>([]);
    const [ips, setIps] = useState<IpUsage[]>([]);

    const fetchData = React.useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const [dashboardRes, portsRes, ipsRes] = await Promise.all([
                api.get('/admin/analytics/infrastructure/dashboard'),
                api.get(`/admin/analytics/ports/usage?limit=${TOP}`),
                api.get(`/admin/analytics/ips/usage?limit=${TOP}`),
            ]);
            setData(dashboardRes.data.data);
            setPorts(portsRes.data.data.ports || []);
            setIps(ipsRes.data.data.ips || []);
        } catch (err) {
            console.error('Failed to fetch infrastructure analytics:', err);
            setError(getApiErrorMessage(err, t, 'admin.analytics.infrastructure.error'));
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
                message={error ?? t('admin.analytics.infrastructure.error')}
                onRetry={fetchData}
                retryLabel={t('admin.analytics.activity.retry')}
            />
        );
    }

    const { locations, nodes, allocations, databases } = data;
    const topPort = ports[0];
    const topIp = ips[0];
    const nodeResources = data.node_resources.nodes.map((n) => ({
        name: n.name,
        memory_usage: n.memory_usage_percentage,
        disk_usage: n.disk_usage_percentage,
    }));
    const empty = t('admin.analytics.infrastructure.empty');

    return (
        <>
            <WidgetRenderer widgets={getWidgets('admin-analytics-infrastructure', 'top-of-page')} />
            <div className='space-y-6'>
                <PageHeader
                    title={t('admin.analytics.infrastructure.title')}
                    description={t('admin.analytics.infrastructure.subtitle')}
                    icon={Server}
                />

                <div className='grid gap-6 md:grid-cols-2 lg:grid-cols-4'>
                    <ResourceCard
                        title={String(locations.total_locations)}
                        subtitle={t('admin.analytics.infrastructure.locations')}
                        description={`${t('admin.analytics.infrastructure.with_nodes', {
                            count: String(locations.with_nodes),
                        })}, ${t('admin.analytics.infrastructure.empty_locations', {
                            count: String(locations.empty_locations),
                        })}`}
                        icon={MapPin}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(nodes.total_nodes)}
                        subtitle={t('admin.analytics.infrastructure.nodes')}
                        description={`${t('admin.analytics.infrastructure.public', {
                            percentage: String(nodes.percentage_public),
                        })}, ${t('admin.analytics.infrastructure.private_nodes', {
                            count: String(nodes.private_nodes),
                        })}`}
                        icon={Server}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(nodes.maintenance_nodes)}
                        subtitle={t('admin.analytics.infrastructure.maintenance_nodes')}
                        description={t('admin.analytics.infrastructure.behind_proxy', {
                            count: String(nodes.proxy_nodes),
                        })}
                        icon={Wrench}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(databases.total_databases)}
                        subtitle={t('admin.analytics.infrastructure.db_hosts')}
                        description={t('admin.analytics.infrastructure.db_hosts_by_type', {
                            count: String(databases.by_type.length),
                        })}
                        icon={Database}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(allocations.assigned)}
                        subtitle={t('admin.analytics.infrastructure.allocations')}
                        description={t('admin.analytics.infrastructure.in_use', {
                            percentage: String(allocations.percentage_used),
                        })}
                        icon={Network}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={String(allocations.available)}
                        subtitle={t('admin.analytics.infrastructure.available_allocations')}
                        description={t('admin.analytics.infrastructure.free_of_total', {
                            total: String(allocations.total_allocations),
                        })}
                        icon={Unplug}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={topPort ? String(topPort.port) : '-'}
                        subtitle={t('admin.analytics.infrastructure.top_used_port')}
                        description={t('admin.analytics.infrastructure.assigned_allocations', {
                            count: String(topPort?.assigned ?? 0),
                        })}
                        icon={EthernetPort}
                        className='fp-surface border'
                    />
                    <ResourceCard
                        title={topIp ? String(topIp.total_ports) : '0'}
                        subtitle={t('admin.analytics.infrastructure.top_ip_total_ports')}
                        description={
                            topIp
                                ? t('admin.analytics.infrastructure.ip_usage', {
                                      ip: topIp.ip,
                                      percentage: String(topIp.usage_percentage),
                                  })
                                : t('admin.analytics.infrastructure.no_allocation_usage_data')
                        }
                        icon={Globe}
                        className='fp-surface border'
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <SimplePieChart
                        title={t('admin.analytics.infrastructure.nodes_by_location')}
                        description={t('admin.analytics.infrastructure.nodes_by_location_desc')}
                        data={data.nodes_by_location.locations.map((l) => ({
                            name: l.location_name,
                            value: l.node_count,
                        }))}
                    />
                    <SimplePieChart
                        title={t('admin.analytics.infrastructure.allocation_usage')}
                        description={t('admin.analytics.infrastructure.allocation_usage_desc')}
                        data={[
                            { name: t('admin.analytics.infrastructure.assigned'), value: allocations.assigned },
                            { name: t('admin.analytics.infrastructure.available'), value: allocations.available },
                        ]}
                    />
                </div>

                <NodeResourceChart
                    title={t('admin.analytics.infrastructure.node_resources')}
                    description={
                        nodeResources.length > 12
                            ? t('admin.analytics.infrastructure.node_resources_top', { count: '12' })
                            : t('admin.analytics.infrastructure.node_resources_desc')
                    }
                    data={nodeResources}
                />

                <div className='grid gap-4 md:grid-cols-2'>
                    <SimpleBarChart
                        title={t('admin.analytics.infrastructure.servers_by_node')}
                        description={t('admin.analytics.infrastructure.servers_by_node_desc')}
                        data={data.servers_by_node.nodes
                            .filter((n) => n.server_count > 0)
                            .slice(0, TOP)
                            .map((n) => ({ name: n.node_name, value: n.server_count }))}
                    />
                    <RankedList
                        title={t('admin.analytics.infrastructure.allocations_by_node')}
                        description={t('admin.analytics.infrastructure.allocations_by_node_desc')}
                        empty={empty}
                        format={(v) => `${v}%`}
                        items={data.allocations_by_node.nodes
                            .filter((n) => n.total_allocations > 0)
                            .sort((a, b) => b.usage_percentage - a.usage_percentage)
                            .slice(0, TOP)
                            .map((n) => ({
                                key: n.node_id,
                                label: n.node_name,
                                value: n.usage_percentage,
                                hint: t('admin.analytics.infrastructure.assigned_of', {
                                    assigned: String(n.assigned_allocations),
                                    total: String(n.total_allocations),
                                }),
                            }))}
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <RankedList
                        title={t('admin.analytics.infrastructure.top_ports')}
                        description={t('admin.analytics.infrastructure.top_ports_desc')}
                        empty={empty}
                        items={ports.map((p) => ({
                            key: p.port,
                            label: t('admin.analytics.infrastructure.port_label', { port: String(p.port) }),
                            value: p.count,
                            hint: t('admin.analytics.infrastructure.port_hint', {
                                assigned: String(p.assigned),
                                available: String(p.available),
                            }),
                        }))}
                    />
                    <RankedList
                        title={t('admin.analytics.infrastructure.top_ips')}
                        description={t('admin.analytics.infrastructure.top_ips_desc')}
                        empty={empty}
                        items={ips.map((ip) => ({
                            key: ip.ip,
                            label: <span className='font-mono'>{ip.ip}</span>,
                            value: ip.total_ports,
                            hint: t('admin.analytics.infrastructure.assigned_of', {
                                assigned: String(ip.assigned_ports),
                                total: String(ip.total_ports),
                            }),
                        }))}
                    />
                </div>

                <div className='grid gap-4 md:grid-cols-2'>
                    <SimplePieChart
                        title={t('admin.analytics.infrastructure.db_types')}
                        description={t('admin.analytics.infrastructure.db_types_desc')}
                        data={databases.by_type.map((d) => ({ name: d.database_type, value: d.count }))}
                    />
                    <RankedList
                        title={t('admin.analytics.infrastructure.db_by_node')}
                        description={t('admin.analytics.infrastructure.db_by_node_desc')}
                        empty={empty}
                        items={databases.by_node.slice(0, TOP).map((d) => ({
                            key: d.node_name,
                            label: d.node_name,
                            value: d.count,
                        }))}
                    />
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('admin-analytics-infrastructure', 'bottom-of-page')} />
        </>
    );
}
