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

import { AdminListToolbar } from '@/components/admin/AdminListToolbar';
import { TipCard } from '@/components/featherui/TipCard';
import { useState, useEffect, useCallback } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { DataTable, RowActionsMenu, StatusDot, TableIdentity } from '@/components/featherui/DataTable';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { toast } from 'sonner';
import {
    Server,
    Database as DatabaseIcon,
    Plus,
    RefreshCw,
    Pencil,
    Trash2,
    MapPin,
    Shield,
    ArrowLeftRight,
    X,
    Activity,
    Wrench,
    MemoryStick,
    HardDrive,
} from 'lucide-react';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';
import { MassTransferServersDialog } from '@/components/admin/MassTransferServersDialog';
import { useIpMask } from '@/hooks/useIpMask';
import { ListPagination } from '@/components/featherui/ListPagination';
import {
    DaemonHealthBadge,
    useDaemonHealthSummaries,
    type DaemonHealthSummary,
} from '@/components/admin/daemon-health';

interface Node {
    id: number;
    name: string;
    description: string;
    location_id: number;
    fqdn: string;
    scheme: string;
    behind_proxy: boolean;
    maintenance_mode: boolean;
    memory: number;
    memory_overallocate: number;
    disk: number;
    disk_overallocate: number;
    upload_size: number;
    daemon_token_id: string;
    daemon_token: string;
    daemonListen: number;
    daemonSFTP: number;
    daemonBase: string;
    created_at: string;
    updated_at: string;
}

interface Location {
    id: number;
    name: string;
}

interface Pagination {
    page: number;
    pageSize: number;
    total: number;
    totalPages: number;
    hasNext: boolean;
    hasPrev: boolean;
}

const NODES_LIST_FILTERS_KEY = 'featherpanel_admin_nodes_filters_v1';
const NODES_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    locationId: '',
    page: 1,
    pageSize: 10,
};

function formatNodeMb(mb: number): string {
    if (!mb) return '0 MB';
    if (mb >= 1024 * 1024) return `${(mb / 1024 / 1024).toFixed(1)} TB`;
    if (mb >= 1024) return `${(mb / 1024).toFixed(1)} GB`;
    return `${mb} MB`;
}

function NodeHealth({ node, health, daemon }: { node: Node; health: string; daemon?: DaemonHealthSummary }) {
    const { t } = useTranslation();
    const tone = health === 'online' ? 'success' : health === 'offline' ? 'danger' : 'muted';
    return (
        <div className='flex flex-wrap items-center gap-2'>
            <StatusDot tone={tone}>{t(`admin.node.health.${health}`)}</StatusDot>
            {daemon ? <DaemonHealthBadge status={daemon.status} failingChecks={daemon.failing_checks} /> : null}
            {node.maintenance_mode ? (
                <span className='text-foreground rounded-md border border-amber-500/25 bg-amber-500/[0.04] px-1.5 py-0.5 text-xs font-medium [&_svg]:text-amber-500'>
                    {t('ui.admin.nodes.maintenance')}
                </span>
            ) : null}
        </div>
    );
}

