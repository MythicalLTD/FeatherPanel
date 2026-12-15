/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studio
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

'use client';

import { PageHeader } from '@/components/featherui/PageHeader';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { useState, useEffect, useCallback } from 'react';
import {
    RefreshCw,
    LayoutGrid,
    List,
    Server,
    ChevronLeft,
    ChevronRight,
    MonitorCog,
    Search,
    Loader2,
} from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useVmsState } from '@/hooks/useVmsState';
import { vmsApi, VmInstance, VmPagination } from '@/lib/vms-api';
import { VmCard } from '@/components/vms/VmCard';
import { cn } from '@/lib/utils';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { Input } from '@/components/featherui/Input';
import { Button } from '@/components/ui/button';
import { filterChipClass } from '@/components/ui/filter-chip';
import { getApiErrorMessage } from '@/lib/api-errors';

interface SortOption {
    id: 'name' | 'status' | 'created' | 'updated';
    name: string;
}

export default function VmsPage() {
    const { t } = useTranslation();
    const { selectedLayout, selectedSort, showOnlyRunning, setSelectedLayout, setSelectedSort, setShowOnlyRunning } =
        useVmsState();

    const [vms, setVms] = useState<VmInstance[]>([]);
    const [searchQuery, setSearchQuery] = useState('');
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [pagination, setPagination] = useState<VmPagination>({
        current_page: 1,
        per_page: 25,
        total_records: 0,
        total_pages: 1,
        has_next: false,
        has_prev: false,
    });

    const sortOptions: SortOption[] = [
        { id: 'name', name: t('servers.sort.name') },
        { id: 'status', name: t('servers.sort.status') },
        { id: 'created', name: t('vms.sort.dateCreated') },
        { id: 'updated', name: t('vms.sort.lastUpdated') },
    ];

    const fetchVms = useCallback(
        async (page = 1) => {
            try {
                setLoading(true);
                setError(null);

                const response = await vmsApi.getVms(page, pagination.per_page, searchQuery);

                if (response.data) {
                    let vmList = response.data.instances;

                    if (selectedSort === 'name') {
                        vmList = vmList.sort((a, b) => a.hostname.localeCompare(b.hostname));
                    } else if (selectedSort === 'status') {
                        vmList = vmList.sort((a, b) => (b.status || '').localeCompare(a.status || ''));
                    } else if (selectedSort === 'created') {
                        vmList = vmList.sort(
                            (a, b) => new Date(b.created_at || 0).getTime() - new Date(a.created_at || 0).getTime(),
                        );
                    } else if (selectedSort === 'updated') {
                        vmList = vmList.sort(
                            (a, b) => new Date(b.updated_at || 0).getTime() - new Date(a.updated_at || 0).getTime(),
                        );
                    }

                    setVms(vmList);
                    setPagination(response.data.pagination);
                }
            } catch (err) {
                console.error('Failed to fetch VMs:', err);
                setError(getApiErrorMessage(err, t, 'vms.errorLoading'));
            } finally {
                setLoading(false);
            }
        },
        [searchQuery, selectedSort, pagination.per_page, t],
    );

    useEffect(() => {
        fetchVms(1);
    }, [searchQuery, selectedSort, fetchVms]);

    const selectedSortOption = sortOptions.find((o) => o.id === selectedSort) || sortOptions[0];

    // Filter by status client-side
    const filteredVms = showOnlyRunning ? vms.filter((vm) => vm.status === 'running') : vms;

    // Compute from/to locally since the backend doesn't return them
    const paginationFrom = pagination.total_records === 0 ? 0 : (pagination.current_page - 1) * pagination.per_page + 1;
    const paginationTo = Math.min(pagination.current_page * pagination.per_page, pagination.total_records);

    return (
        <div className='space-y-6 pb-12'>
            <PageHeader title={t('vms.title')} description={t('vms.description')} icon={MonitorCog} />

            <div className='flex flex-col gap-2 sm:flex-row sm:items-center'>
                <div className='relative min-w-0 flex-1'>
                    <Search
                        className='text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2'
                        aria-hidden
                    />
                    <Input
                        type='text'
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        placeholder={t('vms.searchPlaceholder')}
                        aria-label={t('vms.searchPlaceholder')}
                        className='pl-9'
                    />
                </div>
                <div className='flex flex-wrap items-center gap-2'>
                    <HeadlessSelect
                        value={selectedSortOption.id}
                        onChange={(v) => setSelectedSort(String(v) as typeof selectedSort)}
                        options={sortOptions.map((o) => ({ id: o.id, name: o.name }))}
                        className='w-40'
                    />
                    <button
                        type='button'
                        aria-pressed={showOnlyRunning}
                        onClick={() => setShowOnlyRunning(!showOnlyRunning)}
                        className={filterChipClass(showOnlyRunning, 'h-9 px-3')}
                    >
                        {t('vms.runningOnly')}
                    </button>
                    <div className='fp-surface-field flex h-9 items-center rounded-md border p-0.5'>
                        <button
                            type='button'
                            aria-pressed={selectedLayout === 'grid'}
                            onClick={() => setSelectedLayout('grid')}
                            className={cn(
                                'flex h-full w-8 items-center justify-center rounded-[5px] transition-colors',
                                selectedLayout === 'grid'
                                    ? 'bg-foreground/[0.08] text-foreground'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                            title={t('servers.layout.grid')}
                            aria-label={t('servers.layout.grid')}
                        >
                            <LayoutGrid className='h-4 w-4' />
                        </button>
                        <button
                            type='button'
                            aria-pressed={selectedLayout === 'list'}
                            onClick={() => setSelectedLayout('list')}
                            className={cn(
                                'flex h-full w-8 items-center justify-center rounded-[5px] transition-colors',
                                selectedLayout === 'list'
                                    ? 'bg-foreground/[0.08] text-foreground'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                            title={t('servers.layout.list')}
                            aria-label={t('servers.layout.list')}
                        >
                            <List className='h-4 w-4' />
                        </button>
                    </div>
                    <Button
                        variant='outline'
                        size='icon'
                        className='h-9 w-9'
                        onClick={() => fetchVms(pagination.current_page)}
                        disabled={loading}
                        title={t('vms.refresh')}
                        aria-label={t('vms.refresh')}
                    >
                        <RefreshCw className={cn('h-4 w-4', loading && 'animate-spin')} />
                    </Button>
                </div>
            </div>

            {/* Loading */}
            {loading && (
                <div className='flex flex-col items-center justify-center gap-3 py-24' role='status' aria-busy='true'>
                    <Loader2 className='text-muted-foreground h-5 w-5 animate-spin' aria-hidden />
                    <p className='text-muted-foreground text-sm'>{t('vms.loading')}</p>
                </div>
            )}

            {/* Error */}
            {error && !loading && (
                <ErrorState
                    title={t('vms.errorTitle')}
                    message={error}
                    onRetry={() => fetchVms(1)}
                    retryLabel={t('vms.retry')}
                />
            )}

            {/* Content */}
            {!loading && !error && (
                <>
                    {filteredVms.length === 0 ? (
                        <EmptyState
                            icon={Server}
                            title={searchQuery ? t('vms.noVmsFound') : t('vms.noVms')}
                            description={searchQuery ? t('vms.adjustFilters') : t('vms.getStarted')}
                        />
                    ) : (
                        <div className='space-y-4'>
                            {/* Count + pagination header */}
                            <div className='flex items-center justify-between gap-2'>
                                <p className='text-muted-foreground text-sm'>
                                    {t('vms.pagination.showing', {
                                        from: String(paginationFrom),
                                        to: String(paginationTo),
                                        total: String(pagination.total_records),
                                    })}
                                </p>

                                {pagination.total_pages > 1 && (
                                    <div className='flex items-center gap-1'>
                                        <button
                                            onClick={() => fetchVms(Math.max(1, pagination.current_page - 1))}
                                            disabled={!pagination.has_prev || loading}
                                            className='bg-background border-border hover:bg-muted rounded-lg border p-1.5 disabled:opacity-40'
                                        >
                                            <ChevronLeft className='h-4 w-4' />
                                        </button>
                                        <span className='text-muted-foreground min-w-16 text-center text-sm'>
                                            {pagination.current_page} / {pagination.total_pages}
                                        </span>
                                        <button
                                            onClick={() =>
                                                fetchVms(Math.min(pagination.total_pages, pagination.current_page + 1))
                                            }
                                            disabled={!pagination.has_next || loading}
                                            className='bg-background border-border hover:bg-muted rounded-lg border p-1.5 disabled:opacity-40'
                                        >
                                            <ChevronRight className='h-4 w-4' />
                                        </button>
                                    </div>
                                )}
                            </div>

                            {/* Cards */}
                            {selectedLayout === 'grid' ? (
                                <div className='grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3'>
                                    {filteredVms.map((vm) => (
                                        <VmCard key={vm.id} vm={vm} layout='grid' />
                                    ))}
                                </div>
                            ) : (
                                <div className='space-y-2'>
                                    {filteredVms.map((vm) => (
                                        <VmCard key={vm.id} vm={vm} layout='list' />
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
