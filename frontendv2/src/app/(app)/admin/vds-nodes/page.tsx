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

import { TipCard, TipGrid } from '@/components/featherui/TipCard';
import { useState, useEffect, useCallback } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { toast } from 'sonner';
import { getApiErrorMessage } from '@/lib/api-errors';
import { VdsCapacityOverview } from '@/components/admin/VdsCapacityOverview';
import {
    Server,
    Search,
    RefreshCw,
    Trash2,
    ChevronLeft,
    ChevronRight,
    MapPin,
    Shield,
    Network,
    Pencil,
    HeartHandshakeIcon,
} from 'lucide-react';
import { useIpMask } from '@/hooks/useIpMask';
import { ListPagination } from '@/components/featherui/ListPagination';

interface VmNode {
    id: number;
    name: string;
    description: string | null;
    location_id: number;
    fqdn: string;
    scheme: string;
    port: number;
    user: string;
    token_id: string;
    secret: string;
    tls_no_verify: 'true' | 'false';
    timeout: number;
    addional_headers?: string | null;
    additional_params?: string | null;
    created_at: string;
    updated_at: string;
}

interface Location {
    id: number;
    name: string;
    type: 'game' | 'vps' | 'web';
}

interface Pagination {
    page: number;
    pageSize: number;
    total: number;
    totalPages: number;
    hasNext: boolean;
    hasPrev: boolean;
}

const VDS_NODES_LIST_FILTERS_KEY = 'featherpanel_admin_vds_nodes_filters_v1';
const VDS_NODES_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    locationId: '',
    page: 1,
    pageSize: 10,
};

type ConnectionStatus = 'unknown' | 'online' | 'offline';

