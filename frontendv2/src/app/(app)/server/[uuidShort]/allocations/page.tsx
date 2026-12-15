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

import { activateOnKey } from '@/lib/a11y';
import { useState, useEffect, useCallback } from 'react';
import { useParams, usePathname } from 'next/navigation';
import axios from 'axios';
import { toast } from 'sonner';
import {
    Network,
    Trash2,
    Star,
    Plus,
    Search,
    MoreVertical,
    Copy,
    RefreshCw,
    AlertTriangle,
    Loader2,
    Check,
    Globe,
} from 'lucide-react';

import { BlockedState } from '@/components/featherui/BlockedState';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { PageLoading } from '@/components/featherui/PageLoading';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Badge } from '@/components/ui/badge';

import { useServerPermissions } from '@/hooks/useServerPermissions';
import { useIpMask } from '@/hooks/useIpMask';
import { IpVisibilityButton } from '@/components/common/IpVisibilityButton';
import { AllocationNote } from '@/components/server/AllocationNote';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { Server, AllocationItem, AllocationsResponse, AvailableAllocationsResponse } from '@/types/server';
import { copyToClipboard, cn, isEnabled } from '@/lib/utils';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { Sensitive } from '@/components/common/Sensitive';
import { maskEndpoint } from '@/lib/ip-mask';

