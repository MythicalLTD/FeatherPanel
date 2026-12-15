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
import { TipCard, TipGrid } from '@/components/featherui/TipCard';
import { useState, useEffect, useCallback } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { toast } from 'sonner';
import {
    Server,
    Plus,
    Pencil,
    Trash2,
    ChevronLeft,
    ChevronRight,
    MapPin,
    LayoutTemplate,
    Activity,
} from 'lucide-react';
import { useIpMask } from '@/hooks/useIpMask';
import { ListPagination } from '@/components/featherui/ListPagination';
import { DAEMON_STATUS_STYLES, useDaemonHealthSummaries } from '@/components/admin/daemon-health';

interface WebNode {
    id: number;
    uuid: string;
    name: string;
    description: string | null;
    location_id: number;
    fqdn: string;
    scheme: string;
    behind_proxy: number | boolean;
    maintenance_mode: number | boolean;
    memory: number;
    disk: number;
    daemonListen: number;
    daemonBase: string;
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

type NodeHealth = 'online' | 'offline' | 'checking';

const WEB_NODES_LIST_FILTERS_KEY = 'featherpanel_admin_web_nodes_filters_v1';
const WEB_NODES_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    locationId: '',
    page: 1,
    pageSize: 10,
};

export default function WebNodesPage() {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const privacyMask = useIpMask();
    const router = useRouter();
    const searchParams = useSearchParams();
    const urlLocationId = searchParams.get('location_id') ?? '';

    const { filters, patchFilters, hydrated, resetFilters, isFiltered } = usePersistedListFilters(
        WEB_NODES_LIST_FILTERS_KEY,
        WEB_NODES_LIST_FILTERS_DEFAULTS,
    );
    const { searchQuery, page, pageSize } = filters;
    const locationIdFilter = urlLocationId;

    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [webNodes, setWebNodes] = useState<WebNode[]>([]);
    const [locations, setLocations] = useState<Location[]>([]);
    const [searchQueryDebounced, setDebouncedSearchQuery] = useState('');
    const [refreshKey, setRefreshKey] = useState(0);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [nodeHealth, setNodeHealth] = useState<Record<number, NodeHealth>>({});
    const [isCheckingHealth, setIsCheckingHealth] = useState(false);
    const { summaries: daemonHealth } = useDaemonHealthSummaries(
        'web',
        webNodes.map((node) => node.id),
        isEnabledUnlessExplicitlyFalse(settings?.node_daemon_health_enabled),
    );

    const [pagination, setPagination] = useState<Omit<Pagination, 'page' | 'pageSize'>>({
        total: 0,
        totalPages: 0,
        hasNext: false,
        hasPrev: false,
    });

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-web-nodes');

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
                    params: { limit: 100, type: 'web' },
                });
                setLocations((data.data.locations || []) as Location[]);
            } catch (error) {
                console.error('Error fetching locations:', error);
                toast.error(getApiErrorMessage(error, t, 'admin.locations.messages.fetch_failed'));
            }
        };
        fetchLocations();
    }, [t]);

    const checkNodeHealth = useCallback(async (nodeId: number) => {
        setNodeHealth((prev) => ({ ...prev, [nodeId]: 'checking' }));
        try {
            const { data } = await axios.get(`/api/admin/web-nodes/${nodeId}/health`);
            const status = data?.data?.health?.status === 'healthy' ? 'online' : 'offline';
            setNodeHealth((prev) => ({ ...prev, [nodeId]: status }));
        } catch {
            setNodeHealth((prev) => ({ ...prev, [nodeId]: 'offline' }));
        }
    }, []);

    const checkAllNodesHealth = useCallback(
        async (nodesToCheck: WebNode[]) => {
            setIsCheckingHealth(true);
            try {
                await Promise.all(nodesToCheck.map((node) => checkNodeHealth(node.id)));
            } finally {
                setIsCheckingHealth(false);
            }
        },
        [checkNodeHealth],
    );

    const fetchWebNodes = useCallback(async () => {
        if (!hydrated) {
            return;
        }

        setLoading(true);
        try {
            const { data } = await axios.get('/api/admin/web-nodes', {
                params: {
                    page,
                    limit: pageSize,
                    search: searchQueryDebounced || undefined,
                    location_id: locationIdFilter || undefined,
                },
            });

            setLoadError(null);
            const fetched = (data.data.web_nodes || []) as WebNode[];
            setWebNodes(fetched);
            const apiPagination = data.data.pagination;
            setPagination({
                total: apiPagination.total_records,
                totalPages: Math.ceil(apiPagination.total_records / apiPagination.per_page),
                hasNext: apiPagination.has_next,
                hasPrev: apiPagination.has_prev,
            });

            if (fetched.length > 0) {
                void checkAllNodesHealth(fetched);
            }
        } catch (error) {
            console.error('Error fetching web nodes:', error);
            setLoadError(getApiErrorMessage(error, t, 'admin.webNodes.messages.fetch_failed'));
        } finally {
            setLoading(false);
        }
    }, [page, pageSize, searchQueryDebounced, locationIdFilter, t, hydrated, checkAllNodesHealth]);

    useEffect(() => {
        fetchWebNodes();
    }, [fetchWebNodes, refreshKey]);

    const confirmDelete = async (id: number) => {
        setDeleting(true);
        try {
            await axios.delete(`/api/admin/web-nodes/${id}`);
            toast.success(t('admin.webNodes.messages.delete_success'));
            setRefreshKey((prev) => prev + 1);
            setConfirmDeleteId(null);
        } catch (error) {
            console.error('Error deleting web node:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.webNodes.messages.delete_failed'));
        } finally {
            setDeleting(false);
        }
    };

    const getLocationName = (locationId: number) => {
        return locations.find((l) => l.id === locationId)?.name || t('common.unknown');
    };

    const currentLocation = locationIdFilter ? locations.find((l) => l.id === parseInt(locationIdFilter)) : null;

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-web-nodes', 'top-of-page')} />

            <PageHeader
                title={t('admin.webNodes.title')}
                description={
                    currentLocation
                        ? t('admin.webNodes.viewAndManage', { location: currentLocation.name })
                        : t('admin.webNodes.description')
                }
                icon={LayoutTemplate}
                actions={
                    <div className='flex flex-wrap gap-2'>
                        <Button
                            variant='outline'
                            onClick={() => void checkAllNodesHealth(webNodes)}
                            loading={isCheckingHealth}
                            disabled={webNodes.length === 0}
                        >
                            <Activity className='mr-2 h-4 w-4' />
                            {t('admin.webNodes.status.check_health')}
                        </Button>
                        <Button onClick={() => router.push('/admin/web-nodes/create')}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.webNodes.create')}
                        </Button>
                    </div>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-web-nodes', 'after-header')} />

            <AdminListToolbar
                searchPlaceholder={t('admin.webNodes.search_placeholder')}
                searchValue={searchQuery}
                onSearchChange={(value) => patchFilters({ searchQuery: value })}
            />

            <WidgetRenderer widgets={getWidgets('admin-web-nodes', 'before-list')} />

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
            ) : loadError && webNodes.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void fetchWebNodes()} />
            ) : webNodes.length === 0 ? (
                <ListEmptyState
                    icon={Server}
                    title={t('emptyStates.webNodes.title')}
                    description={t('emptyStates.webNodes.description')}
                    action={
                        <Button onClick={() => router.push('/admin/web-nodes/create')}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.webNodes.create')}
                        </Button>
                    }
                    filtered={isFiltered}
                    onClearFilters={resetFilters}
                />
            ) : (
                <ResourceTable>
                    {webNodes.map((node) => {
                        const health = nodeHealth[node.id];
                        const badges: ResourceBadge[] = [
                            {
                                label:
                                    health === 'online'
                                        ? t('admin.webNodes.status.online')
                                        : health === 'offline'
                                          ? t('admin.webNodes.status.offline')
                                          : t('admin.webNodes.status.checking'),
                                className:
                                    health === 'online'
                                        ? 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400'
                                        : health === 'offline'
                                          ? 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400'
                                          : 'bg-muted text-muted-foreground border-border',
                            },
                            ...(daemonHealth[node.id]
                                ? [
                                      {
                                          label: t(`admin.daemonHealth.status.${daemonHealth[node.id].status}`),
                                          className: DAEMON_STATUS_STYLES[daemonHealth[node.id].status]?.pill,
                                      },
                                  ]
                                : []),
                            {
                                label: getLocationName(node.location_id),
                                className: 'bg-primary/10 text-primary border-primary/20',
                            },
                            ...(node.maintenance_mode
                                ? [
                                      {
                                          label: t('admin.webNodes.form.maintenance_enabled'),
                                          className:
                                              'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
                                      },
                                  ]
                                : []),
                        ];

                        return (
                            <ResourceCard
                                key={node.id}
                                title={node.name}
                                subtitle={privacyMask.text(`${node.scheme}://${node.fqdn}:${node.daemonListen}`)}
                                icon={LayoutTemplate}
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
                                            onClick={() => router.push(`/admin/web-nodes/${node.id}/edit`)}
                                            title={t('admin.webNodes.actions.edit')}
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
                                                    {t('admin.webNodes.actions.confirm_delete')}
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='outline'
                                                    onClick={() => setConfirmDeleteId(null)}
                                                    disabled={deleting}
                                                >
                                                    {t('admin.webNodes.actions.cancel_delete')}
                                                </Button>
                                            </>
                                        ) : (
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                className='hover:text-destructive hover:bg-destructive/10'
                                                onClick={() => setConfirmDeleteId(node.id)}
                                                title={t('admin.webNodes.actions.delete')}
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
                <TipCard title={t('admin.webNodes.help.what.title')} icon={LayoutTemplate}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.webNodes.help.what.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.webNodes.help.utility.title')} icon={Server}>
                    <ul className='text-muted-foreground list-inside list-disc space-y-1 text-sm leading-relaxed'>
                        <li>{t('admin.webNodes.help.utility.connect')}</li>
                        <li>{t('admin.webNodes.help.utility.limits')}</li>
                        <li>{t('admin.webNodes.help.utility.mapLocations')}</li>
                    </ul>
                </TipCard>
                <TipCard title={t('admin.webNodes.help.locations.title')} icon={MapPin}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.webNodes.help.locations.description')}
                    </p>
                </TipCard>
            </TipGrid>

            <WidgetRenderer widgets={getWidgets('admin-web-nodes', 'bottom-of-page')} />
        </div>
    );
}
