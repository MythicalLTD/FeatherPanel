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
import { useState, useEffect } from 'react';
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Sheet, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import { Label } from '@/components/ui/label';
import { toast } from 'sonner';
import { Sparkles, Plus, Pencil, Trash2, ChevronLeft, ChevronRight, FolderTree } from 'lucide-react';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { useFormBaseline } from '@/hooks/useFormBaseline';
import { useDiscardConfirm } from '@/hooks/useUnsavedChangesGuard';
import { ListPagination } from '@/components/featherui/ListPagination';
import { formatApiDate } from '@/lib/dateUtils';

interface Realm {
    id: number;
    name: string;
    description?: string;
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

const REALMS_LIST_FILTERS_KEY = 'featherpanel_admin_realms_filters_v1';
const REALMS_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    page: 1,
    pageSize: 10,
};

export default function RealmsPage() {
    const { t } = useTranslation();
    const router = useRouter();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-realms');
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [realms, setRealms] = useState<Realm[]>([]);
    const { filters, patchFilters, hydrated, resetFilters, isFiltered } = usePersistedListFilters(
        REALMS_LIST_FILTERS_KEY,
        REALMS_LIST_FILTERS_DEFAULTS,
    );
    const { searchQuery, page, pageSize } = filters;
    const [debouncedSearchQuery, setDebouncedSearchQuery] = useState('');

    const [pagination, setPagination] = useState<Omit<Pagination, 'page' | 'pageSize'>>({
        total: 0,
        totalPages: 0,
        hasNext: false,
        hasPrev: false,
    });

    const [createOpen, setCreateOpen] = useState(false);
    const [editOpen, setEditOpen] = useState(false);

    const [editingRealm, setEditingRealm] = useState<Realm | null>(null);

    const [isSubmitting, setIsSubmitting] = useState(false);
    const [newRealm, setNewRealm] = useState({ name: '', description: '' });
    const editedFields = editingRealm ? { name: editingRealm.name, description: editingRealm.description || '' } : null;
    const { dirty: editDirty, commit: commitEdit } = useFormBaseline(editedFields);
    const { dirty: createDirty } = useFormBaseline(newRealm, { trackFromStart: true });
    const guardClose = useDiscardConfirm(
        (editOpen && editDirty) || (createOpen && createDirty),
        t('common.unsavedChanges.leaveConfirm'),
    );
    const [refreshKey, setRefreshKey] = useState(0);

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
        if (!hydrated) {
            return;
        }

        const fetchRealms = async () => {
            setLoading(true);
            try {
                setLoadError(null);
                const { data } = await axios.get('/api/admin/realms', {
                    params: {
                        page,
                        limit: pageSize,
                        search: debouncedSearchQuery || undefined,
                    },
                });

                setRealms(data.data.realms || []);
                const apiPagination = data.data.pagination;
                setPagination({
                    total: apiPagination.total_records,
                    totalPages: Math.ceil(apiPagination.total_records / apiPagination.per_page),
                    hasNext: apiPagination.has_next,
                    hasPrev: apiPagination.has_prev,
                });
            } catch (error) {
                console.error('Error fetching realms:', error);
                setLoadError(getApiErrorMessage(error, t, 'admin.realms.messages.fetch_failed'));
            } finally {
                setLoading(false);
            }
        };

        fetchRealms();
        fetchWidgets();
    }, [page, pageSize, debouncedSearchQuery, refreshKey, t, fetchWidgets, hydrated]);

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        setIsSubmitting(true);
        try {
            await axios.put('/api/admin/realms', newRealm);
            toast.success(t('admin.realms.messages.created'));
            setCreateOpen(false);
            setNewRealm({ name: '', description: '' });
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error creating realm:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.realms.messages.create_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleUpdate = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingRealm) return;
        setIsSubmitting(true);
        try {
            await axios.patch(`/api/admin/realms/${editingRealm.id}`, {
                name: editingRealm.name,
                description: editingRealm.description,
            });
            toast.success(t('admin.realms.messages.updated'));
            setEditOpen(false);
            setEditingRealm(null);
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error updating realm:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.realms.messages.update_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleDelete = async (realm: Realm) => {
        if (!confirm(t('admin.realms.messages.delete_confirm'))) return;
        try {
            await axios.delete(`/api/admin/realms/${realm.id}`);
            toast.success(t('admin.realms.messages.deleted'));
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error deleting realm:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.realms.messages.delete_failed'));
        }
    };

    const handleViewSpells = (realm: Realm) => {
        router.push(`/admin/spells?realm_id=${realm.id}`);
    };

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-realms', 'top-of-page')} />
            <PageHeader
                title={t('admin.realms.title')}
                description={t('admin.realms.subtitle')}
                icon={Sparkles}
                actions={
                    <Button onClick={() => setCreateOpen(true)}>
                        <Plus className='mr-2 h-4 w-4' />
                        {t('admin.realms.create')}
                    </Button>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-realms', 'after-header')} />

            <AdminListToolbar
                searchPlaceholder={t('admin.realms.search_placeholder')}
                searchValue={searchQuery}
                onSearchChange={(value) => patchFilters({ searchQuery: value })}
            />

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
            ) : loadError && realms.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => setRefreshKey((k) => k + 1)} />
            ) : realms.length === 0 ? (
                <ListEmptyState
                    icon={Sparkles}
                    title={t('emptyStates.realms.title')}
                    description={t('emptyStates.realms.description')}
                    action={<Button onClick={() => setCreateOpen(true)}>{t('admin.realms.create')}</Button>}
                    filtered={isFiltered}
                    onClearFilters={resetFilters}
                />
            ) : (
                <ResourceTable>
                    <WidgetRenderer widgets={getWidgets('admin-realms', 'before-list')} />
                    {realms.map((realm) => (
                        <ResourceCard
                            key={realm.id}
                            title={realm.name}
                            subtitle={
                                realm.created_at && !isNaN(new Date(realm.created_at).getTime())
                                    ? formatApiDate(realm.created_at)
                                    : undefined
                            }
                            icon={Sparkles}
                            description={
                                <div className='text-muted-foreground mt-1 text-sm'>
                                    {realm.description || t('ui.admin.realms.noDescription')}
                                </div>
                            }
                            actions={
                                <div className='flex items-center gap-2'>
                                    <Button
                                        aria-label={t('common.edit')}
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => {
                                            setEditingRealm({ ...realm });
                                            commitEdit({ name: realm.name, description: realm.description || '' });
                                            setEditOpen(true);
                                        }}
                                    >
                                        <Pencil className='h-4 w-4' />
                                    </Button>
                                    <Button size='sm' variant='ghost' onClick={() => handleViewSpells(realm)}>
                                        <Sparkles className='h-4 w-4' />
                                    </Button>
                                    <Button
                                        aria-label={t('common.delete')}
                                        size='sm'
                                        variant='ghost'
                                        className='hover:text-destructive hover:bg-destructive/10'
                                        onClick={() => handleDelete(realm)}
                                    >
                                        <Trash2 className='h-4 w-4' />
                                    </Button>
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
                <TipCard title={t('admin.realms.help.what_are_realms.title')} icon={Sparkles}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.realms.help.what_are_realms.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.realms.help.organize_spells.title')} icon={FolderTree}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.realms.help.organize_spells.description')}
                    </p>
                </TipCard>
            </TipGrid>

            <Sheet open={createOpen} onOpenChange={guardClose(setCreateOpen)}>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>{t('admin.realms.form.create_title')}</SheetTitle>
                        <SheetDescription>{t('admin.realms.form.create_description')}</SheetDescription>
                    </SheetHeader>
                    <form onSubmit={handleCreate} className='space-y-4' data-fp-save-shortcut>
                        <div className='space-y-2'>
                            <Label>{t('admin.realms.form.name')}</Label>
                            <Input
                                value={newRealm.name}
                                onChange={(e) => setNewRealm({ ...newRealm, name: e.target.value })}
                                required
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label>{t('admin.realms.form.description')}</Label>
                            <Textarea
                                value={newRealm.description}
                                onChange={(e) => setNewRealm({ ...newRealm, description: e.target.value })}
                                rows={3}
                            />
                        </div>
                        <SheetFooter>
                            <Button type='submit' loading={isSubmitting}>
                                {t('admin.realms.form.submit_create')}
                            </Button>
                        </SheetFooter>
                    </form>
                </div>
            </Sheet>

            <Sheet open={editOpen} onOpenChange={guardClose(setEditOpen)}>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>{t('admin.realms.form.edit_title')}</SheetTitle>
                        <SheetDescription>{t('admin.realms.form.edit_description')}</SheetDescription>
                    </SheetHeader>
                    {editingRealm && (
                        <form onSubmit={handleUpdate} className='space-y-4' data-fp-save-shortcut>
                            <div className='space-y-2'>
                                <Label>{t('admin.realms.form.name')}</Label>
                                <Input
                                    value={editingRealm.name}
                                    onChange={(e) => setEditingRealm({ ...editingRealm, name: e.target.value })}
                                    required
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.realms.form.description')}</Label>
                                <Textarea
                                    value={editingRealm.description || ''}
                                    onChange={(e) => setEditingRealm({ ...editingRealm, description: e.target.value })}
                                    rows={3}
                                />
                            </div>
                            <SheetFooter>
                                <Button type='submit' loading={isSubmitting}>
                                    {t('admin.realms.form.submit_update')}
                                </Button>
                            </SheetFooter>
                        </form>
                    )}
                </div>
            </Sheet>
            <WidgetRenderer widgets={getWidgets('admin-realms', 'bottom-of-page')} />
        </div>
    );
}