export default function VdsNodesPage() {
    const { t } = useTranslation();
    const privacyMask = useIpMask();
    const router = useRouter();
    const searchParams = useSearchParams();
    const urlLocationId = searchParams.get('location_id') ?? '';

    const { filters, patchFilters, hydrated, resetFilters, isFiltered } = usePersistedListFilters(
        VDS_NODES_LIST_FILTERS_KEY,
        VDS_NODES_LIST_FILTERS_DEFAULTS,
    );
    const { searchQuery, page, pageSize } = filters;
    // Location filter must come from the URL only - sticky localStorage locationId
    // hid nodes with no clear-filter UI (same bug as /admin/nodes).
    const locationIdFilter = urlLocationId;

    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [vmNodes, setVmNodes] = useState<VmNode[]>([]);
    const [locations, setLocations] = useState<Location[]>([]);
    const [searchQueryDebounced, setDebouncedSearchQuery] = useState('');
    const [connectionStatus, setConnectionStatus] = useState<Record<number, ConnectionStatus>>({});
    const [isCheckingConnections, setIsCheckingConnections] = useState(false);
    const [refreshKey, setRefreshKey] = useState(0);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);

    const [pagination, setPagination] = useState<Omit<Pagination, 'page' | 'pageSize'>>({
        total: 0,
        totalPages: 0,
        hasNext: false,
        hasPrev: false,
    });

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-vm-nodes');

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
                    params: { limit: 100, type: 'vps' },
                });
                setLocations((data.data.locations || []) as Location[]);
            } catch (error) {
                console.error('Error fetching locations:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.locations.messages.fetch_failed'));
            }
        };
        fetchLocations();
    }, [t]);

    const testConnection = useCallback(
        async (vmNodeId: number) => {
            try {
                const { data } = await axios.get(`/api/admin/vm-nodes/${vmNodeId}/test-connection`);
                const ok = data.data?.ok ?? false;
                setConnectionStatus((prev) => ({ ...prev, [vmNodeId]: ok ? 'online' : 'offline' }));
                if (!ok) {
                    toast.error(t('admin.vdsNodes.messages.connection_failed'));
                }
            } catch (error) {
                console.error(`Error testing connection for VM node ${vmNodeId}:`, error);
                setConnectionStatus((prev) => ({ ...prev, [vmNodeId]: 'offline' }));
                toast.error(getApiErrorMessage(error, t, 'admin.vdsNodes.messages.connection_failed'));
            }
        },
        [t],
    );

    const testAllConnections = useCallback(
        async (nodesToCheck: VmNode[]) => {
            setIsCheckingConnections(true);
            try {
                await Promise.all(nodesToCheck.map((node) => testConnection(node.id)));
            } catch (error) {
                console.error('Error testing all VM node connections:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.vdsNodes.messages.connection_check_failed'));
            } finally {
                setIsCheckingConnections(false);
            }
        },
        [testConnection, t],
    );

    const fetchVmNodes = useCallback(async () => {
        if (!hydrated) {
            return;
        }

        setLoading(true);
        try {
            const { data } = await axios.get('/api/admin/vm-nodes', {
                params: {
                    page,
                    limit: pageSize,
                    search: searchQueryDebounced || undefined,
                    location_id: locationIdFilter || undefined,
                },
            });

            setLoadError(null);
            const fetchedNodes = (data.data.vm_nodes || []) as VmNode[];
            setVmNodes(fetchedNodes);
            const apiPagination = data.data.pagination;
            setPagination({
                total: apiPagination.total_records,
                totalPages: Math.ceil(apiPagination.total_records / apiPagination.per_page),
                hasNext: apiPagination.has_next,
                hasPrev: apiPagination.has_prev,
            });

            // Automatically test connections for all nodes on initial load / refresh.
            if (fetchedNodes.length > 0) {
                testAllConnections(fetchedNodes);
            }
        } catch (error) {
            console.error('Error fetching VM nodes:', error);
            setLoadError(getApiErrorMessage(error, t, 'admin.vdsNodes.messages.fetch_failed'));
        } finally {
            setLoading(false);
        }
    }, [page, pageSize, searchQueryDebounced, locationIdFilter, t, testAllConnections, hydrated]);

    useEffect(() => {
        fetchVmNodes();
    }, [fetchVmNodes, refreshKey]);

    const handleDelete = (id: number) => {
        setConfirmDeleteId(id);
    };

    const confirmDelete = async (id: number) => {
        setDeleting(true);
        try {
            await axios.delete(`/api/admin/vm-nodes/${id}`);
            toast.success(t('admin.vdsNodes.messages.delete_success'));
            setRefreshKey((prev) => prev + 1);
            setConfirmDeleteId(null);
        } catch (error) {
            console.error('Error deleting VM node:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.vdsNodes.messages.delete_failed'));
        } finally {
            setDeleting(false);
        }
    };

    const getLocationName = (locationId: number) => {
        return locations.find((l) => l.id === locationId)?.name || t('common.unknown');
    };

    const getConnectionStatus = (nodeId: number): ConnectionStatus => {
        return connectionStatus[nodeId] || 'unknown';
    };

    const currentLocation = locationIdFilter ? locations.find((l) => l.id === parseInt(locationIdFilter)) : null;

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-vm-nodes', 'top-of-page')} />

            <PageHeader
                title={t('admin.vdsNodes.title')}
                description={
                    currentLocation
                        ? t('admin.vdsNodes.viewAndManage', { location: currentLocation.name })
                        : t('admin.vdsNodes.description')
                }
                icon={Server}
                actions={
                    <div className='flex items-center gap-2'>
                        <Button
                            variant='outline'
                            size='sm'
                            loading={isCheckingConnections}
                            onClick={() => testAllConnections(vmNodes)}
                            title={t('admin.vdsNodes.health.refresh')}
                        >
                            <RefreshCw className='h-4 w-4' />
                        </Button>
                        <Button onClick={() => router.push('/admin/vds-nodes/create')}>
                            <Server className='mr-2 h-4 w-4' />
                            {t('admin.vdsNodes.form.create_short')}
                        </Button>
                    </div>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-vm-nodes', 'after-header')} />

            <VdsCapacityOverview />

            <div className='flex flex-col items-center gap-4 sm:flex-row'>
                <div className='group relative w-full flex-1'>
                    <Search className='text-muted-foreground group-focus-within:text-primary absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors' />
                    <Input
                        placeholder={t('admin.vdsNodes.search_placeholder')}
                        aria-label={t('admin.vdsNodes.search_placeholder')}
                        value={searchQuery}
                        onChange={(e) => patchFilters({ searchQuery: e.target.value })}
                        className='w-full pl-9'
                    />
                </div>
            </div>

            <WidgetRenderer widgets={getWidgets('admin-vm-nodes', 'before-list')} />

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
            ) : loadError && vmNodes.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void fetchVmNodes()} />
            ) : vmNodes.length === 0 ? (
                <ListEmptyState
                    icon={Server}
                    title={t('emptyStates.vdsNodes.title')}
                    description={t('emptyStates.vdsNodes.description')}
                    action={
                        <Button onClick={() => router.push('/admin/vds-nodes/create')}>
                            <Server className='mr-2 h-4 w-4' />
                            {t('admin.vdsNodes.form.create_short')}
                        </Button>
                    }
                    filtered={isFiltered}
                    onClearFilters={resetFilters}
                />
            ) : (
                <ResourceTable>
                    {vmNodes.map((node) => {
                        const status = getConnectionStatus(node.id);
                        const badges: ResourceBadge[] = [
                            {
                                label: t(`admin.vdsNodes.connection.${status}`),
                                className:
                                    status === 'online'
                                        ? 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400'
                                        : status === 'offline'
                                          ? 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400'
                                          : 'bg-muted text-muted-foreground',
                            },
                            {
                                label: getLocationName(node.location_id),
                                className: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                            },
                        ];

                        return (
                            <ResourceCard
                                key={node.id}
                                title={node.name}
                                subtitle={privacyMask.text(`${node.scheme}://${node.fqdn}:${node.port}`)}
                                icon={Server}
                                badges={badges}
                                description={
                                    <div className='text-muted-foreground mt-1 line-clamp-1 text-sm'>
                                        {node.description || t('common.nA')}
                                    </div>
                                }
                                actions={
                                    <div className='flex items-center gap-2'>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => testConnection(node.id)}
                                            title={t('admin.vdsNodes.actions.test_connection')}
                                        >
                                            <HeartHandshakeIcon className='h-4 w-4' />
                                        </Button>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => router.push(`/admin/vds-nodes/${node.id}/edit`)}
                                            title={t('admin.vdsNodes.actions.edit')}
                                        >
                                            <Pencil className='h-4 w-4' />
                                        </Button>
                                        {confirmDeleteId === node.id ? (
                                            <>
                                                <Button
                                                    size='sm'
                                                    variant='destructive'
                                                    onClick={() => confirmDelete(node.id)}
                                                    loading={deleting}
                                                >
                                                    {t('admin.vdsNodes.actions.confirm_delete')}
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='outline'
                                                    onClick={() => setConfirmDeleteId(null)}
                                                    disabled={deleting}
                                                >
                                                    {t('admin.vdsNodes.actions.cancel_delete')}
                                                </Button>
                                            </>
                                        ) : (
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                className='hover:text-destructive hover:bg-destructive/10'
                                                onClick={() => handleDelete(node.id)}
                                                title={t('admin.vdsNodes.actions.delete')}
                                            >
                                                <Trash2 className='h-4 w-4' />
                                            </Button>
                                        )}
                                    </div>
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            {pagination.totalPages > 1 && (
                <div className='mt-8 flex items-center justify-center gap-2'>
                    <Button
                        aria-label={t('common.previousPage')}
                        variant='outline'
                        size='icon'
                        disabled={page === 1}
                        onClick={() => patchFilters({ page: page - 1 })}
                    >
                        <ChevronLeft className='h-4 w-4' />
                    </Button>
                    <span className='text-sm font-medium'>
                        {page} / {pagination.totalPages}
                    </span>
                    <Button
                        aria-label={t('common.nextPage')}
                        variant='outline'
                        size='icon'
                        disabled={page === pagination.totalPages}
                        onClick={() => patchFilters({ page: page + 1 })}
                    >
                        <ChevronRight className='h-4 w-4' />
                    </Button>
                </div>
            )}

            <TipGrid>
                <TipCard title={t('admin.vdsNodes.help.what.title')} icon={Server}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.vdsNodes.help.what.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.vdsNodes.help.utility.title')} icon={Network}>
                    <ul className='text-muted-foreground list-inside list-disc space-y-1 text-sm leading-relaxed'>
                        <li>{t('admin.vdsNodes.help.utility.connect')}</li>
                        <li>{t('admin.vdsNodes.help.utility.monitor')}</li>
                        <li>{t('admin.vdsNodes.help.utility.mapLocations')}</li>
                    </ul>
                </TipCard>
                <TipCard title={t('admin.vdsNodes.help.locations.title')} icon={MapPin}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.vdsNodes.help.locations.description')}
                    </p>
                </TipCard>
            </TipGrid>

            <TipCard title={t('admin.vdsNodes.help.proxmox.title')} icon={Shield} className='mt-6'>
                <div className='text-muted-foreground space-y-4 text-sm'>
                    <p>{t('admin.vdsNodes.help.proxmox.p1')}</p>
                    <p>{t('admin.vdsNodes.help.proxmox.p2')}</p>
                </div>
            </TipCard>

            <WidgetRenderer widgets={getWidgets('admin-vm-nodes', 'bottom-of-page')} />
        </div>
    );
}
