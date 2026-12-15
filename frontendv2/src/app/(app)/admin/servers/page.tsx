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
import { AdminPageTips } from '@/components/admin/AdminPageTips';
import { useState, useEffect, useCallback, useMemo, type ReactNode, type ElementType } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { DataTable, RowActionsMenu, TableIdentity } from '@/components/featherui/DataTable';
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
    Search,
    Pencil,
    Trash2,
    Eye,
    ShieldCheck,
    ArrowLeftRight,
    X,
    Loader2,
    User,
    Layers,
    Gauge,
    AlertTriangle,
    Network,
    Terminal,
    SlidersHorizontal,
    MapPin,
    Activity,
    Ban,
} from 'lucide-react';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';
import { StatusBadge } from '@/components/servers/StatusBadge';
import { displayStatus } from '@/lib/server-utils';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { ApiServer, Pagination, ApiNode } from '@/types/adminServerTypes';
import type { Server as ServerType } from '@/types/server';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Select } from '@/components/ui/select-native';
import { Dialog, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Checkbox, CheckboxField } from '@/components/ui/checkbox';
import { KeepBackupsNotice, nothingToKeep, useKeepBackupsInfo } from '@/components/server/backup/KeepBackupsNotice';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { TransferServerDialog } from '@/components/admin/TransferServerDialog';
import { ServerPowerMenu } from '@/components/admin/ServerPowerMenu';
import { BulkSelectionRow, BulkServerActions } from '@/components/servers/BulkServerActions';
import { Sensitive } from '@/components/common/Sensitive';
import { SystemBadge } from '@/components/admin/SystemBadge';
import { useIpMask } from '@/hooks/useIpMask';
import { ListPagination } from '@/components/featherui/ListPagination';
import { ServerUsageMeters } from '@/components/admin/ServerUsageMeters';
import { serverRowStatus } from '@/components/dashboard/DashboardResourceRows';
import { useAdminServerResources, type AdminServerResources } from '@/hooks/useAdminServerResources';

function resolveAvatarSrc(avatar?: string): string | undefined {
    if (avatar && (avatar.startsWith('http') || avatar.startsWith('/'))) {
        return avatar;
    }

    return undefined;
}

const SERVERS_LIST_FILTERS_KEY = 'featherpanel_admin_servers_filters_v1';
const SERVER_STATUS_FILTER_LABELS = {
    all: 'admin.servers.status_filter.all',
    online: 'admin.servers.status_filter.online',
    offline: 'admin.servers.status_filter.offline',
    suspended: 'admin.servers.status_filter.suspended',
    needs_reconciliation: 'admin.servers.status_filter.needs_reconciliation',
    active: 'admin.servers.status_filter.active',
} as const;
type ServerStatusFilter = keyof typeof SERVER_STATUS_FILTER_LABELS;
const SERVER_STATUS_FILTERS = Object.keys(SERVER_STATUS_FILTER_LABELS) as ServerStatusFilter[];

const SERVER_TYPE_FILTERS = ['all', 'user', 'system'] as const;
type ServerTypeFilter = (typeof SERVER_TYPE_FILTERS)[number];

const isSystemServer = (server: ApiServer) => Number(server.is_system ?? 0) === 1;

const SERVERS_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    statusFilter: 'all' as ServerStatusFilter,
    typeFilter: 'all' as ServerTypeFilter,
    ownerFilter: '',
    nodeFilter: '',
    realmFilter: '',
    spellFilter: '',
    locationFilter: '',
    serverIdFilter: '',
    uuidFilter: '',
    externalIdFilter: '',
    sortBy: 'id' as 'id' | 'name' | 'created_at' | 'updated_at',
    sortOrder: 'DESC' as 'ASC' | 'DESC',
    showAdvancedFilters: false,
    page: 1,
    pageSize: 10,
    filterOwner: null as { id: number; username: string; email?: string } | null,
    filterNode: null as ApiNode | null,
    filterRealm: null as { id: number; name: string } | null,
    filterSpell: null as { id: number; name: string } | null,
    filterLocation: null as { id: number; name: string } | null,
};

const formatMemory = (mb: number) => {
    if (mb === 0) return '∞';
    if (mb >= 1024) return `${(mb / 1024).toFixed(1)} GB`;
    return `${mb} MB`;
};

const formatDisk = (mb: number) => {
    if (mb === 0) return '∞';
    if (mb >= 1024) return `${(mb / 1024).toFixed(1)} GB`;
    return `${mb} MB`;
};

const formatCpu = (cpu: number) => {
    if (cpu === 0) return '∞';
    return `${cpu}%`;
};

/** Live state when the node reported one, otherwise the stored status. */
function liveStatus(server: ApiServer, usage?: AdminServerResources): string {
    const asServer = server as unknown as ServerType;
    if (!usage?.found || !usage.state) return displayStatus(asServer);
    return serverRowStatus(asServer, { status: usage.state, stats: null, lastUpdate: null });
}

function ServerLiveUsage({
    server,
    usage,
    loaded,
    className,
}: {
    server: ApiServer;
    usage?: AdminServerResources;
    loaded: boolean;
    className?: string;
}) {
    return (
        <ServerUsageMeters
            usage={usage?.found ? usage : null}
            limits={{ memory: server.memory, disk: server.disk, cpu: server.cpu }}
            nodeOffline={usage !== undefined && !usage.node_online}
            loading={!loaded && usage === undefined}
            className={className}
        />
    );
}

function ServerOwner({ server }: { server: ApiServer }) {
    const { t } = useTranslation();
    if (isSystemServer(server)) {
        return <SystemBadge />;
    }
    if (!server.owner) {
        return <span className='text-muted-foreground text-xs'>{t('ui.admin.servers.system')}</span>;
    }
    const avatar = resolveAvatarSrc(server.owner.avatar);
    return (
        <div className='flex min-w-0 items-center gap-2'>
            <Avatar className='h-6 w-6 shrink-0'>
                <AvatarFallback name={server.owner.username} />
                {avatar && <AvatarImage src={avatar} alt={server.owner.username} />}
            </Avatar>
            {server.owner.uuid ? (
                <Link
                    href={`/admin/users/${server.owner.uuid}/edit`}
                    onClick={(e) => e.stopPropagation()}
                    className='text-foreground hover:text-primary truncate text-sm font-medium underline-offset-4 transition-colors hover:underline'
                >
                    {server.owner.username}
                </Link>
            ) : (
                <span className='truncate text-sm font-medium'>{server.owner.username}</span>
            )}
        </div>
    );
}

