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

import { AdminListToolbar } from '@/components/admin/AdminListToolbar';
import { TipCard, TipGrid } from '@/components/featherui/TipCard';
import { useState, useEffect } from 'react';
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import { Select } from '@/components/ui/select-native';
import { Label } from '@/components/ui/label';
import { WebHostingAlphaNotice } from '@/components/admin/WebHostingAlphaNotice';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { toast } from 'sonner';
import { cn } from '@/lib/utils';
import {
    Globe,
    Plus,
    Pencil,
    Trash2,
    Server,
    ChevronLeft,
    ChevronRight,
    MapPin,
    Flag,
    Rocket,
    Gamepad2,
    MonitorDot,
    LayoutTemplate,
    Lock,
    Info,
} from 'lucide-react';
import NextImage from 'next/image';
import { useFormBaseline } from '@/hooks/useFormBaseline';
import { useDiscardConfirm } from '@/hooks/useUnsavedChangesGuard';
import { ListPagination } from '@/components/featherui/ListPagination';
import { formatApiDate } from '@/lib/dateUtils';

export type LocationType = 'game' | 'vps' | 'web';

interface Location {
    id: number;
    name: string;
    description?: string;
    flag_code?: string | null;
    latitude?: number | string | null;
    longitude?: number | string | null;
    type: LocationType;
    created_at: string;
    updated_at: string;
}

interface Pagination {
    page: number;
    pageSize: number;
    total: number;
    totalPages: number;
    hasNext: boolean;
    hasPrev: boolean;
}

/** Set to false to allow selecting Web hosting (FeatherQuilld). */
const NO_WEBHOSTING = false;

const LOCATIONS_LIST_FILTERS_KEY = 'featherpanel_admin_locations_filters_v1';
const LOCATIONS_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    typeFilter: 'all' as LocationType | 'all',
    page: 1,
    pageSize: 10,
};

const LOCATION_TYPES: {
    value: LocationType;
    icon: React.ComponentType<{ className?: string }>;
    colorClass: string;
    selectedBorderClass: string;
    selectedBgClass: string;
    badgeClass: string;
    comingSoon: boolean;
}[] = [
    {
        value: 'game',
        icon: Gamepad2,
        colorClass: 'text-emerald-500',
        selectedBorderClass: 'border-emerald-500/60',
        selectedBgClass: 'bg-emerald-500/10',
        badgeClass: 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400',
        comingSoon: false,
    },
    {
        value: 'vps',
        icon: MonitorDot,
        colorClass: 'text-sky-500',
        selectedBorderClass: 'border-sky-500/60',
        selectedBgClass: 'bg-sky-500/10',
        badgeClass: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
        comingSoon: false,
    },
    {
        value: 'web',
        icon: LayoutTemplate,
        colorClass: 'text-primary',
        selectedBorderClass: 'border-violet-500/60',
        selectedBgClass: 'bg-primary/10',
        badgeClass: 'bg-primary/10 text-primary border-primary/20',
        comingSoon: NO_WEBHOSTING,
    },
];

