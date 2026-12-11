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
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { toast } from 'sonner';
import { getApiErrorMessage } from '@/lib/api-errors';
import {
    Server,
    Plus,
    Search,
    Pencil,
    Trash2,
    ChevronLeft,
    ChevronRight,
    Eye,
    Loader2,
    Database,
    Cpu,
    HardDrive,
    User,
    Network,
    HelpCircle,
    Layers,
    X,
    UserPlus,
} from 'lucide-react';
import { cn } from '@/lib/utils';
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
import { Select } from '@/components/ui/select-native';
import { Dialog, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription } from '@/components/ui/sheet';
import { Sensitive } from '@/components/common/Sensitive';
import { ListPagination } from '@/components/featherui/ListPagination';

interface VmInstance {
    id: number;
    vmid: number;
    hostname: string | null;
    node_name: string | null;
    plan_name: string | null;
    plan_memory?: number | null;
    plan_cpus?: number | null;
    plan_cores?: number | null;
    plan_disk?: number | null;
    status: string;
    suspended?: number;
    ip_address: string | null;
    ip_pool_address?: string | null;
    user_username?: string | null;
    user_email?: string | null;
    user_uuid?: string | null;
    /** 1 = system VDS owned by the panel (no owner). */
    is_system?: number | boolean;
    vm_node_id?: number | null;
    created_at: string;
}

interface Pagination {
    page: number;
    pageSize: number;
    total: number;
    totalPages: number;
    hasNext: boolean;
    hasPrev: boolean;
    from: number;
    to: number;
}

interface VmNode {
    id: number;
    name: string;
    pve_host: string;
}

interface User {
    id: number;
    uuid: string;
    username: string;
    email: string;
}

function formatMemory(mb: number): string {
    if (mb >= 1024) return `${(mb / 1024).toFixed(1)} GB`;
    return `${mb} MB`;
}

function formatDisk(gb: number): string {
    return `${gb} GB`;
}

const VM_INSTANCES_LIST_FILTERS_KEY = 'featherpanel_admin_vm_instances_filters_v1';
const VM_INSTANCES_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    ownerFilter: '',
    nodeFilter: '',
    statusFilter: '',
    typeFilter: 'all' as 'all' | 'user' | 'system',
    sortBy: 'id' as 'id' | 'hostname' | 'created_at',
    sortOrder: 'DESC' as 'ASC' | 'DESC',
    page: 1,
    pageSize: 10,
    filterOwner: null as User | null,
    filterNode: null as VmNode | null,
};