export default function ServersPage() {
    const { t } = useTranslation();
    const privacyMask = useIpMask();
    const dateOpts = useDateFormatOptions();
    const router = useRouter();

    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [servers, setServers] = useState<ApiServer[]>([]);
    const [statusCounts, setStatusCounts] = useState<Partial<Record<ServerStatusFilter, number>>>({});
    const [debouncedSearchQuery, setDebouncedSearchQuery] = useState('');
    const { filters, patchFilters, resetFilters, hydrated, isFiltered } = usePersistedListFilters(
        SERVERS_LIST_FILTERS_KEY,
        SERVERS_LIST_FILTERS_DEFAULTS,
    );
    const {
        searchQuery,
        statusFilter,
        typeFilter,
        ownerFilter,
        nodeFilter,
        realmFilter,
        spellFilter,
        locationFilter,
        serverIdFilter,
        uuidFilter,
        externalIdFilter,
        sortBy,
        sortOrder,
        showAdvancedFilters,
        page,
        pageSize,
        filterOwner,
        filterNode,
        filterRealm,
        filterSpell,
        filterLocation,
    } = filters;
    const [refreshKey, setRefreshKey] = useState(0);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [isHardDelete, setIsHardDelete] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [keepBackups, setKeepBackups] = useState(false);
    const keepInfo = useKeepBackupsInfo(
        confirmDeleteId && !isHardDelete ? `/api/admin/servers/${confirmDeleteId}/keep-backups` : null,
    );
    const keepRequested = keepBackups && !nothingToKeep(keepInfo);
    const [selectedServer, setSelectedServer] = useState<ApiServer | null>(null);
    const [isViewDrawerOpen, setIsViewDrawerOpen] = useState(false);

    const [isTransferDialogOpen, setIsTransferDialogOpen] = useState(false);
    const [transferServer, setTransferServer] = useState<ApiServer | null>(null);
    const [cancellingTransferId, setCancellingTransferId] = useState<number | null>(null);

    const [pagination, setPagination] = useState<Omit<Pagination, 'page' | 'pageSize'>>({
        total: 0,
        totalPages: 0,
        hasNext: false,
        hasPrev: false,
        from: 0,
        to: 0,
    });

    const [isOwnerFilterModalOpen, setIsOwnerFilterModalOpen] = useState(false);
    const [isNodeFilterModalOpen, setIsNodeFilterModalOpen] = useState(false);
    const [isRealmFilterModalOpen, setIsRealmFilterModalOpen] = useState(false);
    const [isSpellFilterModalOpen, setIsSpellFilterModalOpen] = useState(false);
    const [isLocationFilterModalOpen, setIsLocationFilterModalOpen] = useState(false);
    const [ownerFilterSearch, setOwnerFilterSearch] = useState('');
    const [ownerFilterResults, setOwnerFilterResults] = useState<
        { id: number; uuid: string; username: string; email: string }[]
    >([]);
    const [ownerFilterLoading, setOwnerFilterLoading] = useState(false);
    const [nodeSearch, setNodeSearch] = useState('');
    const [nodesList, setNodesList] = useState<ApiNode[]>([]);
    const [loadingNodes, setLoadingNodes] = useState(false);
    const [realmFilterSearch, setRealmFilterSearch] = useState('');
    const [spellFilterSearch, setSpellFilterSearch] = useState('');
    const [locationFilterSearch, setLocationFilterSearch] = useState('');
    const [realmsList, setRealmsList] = useState<{ id: number; name: string; description?: string }[]>([]);
    const [spellsList, setSpellsList] = useState<{ id: number; name: string; description?: string }[]>([]);
    const [locationsList, setLocationsList] = useState<{ id: number; name: string; description?: string }[]>([]);
    const [selectedServerIds, setSelectedServerIds] = useState<number[]>([]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearchQuery(searchQuery);
            if (searchQuery !== debouncedSearchQuery) {
                patchFilters({ page: 1 });
            }
        }, 500);
        return () => clearTimeout(timer);
    }, [searchQuery, debouncedSearchQuery, patchFilters]);

    const fetchServers = useCallback(
        async (signal: AbortSignal) => {
            if (!hydrated) {
                return;
            }

            setLoading(true);
            try {
                const { data } = await axios.get('/api/admin/servers', {
                    signal,
                    params: {
                        page,
                        limit: pageSize,
                        search: debouncedSearchQuery || undefined,
                        status_filter: statusFilter,
                        is_system: typeFilter === 'all' ? undefined : String(typeFilter === 'system'),
                        owner_id: ownerFilter || undefined,
                        node_id: nodeFilter || undefined,
                        realm_id: realmFilter || undefined,
                        spell_id: spellFilter || undefined,
                        location_id: locationFilter || undefined,
                        server_id: serverIdFilter || undefined,
                        uuid: uuidFilter || undefined,
                        external_id: externalIdFilter || undefined,
                        sort_by: sortBy,
                        sort_order: sortOrder,
                    },
                });

                if (signal.aborted) return;
                setLoadError(null);
                setServers(data.data.servers || []);
                setStatusCounts(data.data.status_counts ?? {});
                const apiPagination = data.data.pagination;
                setPagination({
                    total: apiPagination.total_records,
                    totalPages: Math.ceil(apiPagination.total_records / apiPagination.per_page),
                    hasNext: apiPagination.has_next,
                    hasPrev: apiPagination.has_prev,
                    from: apiPagination.from,
                    to: apiPagination.to,
                });
            } catch (error) {
                if (signal.aborted) return;
                setStatusCounts({});
                console.error('Error fetching servers:', error);
                setLoadError(getApiErrorMessage(error, t, 'admin.servers.messages.fetch_failed'));
            } finally {
                if (!signal.aborted) setLoading(false);
            }
        },
        [
            page,
            pageSize,
            debouncedSearchQuery,
            statusFilter,
            typeFilter,
            ownerFilter,
            nodeFilter,
            realmFilter,
            spellFilter,
            locationFilter,
            serverIdFilter,
            uuidFilter,
            externalIdFilter,
            sortBy,
            sortOrder,
            t,
            hydrated,
        ],
    );

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-servers');
    const visibleServerIds = useMemo(() => servers.map((server) => server.id), [servers]);
    const { resources: liveResources, loaded: liveLoaded } = useAdminServerResources(visibleServerIds);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const controller = new AbortController();
        void fetchServers(controller.signal);
        return () => controller.abort();
    }, [fetchServers, refreshKey]);

    const toggleServerSelection = (serverId: number) => {
        setSelectedServerIds((prev) =>
            prev.includes(serverId) ? prev.filter((id) => id !== serverId) : [...prev, serverId],
        );
    };

    const clearSelection = () => setSelectedServerIds([]);

    const selectAllVisible = () => {
        const visibleIds = servers.map((server) => server.id);
        setSelectedServerIds(visibleIds);
    };

    const selectedServers = servers.filter((server) => selectedServerIds.includes(server.id));

    const handleBulkFinished = (failedUuidShorts: string[]) => {
        // Failed servers stay selected so they can be retried.
        setSelectedServerIds(
            servers.filter((server) => failedUuidShorts.includes(server.uuidShort)).map((server) => server.id),
        );
    };

    const handleDelete = (server: ApiServer, hard: boolean = false) => {
        setConfirmDeleteId(server.id);
        setIsHardDelete(hard);
        setKeepBackups(false);
    };

    const confirmDelete = async () => {
        if (!confirmDeleteId) return;
        setDeleting(true);
        try {
            const endpoint = isHardDelete
                ? `/api/admin/servers/${confirmDeleteId}/hard`
                : `/api/admin/servers/${confirmDeleteId}`;

            const { data } = await axios.delete(endpoint, {
                params: !isHardDelete && keepRequested ? { keep_backups: 1 } : undefined,
            });
            toast.success(
                t(
                    isHardDelete
                        ? 'admin.servers.messages.hard_delete_success'
                        : 'admin.servers.messages.delete_success',
                ),
            );
            if (!isHardDelete && keepRequested) {
                const kept = Number(data?.data?.kept_backups ?? 0);
                toast.info(t('admin.serverBackups.keptAfterDelete', { count: String(kept) }));
            }
            setRefreshKey((prev) => prev + 1);
            setConfirmDeleteId(null);
        } catch (error) {
            console.error('Error deleting server:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.servers.messages.delete_failed'));
        } finally {
            setDeleting(false);
        }
    };

    const handleView = async (server: ApiServer) => {
        try {
            const { data } = await axios.get(`/api/admin/servers/${server.id}`);
            if (data && data.success && data.data) {
                setSelectedServer(data.data);
                setIsViewDrawerOpen(true);
            } else {
                toast.error(t('admin.servers.messages.fetch_details_failed'));
            }
        } catch (error) {
            console.error('Error fetching server details:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.servers.messages.fetch_details_failed'));
        }
    };

    const handleCancelTransfer = async (server: ApiServer) => {
        setCancellingTransferId(server.id);
        try {
            await axios.delete(`/api/admin/servers/${server.id}/transfer`);
            toast.success(t('admin.servers.messages.transfer_cancelled'));
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error cancelling transfer:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.servers.messages.transfer_cancel_failed'));
        } finally {
            setCancellingTransferId(null);
        }
    };

    const openTransferDialog = (server: ApiServer) => {
        setTransferServer(server);
        setIsTransferDialogOpen(true);
    };

    const fetchNodes = async (search: string = '') => {
        setLoadingNodes(true);
        try {
            const { data } = await axios.get('/api/admin/nodes', {
                params: {
                    limit: 50,
                    search: search || undefined,
                },
            });
            setNodesList(data.data.nodes || []);
        } catch (error) {
            console.error('Error fetching nodes for filter:', error);
            setNodesList([]);
        } finally {
            setLoadingNodes(false);
        }
    };

    const formatBackupLimit = (limit: number | undefined) => {
        if (limit === undefined || limit === null) return '-';
        if (limit === 0) return t('admin.servers.form.disabled');
        return String(limit);
    };

    const fetchOwnerFilterUsers = useCallback(async (query: string) => {
        setOwnerFilterLoading(true);
        try {
            const { data } = await axios.get('/api/admin/users', {
                params: {
                    page: 1,
                    limit: 10,
                    search: query || undefined,
                },
            });

            if (data?.success) {
                setOwnerFilterResults(data.data.users || []);
            } else {
                setOwnerFilterResults([]);
            }
        } catch {
            setOwnerFilterResults([]);
        } finally {
            setOwnerFilterLoading(false);
        }
    }, []);

    const countAll = statusCounts.all;
    const toggleStatus = (status: ServerStatusFilter) =>
        patchFilters({ statusFilter: statusFilter === status ? 'all' : status, page: 1 });
    const statusBand: StatBandItem[] =
        countAll === undefined || countAll === 0
            ? []
            : [
                  {
                      key: 'all',
                      label: t('admin.servers.stats.total'),
                      icon: Server,
                      value: countAll.toLocaleString(),
                      sub: isFiltered ? t('admin.servers.stats.matching') : t('admin.servers.stats.on_panel'),
                      onClick: statusFilter !== 'all' ? () => toggleStatus('all') : undefined,
                  },
                  {
                      key: 'online',
                      label: t('admin.servers.status_filter.online'),
                      icon: Activity,
                      value: (statusCounts.online ?? 0).toLocaleString(),
                      segments: { filled: statusCounts.online ?? 0, total: countAll },
                      sub: t('admin.servers.stats.offline_count', {
                          count: (statusCounts.offline ?? 0).toLocaleString(),
                      }),
                      onClick: () => toggleStatus('online'),
                      active: statusFilter === 'online',
                  },
                  {
                      key: 'suspended',
                      label: t('admin.servers.status_filter.suspended'),
                      icon: Ban,
                      value: (statusCounts.suspended ?? 0).toLocaleString(),
                      tone: (statusCounts.suspended ?? 0) > 0 ? 'warning' : 'default',
                      sub: t('admin.servers.stats.suspended_hint'),
                      onClick: () => toggleStatus('suspended'),
                      active: statusFilter === 'suspended',
                  },
                  {
                      key: 'reconcile',
                      label: t('admin.servers.stats.attention'),
                      icon: AlertTriangle,
                      value: (statusCounts.needs_reconciliation ?? 0).toLocaleString(),
                      tone: (statusCounts.needs_reconciliation ?? 0) > 0 ? 'danger' : 'default',
                      sub: t('admin.servers.stats.attention_hint'),
                      onClick: () => toggleStatus('needs_reconciliation'),
                      active: statusFilter === 'needs_reconciliation',
                  },
              ];

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-servers', 'top-of-page')} />

            <PageHeader
                title={t('admin.servers.title')}
                description={t('admin.servers.description')}
                icon={Server}
                actions={
                    <Button onClick={() => router.push('/admin/servers/create')}>
                        <Plus className='mr-2 h-4 w-4' />
                        {t('admin.servers.create')}
                    </Button>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-servers', 'after-header')} />

            {statusBand.length > 0 && <StatBand items={statusBand} />}

            <AdminListToolbar
                stacked
                searchPlaceholder={t('admin.servers.search_placeholder')}
                searchValue={searchQuery}
                onSearchChange={(value) => patchFilters({ searchQuery: value })}
            >
                <div className='flex flex-col items-stretch gap-2 xl:flex-row xl:items-center'>
                    <div className='grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center'>
                        <Button
                            variant={filterOwner ? 'selected' : 'outline'}
                            size='sm'
                            className='min-w-0 justify-start overflow-hidden sm:h-9 sm:justify-center'
                            onClick={() => {
                                setIsOwnerFilterModalOpen(true);
                                if (!ownerFilterResults.length) {
                                    fetchOwnerFilterUsers('');
                                }
                            }}
                        >
                            <User className='mr-2 h-3.5 w-3.5' />
                            {filterOwner
                                ? t('admin.servers.filters.user_selected', { username: filterOwner.username })
                                : t('admin.servers.filters.user')}
                        </Button>
                        <Button
                            variant={filterNode ? 'selected' : 'outline'}
                            size='sm'
                            className='min-w-0 justify-start overflow-hidden sm:h-9 sm:justify-center'
                            onClick={() => {
                                fetchNodes();
                                setIsNodeFilterModalOpen(true);
                            }}
                        >
                            <Network className='mr-2 h-3.5 w-3.5' />
                            {filterNode
                                ? t('admin.servers.filters.node_selected', { name: filterNode.name })
                                : t('admin.servers.filters.node')}
                        </Button>
                        <Button
                            variant={filterRealm ? 'selected' : 'outline'}
                            size='sm'
                            className='min-w-0 justify-start overflow-hidden sm:h-9 sm:justify-center'
                            onClick={() => {
                                setIsRealmFilterModalOpen(true);
                            }}
                        >
                            <Layers className='mr-2 h-3.5 w-3.5' />
                            {filterRealm
                                ? t('admin.servers.filters.realm_selected', { name: filterRealm.name })
                                : t('admin.servers.filters.realm')}
                        </Button>
                        <Button
                            variant={filterSpell ? 'selected' : 'outline'}
                            size='sm'
                            className='min-w-0 justify-start overflow-hidden sm:h-9 sm:justify-center'
                            onClick={() => {
                                setIsSpellFilterModalOpen(true);
                                if (!spellsList.length) {
                                    // initial load without search
                                    axios
                                        .get('/api/admin/spells', {
                                            params: { page: 1, limit: 25, realm_id: filterRealm?.id || undefined },
                                        })
                                        .then(({ data }) => setSpellsList(data?.data?.spells || []))
                                        .catch(() => setSpellsList([]));
                                }
                            }}
                        >
                            <Gauge className='mr-2 h-3.5 w-3.5' />
                            {filterSpell
                                ? t('admin.servers.filters.spell_selected', { name: filterSpell.name })
                                : t('admin.servers.filters.spell')}
                        </Button>
                        <Button
                            variant={filterLocation ? 'selected' : 'outline'}
                            size='sm'
                            className='min-w-0 justify-start overflow-hidden sm:h-9 sm:justify-center'
                            onClick={() => {
                                setIsLocationFilterModalOpen(true);
                                if (!locationsList.length) {
                                    axios
                                        .get('/api/admin/locations', {
                                            params: { page: 1, limit: 25, type: 'game' },
                                        })
                                        .then(({ data }) => setLocationsList(data?.data?.locations || []))
                                        .catch(() => setLocationsList([]));
                                }
                            }}
                        >
                            <MapPin className='mr-2 h-3.5 w-3.5' />
                            {filterLocation
                                ? t('admin.servers.filters.location_selected', { name: filterLocation.name })
                                : t('admin.servers.filters.location')}
                        </Button>
                        <Button
                            variant={showAdvancedFilters ? 'selected' : 'ghost'}
                            size='sm'
                            aria-expanded={showAdvancedFilters}
                            className='min-w-0 justify-start overflow-hidden sm:h-9 sm:justify-center'
                            onClick={() => patchFilters({ showAdvancedFilters: !showAdvancedFilters })}
                        >
                            <SlidersHorizontal className='mr-2 h-3.5 w-3.5' />
                            {t('admin.servers.filters.advanced')}
                        </Button>
                        {isFiltered && (
                            <Button
                                variant='ghost'
                                size='sm'
                                className='text-muted-foreground min-w-0 justify-start sm:h-9 sm:justify-center'
                                onClick={() => resetFilters()}
                            >
                                <X className='mr-2 h-3.5 w-3.5' />
                                {t('admin.servers.filters.clear')}
                            </Button>
                        )}
                    </div>
                    <div className='grid gap-2 sm:flex sm:items-center xl:ml-auto'>
                        <Select
                            aria-label={t('admin.servers.status_filter.label')}
                            title={t('admin.servers.status_filter.hint')}
                            value={statusFilter}
                            onChange={(e) => {
                                patchFilters({ statusFilter: e.target.value as ServerStatusFilter, page: 1 });
                            }}
                            className='w-full sm:w-48'
                        >
                            {SERVER_STATUS_FILTERS.map((status) => {
                                const label = t(SERVER_STATUS_FILTER_LABELS[status]);
                                const count = statusCounts[status];
                                return (
                                    <option key={status} value={status}>
                                        {count === undefined
                                            ? label
                                            : t('admin.servers.status_filter.with_count', {
                                                  label,
                                                  count: String(count),
                                              })}
                                    </option>
                                );
                            })}
                        </Select>
                        <Select
                            aria-label={t('admin.system_resources.filter_label')}
                            value={typeFilter}
                            onChange={(e) => {
                                const next = e.target.value as ServerTypeFilter;
                                patchFilters({
                                    typeFilter: SERVER_TYPE_FILTERS.includes(next) ? next : 'all',
                                    page: 1,
                                });
                            }}
                            className='w-full sm:w-36'
                        >
                            <option value='all'>{t('admin.system_resources.filter_all')}</option>
                            <option value='user'>{t('admin.system_resources.filter_user')}</option>
                            <option value='system'>{t('admin.system_resources.filter_system')}</option>
                        </Select>
                        <Select
                            aria-label={t('admin.servers.sort.label')}
                            value={`${sortBy}-${sortOrder}`}
                            onChange={(e) => {
                                const [field, order] = e.target.value.split('-') as [
                                    'id' | 'name' | 'created_at' | 'updated_at',
                                    'ASC' | 'DESC',
                                ];
                                patchFilters({ sortBy: field, sortOrder: order, page: 1 });
                            }}
                            className='w-full sm:w-44'
                        >
                            <option value='id-DESC'>{t('admin.servers.sort.newest')}</option>
                            <option value='id-ASC'>{t('admin.servers.sort.oldest')}</option>
                            <option value='name-ASC'>{t('admin.servers.sort.name_asc')}</option>
                            <option value='name-DESC'>{t('admin.servers.sort.name_desc')}</option>
                            <option value='created_at-DESC'>{t('admin.servers.sort.created_desc')}</option>
                            <option value='created_at-ASC'>{t('admin.servers.sort.created_asc')}</option>
                        </Select>
                    </div>
                </div>
                {showAdvancedFilters && (
                    <div className='grid grid-cols-1 gap-3 pt-2 md:grid-cols-3'>
                        <Input
                            type='number'
                            min={1}
                            value={serverIdFilter}
                            onChange={(e) => {
                                patchFilters({ serverIdFilter: e.target.value, page: 1 });
                            }}
                            placeholder={t('admin.servers.filters.server_id')}
                            aria-label={t('admin.servers.filters.server_id')}
                            className='h-9 text-xs'
                        />
                        <Input
                            value={uuidFilter}
                            onChange={(e) => {
                                patchFilters({ uuidFilter: e.target.value, page: 1 });
                            }}
                            placeholder={t('admin.servers.filters.uuid')}
                            aria-label={t('admin.servers.filters.uuid')}
                            className='h-9 text-xs'
                        />
                        <Input
                            value={externalIdFilter}
                            onChange={(e) => {
                                patchFilters({ externalIdFilter: e.target.value, page: 1 });
                            }}
                            placeholder={t('admin.servers.filters.external_id')}
                            aria-label={t('admin.servers.filters.external_id')}
                            className='h-9 text-xs'
                        />
                    </div>
                )}
            </AdminListToolbar>

            <WidgetRenderer widgets={getWidgets('admin-servers', 'before-list')} />

            {loading ? (
                <TableSkeleton count={5} />
            ) : loadError && servers.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => setRefreshKey((k) => k + 1)} />
            ) : servers.length === 0 ? (
                <ListEmptyState
                    icon={Server}
                    title={t('emptyStates.servers.title')}
                    description={t('emptyStates.servers.description')}
                    action={
                        <Button onClick={() => router.push('/admin/servers/create')}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.servers.create')}
                        </Button>
                    }
                    filtered={isFiltered}
                    onClearFilters={resetFilters}
                />
            ) : (
                <>
                    <BulkSelectionRow
                        compact
                        className='mb-2'
                        selectedCount={selectedServers.length}
                        visibleCount={servers.length}
                        onSelectAll={selectAllVisible}
                        onClear={clearSelection}
                    />
                    <DataTable
                        rows={servers}
                        rowKey={(server) => server.id}
                        onRowClick={(server) => router.push(`/admin/servers/${server.id}/edit`)}
                        columns={[
                            {
                                key: 'select',
                                header: null,
                                className: 'w-10 pr-0',
                                cell: (server) => (
                                    <span onClick={(e) => e.stopPropagation()} className='inline-flex'>
                                        <Checkbox
                                            checked={selectedServerIds.includes(server.id)}
                                            onCheckedChange={() => toggleServerSelection(server.id)}
                                            className='h-4 w-4'
                                        />
                                    </span>
                                ),
                            },
                            {
                                key: 'server',
                                header: t('admin.servers.table.server'),
                                className: 'w-[26%]',
                                cell: (server) => (
                                    <TableIdentity
                                        title={server.name}
                                        subtitle={<span className='font-mono'>{server.uuidShort}</span>}
                                        icon={Server}
                                    />
                                ),
                            },
                            {
                                key: 'owner',
                                header: t('admin.servers.table.owner'),
                                cell: (server) => <ServerOwner server={server} />,
                            },
                            {
                                key: 'node',
                                header: t('admin.servers.table.node'),
                                className: 'text-muted-foreground text-xs whitespace-nowrap',
                                cell: (server) => server.node?.name || t('ui.admin.servers.unknownNode'),
                            },
                            {
                                key: 'status',
                                header: t('admin.servers.table.status'),
                                cell: (server) => (
                                    <StatusBadge status={liveStatus(server, liveResources[server.id])} t={t} />
                                ),
                            },
                            {
                                key: 'usage',
                                header: t('admin.servers.table.usage'),
                                className: 'hidden lg:table-cell w-72',
                                cell: (server) => (
                                    <ServerLiveUsage
                                        server={server}
                                        usage={liveResources[server.id]}
                                        loaded={liveLoaded}
                                    />
                                ),
                            },
                        ]}
                        mobileCard={(server) => (
                            <div className='space-y-2.5'>
                                <div className='flex items-start justify-between gap-3'>
                                    <TableIdentity
                                        title={server.name}
                                        subtitle={<span className='font-mono'>{server.uuidShort}</span>}
                                        icon={Server}
                                    />
                                    <span onClick={(e) => e.stopPropagation()} className='inline-flex pt-1'>
                                        <Checkbox
                                            checked={selectedServerIds.includes(server.id)}
                                            onCheckedChange={() => toggleServerSelection(server.id)}
                                            className='h-4 w-4'
                                        />
                                    </span>
                                </div>
                                <div className='flex flex-wrap items-center gap-3'>
                                    <StatusBadge status={liveStatus(server, liveResources[server.id])} t={t} />
                                    <ServerOwner server={server} />
                                    <span className='text-muted-foreground text-xs'>
                                        {server.node?.name || t('ui.admin.servers.unknownNode')}
                                    </span>
                                </div>
                                <ServerLiveUsage server={server} usage={liveResources[server.id]} loaded={liveLoaded} />
                            </div>
                        )}
                        actions={(server) => (
                            <>
                                <ServerPowerMenu
                                    uuidShort={server.uuidShort}
                                    serverName={server.name}
                                    disabled={server.status === 'transferring'}
                                />
                                <Button
                                    size='sm'
                                    variant='ghost'
                                    onClick={() => router.push(`/server/${server.uuidShort}`)}
                                    title={t('admin.servers.details.view_console')}
                                >
                                    <Terminal className='h-4 w-4' />
                                </Button>
                                <RowActionsMenu
                                    items={[
                                        {
                                            label: t('admin.servers.actions.view'),
                                            icon: Eye,
                                            onClick: () => handleView(server),
                                        },
                                        {
                                            label: t('admin.servers.actions.edit'),
                                            icon: Pencil,
                                            href: `/admin/servers/${server.id}/edit`,
                                        },
                                        server.status === 'transferring'
                                            ? {
                                                  label: t('common.cancel'),
                                                  icon: X,
                                                  disabled: cancellingTransferId === server.id,
                                                  onClick: () => handleCancelTransfer(server),
                                              }
                                            : {
                                                  label: t('admin.servers.actions.transfer'),
                                                  icon: ArrowLeftRight,
                                                  onClick: () => openTransferDialog(server),
                                              },
                                        {
                                            label: t('admin.servers.actions.delete'),
                                            icon: Trash2,
                                            destructive: true,
                                            separated: true,
                                            onClick: () => handleDelete(server),
                                        },
                                    ]}
                                />
                            </>
                        )}
                    />

                    {pagination.totalPages > 1 && (
                        <ListPagination
                            page={page}
                            totalPages={pagination.totalPages}
                            onPageChange={(nextPage) => patchFilters({ page: nextPage })}
                            className='mt-4'
                        />
                    )}
                </>
            )}

            <Sheet open={isViewDrawerOpen} onOpenChange={setIsViewDrawerOpen}>
                <SheetContent side='right' className='custom-scrollbar overflow-y-auto sm:max-w-2xl'>
                    {selectedServer && (
                        <>
                            <SheetHeader>
                                <div className='flex items-center justify-between'>
                                    <div>
                                        <SheetTitle className='flex items-center gap-2'>
                                            <Server className='text-primary h-5 w-5' />
                                            {t('admin.servers.details.title')}
                                        </SheetTitle>
                                        <SheetDescription>
                                            {t('admin.servers.details.subtitle', { name: selectedServer?.name })}
                                        </SheetDescription>
                                    </div>
                                    <Button
                                        variant='outline'
                                        size='sm'
                                        onClick={() => router.push(`/server/${selectedServer?.uuidShort}`)}
                                        className='rounded-lg border-dashed'
                                    >
                                        <Eye className='mr-2 h-4 w-4' />
                                        {t('admin.servers.details.view_console')}
                                    </Button>
                                </div>
                            </SheetHeader>

                            <div className='mt-8 space-y-8'>
                                <Tabs defaultValue='details' className='w-full'>
                                    <TabsList className='grid w-full grid-cols-3'>
                                        <TabsTrigger value='details' className='rounded-lg text-xs font-medium'>
                                            {t('admin.servers.details.tabs.details')}
                                        </TabsTrigger>
                                        <TabsTrigger value='resources' className='rounded-lg text-xs font-medium'>
                                            {t('admin.servers.details.tabs.resources')}
                                        </TabsTrigger>
                                        <TabsTrigger value='relationships' className='rounded-lg text-xs font-medium'>
                                            {t('admin.servers.details.tabs.relationships')}
                                        </TabsTrigger>
                                    </TabsList>

                                    <TabsContent value='details' className='mt-6 space-y-6'>
                                        <div className='grid grid-cols-1 gap-4 md:grid-cols-2'>
                                            <div className='fp-surface-inset rounded-lg border p-5'>
                                                <h4 className='text-muted-foreground mb-4 text-xs font-medium'>
                                                    {t('admin.servers.details.basic_info')}
                                                </h4>
                                                <div className='space-y-4'>
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.uuid')}
                                                        value={selectedServer?.uuid}
                                                        isMono
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.short_uuid')}
                                                        value={selectedServer?.uuidShort}
                                                        isMono
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.created')}
                                                        value={
                                                            selectedServer?.created_at ? (
                                                                <span
                                                                    title={formatDateTimeInTz(
                                                                        selectedServer.created_at,
                                                                        dateOpts,
                                                                    )}
                                                                >
                                                                    {formatRelativeTime(
                                                                        selectedServer.created_at,
                                                                        dateOpts,
                                                                    )}
                                                                </span>
                                                            ) : (
                                                                'N/A'
                                                            )
                                                        }
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.updated')}
                                                        value={
                                                            selectedServer?.updated_at ? (
                                                                <span
                                                                    title={formatDateTimeInTz(
                                                                        selectedServer.updated_at,
                                                                        dateOpts,
                                                                    )}
                                                                >
                                                                    {formatRelativeTime(
                                                                        selectedServer.updated_at,
                                                                        dateOpts,
                                                                    )}
                                                                </span>
                                                            ) : (
                                                                'N/A'
                                                            )
                                                        }
                                                    />
                                                </div>
                                            </div>

                                            <div className='fp-surface-inset rounded-lg border p-5'>
                                                <h4 className='text-muted-foreground mb-4 text-xs font-medium'>
                                                    {t('admin.servers.details.configuration')}
                                                </h4>
                                                <div className='space-y-4'>
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.image')}
                                                        value={selectedServer?.image}
                                                        truncate
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.startup')}
                                                        value={selectedServer?.startup}
                                                        isMono
                                                        truncate
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.skip_scripts')}
                                                        value={
                                                            selectedServer?.skip_scripts
                                                                ? t('common.yes')
                                                                : t('common.no')
                                                        }
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.oom_disabled')}
                                                        value={
                                                            selectedServer?.oom_disabled
                                                                ? t('common.yes')
                                                                : t('common.no')
                                                        }
                                                    />
                                                </div>
                                            </div>
                                        </div>
                                    </TabsContent>

                                    <TabsContent value='resources' className='mt-6 space-y-6'>
                                        <div className='grid grid-cols-1 gap-4 md:grid-cols-2'>
                                            <div className='fp-surface-inset rounded-lg border p-5'>
                                                <h4 className='text-muted-foreground mb-4 text-xs font-medium'>
                                                    {t('admin.servers.details.resource_limits')}
                                                </h4>
                                                <div className='space-y-4'>
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.memory')}
                                                        value={formatMemory(selectedServer?.memory || 0)}
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.swap')}
                                                        value={formatMemory(selectedServer?.swap || 0)}
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.disk')}
                                                        value={formatDisk(selectedServer?.disk || 0)}
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.cpu')}
                                                        value={formatCpu(selectedServer?.cpu || 0)}
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.io')}
                                                        value={selectedServer?.io}
                                                    />
                                                </div>
                                            </div>

                                            <div className='fp-surface-inset rounded-lg border p-5'>
                                                <h4 className='text-muted-foreground mb-4 text-xs font-medium'>
                                                    {t('admin.servers.details.system_quotas')}
                                                </h4>
                                                <div className='space-y-4'>
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.allocation_limit')}
                                                        value={selectedServer?.allocation_limit || '∞'}
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.database_limit')}
                                                        value={selectedServer?.database_limit || '∞'}
                                                    />
                                                    <DetailItem
                                                        label={t('admin.servers.details.labels.backup_limit')}
                                                        value={formatBackupLimit(selectedServer?.backup_limit)}
                                                    />
                                                </div>
                                            </div>
                                        </div>
                                    </TabsContent>

                                    <TabsContent value='relationships' className='mt-6'>
                                        <div className='grid grid-cols-1 gap-4'>
                                            <RelationCard
                                                icon={User}
                                                title={t('admin.servers.details.labels.owner')}
                                                name={
                                                    selectedServer?.owner?.username ??
                                                    (selectedServer && isSystemServer(selectedServer)
                                                        ? t('admin.system_resources.badge')
                                                        : undefined)
                                                }
                                                avatarUrl={resolveAvatarSrc(selectedServer?.owner?.avatar)}
                                                nameHref={
                                                    selectedServer?.owner?.uuid
                                                        ? `/admin/users/${selectedServer.owner.uuid}/edit`
                                                        : undefined
                                                }
                                                detail={
                                                    selectedServer?.owner
                                                        ? privacyMask.text(selectedServer.owner.email)
                                                        : selectedServer && isSystemServer(selectedServer)
                                                          ? t('admin.system_resources.server_no_owner')
                                                          : undefined
                                                }
                                                secondary={
                                                    selectedServer?.owner?.last_seen
                                                        ? `${t('admin.users.last_seen')}: ${formatRelativeTime(selectedServer.owner.last_seen, dateOpts)}`
                                                        : undefined
                                                }
                                                secondaryTitle={
                                                    selectedServer?.owner?.last_seen
                                                        ? formatDateTimeInTz(selectedServer.owner.last_seen, dateOpts)
                                                        : undefined
                                                }
                                            />
                                            <RelationCard
                                                icon={Network}
                                                title={t('admin.servers.details.labels.node')}
                                                name={selectedServer?.node?.name}
                                                detail={privacyMask.text(selectedServer?.node?.fqdn)}
                                            />
                                            <RelationCard
                                                icon={Layers}
                                                title={t('admin.servers.details.labels.realm_spell')}
                                                name={`${selectedServer?.realm?.name} / ${selectedServer?.spell?.name}`}
                                                detail={`${selectedServer?.realm?.description?.substring(0, 50)}...`}
                                            />
                                        </div>
                                    </TabsContent>
                                </Tabs>
                            </div>

                            <SheetFooter className='border-border/50 mt-8 border-t pt-6'>
                                <Button
                                    variant='outline'
                                    onClick={() => setIsViewDrawerOpen(false)}
                                    className='w-full rounded-lg sm:w-auto'
                                >
                                    {t('common.close')}
                                </Button>
                            </SheetFooter>
                        </>
                    )}
                </SheetContent>
            </Sheet>

            <BulkServerActions
                selected={selectedServers.map((server) => ({ uuidShort: server.uuidShort, name: server.name }))}
                onClear={clearSelection}
                onFinished={handleBulkFinished}
            />

            <AlertDialog
                open={confirmDeleteId !== null}
                onOpenChange={(open) => !open && !deleting && setConfirmDeleteId(null)}
            >
                <AlertDialogContent className='sm:max-w-125'>
                    <AlertDialogHeader>
                        <AlertDialogTitle className='text-destructive flex items-center gap-2'>
                            <AlertTriangle className='h-6 w-6' />
                            {isHardDelete
                                ? t('admin.servers.messages.hard_delete_warning_title')
                                : t('common.areYouSure')}
                        </AlertDialogTitle>
                        <AlertDialogDescription className='space-y-4 pt-4'>
                            {isHardDelete ? (
                                <>
                                    <p className='text-foreground font-semibold'>
                                        {t('admin.servers.messages.hard_delete_warning_p1')}
                                    </p>
                                    <ul className='list-inside list-disc space-y-1 text-sm'>
                                        <li>{t('admin.servers.messages.hard_delete_item1')}</li>
                                        <li>{t('admin.servers.messages.hard_delete_item2')}</li>
                                        <li>{t('admin.servers.messages.hard_delete_item3')}</li>
                                    </ul>
                                    <div className='bg-destructive/10 border-destructive/20 text-destructive rounded-lg border p-4 text-sm font-semibold'>
                                        {t('admin.servers.messages.hard_delete_caution')}
                                    </div>
                                    <p className='text-xs italic'>{t('admin.servers.messages.hard_delete_p2')}</p>
                                </>
                            ) : (
                                t('common.delete_confirm_description')
                            )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    {!isHardDelete && (
                        <CheckboxField
                            className='fp-surface-inset rounded-lg border p-3'
                            checked={keepRequested}
                            onCheckedChange={setKeepBackups}
                            disabled={deleting || nothingToKeep(keepInfo)}
                            label={t('admin.serverBackups.keepOnDelete')}
                            description={
                                nothingToKeep(keepInfo)
                                    ? t('keptBackups.nothingToKeep')
                                    : t('admin.serverBackups.keepOnDeleteHint')
                            }
                        />
                    )}
                    {!isHardDelete && <KeepBackupsNotice info={keepInfo} checked={keepBackups} />}
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={deleting}>{t('common.cancel')}</AlertDialogCancel>
                        <div className='flex gap-2'>
                            {!isHardDelete && (
                                <Button
                                    variant='outline'
                                    className='border-destructive text-destructive hover:bg-destructive/10'
                                    onClick={() => setIsHardDelete(true)}
                                    disabled={deleting}
                                >
                                    {t('admin.servers.actions.hard_delete')}
                                </Button>
                            )}
                            <AlertDialogAction
                                onClick={(e) => {
                                    e.preventDefault();
                                    confirmDelete();
                                }}
                                disabled={deleting}
                                className='bg-destructive hover:bg-destructive/90'
                            >
                                {deleting ? <Loader2 className='mr-2 h-4 w-4 animate-spin' /> : null}
                                {t('admin.servers.actions.confirm_delete')}
                            </AlertDialogAction>
                        </div>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <Dialog
                open={isOwnerFilterModalOpen}
                onClose={() => setIsOwnerFilterModalOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsOwnerFilterModalOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('admin.servers.filters.user')}</DialogTitle>
                </DialogHeader>
                <div className='space-y-4'>
                    <div className='relative'>
                        <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                        <Input
                            placeholder={t('admin.servers.filters.user_search_placeholder')}
                            value={ownerFilterSearch}
                            onChange={(e) => {
                                const value = e.target.value;
                                setOwnerFilterSearch(value);
                                fetchOwnerFilterUsers(value);
                            }}
                            className='pl-9'
                        />
                    </div>
                    <div className='custom-scrollbar max-h-87.5 space-y-2 overflow-y-auto pr-1'>
                        {ownerFilterLoading ? (
                            <div className='flex items-center justify-center py-10'>
                                <Loader2 className='text-primary h-6 w-6 animate-spin' />
                            </div>
                        ) : ownerFilterResults.length === 0 ? (
                            <div className='text-muted-foreground py-10 text-center text-sm'>
                                {t('admin.servers.filters.user_no_results')}
                            </div>
                        ) : (
                            ownerFilterResults.map((user) => (
                                <button
                                    key={user.id}
                                    onClick={() => {
                                        patchFilters({
                                            filterOwner: { id: user.id, username: user.username, email: user.email },
                                            ownerFilter: String(user.id),
                                            page: 1,
                                        });
                                        setIsOwnerFilterModalOpen(false);
                                    }}
                                    className={`w-full rounded-lg border p-4 text-left transition-all ${
                                        filterOwner?.id === user.id
                                            ? 'border-primary bg-primary/5'
                                            : 'border-border/50 hover:bg-muted/50'
                                    }`}
                                >
                                    <div className='flex items-center justify-between'>
                                        <div>
                                            <p className='text-sm font-semibold'>{user.username}</p>
                                            <p className='text-muted-foreground text-xs'>
                                                <Sensitive>{user.email}</Sensitive>
                                            </p>
                                        </div>
                                        {filterOwner?.id === user.id && (
                                            <ShieldCheck className='text-primary h-5 w-5' />
                                        )}
                                    </div>
                                </button>
                            ))
                        )}
                    </div>
                    {filterOwner && (
                        <Button
                            variant='ghost'
                            size='sm'
                            className='w-full justify-start text-xs'
                            onClick={() => {
                                patchFilters({ filterOwner: null, ownerFilter: '', page: 1 });
                            }}
                        >
                            {t('admin.servers.filters.clear')}
                        </Button>
                    )}
                </div>
            </Dialog>

            <Dialog
                open={isNodeFilterModalOpen}
                onClose={() => setIsNodeFilterModalOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsNodeFilterModalOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('admin.servers.filters.node')}</DialogTitle>
                </DialogHeader>
                <div className='space-y-4'>
                    <div className='relative'>
                        <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                        <Input
                            placeholder={t('admin.servers.filters.node_search_placeholder')}
                            value={nodeSearch}
                            onChange={(e) => {
                                setNodeSearch(e.target.value);
                                fetchNodes(e.target.value);
                            }}
                            className='pl-9'
                        />
                    </div>
                    <div className='custom-scrollbar max-h-87.5 space-y-2 overflow-y-auto pr-1'>
                        {loadingNodes ? (
                            <div className='flex items-center justify-center py-10'>
                                <Loader2 className='text-primary h-6 w-6 animate-spin' />
                            </div>
                        ) : nodesList.length === 0 ? (
                            <div className='text-muted-foreground py-10 text-center text-sm'>
                                {t('admin.servers.filters.node_no_results')}
                            </div>
                        ) : (
                            nodesList.map((node) => (
                                <button
                                    key={node.id}
                                    onClick={() => {
                                        patchFilters({
                                            filterNode: node,
                                            nodeFilter: String(node.id),
                                            page: 1,
                                        });
                                        setIsNodeFilterModalOpen(false);
                                    }}
                                    className={`w-full rounded-lg border p-4 text-left transition-all ${
                                        filterNode?.id === node.id
                                            ? 'border-primary bg-primary/5'
                                            : 'border-border/50 hover:bg-muted/50'
                                    }`}
                                >
                                    <div className='flex items-center justify-between'>
                                        <div>
                                            <p className='text-sm font-semibold'>{node.name}</p>
                                            <p className='text-muted-foreground text-xs'>
                                                <Sensitive>{node.fqdn}</Sensitive>
                                            </p>
                                        </div>
                                        {filterNode?.id === node.id && <ShieldCheck className='text-primary h-5 w-5' />}
                                    </div>
                                </button>
                            ))
                        )}
                    </div>
                    {filterNode && (
                        <Button
                            variant='ghost'
                            size='sm'
                            className='w-full justify-start text-xs'
                            onClick={() => {
                                patchFilters({ filterNode: null, nodeFilter: '', page: 1 });
                            }}
                        >
                            {t('admin.servers.filters.clear')}
                        </Button>
                    )}
                </div>
            </Dialog>

            <Dialog
                open={isRealmFilterModalOpen}
                onClose={() => setIsRealmFilterModalOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsRealmFilterModalOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('admin.servers.filters.realm')}</DialogTitle>
                </DialogHeader>
                <div className='space-y-4'>
                    <div className='relative'>
                        <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                        <Input
                            placeholder={t('admin.servers.filters.realm_search_placeholder')}
                            value={realmFilterSearch}
                            onChange={async (e) => {
                                const value = e.target.value;
                                setRealmFilterSearch(value);
                                try {
                                    const { data } = await axios.get('/api/admin/realms', {
                                        params: { page: 1, limit: 25, search: value || undefined },
                                    });
                                    setRealmsList(data?.data?.realms || []);
                                } catch {
                                    setRealmsList([]);
                                }
                            }}
                            className='pl-9'
                        />
                    </div>
                    <div className='custom-scrollbar max-h-87.5 space-y-2 overflow-y-auto pr-1'>
                        {realmsList.length === 0 ? (
                            <div className='text-muted-foreground py-10 text-center text-sm'>
                                {t('admin.servers.filters.realm_no_results')}
                            </div>
                        ) : (
                            realmsList.map((realm) => (
                                <button
                                    key={realm.id}
                                    onClick={() => {
                                        patchFilters({
                                            filterRealm: { id: realm.id, name: realm.name },
                                            realmFilter: String(realm.id),
                                            page: 1,
                                        });
                                        setIsRealmFilterModalOpen(false);
                                    }}
                                    className={`w-full rounded-lg border p-4 text-left transition-all ${
                                        filterRealm?.id === realm.id
                                            ? 'border-primary bg-primary/5'
                                            : 'border-border/50 hover:bg-muted/50'
                                    }`}
                                >
                                    <div className='flex items-center justify-between'>
                                        <div>
                                            <p className='text-sm font-semibold'>{realm.name}</p>
                                            {realm.description && (
                                                <p className='text-muted-foreground line-clamp-2 text-xs'>
                                                    {realm.description}
                                                </p>
                                            )}
                                        </div>
                                        {filterRealm?.id === realm.id && (
                                            <ShieldCheck className='text-primary h-5 w-5' />
                                        )}
                                    </div>
                                </button>
                            ))
                        )}
                    </div>
                    {filterRealm && (
                        <Button
                            variant='ghost'
                            size='sm'
                            className='w-full justify-start text-xs'
                            onClick={() => {
                                patchFilters({ filterRealm: null, realmFilter: '', page: 1 });
                            }}
                        >
                            {t('admin.servers.filters.clear')}
                        </Button>
                    )}
                </div>
            </Dialog>

            <Dialog
                open={isSpellFilterModalOpen}
                onClose={() => setIsSpellFilterModalOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsSpellFilterModalOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('admin.servers.filters.spell')}</DialogTitle>
                </DialogHeader>
                <div className='space-y-4'>
                    <div className='relative'>
                        <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                        <Input
                            placeholder={t('admin.servers.filters.spell_search_placeholder')}
                            value={spellFilterSearch}
                            onChange={async (e) => {
                                const value = e.target.value;
                                setSpellFilterSearch(value);
                                try {
                                    const { data } = await axios.get('/api/admin/spells', {
                                        params: {
                                            page: 1,
                                            limit: 25,
                                            search: value || undefined,
                                            realm_id: filterRealm?.id || undefined,
                                        },
                                    });
                                    setSpellsList(data?.data?.spells || []);
                                } catch {
                                    setSpellsList([]);
                                }
                            }}
                            className='pl-9'
                        />
                    </div>
                    <div className='custom-scrollbar max-h-87.5 space-y-2 overflow-y-auto pr-1'>
                        {spellsList.length === 0 ? (
                            <div className='text-muted-foreground py-10 text-center text-sm'>
                                {t('admin.servers.filters.spell_no_results')}
                            </div>
                        ) : (
                            spellsList.map((spell) => (
                                <button
                                    key={spell.id}
                                    onClick={() => {
                                        patchFilters({
                                            filterSpell: { id: spell.id, name: spell.name },
                                            spellFilter: String(spell.id),
                                            page: 1,
                                        });
                                        setIsSpellFilterModalOpen(false);
                                    }}
                                    className={`w-full rounded-lg border p-4 text-left transition-all ${
                                        filterSpell?.id === spell.id
                                            ? 'border-primary bg-primary/5'
                                            : 'border-border/50 hover:bg-muted/50'
                                    }`}
                                >
                                    <div className='flex items-center justify-between'>
                                        <div>
                                            <p className='text-sm font-semibold'>{spell.name}</p>
                                            {spell.description && (
                                                <p className='text-muted-foreground line-clamp-2 text-xs'>
                                                    {spell.description}
                                                </p>
                                            )}
                                        </div>
                                        {filterSpell?.id === spell.id && (
                                            <ShieldCheck className='text-primary h-5 w-5' />
                                        )}
                                    </div>
                                </button>
                            ))
                        )}
                    </div>
                    {filterSpell && (
                        <Button
                            variant='ghost'
                            size='sm'
                            className='w-full justify-start text-xs'
                            onClick={() => {
                                patchFilters({ filterSpell: null, spellFilter: '', page: 1 });
                            }}
                        >
                            {t('admin.servers.filters.clear')}
                        </Button>
                    )}
                </div>
            </Dialog>

            <Dialog
                open={isLocationFilterModalOpen}
                onClose={() => setIsLocationFilterModalOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsLocationFilterModalOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('admin.servers.filters.location')}</DialogTitle>
                </DialogHeader>
                <div className='space-y-4'>
                    <div className='relative'>
                        <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                        <Input
                            placeholder={t('admin.servers.filters.location_search_placeholder')}
                            value={locationFilterSearch}
                            onChange={async (e) => {
                                const value = e.target.value;
                                setLocationFilterSearch(value);
                                try {
                                    const { data } = await axios.get('/api/admin/locations', {
                                        params: {
                                            page: 1,
                                            limit: 25,
                                            search: value || undefined,
                                            type: 'game',
                                        },
                                    });
                                    setLocationsList(data?.data?.locations || []);
                                } catch {
                                    setLocationsList([]);
                                }
                            }}
                            className='pl-9'
                        />
                    </div>
                    <div className='custom-scrollbar max-h-87.5 space-y-2 overflow-y-auto pr-1'>
                        {locationsList.length === 0 ? (
                            <div className='text-muted-foreground py-10 text-center text-sm'>
                                {t('admin.servers.filters.location_no_results')}
                            </div>
                        ) : (
                            locationsList.map((location) => (
                                <button
                                    key={location.id}
                                    onClick={() => {
                                        patchFilters({
                                            filterLocation: { id: location.id, name: location.name },
                                            locationFilter: String(location.id),
                                            page: 1,
                                        });
                                        setIsLocationFilterModalOpen(false);
                                    }}
                                    className={`w-full rounded-lg border p-4 text-left transition-all ${
                                        filterLocation?.id === location.id
                                            ? 'border-primary bg-primary/5'
                                            : 'border-border/50 hover:bg-muted/50'
                                    }`}
                                >
                                    <div className='flex items-center justify-between'>
                                        <div>
                                            <p className='text-sm font-semibold'>{location.name}</p>
                                            {location.description && (
                                                <p className='text-muted-foreground line-clamp-2 text-xs'>
                                                    {location.description}
                                                </p>
                                            )}
                                        </div>
                                        {filterLocation?.id === location.id && (
                                            <ShieldCheck className='text-primary h-5 w-5' />
                                        )}
                                    </div>
                                </button>
                            ))
                        )}
                    </div>
                    {filterLocation && (
                        <Button
                            variant='ghost'
                            size='sm'
                            className='w-full justify-start text-xs'
                            onClick={() => {
                                patchFilters({ filterLocation: null, locationFilter: '', page: 1 });
                            }}
                        >
                            {t('admin.servers.filters.clear')}
                        </Button>
                    )}
                </div>
            </Dialog>

            <TransferServerDialog
                server={transferServer}
                open={isTransferDialogOpen}
                onOpenChange={setIsTransferDialogOpen}
                onCompleted={() => setRefreshKey((prev) => prev + 1)}
            />
        </div>
    );
}