function TypeSelector({
    value,
    onChange,
    readOnly = false,
}: {
    value: LocationType;
    onChange: (v: LocationType) => void;
    readOnly?: boolean;
}) {
    const { t } = useTranslation();

    return (
        <div className='space-y-2'>
            <div className='grid grid-cols-3 gap-3'>
                {LOCATION_TYPES.map((opt) => {
                    const Icon = opt.icon;
                    const selected = value === opt.value;
                    const isDisabled = readOnly || !!opt.comingSoon;

                    return (
                        <button
                            key={opt.value}
                            type='button'
                            onClick={() => {
                                if (!isDisabled) onChange(opt.value);
                            }}
                            disabled={isDisabled}
                            className={cn(
                                'relative flex flex-col items-center gap-2 rounded-lg border-2 p-4 text-center transition-all duration-150',
                                isDisabled ? 'cursor-not-allowed' : 'cursor-pointer',
                                selected && !isDisabled
                                    ? `${opt.selectedBorderClass} ${opt.selectedBgClass}`
                                    : selected && isDisabled
                                      ? `${opt.selectedBorderClass} ${opt.selectedBgClass} opacity-75`
                                      : !isDisabled
                                        ? 'border-border/40 bg-card/50 hover:border-border hover:bg-card'
                                        : 'border-border/20 bg-card/20 opacity-50',
                            )}
                        >
                            <div
                                className={cn(
                                    'flex h-9 w-9 items-center justify-center rounded-lg',
                                    selected
                                        ? `${opt.selectedBgClass} border ${opt.selectedBorderClass}`
                                        : 'bg-muted/50',
                                )}
                            >
                                <Icon className={cn('h-5 w-5', selected ? opt.colorClass : 'text-muted-foreground')} />
                            </div>
                            <div>
                                <p
                                    className={cn(
                                        'text-xs leading-tight font-semibold',
                                        selected ? opt.colorClass : 'text-foreground',
                                    )}
                                >
                                    {t(`admin.locations.type.${opt.value}.label`)}
                                </p>
                                <p className='text-muted-foreground mt-0.5 text-xs leading-tight'>
                                    {t(`admin.locations.type.${opt.value}.description`)}
                                </p>
                            </div>

                            {opt.comingSoon && !readOnly && (
                                <span className='bg-background/80 absolute inset-0 flex items-end justify-center rounded-lg pb-2'>
                                    <span className='text-muted-foreground/80 bg-card/80 border-border/40 inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-semibold'>
                                        <Lock className='h-2.5 w-2.5' />
                                        {t(`admin.locations.type.${opt.value}.coming_soon`)}
                                    </span>
                                </span>
                            )}

                            {selected && !isDisabled && (
                                <span
                                    className={cn('absolute top-1.5 right-1.5 h-2 w-2 rounded-full bg-emerald-500')}
                                />
                            )}

                            {readOnly && selected && (
                                <span className='absolute top-1.5 right-1.5'>
                                    <Lock className='text-muted-foreground/60 h-3 w-3' />
                                </span>
                            )}
                        </button>
                    );
                })}
            </div>
            {readOnly && (
                <p className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                    <Info className='h-3 w-3 shrink-0' />
                    {t('admin.locations.form.type_immutable_notice')}
                </p>
            )}
        </div>
    );
}

function TypeBadge({ type }: { type: LocationType }) {
    const { t } = useTranslation();
    const cfg = LOCATION_TYPES.find((x) => x.value === type);
    if (!cfg) return null;
    const Icon = cfg.icon;
    return (
        <span
            className={cn(
                'border-border text-foreground/85 inline-flex h-6 items-center gap-1.5 rounded-md border px-2 text-xs font-medium',
            )}
        >
            <Icon className='text-muted-foreground h-3 w-3' />
            {t(`admin.locations.type.${type}.badge`)}
        </span>
    );
}

/**
 * The admin Locations list. Without `fixedType` it shows every location (the shared page in the
 * Nodes section) with a type filter; with it, only that type's locations, created as that type
 * (the Locations tab of the VDS and Web hosting sections).
 */