export default function ServerAllocationsPage() {
    const { t } = useTranslation();
    const { settings, loading: settingsLoading } = useSettings();
    const params = useParams();
    const pathname = usePathname();
    const uuidShort = params.uuidShort as string;

    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const canRead = hasPermission('allocation.read');
    const canCreate = hasPermission('allocation.create');
    const canUpdate = hasPermission('allocation.update');
    const canDelete = hasPermission('allocation.delete');

    const [server, setServer] = useState<Server | null>(null);
    const [allocations, setAllocations] = useState<AllocationItem[]>([]);
    const [loading, setLoading] = useState(true);
    const [searchQuery, setSearchQuery] = useState('');
    const [isAutoAllocating, setIsAutoAllocating] = useState(false);

    const { fetchWidgets, getWidgets } = usePluginWidgets('server-allocations');
    const ipMask = useIpMask();

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const [deleteDialogOpen, setDeleteDialogOpen] = useState(false);
    const [selectedAllocation, setSelectedAllocation] = useState<AllocationItem | null>(null);
    const [isDeleting, setIsDeleting] = useState(false);

    const [primaryDialogOpen, setPrimaryDialogOpen] = useState(false);
    const [isSettingPrimary, setIsSettingPrimary] = useState(false);

    const [assignDialogOpen, setAssignDialogOpen] = useState(false);
    const [availableAllocations, setAvailableAllocations] = useState<AllocationItem[]>([]);
    const [isLoadingAvailable, setIsLoadingAvailable] = useState(false);
    const [selectedAssignId, setSelectedAssignId] = useState<number | null>(null);
    const [isAssigning, setIsAssigning] = useState(false);

    const [loadError, setLoadError] = useState<string | null>(null);

    const fetchAllocations = useCallback(async () => {
        if (!uuidShort) return;

        try {
            setLoading(true);
            const { data } = await axios.get<AllocationsResponse>(`/api/user/servers/${uuidShort}/allocations`);

            setLoadError(null);
            if (data.success) {
                setServer(data.data.server as unknown as Server);
                setAllocations(data.data.allocations);
            } else {
                toast.error(t('serverAllocations.failedToFetch'));
            }
        } catch (error) {
            console.error('Error fetching allocations:', error);
            setLoadError(getApiErrorMessage(error, t, 'serverAllocations.failedToFetch'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, t]);

    useEffect(() => {
        if (!permissionsLoading) {
            if (canRead) {
                fetchAllocations();
            } else {
                setLoading(false);
            }
        }
    }, [canRead, permissionsLoading, fetchAllocations]);

    const fetchAvailableAllocations = async () => {
        try {
            setIsLoadingAvailable(true);
            const { data } = await axios.get<AvailableAllocationsResponse>(
                `/api/user/servers/${uuidShort}/allocations/available`,
            );

            if (data.success) {
                const items = data.data.allocations ? data.data.allocations : Array.isArray(data.data) ? data.data : [];

                setAvailableAllocations((items as AllocationItem[]) || []);
            } else {
                console.warn('Failed to fetch available allocations');
                setAvailableAllocations([]);
            }
        } catch (error) {
            console.error('Error fetching available allocations:', error);
            setAvailableAllocations([]);
        } finally {
            setIsLoadingAvailable(false);
        }
    };

    const handleOpenAssign = () => {
        setAssignDialogOpen(true);
        fetchAvailableAllocations();
    };

    const handleAutoAllocate = async () => {
        try {
            setIsAutoAllocating(true);
            const { data } = await axios.post(`/api/user/servers/${uuidShort}/allocations/auto`);

            if (data.success) {
                toast.success(t('serverAllocations.autoAllocationCompleted'));
                fetchAllocations();
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverAllocations.failedToAutoAllocate'));
            }
        } catch (error) {
            console.error('Error auto-allocating:', error);
            toast.error(getApiErrorMessage(error, t, 'serverAllocations.failedToAutoAllocate'));
        } finally {
            setIsAutoAllocating(false);
        }
    };

    const handleAssignAllocation = async () => {
        if (!selectedAssignId && !isAutoAllocating) return;

        try {
            setIsAssigning(true);
            const { data } = await axios.post(`/api/user/servers/${uuidShort}/allocations/auto`, {
                allocation_id: selectedAssignId,
            });

            if (data.success) {
                toast.success(t('serverAllocations.allocationCreated'));
                fetchAllocations();
                setAssignDialogOpen(false);
                setSelectedAssignId(null);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverAllocations.failedToCreate'));
            }
        } catch (error) {
            console.error('Error assigning allocation:', error);
            toast.error(getApiErrorMessage(error, t, 'serverAllocations.failedToCreate'));
        } finally {
            setIsAssigning(false);
        }
    };

    const handleDelete = async () => {
        if (!selectedAllocation) return;

        try {
            setIsDeleting(true);
            const { data } = await axios.delete(`/api/user/servers/${uuidShort}/allocations/${selectedAllocation.id}`);

            if (data.success) {
                toast.success(t('serverAllocations.allocationDeleted'));
                setAllocations((prev) => prev.filter((a) => a.id !== selectedAllocation.id));
                setDeleteDialogOpen(false);
                setSelectedAllocation(null);
                if (server) {
                    setServer({ ...server, current_allocations: Math.max(0, (server.current_allocations || 1) - 1) });
                }
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverAllocations.failedToDelete'));
            }
        } catch (error) {
            console.error('Error deleting allocation:', error);
            toast.error(getApiErrorMessage(error, t, 'serverAllocations.failedToDelete'));
        } finally {
            setIsDeleting(false);
        }
    };

    const handleSetPrimary = async () => {
        if (!selectedAllocation) return;

        try {
            setIsSettingPrimary(true);
            const { data } = await axios.post(
                `/api/user/servers/${uuidShort}/allocations/${selectedAllocation.id}/primary`,
            );

            if (data.success) {
                toast.success(t('serverAllocations.primaryUpdated'));
                setAllocations((prev) =>
                    prev.map((a) => ({
                        ...a,
                        is_primary: a.id === selectedAllocation.id,
                    })),
                );
                if (server) {
                    setServer({ ...server, primary_allocation_id: selectedAllocation.id });
                }
                setPrimaryDialogOpen(false);
                setSelectedAllocation(null);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'serverAllocations.failedToSetPrimary'));
            }
        } catch (error) {
            console.error('Error setting primary allocation:', error);
            toast.error(getApiErrorMessage(error, t, 'serverAllocations.failedToSetPrimary'));
        } finally {
            setIsSettingPrimary(false);
        }
    };

    const handleCopy = (text: string) => {
        copyToClipboard(text, t);
        toast.success(t('common.copiedToClipboard'));
    };

    const filteredAllocations = allocations.filter((alloc) => {
        const searchLower = searchQuery.toLowerCase();
        return (
            alloc.ip.toLowerCase().includes(searchLower) ||
            alloc.port.toString().includes(searchLower) ||
            alloc.ip_alias?.toLowerCase().includes(searchLower) ||
            alloc.notes?.toLowerCase().includes(searchLower) ||
            alloc.server_notes?.toLowerCase().includes(searchLower)
        );
    });

    if (permissionsLoading) {
        return <PageLoading />;
    }

    if (!canRead) {
        return (
            <BlockedState
                icon={Network}
                title={t('serverAllocations.noAllocationPermission')}
                description={t('common.contactAdmin')}
            />
        );
    }

    const limitReached =
        server && server.allocation_limit !== 0 && (server.current_allocations || 0) >= server.allocation_limit;
    const showHeaderCreateActions = canCreate && allocations.length > 0;

    return (
        <div key={pathname} className='space-y-6 pb-12'>
            <ServerPageHeader
                title={t('serverAllocations.title')}
                description={
                    <div className='flex flex-wrap items-center gap-x-3 gap-y-2'>
                        <span>{t('serverAllocations.description')}</span>
                        {server && (
                            <span className='text-muted-foreground border-border inline-flex h-6 items-center rounded-md border px-2 text-xs font-medium whitespace-nowrap tabular-nums'>
                                {server.current_allocations || allocations.length} /{' '}
                                {server.allocation_limit === 0 ? '∞' : server.allocation_limit}
                            </span>
                        )}
                    </div>
                }
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto sm:flex-nowrap sm:items-center sm:gap-3'>
                        {showHeaderCreateActions && isEnabled(settings?.server_allow_allocation_select) && (
                            <Button
                                variant='glass'
                                size='default'
                                onClick={handleOpenAssign}
                                disabled={limitReached || isAutoAllocating || loading || settingsLoading}
                                className='order-1 min-w-0 flex-1 sm:order-2 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverAllocations.assignAllocation')}
                            </Button>
                        )}
                        {showHeaderCreateActions && (
                            <Button
                                size='default'
                                onClick={handleAutoAllocate}
                                disabled={limitReached || isAutoAllocating || loading}
                                className='order-1 min-w-0 flex-1 transition-all active:scale-95 sm:order-2 sm:flex-none'
                            >
                                {isAutoAllocating ? (
                                    <Loader2 className='mr-2 h-5 w-5 animate-spin' />
                                ) : (
                                    <RefreshCw className='mr-2 h-4 w-4' />
                                )}
                                {t('serverAllocations.autoAllocate')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={() => fetchAllocations()}
                            disabled={loading}
                            className='order-2 sm:order-1'
                            aria-label={t('serverAllocations.refresh')}
                        >
                            <RefreshCw className={cn('h-4 w-4 sm:mr-2', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('serverAllocations.refresh')}</span>
                        </Button>
                    </div>
                }
            />

            <WidgetRenderer widgets={getWidgets('server-allocations', 'allocation-header')} />

            {limitReached && (
                <div className='fp-surface-inset rounded-lg border px-3.5 py-3 text-sm'>
                    <div className='flex items-start gap-3'>
                        <div className='mt-0.5 shrink-0'>
                            <AlertTriangle className='h-4 w-4 text-amber-500' />
                        </div>
                        <div className='space-y-1'>
                            <h3 className='text-foreground font-medium'>{t('serverAllocations.limitReached')}</h3>
                            <p className='text-muted-foreground'>
                                {t('serverAllocations.allocationStatusDescription', {
                                    current: String(server?.current_allocations ?? allocations.length),
                                    limit: String(server?.allocation_limit),
                                })}
                            </p>
                        </div>
                    </div>
                </div>
            )}

            <div className='space-y-6'>
                <div className='flex items-center gap-4'>
                    <div className='group relative w-full min-w-0 flex-1'>
                        <Search className='text-muted-foreground group-focus-within:text-primary absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors' />
                        <Input
                            placeholder={t('serverAllocations.searchAllocations')}
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                            variant='surface'
                            className='pl-9'
                        />
                    </div>
                </div>

                {permissionsLoading || loading ? (
                    <div className='grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3'>
                        {[1, 2, 3, 4, 5, 6].map((i) => (
                            <div key={i} className='bg-card/20 h-40 animate-pulse rounded-lg' />
                        ))}
                    </div>
                ) : loadError && allocations.length === 0 ? (
                    <ErrorState message={loadError} onRetry={() => fetchAllocations()} />
                ) : allocations.length === 0 ? (
                    <EmptyState
                        title={t('serverAllocations.noAllocationsFound')}
                        description={t('serverAllocations.noAllocationsDescription')}
                        icon={Network}
                        action={
                            canCreate && !limitReached ? (
                                <Button size='default' onClick={handleAutoAllocate}>
                                    {t('serverAllocations.createFirstAllocation')}
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className='fp-surface divide-border/60 divide-y overflow-hidden rounded-lg border'>
                        {filteredAllocations.map((allocation) => (
                            <div key={allocation.id} className={cn('flex items-start gap-3 px-4 py-3 sm:items-center')}>
                                <span
                                    className={cn(
                                        'fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border',
                                        allocation.is_primary ? 'text-foreground' : 'text-muted-foreground',
                                    )}
                                >
                                    <Globe className='h-4 w-4' />
                                </span>
                                <div className='min-w-0 flex-1 space-y-1'>
                                    <div className='flex min-w-0 flex-wrap items-center gap-2'>
                                        <span className='truncate font-mono text-sm font-semibold'>
                                            {ipMask.endpoint(allocation.ip_alias || allocation.ip, allocation.port)}
                                        </span>
                                        {allocation.is_primary && (
                                            <Badge variant='outline' className='h-5 px-1.5'>
                                                {t('serverAllocations.primary')}
                                            </Badge>
                                        )}
                                    </div>
                                    <div className='text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-xs'>
                                        <span className='inline-flex items-center gap-1'>
                                            {t('ui.server.allocations.iP')}
                                            <span className='text-foreground/80 font-mono'>
                                                <Sensitive>{allocation.ip}</Sensitive>
                                            </span>
                                            <IpVisibilityButton className='-my-1' />
                                        </span>
                                        <span>
                                            {t('ui.server.allocations.port')}{' '}
                                            <span className='text-foreground/80 font-mono'>{allocation.port}</span>
                                        </span>
                                        {allocation.notes && (
                                            <span
                                                className='truncate italic'
                                                title={t('serverAllocations.notes.adminNote')}
                                            >
                                                &quot;{allocation.notes}&quot;
                                            </span>
                                        )}
                                    </div>
                                    <AllocationNote
                                        uuidShort={uuidShort}
                                        allocationId={allocation.id}
                                        note={allocation.server_notes}
                                        canEdit={canUpdate}
                                        onSaved={(note) =>
                                            setAllocations((prev) =>
                                                prev.map((a) =>
                                                    a.id === allocation.id ? { ...a, server_notes: note } : a,
                                                ),
                                            )
                                        }
                                    />
                                </div>
                                <div className='flex shrink-0 items-center gap-1'>
                                    <button
                                        type='button'
                                        onClick={() => handleCopy(`${allocation.ip}:${allocation.port}`)}
                                        title={t('common.copy')}
                                        aria-label={t('common.copy')}
                                        className='text-muted-foreground hover:text-foreground hover:bg-muted flex h-8 w-8 items-center justify-center rounded-md transition-colors'
                                    >
                                        <Copy className='h-4 w-4' />
                                    </button>
                                    {!allocation.is_primary && (canUpdate || canDelete) && (
                                        <DropdownMenu>
                                            <DropdownMenuTrigger className='text-muted-foreground hover:text-foreground hover:bg-muted flex h-8 w-8 items-center justify-center rounded-md transition-colors outline-none'>
                                                <MoreVertical className='h-4 w-4' />
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align='end' className='w-56 rounded-lg p-1'>
                                                {canUpdate && (
                                                    <DropdownMenuItem
                                                        onClick={() => {
                                                            setSelectedAllocation(allocation);
                                                            setPrimaryDialogOpen(true);
                                                        }}
                                                        className='flex cursor-pointer items-center gap-3 rounded-lg p-3'
                                                    >
                                                        <Star className='h-4 w-4 text-amber-400' />
                                                        <span className='font-semibold'>
                                                            {t('serverAllocations.setPrimary')}
                                                        </span>
                                                    </DropdownMenuItem>
                                                )}

                                                {canDelete && (
                                                    <>
                                                        {canUpdate && (
                                                            <DropdownMenuSeparator className='bg-border/40 my-1' />
                                                        )}
                                                        <DropdownMenuItem
                                                            onClick={() => {
                                                                setSelectedAllocation(allocation);
                                                                setDeleteDialogOpen(true);
                                                            }}
                                                            className='flex cursor-pointer items-center gap-3 rounded-lg p-3 text-red-500 focus:bg-red-500/10 focus:text-red-500'
                                                        >
                                                            <Trash2 className='h-4 w-4' />
                                                            <span className='font-semibold'>{t('common.delete')}</span>
                                                        </DropdownMenuItem>
                                                    </>
                                                )}
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                )}

                <WidgetRenderer widgets={getWidgets('server-allocations', 'allocation-bottom')} />

                <Dialog open={deleteDialogOpen} onOpenChange={setDeleteDialogOpen}>
                    <DialogContent className='max-w-md overflow-hidden p-0'>
                        <div className='space-y-6 p-6'>
                            <DialogHeader>
                                <div className='flex items-center gap-4'>
                                    <div className='fp-surface-inset flex h-10 w-10 items-center justify-center rounded-lg border'>
                                        <Trash2 className='h-5 w-5 text-red-500' />
                                    </div>
                                    <div className='space-y-0.5'>
                                        <DialogTitle>{t('serverAllocations.confirmDeleteTitle')}</DialogTitle>
                                        <DialogDescription>
                                            {t('serverAllocations.confirmDeleteDescription')}
                                        </DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>

                            <div className='rounded-lg border border-red-500/20 bg-red-500/5 p-4'>
                                <div className='flex items-center justify-between font-mono text-sm'>
                                    <span>
                                        <Sensitive>
                                            {maskEndpoint(selectedAllocation?.ip, selectedAllocation?.port, false)}
                                        </Sensitive>
                                    </span>
                                </div>
                            </div>

                            <DialogFooter>
                                <Button variant='ghost' onClick={() => setDeleteDialogOpen(false)} className='flex-1'>
                                    {t('common.cancel')}
                                </Button>
                                <Button
                                    variant='destructive'
                                    onClick={handleDelete}
                                    disabled={isDeleting}
                                    className='flex-1'
                                >
                                    {isDeleting && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                                    {t('serverAllocations.confirmDelete')}
                                </Button>
                            </DialogFooter>
                        </div>
                    </DialogContent>
                </Dialog>

                <Dialog open={primaryDialogOpen} onOpenChange={setPrimaryDialogOpen}>
                    <DialogContent className='max-w-md overflow-hidden p-0'>
                        <div className='space-y-6 p-6'>
                            <DialogHeader>
                                <div className='flex items-center gap-4'>
                                    <div className='fp-surface-inset flex h-10 w-10 items-center justify-center rounded-lg border'>
                                        <Star className='h-5 w-5 fill-amber-500 text-amber-600 dark:text-amber-400' />
                                    </div>
                                    <div className='space-y-0.5'>
                                        <DialogTitle>{t('serverAllocations.confirmSetPrimaryTitle')}</DialogTitle>
                                        <DialogDescription>
                                            {t('serverAllocations.confirmSetPrimaryDescription')}
                                        </DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>

                            <div className='fp-surface-inset flex items-center justify-between rounded-lg border p-4'>
                                <span className='font-mono text-sm font-semibold'>
                                    <Sensitive>
                                        {maskEndpoint(selectedAllocation?.ip, selectedAllocation?.port, false)}
                                    </Sensitive>
                                </span>
                                <Badge variant='outline'>{t('ui.server.allocations.newPrimary')}</Badge>
                            </div>

                            <DialogFooter>
                                <Button variant='ghost' onClick={() => setPrimaryDialogOpen(false)} className='flex-1'>
                                    {t('common.cancel')}
                                </Button>
                                <Button onClick={handleSetPrimary} disabled={isSettingPrimary} className='flex-1'>
                                    {isSettingPrimary && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                                    {t('serverAllocations.confirmSetPrimary')}
                                </Button>
                            </DialogFooter>
                        </div>
                    </DialogContent>
                </Dialog>

                <Dialog open={assignDialogOpen} onOpenChange={setAssignDialogOpen}>
                    <DialogContent className='max-w-lg overflow-hidden p-0'>
                        <div className='space-y-6 p-6'>
                            <DialogHeader>
                                <div className='flex items-center gap-4'>
                                    <div className='fp-icon-tile flex h-9 w-9 items-center justify-center rounded-lg'>
                                        <Plus className='h-4 w-4' />
                                    </div>
                                    <div className='space-y-0.5'>
                                        <DialogTitle>{t('serverAllocations.assignAllocation')}</DialogTitle>
                                        <DialogDescription>
                                            {t('serverAllocations.selectAllocationDescription')}
                                        </DialogDescription>
                                    </div>
                                </div>
                            </DialogHeader>

                            <div className='custom-scrollbar max-h-[50vh] space-y-2 overflow-y-auto pr-2'>
                                {isLoadingAvailable ? (
                                    <div className='flex justify-center py-12'>
                                        <Loader2 className='text-primary h-8 w-8 animate-spin opacity-50' />
                                    </div>
                                ) : availableAllocations.length === 0 ? (
                                    <div className='border-border/60 flex flex-col items-center justify-center rounded-lg border-2 border-dashed py-12 text-center'>
                                        <p className='text-muted-foreground font-medium'>
                                            {t('serverAllocations.noAvailableAllocations')}
                                        </p>
                                    </div>
                                ) : (
                                    availableAllocations.map((item) => (
                                        <div
                                            role='button'
                                            tabIndex={0}
                                            onKeyDown={activateOnKey}
                                            key={item.id}
                                            className={cn(
                                                'flex cursor-pointer items-center justify-between rounded-lg border px-4 py-3 transition-colors',
                                                selectedAssignId === item.id
                                                    ? 'border-primary bg-primary/[0.04]'
                                                    : 'border-border hover:bg-muted/40',
                                            )}
                                            onClick={() => setSelectedAssignId(item.id)}
                                        >
                                            <div className='flex items-center gap-4'>
                                                <div
                                                    className={cn(
                                                        'fp-icon-tile flex h-9 w-9 items-center justify-center rounded-lg border',
                                                    )}
                                                >
                                                    <Network className='text-muted-foreground h-4 w-4' />
                                                </div>
                                                <div className='flex flex-col'>
                                                    <span className='font-mono text-sm font-semibold tracking-tight'>
                                                        <Sensitive>{maskEndpoint(item.ip, item.port, false)}</Sensitive>
                                                    </span>
                                                    <span className='text-muted-foreground text-xs font-medium'>
                                                        {item.ip_alias
                                                            ? ipMask.ipLike(item.ip_alias)
                                                            : t('ui.server.allocations.noAlias')}
                                                    </span>
                                                </div>
                                            </div>
                                            {selectedAssignId === item.id && (
                                                <div className='bg-primary text-primary-foreground flex h-5 w-5 items-center justify-center rounded-full'>
                                                    <Check className='h-3.5 w-3.5' />
                                                </div>
                                            )}
                                        </div>
                                    ))
                                )}
                            </div>

                            <DialogFooter>
                                <Button variant='ghost' onClick={() => setAssignDialogOpen(false)} className='flex-1'>
                                    {t('common.cancel')}
                                </Button>
                                <Button
                                    onClick={handleAssignAllocation}
                                    disabled={isAssigning || !selectedAssignId}
                                    className='flex-1'
                                >
                                    {isAssigning && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                                    {t('serverAllocations.assignAllocation')}
                                </Button>
                            </DialogFooter>
                        </div>
                    </DialogContent>
                </Dialog>
            </div>
        </div>
    );
}