function DetailItem({
    label,
    value,
    isMono = false,
    truncate = false,
}: {
    label: string;
    value: ReactNode;
    isMono?: boolean;
    truncate?: boolean;
}) {
    return (
        <div className='flex flex-col gap-1'>
            <span className='text-muted-foreground text-xs font-semibold'>{label}</span>
            <div className={`text-sm font-medium ${isMono ? 'font-mono text-xs' : ''} ${truncate ? 'truncate' : ''}`}>
                {value}
            </div>
        </div>
    );
}

function RelationCard({
    icon: Icon,
    title,
    name,
    nameHref,
    avatarUrl,
    detail,
    secondary,
    secondaryTitle,
}: {
    icon: ElementType;
    title: string;
    name: string | undefined;
    nameHref?: string;
    avatarUrl?: string;
    detail?: string;
    secondary?: ReactNode;
    secondaryTitle?: string;
}) {
    const nameContent =
        nameHref && name ? (
            <Link
                href={nameHref}
                className='text-primary hover:text-primary/80 truncate text-sm font-semibold underline-offset-4 transition-colors hover:underline'
            >
                {name}
            </Link>
        ) : (
            <p className='truncate text-sm font-semibold'>{name || 'N/A'}</p>
        );

    return (
        <div className='fp-surface-inset group hover:border-primary/30 rounded-lg border p-4 transition-all'>
            <div className='mb-2 flex items-center gap-3'>
                <div className='bg-primary/10 text-primary group-hover:bg-primary rounded-lg p-2 transition-all group-hover:text-white'>
                    {Icon && typeof Icon === 'function' ? <Icon className='h-3.5 w-3.5' /> : null}
                </div>
                <span className='text-muted-foreground text-xs font-semibold'>{title}</span>
            </div>
            {avatarUrl ? (
                <div className='flex min-w-0 items-center gap-2.5'>
                    <Avatar className='h-9 w-9 shrink-0'>
                        <AvatarFallback name={name} />
                        <AvatarImage src={avatarUrl} alt={name || ''} />
                    </Avatar>
                    <div className='min-w-0 flex-1'>{nameContent}</div>
                </div>
            ) : (
                nameContent
            )}
            {detail && <p className='text-muted-foreground truncate text-xs'>{detail}</p>}
            {secondary && (
                <p className='text-muted-foreground mt-1 truncate text-xs' title={secondaryTitle}>
                    {secondary}
                </p>
            )}
            <AdminPageTips page='servers' />
        </div>
    );
}