export function LocationsPage({ fixedType }: { fixedType?: LocationType } = {}) {
    const { t } = useTranslation();
    const router = useRouter();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [locations, setLocations] = useState<Location[]>([]);
    const { filters, patchFilters, hydrated, resetFilters, isFiltered } = usePersistedListFilters(
        fixedType ? `${LOCATIONS_LIST_FILTERS_KEY}_${fixedType}` : LOCATIONS_LIST_FILTERS_KEY,
        LOCATIONS_LIST_FILTERS_DEFAULTS,
    );
    const { searchQuery, typeFilter, page, pageSize } = filters;
    const listType = fixedType ?? (typeFilter === 'all' ? undefined : typeFilter);
    const defaultCreateType: LocationType = fixedType ?? 'game';
    const [debouncedSearchQuery, setDebouncedSearchQuery] = useState('');

    const [pagination, setPagination] = useState<Omit<Pagination, 'page' | 'pageSize'>>({
        total: 0,
        totalPages: 0,
        hasNext: false,
        hasPrev: false,
    });

    const [editOpen, setEditOpen] = useState(false);
    const [createOpen, setCreateOpen] = useState(false);
    const [editingLocation, setEditingLocation] = useState<Location | null>(null);
    const [isSubmitting, setIsSubmitting] = useState(false);

    const [editForm, setEditForm] = useState<{
        name: string;
        description: string;
        flag_code: string;
        latitude: string;
        longitude: string;
        type: LocationType;
    }>({ name: '', description: '', flag_code: '', latitude: '', longitude: '', type: 'game' });

    const [createForm, setCreateForm] = useState<{
        name: string;
        description: string;
        flag_code: string;
        latitude: string;
        longitude: string;
        type: LocationType;
    }>({ name: '', description: '', flag_code: '', latitude: '', longitude: '', type: defaultCreateType });
    const [webHostingAccepted, setWebHostingAccepted] = useState(false);
    const { dirty: editFormDirty, commit: commitEditForm } = useFormBaseline(editForm);
    const { dirty: createFormDirty } = useFormBaseline(createForm, { trackFromStart: true });
    const guardClose = useDiscardConfirm(
        (editOpen && editFormDirty) || (createOpen && createFormDirty),
        t('common.unsavedChanges.leaveConfirm'),
    );

    const [refreshKey, setRefreshKey] = useState(0);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [countryCodes, setCountryCodes] = useState<Record<string, string>>({});

    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-locations');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearchQuery(searchQuery);
            if (searchQuery !== debouncedSearchQuery) {
                patchFilters({ page: 1 });
            }
        }, 500);
        return () => clearTimeout(timer);
    }, [searchQuery, debouncedSearchQuery, patchFilters]);

    useEffect(() => {
        const fetchCountryCodes = async () => {
            try {
                const { data } = await axios.get('/api/system/country-codes');
                if (data?.success && data.data?.country_codes) {
                    const sorted = Object.entries(data.data.country_codes as Record<string, string>).sort((a, b) =>
                        a[1].localeCompare(b[1]),
                    );
                    setCountryCodes(Object.fromEntries(sorted) as Record<string, string>);
                }
            } catch (error) {
                toast.error(getApiErrorMessage(error, t, 'admin.locations.messages.country_codes_failed'));
            }
        };
        fetchCountryCodes();
    }, [t]);

    useEffect(() => {
        if (!hydrated) {
            return;
        }

        const fetchLocations = async () => {
            setLoading(true);
            try {
                setLoadError(null);
                const { data } = await axios.get('/api/admin/locations', {
                    params: {
                        page,
                        limit: pageSize,
                        search: debouncedSearchQuery || undefined,
                        type: listType,
                    },
                });
                setLocations(data.data.locations || []);
                const p = data.data.pagination;
                setPagination({
                    total: p.total_records,
                    totalPages: Math.ceil(p.total_records / p.per_page),
                    hasNext: p.has_next,
                    hasPrev: p.has_prev,
                });
            } catch (error) {
                setLoadError(getApiErrorMessage(error, t, 'admin.locations.messages.fetch_failed'));
            } finally {
                setLoading(false);
            }
        };
        fetchLocations();
    }, [page, pageSize, debouncedSearchQuery, listType, refreshKey, t, hydrated]);

    const handleEdit = async (location: Location) => {
        try {
            const { data } = await axios.get(`/api/admin/locations/${location.id}`);
            const loc = data.data.location as Location;
            setEditingLocation(loc);
            const loaded = {
                name: loc.name || '',
                description: loc.description || '',
                flag_code: loc.flag_code || '__NONE__',
                latitude: loc.latitude != null && loc.latitude !== '' ? String(loc.latitude) : '',
                longitude: loc.longitude != null && loc.longitude !== '' ? String(loc.longitude) : '',
                type: (loc.type as LocationType) || 'game',
            };
            setEditForm(loaded);
            commitEditForm(loaded);
            setEditOpen(true);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.locations.messages.fetch_details_failed'));
        }
    };

    const handleDelete = (location: Location) => setConfirmDeleteId(location.id);

    const confirmDelete = async (location: Location) => {
        setDeleting(true);
        try {
            await axios.delete(`/api/admin/locations/${location.id}`);
            toast.success(t('admin.locations.messages.deleted'));
            setRefreshKey((prev) => prev + 1);
            setConfirmDeleteId(null);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.locations.messages.delete_failed'));
        } finally {
            setDeleting(false);
        }
    };

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        if (createForm.type === 'web' && !webHostingAccepted) {
            toast.error(t('admin.locations.form.webhosting_alpha_required'));
            return;
        }
        setIsSubmitting(true);
        try {
            const payload: Record<string, unknown> = {
                name: createForm.name,
                type: createForm.type,
                ...(createForm.type === 'web' ? { webhosting_alpha_accepted: true } : {}),
                ...(createForm.description ? { description: createForm.description } : {}),
                flag_code: createForm.flag_code === '__NONE__' ? null : createForm.flag_code || null,
            };
            const createLat = createForm.latitude.trim();
            const createLng = createForm.longitude.trim();
            if (createLat !== '' || createLng !== '') {
                payload.latitude = createLat === '' ? null : Number(createLat);
                payload.longitude = createLng === '' ? null : Number(createLng);
            }
            await axios.put('/api/admin/locations', payload);
            toast.success(t('admin.locations.messages.created'));
            setCreateOpen(false);
            setCreateForm({
                name: '',
                description: '',
                flag_code: '',
                latitude: '',
                longitude: '',
                type: defaultCreateType,
            });
            setWebHostingAccepted(false);
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.locations.messages.create_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleUpdate = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingLocation) return;
        setIsSubmitting(true);
        try {
            const editLat = editForm.latitude.trim();
            const editLng = editForm.longitude.trim();
            const payload: Record<string, unknown> = {
                name: editForm.name,
                ...(editForm.description !== undefined ? { description: editForm.description || undefined } : {}),
                flag_code: editForm.flag_code === '__NONE__' ? null : editForm.flag_code || null,
                latitude: editLat === '' ? null : Number(editLat),
                longitude: editLng === '' ? null : Number(editLng),
            };
            await axios.patch(`/api/admin/locations/${editingLocation.id}`, payload);
            toast.success(t('admin.locations.messages.updated'));
            setEditOpen(false);
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.locations.messages.update_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleViewNodes = (location: Location) => {
        if (location.type === 'vps') {
            router.push(`/admin/vds-nodes?location_id=${location.id}`);
            return;
        }
        if (location.type === 'web') {
            router.push(`/admin/web-nodes?location_id=${location.id}`);
            return;
        }
        router.push(`/admin/nodes?location_id=${location.id}`);
    };

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-locations', 'top-of-page')} />

            <PageHeader
                title={fixedType ? t(`admin.locations.scoped.${fixedType}.title`) : t('admin.locations.title')}
                description={
                    fixedType ? t(`admin.locations.scoped.${fixedType}.subtitle`) : t('admin.locations.subtitle')
                }
                icon={Globe}
                actions={
                    <Button onClick={() => setCreateOpen(true)}>
                        <Plus className='mr-2 h-4 w-4' />
                        {t('admin.locations.create')}
                    </Button>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-locations', 'after-header')} />

            <AdminListToolbar
                searchPlaceholder={t('admin.locations.search_placeholder')}
                searchValue={searchQuery}
                onSearchChange={(value) => patchFilters({ searchQuery: value })}
            >
                {!fixedType && (
                    <Select
                        value={typeFilter}
                        onChange={(e) => patchFilters({ typeFilter: e.target.value as LocationType | 'all', page: 1 })}
                        aria-label={t('admin.locations.form.type')}
                        className='h-9 w-full rounded-md sm:w-[180px]'
                    >
                        <option value='all'>{t('admin.locations.filters.all_types')}</option>
                        {LOCATION_TYPES.map((opt) => (
                            <option key={opt.value} value={opt.value}>
                                {t(`admin.locations.type.${opt.value}.label`)}
                            </option>
                        ))}
                    </Select>
                )}
            </AdminListToolbar>

            <WidgetRenderer widgets={getWidgets('admin-locations', 'before-list')} />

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
            ) : loadError && locations.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => setRefreshKey((k) => k + 1)} />
            ) : locations.length === 0 ? (
                <ListEmptyState
                    icon={Globe}
                    title={t('emptyStates.locations.title')}
                    description={t('emptyStates.locations.description')}
                    action={
                        <Button onClick={() => setCreateOpen(true)}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.locations.create')}
                        </Button>
                    }
                    filtered={isFiltered}
                    onClearFilters={resetFilters}
                />
            ) : (
                <ResourceTable>
                    {locations.map((location) => (
                        <ResourceCard
                            key={location.id}
                            title={location.name}
                            subtitle={
                                location.created_at && !isNaN(new Date(location.created_at).getTime())
                                    ? formatApiDate(location.created_at)
                                    : undefined
                            }
                            icon={Globe}
                            badges={<TypeBadge type={location.type ?? 'game'} />}
                            description={
                                <div className='text-muted-foreground mt-1 flex items-center gap-2 text-sm'>
                                    {location.flag_code && (
                                        <NextImage
                                            src={`https://flagcdn.com/16x12/${location.flag_code}.png`}
                                            alt=''
                                            width={16}
                                            height={12}
                                            className='shrink-0 rounded-sm'
                                            unoptimized
                                            onError={(e) => {
                                                e.currentTarget.style.display = 'none';
                                            }}
                                        />
                                    )}
                                    <span className={location.description ? undefined : 'italic opacity-70'}>
                                        {location.description || t('admin.locations.noDescription')}
                                    </span>
                                    {location.latitude != null &&
                                        location.longitude != null &&
                                        location.latitude !== '' &&
                                        location.longitude !== '' && (
                                            <span className='text-muted-foreground'>
                                                · {Number(location.latitude).toFixed(2)},{' '}
                                                {Number(location.longitude).toFixed(2)}
                                            </span>
                                        )}
                                </div>
                            }
                            actions={
                                <div className='flex items-center gap-2'>
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => handleEdit(location)}
                                        title={t('admin.locations.actions.edit')}
                                    >
                                        <Pencil className='h-4 w-4' />
                                    </Button>
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => handleViewNodes(location)}
                                        title={t('admin.locations.actions.view_nodes')}
                                    >
                                        <Server className='h-4 w-4' />
                                    </Button>
                                    {confirmDeleteId === location.id ? (
                                        <>
                                            <Button
                                                size='sm'
                                                variant='destructive'
                                                onClick={() => confirmDelete(location)}
                                                loading={deleting}
                                                title={t('admin.locations.actions.confirm_delete')}
                                            >
                                                {t('common.confirm')}
                                            </Button>
                                            <Button
                                                size='sm'
                                                variant='outline'
                                                onClick={() => setConfirmDeleteId(null)}
                                                disabled={deleting}
                                                title={t('admin.locations.actions.cancel_delete')}
                                            >
                                                {t('common.cancel')}
                                            </Button>
                                        </>
                                    ) : (
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            className='hover:text-destructive hover:bg-destructive/10'
                                            onClick={() => handleDelete(location)}
                                            title={t('admin.locations.actions.delete')}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    )}
                                </div>
                            }
                        />
                    ))}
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
                <TipCard title={t('admin.locations.help.what.title')} icon={MapPin}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.locations.help.what.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.locations.help.examples.title')} icon={Flag}>
                    <div className='text-muted-foreground space-y-2 text-sm leading-relaxed'>
                        <ul className='list-inside list-disc space-y-1'>
                            <li>
                                <b>{t('admin.locations.help.examples.usa')}</b>:{' '}
                                {t('admin.locations.help.examples.usa_desc')}
                            </li>
                            <li>
                                <b>{t('admin.locations.help.examples.romania')}</b>:{' '}
                                {t('admin.locations.help.examples.romania_desc')}
                            </li>
                        </ul>
                        <p>{t('admin.locations.help.examples.naming')}</p>
                    </div>
                </TipCard>
                <TipCard title={t('admin.locations.help.getting_started.title')} icon={Rocket}>
                    <div className='text-muted-foreground text-sm leading-relaxed'>
                        <ol className='list-inside list-decimal space-y-1'>
                            <li>{t('admin.locations.help.getting_started.step1')}</li>
                            <li>{t('admin.locations.help.getting_started.step2')}</li>
                            <li>{t('admin.locations.help.getting_started.step3')}</li>
                        </ol>
                    </div>
                </TipCard>
            </TipGrid>

            {/* Edit Sheet */}
            <Sheet open={editOpen} onOpenChange={guardClose(setEditOpen)}>
                <SheetContent>
                    <SheetHeader>
                        <SheetTitle>{t('admin.locations.form.edit_title')}</SheetTitle>
                        <SheetDescription>
                            {editingLocation
                                ? t('admin.locations.form.edit_description', { name: editingLocation.name })
                                : ''}
                        </SheetDescription>
                    </SheetHeader>
                    <form onSubmit={handleUpdate} className='mt-6 space-y-5' data-fp-save-shortcut>
                        <div className='space-y-2'>
                            <Label htmlFor='edit-name'>
                                {t('admin.locations.form.name')} <span className='font-semibold text-red-500'>*</span>
                            </Label>
                            <Input
                                id='edit-name'
                                value={editForm.name}
                                onChange={(e) => setEditForm({ ...editForm, name: e.target.value })}
                                required
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='edit-description'>{t('admin.locations.form.description')}</Label>
                            <Input
                                id='edit-description'
                                value={editForm.description}
                                onChange={(e) => setEditForm({ ...editForm, description: e.target.value })}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='edit-flag'>{t('admin.locations.form.flag')}</Label>
                            <Select
                                id='edit-flag'
                                value={editForm.flag_code}
                                onChange={(e) => setEditForm({ ...editForm, flag_code: e.target.value })}
                            >
                                <option value='__NONE__'>{t('admin.locations.form.flag_none')}</option>
                                {Object.entries(countryCodes).map(([code, name]) => (
                                    <option key={code} value={code}>
                                        {name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className='grid grid-cols-2 gap-3'>
                            <div className='space-y-2'>
                                <Label htmlFor='edit-latitude'>{t('admin.locations.form.latitude')}</Label>
                                <Input
                                    id='edit-latitude'
                                    type='number'
                                    step='any'
                                    min={-90}
                                    max={90}
                                    placeholder='48.2082'
                                    value={editForm.latitude}
                                    onChange={(e) => setEditForm({ ...editForm, latitude: e.target.value })}
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label htmlFor='edit-longitude'>{t('admin.locations.form.longitude')}</Label>
                                <Input
                                    id='edit-longitude'
                                    type='number'
                                    step='any'
                                    min={-180}
                                    max={180}
                                    placeholder='16.3738'
                                    value={editForm.longitude}
                                    onChange={(e) => setEditForm({ ...editForm, longitude: e.target.value })}
                                />
                            </div>
                        </div>
                        <p className='text-muted-foreground text-xs'>{t('admin.locations.form.coordinates_help')}</p>
                        <div className='space-y-2'>
                            <Label>{t('admin.locations.form.type')}</Label>
                            <TypeSelector
                                value={editForm.type}
                                onChange={(v) => setEditForm({ ...editForm, type: v })}
                                readOnly
                            />
                        </div>
                        <SheetFooter>
                            <Button type='button' variant='outline' onClick={() => setEditOpen(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button type='submit' loading={isSubmitting}>
                                {t('common.saveChanges')}
                            </Button>
                        </SheetFooter>
                    </form>
                </SheetContent>
            </Sheet>

            {/* Create Sheet */}
            <Sheet
                open={createOpen}
                onOpenChange={guardClose((open) => {
                    setCreateOpen(open);
                    if (!open) setWebHostingAccepted(false);
                })}
            >
                <SheetContent>
                    <SheetHeader>
                        <SheetTitle>{t('admin.locations.form.create_title')}</SheetTitle>
                        <SheetDescription>{t('admin.locations.form.create_description')}</SheetDescription>
                    </SheetHeader>
                    <form onSubmit={handleCreate} className='mt-6 space-y-5' data-fp-save-shortcut>
                        <div className='space-y-2'>
                            <Label htmlFor='create-name'>
                                {t('admin.locations.form.name')} <span className='font-semibold text-red-500'>*</span>
                            </Label>
                            <Input
                                id='create-name'
                                value={createForm.name}
                                onChange={(e) => setCreateForm({ ...createForm, name: e.target.value })}
                                required
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='create-description'>{t('admin.locations.form.description')}</Label>
                            <Input
                                id='create-description'
                                value={createForm.description}
                                onChange={(e) => setCreateForm({ ...createForm, description: e.target.value })}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='create-flag'>{t('admin.locations.form.flag')}</Label>
                            <Select
                                id='create-flag'
                                value={createForm.flag_code}
                                onChange={(e) => setCreateForm({ ...createForm, flag_code: e.target.value })}
                            >
                                <option value='__NONE__'>{t('admin.locations.form.flag_none')}</option>
                                {Object.entries(countryCodes).map(([code, name]) => (
                                    <option key={code} value={code}>
                                        {name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className='grid grid-cols-2 gap-3'>
                            <div className='space-y-2'>
                                <Label htmlFor='create-latitude'>{t('admin.locations.form.latitude')}</Label>
                                <Input
                                    id='create-latitude'
                                    type='number'
                                    step='any'
                                    min={-90}
                                    max={90}
                                    placeholder='48.2082'
                                    value={createForm.latitude}
                                    onChange={(e) => setCreateForm({ ...createForm, latitude: e.target.value })}
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label htmlFor='create-longitude'>{t('admin.locations.form.longitude')}</Label>
                                <Input
                                    id='create-longitude'
                                    type='number'
                                    step='any'
                                    min={-180}
                                    max={180}
                                    placeholder='16.3738'
                                    value={createForm.longitude}
                                    onChange={(e) => setCreateForm({ ...createForm, longitude: e.target.value })}
                                />
                            </div>
                        </div>
                        <p className='text-muted-foreground text-xs'>{t('admin.locations.form.coordinates_help')}</p>
                        {fixedType ? (
                            <p className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                                <Info className='h-3 w-3 shrink-0' />
                                {t('admin.locations.form.type_fixed', {
                                    type: t(`admin.locations.type.${fixedType}.label`),
                                })}
                            </p>
                        ) : (
                            <div className='space-y-2'>
                                <Label>
                                    {t('admin.locations.form.type')}{' '}
                                    <span className='font-semibold text-red-500'>*</span>
                                </Label>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.locations.form.type_description')}
                                </p>
                                <TypeSelector
                                    value={createForm.type}
                                    onChange={(v) => {
                                        setCreateForm({ ...createForm, type: v });
                                        setWebHostingAccepted(false);
                                    }}
                                />
                            </div>
                        )}
                        {createForm.type === 'web' && (
                            <WebHostingAlphaNotice
                                accepted={webHostingAccepted}
                                onAcceptedChange={setWebHostingAccepted}
                            />
                        )}
                        <SheetFooter>
                            <Button
                                type='button'
                                variant='outline'
                                onClick={() => {
                                    setCreateOpen(false);
                                    setWebHostingAccepted(false);
                                }}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button
                                type='submit'
                                loading={isSubmitting}
                                disabled={createForm.type === 'web' && !webHostingAccepted}
                            >
                                {t('common.create')}
                            </Button>
                        </SheetFooter>
                    </form>
                </SheetContent>
            </Sheet>

            <WidgetRenderer widgets={getWidgets('admin-locations', 'bottom-of-page')} />
        </div>
    );
}