export default function VmInstancesPage() {
    const { t } = useTranslation();
    const router = useRouter();

    const { filters, patchFilters, resetFilters, hydrated, isFiltered } = usePersistedListFilters(
        VM_INSTANCES_LIST_FILTERS_KEY,
        VM_INSTANCES_LIST_FILTERS_DEFAULTS,
    );
    const {
        searchQuery,
        ownerFilter,
        nodeFilter,
        statusFilter,
        typeFilter,
        sortBy,
        sortOrder,
        page,
        pageSize,
        filterOwner,
        filterNode,
    } = filters;

    const [loading, setLoading] = useState(true);
    const [instances, setInstances] = useState<VmInstance[]>([]);
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [isHardDelete, setIsHardDelete] = useState(false);
    const [deleting, setDeleting] = useState(false);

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
    const [ownerFilterSearch, setOwnerFilterSearch] = useState('');
    const [ownerFilterResults, setOwnerFilterResults] = useState<User[]>([]);
    const [ownerFilterLoading, setOwnerFilterLoading] = useState(false);
    const [nodesList, setNodesList] = useState<VmNode[]>([]);
    const [loadingNodes, setLoadingNodes] = useState(false);
    const [selectedInstance, setSelectedInstance] = useState<VmInstance | null>(null);
    const [isViewDrawerOpen, setIsViewDrawerOpen] = useState(false);

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-vm-instances');

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(searchQuery);
            if (searchQuery !== debouncedSearch) {
                patchFilters({ page: 1 });
            }
        }, 500);
        return () => clearTimeout(timer);
    }, [searchQuery, debouncedSearch, patchFilters]);

    const fetchInstances = useCallback(async () => {
        if (!hydrated) {
            return;
        }

        setLoading(true);
        try {
            const { data } = await axios.get('/api/admin/vm-instances', {
                params: {
                    page,
                    limit: pageSize,
                    search: debouncedSearch || undefined,
                    owner_id: ownerFilter || undefined,
                    node_id: nodeFilter || undefined,
                    status: statusFilter || undefined,
                    is_system: typeFilter === 'all' ? undefined : String(typeFilter === 'system'),
                },
            });

            setInstances(data.data?.instances ?? []);
            const pag = data.data?.pagination ?? {};
            setPagination({
                total: pag.total_records || 0,
                totalPages: Math.ceil((pag.total_records || 0) / (pag.per_page || 10)),
                hasNext: pag.has_next || false,
                hasPrev: pag.has_prev || false,
                from: pag.from || 0,
                to: pag.to || 0,
            });
        } catch (error) {
            console.error('Error fetching VM instances:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.vmInstances.messages.fetch_failed'));
        } finally {
            setLoading(false);
        }
    }, [page, pageSize, debouncedSearch, ownerFilter, nodeFilter, statusFilter, typeFilter, t, hydrated]);

    useEffect(() => {
        fetchWidgets();
        fetchInstances();
    }, [fetchInstances, fetchWidgets]);

    const handleDeleteClick = (e: React.MouseEvent, id: number) => {
        e.stopPropagation();
        setConfirmDeleteId(id);
        setIsHardDelete(false);
    };

    const handleConfirmDelete = async () => {
        if (!confirmDeleteId) return;
        setDeleting(true);
        try {
            await axios.delete(`/api/admin/vm-instances/${confirmDeleteId}`);
            toast.success(t('admin.vmInstances.messages.delete_success'));
            setConfirmDeleteId(null);
            fetchInstances();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'common.error'));
        } finally {
            setDeleting(false);
        }
    };

    const handleHardDelete = async (e: React.MouseEvent) => {
        e.preventDefault();
        if (!confirmDeleteId) return;
        setDeleting(true);
        try {
            await axios.delete(`/api/admin/vm-instances/${confirmDeleteId}/hard`);
            toast.success(t('admin.vmInstances.hard_delete_success'));
            setConfirmDeleteId(null);
            setIsHardDelete(false);
            fetchInstances();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'common.error'));
        } finally {
            setDeleting(false);
        }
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

    const fetchNodes = async () => {
        setLoadingNodes(true);
        try {
            const { data } = await axios.get('/api/admin/vm-nodes', {
                params: { limit: 50 },
            });
            setNodesList(data.data?.vm_nodes || []);
        } catch (error) {
            console.error('Error fetching nodes:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.vmInstances.errors.fetch_failed'));
        } finally {
            setLoadingNodes(false);
        }
    };

    const handleView = async (instance: VmInstance) => {
        try {
            const { data } = await axios.get(`/api/admin/vm-instances/${instance.id}`);
            if (data && data.success && data.data) {
                setSelectedInstance(data.data.instance);
                setIsViewDrawerOpen(true);
            } else {
                toast.error(t('admin.vmInstances.messages.fetch_failed'));
            }
        } catch (error) {
            console.error('Error fetching VM instance details:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.vmInstances.messages.fetch_failed'));
        }
    };

    const vmStatusStyles: Record<string, string> = {
        running: 'bg-green-500/10 text-green-600 border-green-500/20',
        stopped: 'bg-red-500/10 text-red-600 border-red-500/20',
        starting: 'bg-blue-500/10 text-blue-600 border-blue-500/20',
        stopping: 'bg-orange-500/10 text-orange-600 border-orange-500/20',
        suspended: 'bg-amber-500/10 text-amber-600 border-amber-500/20',
        error: 'bg-red-500/10 text-red-600 border-red-500/20',
        creating: 'bg-blue-500/10 text-blue-600 border-blue-500/20',
        deleting: 'bg-orange-500/10 text-orange-600 border-orange-500/20',
        unknown: 'bg-muted text-muted-foreground border-border/50',
    };

    const statusDotStyles: Record<string, string> = {
        running: 'bg-green-500',
        stopped: 'bg-red-500',
        starting: 'bg-blue-500',
        stopping: 'bg-orange-500',
        suspended: 'bg-amber-500',
        error: 'bg-red-500',
        creating: 'bg-blue-500',
        deleting: 'bg-orange-500',
        unknown: 'bg-muted-foreground',
    };

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-vm-instances', 'top-of-page')} />

            <PageHeader
                title={t('admin.vmInstances.title')}
                description={t('admin.vmInstances.description')}
                icon={Server}
                actions={
                    <Button size='sm' onClick={() => router.push('/admin/vm-instances/create')}>
                        <Plus className='mr-2 h-4 w-4' />
                        {t('admin.vmInstances.create')}
                    </Button>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-vm-instances', 'after-header')} />

            <div className='fp-surface flex flex-col items-stretch gap-4 rounded-xl border p-4'>
                <div className='group relative w-full flex-1'>
                    <Search className='text-muted-foreground group-focus-within:text-primary absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors' />
                    <Input
                        placeholder={t('admin.vmInstances.search_placeholder')}
                        value={searchQuery}
                        onChange={(e) => patchFilters({ searchQuery: e.target.value })}
                        className='h-11 w-full pl-10'
                    />
                </div>
                <div className='flex flex-col items-stretch justify-between gap-2 sm:flex-row sm:items-center'>
                    <div className='flex flex-wrap items-center gap-2'>
                        <Button
                            variant={filterOwner ? 'default' : 'outline'}
                            size='sm'
                            className='h-9 text-xs'
                            onClick={() => {
                                setIsOwnerFilterModalOpen(true);
                                if (!ownerFilterResults.length) {
                                    fetchOwnerFilterUsers('');
                                }
                            }}
                        >
                            <User className='mr-2 h-3.5 w-3.5' />
                            {filterOwner
                                ? t('admin.vmInstances.filters.user_selected', { username: filterOwner.username })
                                : t('admin.vmInstances.filters.user')}
                        </Button>
                        <Button
                            variant={filterNode ? 'default' : 'outline'}
                            size='sm'
                            className='h-9 text-xs'
                            onClick={() => {
                                fetchNodes();
                                setIsNodeFilterModalOpen(true);
                            }}
                        >
                            <Network className='mr-2 h-3.5 w-3.5' />
                            {filterNode
                                ? t('admin.vmInstances.filters.node_selected', { name: filterNode.name })
                                : t('admin.vmInstances.filters.node')}
                        </Button>
                        {(filterOwner || filterNode) && (
                            <Button
                                variant='ghost'
                                size='sm'
                                className='h-9 text-xs'
                                onClick={() => {
                                    resetFilters();
                                }}
                            >
                                <X className='mr-2 h-3.5 w-3.5' />
                                {t('admin.vmInstances.filters.clear')}
                            </Button>
                        )}
                    </div>
                    <div className='flex items-center gap-2'>
                        <Select
                            aria-label={t('admin.system_resources.filter_label')}
                            value={typeFilter}
                            onChange={(e) => {
                                const next = e.target.value;
                                patchFilters({
                                    typeFilter: next === 'user' || next === 'system' ? next : 'all',
                                    page: 1,
                                });
                            }}
                            className='bg-background/50 border-border/50 h-11 w-44 rounded-xl text-sm'
                        >
                            <option value='all'>{t('admin.system_resources.filter_all')}</option>
                            <option value='user'>{t('admin.system_resources.filter_user')}</option>
                            <option value='system'>{t('admin.system_resources.filter_system')}</option>
                        </Select>
                        <Select
                            value={`${sortBy}-${sortOrder}`}
                            onChange={(e) => {
                                const [field, order] = e.target.value.split('-') as [
                                    'id' | 'hostname' | 'created_at',
                                    'ASC' | 'DESC',
                                ];
                                patchFilters({ sortBy: field, sortOrder: order, page: 1 });
                            }}
                            className='bg-background/50 border-border/50 h-11 w-55 rounded-xl text-sm'
                        >
                            <option value='id-DESC'>{t('admin.vmInstances.sort.newest')}</option>
                            <option value='id-ASC'>{t('admin.vmInstances.sort.oldest')}</option>
                            <option value='hostname-ASC'>{t('admin.vmInstances.sort.hostname_asc')}</option>
                            <option value='hostname-DESC'>{t('admin.vmInstances.sort.hostname_desc')}</option>
                            <option value='created_at-DESC'>{t('admin.vmInstances.sort.created_desc')}</option>
                            <option value='created_at-ASC'>{t('admin.vmInstances.sort.created_asc')}</option>
                        </Select>
                    </div>
                </div>
            </div>

            <WidgetRenderer widgets={getWidgets('admin-vm-instances', 'before-list')} />

            {loading ? (
                <TableSkeleton count={5} />
            ) : instances.length === 0 ? (
                <ListEmptyState
                    icon={Server}
                    title={t('emptyStates.vmInstances.title')}
                    description={t('emptyStates.vmInstances.description')}
                    action={
                        <Button size='sm' onClick={() => router.push('/admin/vm-instances/create')}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.vmInstances.create')}
                        </Button>
                    }
                    filtered={isFiltered}
                    onClearFilters={resetFilters}
                />
            ) : (
                <>
                    {pagination.totalPages > 1 && (
                        <ListPagination
                            page={page}
                            totalPages={pagination.totalPages}
                            totalItems={pagination.total}
                            pageSize={pageSize}
                            onPageChange={(nextPage) => patchFilters({ page: nextPage })}
                            className='mb-4'
                        />
                    )}
                    <ResourceTable>
                        {instances.map((inst) => {
                            const isSystemVm = Number(inst.is_system ?? 0) === 1;
                            const badges: ResourceBadge[] = [
                                {
                                    label: inst.node_name || t('admin.vmInstances.unknown_node'),
                                    className: 'bg-primary/10 text-primary border-primary/20',
                                },
                                isSystemVm
                                    ? {
                                          label: t('admin.system_resources.badge'),
                                          className: 'bg-primary/10 text-primary border-primary/30',
                                      }
                                    : {
                                          label: inst.user_username || t('admin.vmInstances.unassigned'),
                                          className: 'bg-muted text-muted-foreground border-border/50',
                                      },
                            ];
                            const mem = inst.plan_memory ?? 0;
                            const cpus = (inst.plan_cpus ?? 1) * (inst.plan_cores ?? 1);
                            const disk = inst.plan_disk ?? 0;
                            const ip = inst.ip_pool_address ?? inst.ip_address ?? null;
                            const isUnassigned = !inst.user_uuid && !isSystemVm;
                            return (
                                <ResourceCard
                                    key={inst.id}
                                    title={inst.hostname ?? `VM ${inst.vmid}`}
                                    subtitle={`VMID ${inst.vmid}`}
                                    icon={Server}
                                    badges={badges}
                                    description={
                                        <div className='mt-2 flex flex-wrap items-center gap-4'>
                                            <span
                                                className={cn(
                                                    'inline-flex items-center gap-2 rounded-full border px-3 py-1 text-sm font-medium',
                                                    vmStatusStyles[inst.status] ?? vmStatusStyles.unknown,
                                                )}
                                            >
                                                <span
                                                    className={cn(
                                                        'h-2 w-2 shrink-0 rounded-full',
                                                        statusDotStyles[inst.status] ?? 'bg-muted-foreground',
                                                    )}
                                                />
                                                {inst.status}
                                            </span>
                                            {ip && (
                                                <div className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                                                    <Network className='h-3.5 w-3.5' />
                                                    <span className='font-mono'>{ip}</span>
                                                </div>
                                            )}
                                            {mem > 0 && (
                                                <div className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                                                    <Database className='h-3.5 w-3.5' />
                                                    <span>{formatMemory(mem)}</span>
                                                </div>
                                            )}
                                            {cpus > 0 && (
                                                <div className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                                                    <Cpu className='h-3.5 w-3.5' />
                                                    <span>{cpus} vCPU</span>
                                                </div>
                                            )}
                                            {disk > 0 && (
                                                <div className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                                                    <HardDrive className='h-3.5 w-3.5' />
                                                    <span>{formatDisk(disk)}</span>
                                                </div>
                                            )}
                                        </div>
                                    }
                                    onClick={() => router.push(`/vds/${inst.id}`)}
                                    actions={
                                        <div className='flex items-center gap-2' onClick={(e) => e.stopPropagation()}>
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                onClick={() => handleView(inst)}
                                                title={t('admin.servers.actions.view')}
                                            >
                                                <Eye className='h-4 w-4' />
                                            </Button>
                                            {isUnassigned && (
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    className='text-primary hover:text-primary hover:bg-primary/10'
                                                    onClick={() =>
                                                        router.push(
                                                            `/admin/vm-instances/${inst.id}/edit?tab=details&assign=1`,
                                                        )
                                                    }
                                                    title={t('admin.vmInstances.assign_owner')}
                                                >
                                                    <UserPlus className='h-4 w-4' />
                                                </Button>
                                            )}
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                onClick={() => router.push(`/admin/vm-instances/${inst.id}/edit`)}
                                                title={t('common.edit')}
                                            >
                                                <Pencil className='h-4 w-4' />
                                            </Button>
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                className='text-destructive hover:text-destructive hover:bg-destructive/10'
                                                onClick={(e) => handleDeleteClick(e, inst.id)}
                                                title={t('common.delete')}
                                            >
                                                <Trash2 className='h-4 w-4' />
                                            </Button>
                                        </div>
                                    }
                                />
                            );
                        })}
                    </ResourceTable>

                    {pagination.totalPages > 1 && (
                        <div className='mt-8 flex items-center justify-center gap-2'>
                            <Button
                                variant='outline'
                                size='icon'
                                disabled={!pagination.hasPrev}
                                onClick={() => patchFilters({ page: page - 1 })}
                            >
                                <ChevronLeft className='h-4 w-4' />
                            </Button>
                            <span className='text-sm font-medium'>
                                {page} / {pagination.totalPages}
                            </span>
                            <Button
                                variant='outline'
                                size='icon'
                                disabled={!pagination.hasNext}
                                onClick={() => patchFilters({ page: page + 1 })}
                            >
                                <ChevronRight className='h-4 w-4' />
                            </Button>
                        </div>
                    )}
                </>
            )}

            <TipGrid>
                <TipCard title={t('admin.vmInstances.help.managing.title')} icon={Server}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.vmInstances.help.managing.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.vmInstances.help.resources.title')} icon={Layers}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.vmInstances.help.resources.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.vmInstances.help.tips.title')} icon={HelpCircle} className='md:col-span-2'>
                    <ul className='text-muted-foreground list-inside list-disc space-y-1 text-sm leading-relaxed'>
                        <li>{t('admin.vmInstances.help.tips.item1')}</li>
                        <li>{t('admin.vmInstances.help.tips.item2')}</li>
                        <li>{t('admin.vmInstances.help.tips.item3')}</li>
                    </ul>
                </TipCard>
            </TipGrid>

            <AlertDialog
                open={confirmDeleteId !== null}
                onOpenChange={() => {
                    if (!deleting) {
                        setConfirmDeleteId(null);
                        setIsHardDelete(false);
                    }
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t(
                                isHardDelete
                                    ? 'admin.vmInstances.hard_delete_title'
                                    : 'admin.vmInstances.delete_confirm_title',
                            )}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t(
                                isHardDelete
                                    ? 'admin.vmInstances.hard_delete_desc'
                                    : 'admin.vmInstances.delete_confirm_desc',
                            )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={deleting}>{t('common.cancel')}</AlertDialogCancel>
                        {!isHardDelete && (
                            <Button
                                type='button'
                                variant='outline'
                                onClick={() => setIsHardDelete(true)}
                                disabled={deleting}
                            >
                                {t('admin.vmInstances.hard_delete')}
                            </Button>
                        )}
                        <AlertDialogAction
                            onClick={isHardDelete ? handleHardDelete : handleConfirmDelete}
                            disabled={deleting}
                            className='bg-destructive text-destructive-foreground hover:bg-destructive/90'
                        >
                            {deleting ? (
                                <>
                                    <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                    {t('common.deleting')}
                                </>
                            ) : (
                                t(isHardDelete ? 'admin.vmInstances.hard_delete_confirm' : 'common.delete')
                            )}
                        </AlertDialogAction>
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
                    <DialogTitle>{t('admin.vmInstances.filters.select_user')}</DialogTitle>
                </DialogHeader>
                <div className='space-y-4'>
                    <Input
                        placeholder={t('common.search')}
                        value={ownerFilterSearch}
                        onChange={(e) => {
                            setOwnerFilterSearch(e.target.value);
                            fetchOwnerFilterUsers(e.target.value);
                        }}
                        className='mb-4'
                    />
                    <div className='max-h-100 space-y-2 overflow-y-auto'>
                        {ownerFilterLoading ? (
                            <div className='py-4 text-center'>
                                <Loader2 className='mx-auto h-6 w-6 animate-spin' />
                            </div>
                        ) : ownerFilterResults.length === 0 ? (
                            <p className='text-muted-foreground py-4 text-center'>{t('common.no_results')}</p>
                        ) : (
                            ownerFilterResults.map((user) => (
                                <button
                                    key={user.id}
                                    type='button'
                                    onClick={() => {
                                        patchFilters({
                                            filterOwner: user,
                                            ownerFilter: String(user.id),
                                            page: 1,
                                        });
                                        setIsOwnerFilterModalOpen(false);
                                    }}
                                    className='border-border/50 hover:border-primary hover:bg-primary/5 w-full rounded-xl border p-3 text-left'
                                >
                                    <div className='flex flex-col'>
                                        <span className='font-semibold'>{user.username}</span>
                                        <span className='text-muted-foreground text-xs'>
                                            <Sensitive>{user.email}</Sensitive>
                                        </span>
                                    </div>
                                </button>
                            ))
                        )}
                    </div>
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
                    <DialogTitle>{t('admin.vmInstances.filters.select_node')}</DialogTitle>
                </DialogHeader>
                <div className='space-y-4'>
                    <div className='max-h-100 space-y-2 overflow-y-auto'>
                        {loadingNodes ? (
                            <div className='py-4 text-center'>
                                <Loader2 className='mx-auto h-6 w-6 animate-spin' />
                            </div>
                        ) : nodesList.length === 0 ? (
                            <p className='text-muted-foreground py-4 text-center'>{t('common.no_results')}</p>
                        ) : (
                            nodesList.map((node) => (
                                <button
                                    key={node.id}
                                    type='button'
                                    onClick={() => {
                                        patchFilters({
                                            filterNode: node,
                                            nodeFilter: String(node.id),
                                            page: 1,
                                        });
                                        setIsNodeFilterModalOpen(false);
                                    }}
                                    className='border-border/50 hover:border-primary hover:bg-primary/5 w-full rounded-xl border p-3 text-left'
                                >
                                    <div className='flex flex-col'>
                                        <span className='font-semibold'>{node.name}</span>
                                        <span className='text-muted-foreground text-xs'>{node.pve_host}</span>
                                    </div>
                                </button>
                            ))
                        )}
                    </div>
                </div>
            </Dialog>

            <Sheet open={isViewDrawerOpen} onOpenChange={setIsViewDrawerOpen}>
                <SheetContent side='right' className='custom-scrollbar overflow-y-auto sm:max-w-2xl'>
                    {selectedInstance && (
                        <>
                            <SheetHeader>
                                <div className='flex items-center justify-between'>
                                    <div>
                                        <SheetTitle className='flex items-center gap-2'>
                                            <Server className='text-primary h-5 w-5' />
                                            {t('admin.vmInstances.details.title')}
                                        </SheetTitle>
                                        <SheetDescription>
                                            {t('admin.vmInstances.details.subtitle', {
                                                name: selectedInstance.hostname || `VM ${selectedInstance.vmid}`,
                                            })}
                                        </SheetDescription>
                                    </div>
                                    <Button
                                        variant='outline'
                                        size='sm'
                                        onClick={() => router.push(`/vds/${selectedInstance.id}`)}
                                        className='rounded-xl border-dashed'
                                    >
                                        <Eye className='mr-2 h-4 w-4' />
                                        {t('admin.vmInstances.details.view_client_area')}
                                    </Button>
                                </div>
                            </SheetHeader>

                            <div className='mt-8 space-y-6'>
                                <div className='grid grid-cols-1 gap-4'>
                                    <div className='bg-muted/30 border-border/50 rounded-xl border p-5'>
                                        <h4 className='text-primary mb-4 text-xs font-semibold'>
                                            {t('admin.vmInstances.details.basic_info')}
                                        </h4>
                                        <div className='space-y-4'>
                                            <DetailItem
                                                label={t('admin.vmInstances.details.labels.vmid')}
                                                value={String(selectedInstance.vmid)}
                                                isMono
                                            />
                                            <DetailItem
                                                label={t('admin.vmInstances.details.labels.hostname')}
                                                value={
                                                    selectedInstance.hostname || t('admin.vmInstances.details.not_set')
                                                }
                                            />
                                            <DetailItem
                                                label={t('admin.vmInstances.details.labels.ip_address')}
                                                value={
                                                    selectedInstance.ip_pool_address ||
                                                    selectedInstance.ip_address ||
                                                    t('admin.vmInstances.details.not_assigned')
                                                }
                                                isMono
                                            />
                                            <DetailItem
                                                label={t('admin.vmInstances.details.labels.status')}
                                                value={
                                                    <span
                                                        className={cn(
                                                            'inline-flex items-center gap-2 rounded-full border px-3 py-1 text-sm font-medium',
                                                            vmStatusStyles[selectedInstance.status] ??
                                                                vmStatusStyles.unknown,
                                                        )}
                                                    >
                                                        <span
                                                            className={cn(
                                                                'h-2 w-2 shrink-0 rounded-full',
                                                                statusDotStyles[selectedInstance.status] ??
                                                                    'bg-muted-foreground',
                                                            )}
                                                        />
                                                        {selectedInstance.status}
                                                    </span>
                                                }
                                            />
                                            <DetailItem
                                                label={t('admin.vmInstances.details.labels.created')}
                                                value={
                                                    selectedInstance.created_at
                                                        ? new Date(selectedInstance.created_at).toLocaleString()
                                                        : 'N/A'
                                                }
                                            />
                                        </div>
                                    </div>

                                    <div className='bg-muted/30 border-border/50 rounded-xl border p-5'>
                                        <h4 className='text-primary mb-4 text-xs font-semibold'>
                                            {t('admin.vmInstances.details.ownership_node')}
                                        </h4>
                                        <div className='space-y-4'>
                                            <DetailItem
                                                label={t('admin.vmInstances.details.labels.owner')}
                                                value={
                                                    selectedInstance.user_username || t('admin.vmInstances.unassigned')
                                                }
                                            />
                                            {selectedInstance.user_email && (
                                                <DetailItem
                                                    label={t('admin.vmInstances.details.labels.owner_email')}
                                                    value={selectedInstance.user_email}
                                                    isMono
                                                />
                                            )}
                                            <DetailItem
                                                label={t('admin.vmInstances.details.labels.node')}
                                                value={
                                                    selectedInstance.node_name || t('admin.vmInstances.details.unknown')
                                                }
                                            />
                                            {selectedInstance.plan_name && (
                                                <DetailItem
                                                    label={t('admin.vmInstances.details.labels.plan')}
                                                    value={selectedInstance.plan_name}
                                                />
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </>
                    )}
                </SheetContent>
            </Sheet>
        </div>
    );
}

function DetailItem({ label, value, isMono = false }: { label: string; value: React.ReactNode; isMono?: boolean }) {
    return (
        <div className='flex items-start justify-between gap-4'>
            <span className='text-muted-foreground shrink-0 text-sm font-medium'>{label}</span>
            <span className={cn('text-foreground text-right text-sm break-all', isMono && 'font-mono')}>{value}</span>
        </div>
    );
}