export default function NodesPage() {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const privacyMask = useIpMask();
    const router = useRouter();
    const searchParams = useSearchParams();
    const urlLocationId = searchParams.get('location_id') ?? '';

    const { filters, patchFilters, hydrated, resetFilters, isFiltered } = usePersistedListFilters(
        NODES_LIST_FILTERS_KEY,
        NODES_LIST_FILTERS_DEFAULTS,
    );
    const { searchQuery, page, pageSize } = filters;
    // Location filter must come from the URL only. Persisting it without a visible clear
    // control left the list empty (e.g. after Locations → View nodes) while dashboard
    // status still showed all nodes via an unfiltered endpoint.
    const locationIdFilter = urlLocationId;

    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [nodes, setNodes] = useState<Node[]>([]);
    const [locations, setLocations] = useState<Location[]>([]);
    const [searchQueryDebounced, setDebouncedSearchQuery] = useState('');
    const [nodeHealth, setNodeHealth] = useState<Record<number, string>>({});
    const [isCheckingHealth, setIsCheckingHealth] = useState(false);
    const [refreshKey, setRefreshKey] = useState(0);
    const { summaries: daemonHealth } = useDaemonHealthSummaries(
        'wings',
        nodes.map((node) => node.id),
        isEnabledUnlessExplicitlyFalse(settings?.node_daemon_health_enabled),
    );
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [massTransferNode, setMassTransferNode] = useState<Node | null>(null);

    const [pagination, setPagination] = useState<Omit<Pagination, 'page' | 'pageSize'>>({
        total: 0,
        totalPages: 0,
        hasNext: false,
        hasPrev: false,
    });

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-nodes');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearchQuery(searchQuery);
            if (searchQuery !== searchQueryDebounced) {
                patchFilters({ page: 1 });
            }
        }, 500);
        return () => clearTimeout(timer);
    }, [searchQuery, searchQueryDebounced, patchFilters]);

    useEffect(() => {
        const fetchLocations = async () => {
            try {
                const { data } = await axios.get('/api/admin/locations', {
                    params: { limit: 100, type: 'game' },
                });
                setLocations(data.data.locations || []);
            } catch (error) {
                console.error('Error fetching locations:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.locations.messages.fetch_failed'));
            }
        };
        fetchLocations();
    }, [t]);

    useEffect(() => {
        if (!locationIdFilter) {
            return;
        }

        let cancelled = false;
        const fetchLocation = async () => {
            try {
                const { data } = await axios.get(`/api/admin/locations/${locationIdFilter}`);
                const location = data.data?.location;
                if (!cancelled && location?.id) {
                    setLocations((prev) =>
                        prev.some((l) => l.id === location.id)
                            ? prev
                            : [...prev, { id: location.id, name: location.name }],
                    );
                }
            } catch (error) {
                console.error('Error fetching filtered location:', error);
            }
        };
        void fetchLocation();

        return () => {
            cancelled = true;
        };
    }, [locationIdFilter]);

    useEffect(() => {
        if (loading || pagination.totalPages <= 0 || page <= pagination.totalPages) {
            return;
        }
        patchFilters({ page: pagination.totalPages });
    }, [loading, pagination.totalPages, page, patchFilters]);

    const checkNodeHealth = useCallback(async (nodeId: number) => {
        try {
            const { data } = await axios.get(`/api/wings/admin/node/${nodeId}/system`);
            setNodeHealth((prev) => ({ ...prev, [nodeId]: data.success ? 'online' : 'offline' }));
        } catch {
            // An unreachable node is an expected state (503 DAEMON_UNREACHABLE), shown as offline.
            setNodeHealth((prev) => ({ ...prev, [nodeId]: 'offline' }));
        }
    }, []);

    const checkAllNodesHealth = useCallback(
        async (nodesToCheck: Node[]) => {
            setIsCheckingHealth(true);
            try {
                for (const node of nodesToCheck) {
                    await checkNodeHealth(node.id);
                }
            } catch (error) {
                console.error('Error checking all nodes health:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.node.messages.health_check_failed'));
            } finally {
                setIsCheckingHealth(false);
            }
        },
        [checkNodeHealth, t],
    );

    const fetchNodes = useCallback(async () => {
        if (!hydrated) {
            return;
        }

        setLoading(true);
        try {
            const { data } = await axios.get('/api/admin/nodes', {
                params: {
                    page,
                    limit: pageSize,
                    search: searchQueryDebounced || undefined,
                    location_id: locationIdFilter || undefined,
                },
            });

            setLoadError(null);
            const fetchedNodes = data.data.nodes || [];
            setNodes(fetchedNodes);
            const apiPagination = data.data.pagination;
            setPagination({
                total: apiPagination.total_records,
                totalPages: Math.ceil(apiPagination.total_records / apiPagination.per_page),
                hasNext: apiPagination.has_next,
                hasPrev: apiPagination.has_prev,
            });

            if (fetchedNodes.length > 0) {
                checkAllNodesHealth(fetchedNodes);
            }
        } catch (error) {
            console.error('Error fetching nodes:', error);
            setLoadError(getApiErrorMessage(error, t, 'admin.node.messages.fetch_failed'));
        } finally {
            setLoading(false);
        }
    }, [page, pageSize, searchQueryDebounced, locationIdFilter, t, checkAllNodesHealth, hydrated]);

    useEffect(() => {
        fetchNodes();
    }, [fetchNodes, refreshKey]);

    const handleDelete = (id: number) => {
        setConfirmDeleteId(id);
    };

    const confirmDelete = async (id: number) => {
        setDeleting(true);
        try {
            await axios.delete(`/api/admin/nodes/${id}`);
            toast.success(t('admin.node.messages.delete_success'));
            setRefreshKey((prev) => prev + 1);
            setConfirmDeleteId(null);
        } catch (error) {
            console.error('Error deleting node:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.node.messages.delete_failed'));
        } finally {
            setDeleting(false);
        }
    };

    const getLocationName = (locationId: number) => {
        return locations.find((l) => l.id === locationId)?.name || t('common.unknown');
    };

    const getNodeHealthStatus = (nodeId: number) => {
        return nodeHealth[nodeId] || 'unknown';
    };

    const currentLocation = locationIdFilter ? locations.find((l) => l.id === parseInt(locationIdFilter)) : null;

    const onlineCount = nodes.filter((n) => nodeHealth[n.id] === 'online').length;
    const offlineCount = nodes.filter((n) => nodeHealth[n.id] === 'offline').length;
    const maintenanceCount = nodes.filter((n) => n.maintenance_mode).length;
    const totalMemory = nodes.reduce((sum, n) => sum + (Number(n.memory) || 0), 0);
    const totalDisk = nodes.reduce((sum, n) => sum + (Number(n.disk) || 0), 0);
    const healthChecked = Object.keys(nodeHealth).length > 0;
    const statItems: StatBandItem[] = [
        {
            key: 'online',
            label: t('admin.node.stats.online'),
            icon: Activity,
            value: healthChecked ? `${onlineCount} / ${nodes.length}` : `${nodes.length}`,
            sub: healthChecked
                ? offlineCount > 0
                    ? t('admin.node.stats.offline_count', { count: String(offlineCount) })
                    : t('admin.node.stats.all_reachable')
                : t('admin.node.stats.checking'),
            tone: offlineCount > 0 ? 'danger' : 'default',
            segments: healthChecked ? { filled: onlineCount, total: nodes.length } : undefined,
        },
        {
            key: 'maintenance',
            label: t('admin.node.stats.maintenance'),
            icon: Wrench,
            value: String(maintenanceCount),
            sub: maintenanceCount > 0 ? t('admin.node.stats.maintenance_hint') : t('admin.node.stats.maintenance_none'),
            tone: maintenanceCount > 0 ? 'warning' : 'default',
        },
        {
            key: 'memory',
            label: t('admin.node.stats.memory'),
            icon: MemoryStick,
            value: formatNodeMb(totalMemory),
            sub: t('admin.node.stats.capacity_hint'),
        },
        {
            key: 'disk',
            label: t('admin.node.stats.disk'),
            icon: HardDrive,
            value: formatNodeMb(totalDisk),
            sub: t('admin.node.stats.capacity_hint'),
        },
    ];

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-nodes', 'top-of-page')} />

            <PageHeader
                title={t('admin.node.title')}
                description={
                    currentLocation
                        ? t('admin.node.viewAndManage', { location: currentLocation.name })
                        : t('admin.node.description')
                }
                icon={Server}
                actions={
                    <div className='flex items-center gap-2'>
                        <Button
                            variant='outline'
                            size='sm'
                            loading={isCheckingHealth}
                            onClick={() => checkAllNodesHealth(nodes)}
                            title={t('admin.node.health.refresh')}
                        >
                            <RefreshCw className='h-4 w-4' />
                        </Button>
                        <Button onClick={() => router.push('/admin/nodes/create')}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.node.create')}
                        </Button>
                    </div>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-nodes', 'after-header')} />

            {!loading && nodes.length > 0 && <StatBand items={statItems} />}

            <AdminListToolbar
                searchPlaceholder={t('admin.node.search_placeholder')}
                searchValue={searchQuery}
                onSearchChange={(value) => patchFilters({ searchQuery: value })}
            >
                {locationIdFilter ? (
                    <Button
                        variant='outline'
                        className='shrink-0 gap-2'
                        onClick={() => {
                            patchFilters({ page: 1 });
                            router.replace('/admin/nodes');
                        }}
                    >
                        <MapPin className='h-4 w-4' />
                        {currentLocation?.name || t('admin.servers.filters.location')}
                        <X className='h-4 w-4' />
                    </Button>
                ) : null}
            </AdminListToolbar>

            <WidgetRenderer widgets={getWidgets('admin-nodes', 'before-list')} />

            {pagination.totalPages > 1 && !loading && (
                <ListPagination
                    page={page}
                    totalPages={pagination.totalPages}
                    onPageChange={(nextPage) => patchFilters({ page: nextPage })}
                    className='mb-4'
                />
            )}

            {loading ? (
                <TableSkeleton count={5} />
            ) : loadError && nodes.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void fetchNodes()} />
            ) : nodes.length === 0 ? (
                <ListEmptyState
                    icon={Server}
                    title={t('emptyStates.nodes.title')}
                    description={t('emptyStates.nodes.description')}
                    action={
                        <Button onClick={() => router.push('/admin/nodes/create')}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.node.create')}
                        </Button>
                    }
                    filtered={isFiltered || Boolean(locationIdFilter)}
                    onClearFilters={() => {
                        resetFilters();
                        if (locationIdFilter) router.replace('/admin/nodes');
                    }}
                />
            ) : (
                <DataTable
                    rows={nodes}
                    rowKey={(node) => node.id}
                    onRowClick={(node) => router.push(`/admin/nodes/${node.id}/edit`)}
                    columns={[
                        {
                            key: 'node',
                            header: t('admin.node.table.node'),
                            className: 'w-[30%]',
                            cell: (node) => (
                                <TableIdentity title={node.name} subtitle={privacyMask.text(node.fqdn)} icon={Server} />
                            ),
                        },
                        {
                            key: 'status',
                            header: t('admin.node.table.status'),
                            cell: (node) => (
                                <NodeHealth
                                    node={node}
                                    health={getNodeHealthStatus(node.id)}
                                    daemon={daemonHealth[node.id]}
                                />
                            ),
                        },
                        {
                            key: 'location',
                            header: t('admin.node.table.location'),
                            className: 'text-muted-foreground text-xs',
                            cell: (node) => (
                                <span className='inline-flex items-center gap-1.5'>
                                    <MapPin className='h-3.5 w-3.5' />
                                    {getLocationName(node.location_id)}
                                </span>
                            ),
                        },
                        {
                            key: 'capacity',
                            header: t('admin.node.table.capacity'),
                            className: 'text-muted-foreground text-xs whitespace-nowrap',
                            cell: (node) => (
                                <span>
                                    {formatNodeMb(node.memory)} / {formatNodeMb(node.disk)}
                                </span>
                            ),
                        },
                        {
                            key: 'daemon',
                            header: t('admin.node.table.daemon'),
                            className: 'text-muted-foreground hidden font-mono text-xs xl:table-cell',
                            cell: (node) => `${node.scheme}:${node.daemonListen}`,
                        },
                    ]}
                    mobileCard={(node) => (
                        <div className='space-y-2.5'>
                            <TableIdentity title={node.name} subtitle={privacyMask.text(node.fqdn)} icon={Server} />
                            <div className='text-muted-foreground flex flex-wrap items-center gap-3 text-xs'>
                                <NodeHealth
                                    node={node}
                                    health={getNodeHealthStatus(node.id)}
                                    daemon={daemonHealth[node.id]}
                                />
                                <span className='inline-flex items-center gap-1.5'>
                                    <MapPin className='h-3.5 w-3.5' />
                                    {getLocationName(node.location_id)}
                                </span>
                                <span>
                                    {formatNodeMb(node.memory)} / {formatNodeMb(node.disk)}
                                </span>
                            </div>
                        </div>
                    )}
                    actions={(node) =>
                        confirmDeleteId === node.id ? (
                            <>
                                <Button
                                    size='sm'
                                    variant='destructive'
                                    onClick={() => confirmDelete(node.id)}
                                    loading={deleting}
                                >
                                    {t('admin.node.actions.confirm_delete')}
                                </Button>
                                <Button
                                    size='sm'
                                    variant='outline'
                                    onClick={() => setConfirmDeleteId(null)}
                                    disabled={deleting}
                                >
                                    {t('admin.node.actions.cancel_delete')}
                                </Button>
                            </>
                        ) : (
                            <RowActionsMenu
                                items={[
                                    {
                                        label: t('admin.node.actions.edit'),
                                        icon: Pencil,
                                        href: `/admin/nodes/${node.id}/edit`,
                                    },
                                    {
                                        label: t('admin.node.actions.databases'),
                                        icon: DatabaseIcon,
                                        href: `/admin/nodes/${node.id}/databases`,
                                    },
                                    {
                                        label: t('admin.node.mass_transfer.button'),
                                        icon: ArrowLeftRight,
                                        onClick: () => setMassTransferNode(node),
                                    },
                                    {
                                        label: t('admin.node.actions.delete'),
                                        icon: Trash2,
                                        destructive: true,
                                        separated: true,
                                        onClick: () => handleDelete(node.id),
                                    },
                                ]}
                            />
                        )
                    }
                />
            )}

            {pagination.totalPages > 1 && (
                <ListPagination
                    page={page}
                    totalPages={pagination.totalPages}
                    onPageChange={(nextPage) => patchFilters({ page: nextPage })}
                    className='mt-4'
                />
            )}

            <TipCard title={t('admin.node.help.wings.title')} icon={Shield} className='mt-6'>
                <div className='text-muted-foreground space-y-4 text-sm'>
                    <p>{t('admin.node.help.wings.p1')}</p>
                    <p>{t('admin.node.help.wings.p2')}</p>
                </div>
            </TipCard>

            <WidgetRenderer widgets={getWidgets('admin-nodes', 'bottom-of-page')} />

            {massTransferNode ? (
                <MassTransferServersDialog
                    sourceNodeId={massTransferNode.id}
                    sourceNodeName={massTransferNode.name}
                    open={!!massTransferNode}
                    onOpenChange={(open) => {
                        if (!open) setMassTransferNode(null);
                    }}
                    onCompleted={() => setRefreshKey((prev) => prev + 1)}
                />
            ) : null}
        </div>
    );
}
