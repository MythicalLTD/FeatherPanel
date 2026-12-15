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
import React, { useState, useEffect, useCallback } from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import axios from 'axios';
import { Plus, Pencil, Trash2, Ticket as TicketIcon, Tags, Info, HelpCircle } from 'lucide-react';
import Image from 'next/image';
import { PageHeader } from '@/components/featherui/PageHeader';
import { TicketSettingsTabs } from '@/components/admin/TicketSettingsTabs';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Sheet, SheetDescription, SheetHeader, SheetTitle, SheetFooter } from '@/components/ui/sheet';
import { Label } from '@/components/ui/label';
import { toast } from 'sonner';
import { cn, resolveAttachmentUrl } from '@/lib/utils';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';

interface Category {
    id: number;
    name: string;
    icon: string | null;
    color: string;
    support_email: string;
    open_hours: string | null;
}

export default function TicketCategoriesPage() {
    const { t } = useTranslation();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-tickets-categories');
    const [categories, setCategories] = useState<Category[]>([]);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [createOpen, setCreateOpen] = useState(false);
    const [editOpen, setEditOpen] = useState(false);
    const [selectedCategory, setSelectedCategory] = useState<Category | null>(null);

    const [formData, setFormData] = useState({
        name: '',
        icon: '',
        color: '#3B82F6',
        support_email: '',
        open_hours: '',
    });
    const [iconFile, setIconFile] = useState<File | null>(null);
    const [iconPreview, setIconPreview] = useState<string | null>(null);
    const [isSubmitting, setIsSubmitting] = useState(false);

    const fetchCategories = useCallback(async () => {
        setLoading(true);
        try {
            const response = await axios.get('/api/admin/tickets/categories');
            setCategories(response.data.data.categories || []);
        } catch (error) {
            console.error('Error fetching categories:', error);
            toast.error(t('admin.tickets.categories.fetch_error'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        fetchCategories();
    }, [fetchCategories]);

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        setIsSubmitting(true);
        try {
            let iconUrl = formData.icon;

            if (iconFile) {
                const uploadFormData = new FormData();
                uploadFormData.append('icon', iconFile);
                const uploadRes = await axios.post('/api/admin/tickets/categories/upload-icon', uploadFormData, {
                    headers: { 'Content-Type': 'multipart/form-data' },
                });
                if (uploadRes.data.success) {
                    iconUrl = uploadRes.data.data.url;
                } else {
                    toast.error(t('admin.tickets.categories.upload_error'));
                    return;
                }
            }

            await axios.put('/api/admin/tickets/categories', { ...formData, icon: iconUrl });
            toast.success(t('admin.tickets.categories.create_success'));
            setCreateOpen(false);
            fetchCategories();
            resetForm();
        } catch (error) {
            console.error('Error creating category:', error);
            toast.error(t('admin.tickets.categories.create_error'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleUpdate = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedCategory) return;
        setIsSubmitting(true);
        try {
            let iconUrl = formData.icon;

            if (iconFile) {
                const uploadFormData = new FormData();
                uploadFormData.append('icon', iconFile);
                const uploadRes = await axios.post('/api/admin/tickets/categories/upload-icon', uploadFormData, {
                    headers: { 'Content-Type': 'multipart/form-data' },
                });
                if (uploadRes.data.success) {
                    iconUrl = uploadRes.data.data.url;
                } else {
                    toast.error(t('admin.tickets.categories.upload_error'));
                    return;
                }
            }

            await axios.patch(`/api/admin/tickets/categories/${selectedCategory.id}`, { ...formData, icon: iconUrl });
            toast.success(t('admin.tickets.categories.update_success'));
            setEditOpen(false);
            fetchCategories();
            resetForm();
        } catch (error) {
            console.error('Error updating category:', error);
            toast.error(t('admin.tickets.categories.update_error'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm(t('admin.tickets.categories.delete_confirm'))) return;
        try {
            await axios.delete(`/api/admin/tickets/categories/${id}`);
            toast.success(t('admin.tickets.categories.delete_success'));
            fetchCategories();
        } catch (error) {
            console.error('Error deleting category:', error);
            toast.error(t('admin.tickets.categories.delete_error'));
        }
    };

    const resetForm = () => {
        setFormData({
            name: '',
            icon: '',
            color: '#3B82F6',
            support_email: '',
            open_hours: '',
        });
        setSelectedCategory(null);
        setIconFile(null);
        setIconPreview(null);
    };

    const handleFileSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) {
            setIconFile(file);
            const reader = new FileReader();
            reader.onload = (e) => {
                setIconPreview(e.target?.result as string);
            };
            reader.readAsDataURL(file);
        }
    };

    const openEdit = (category: Category) => {
        setSelectedCategory(category);
        setFormData({
            name: category.name,
            icon: category.icon || '',
            color: category.color,
            support_email: category.support_email,
            open_hours: category.open_hours || '',
        });
        setIconPreview(category.icon);
        setEditOpen(true);
    };

    const filteredCategories = categories.filter(
        (c) =>
            c.name.toLowerCase().includes(search.toLowerCase()) ||
            c.support_email.toLowerCase().includes(search.toLowerCase()),
    );

    return (
        <>
            <WidgetRenderer widgets={getWidgets('admin-tickets-categories', 'top-of-page')} />
            <div className='space-y-6'>
                <PageHeader
                    title={t('admin.tickets.categories.title')}
                    description={t('admin.tickets.categories.description')}
                    icon={Tags}
                    actions={
                        <Button
                            onClick={() => {
                                resetForm();
                                setCreateOpen(true);
                            }}
                        >
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.tickets.categories.create')}
                        </Button>
                    }
                />
                <TicketSettingsTabs />

                <AdminListToolbar
                    searchPlaceholder={t('admin.tickets.categories.search_placeholder')}
                    searchValue={search}
                    onSearchChange={(value) => setSearch(value)}
                />

                {loading ? (
                    <TableSkeleton count={5} />
                ) : filteredCategories.length === 0 ? (
                    <ListEmptyState
                        icon={Tags}
                        title={t('emptyStates.ticketCategories.title')}
                        description={t('emptyStates.ticketCategories.description')}
                        action={
                            <Button
                                onClick={() => {
                                    resetForm();
                                    setCreateOpen(true);
                                }}
                            >
                                {t('admin.tickets.categories.create')}
                            </Button>
                        }
                        filtered={Boolean(search.trim())}
                        onClearFilters={() => setSearch('')}
                    />
                ) : (
                    <ResourceTable>
                        {filteredCategories.map((category) => (
                            <ResourceCard
                                key={category.id}
                                icon={({ className }: { className?: string }) => (
                                    <div
                                        className={cn(
                                            'relative flex items-center justify-center overflow-hidden rounded-lg',
                                            className,
                                        )}
                                    >
                                        {category.icon ? (
                                            <Image
                                                src={resolveAttachmentUrl(category.icon) ?? category.icon}
                                                alt={category.name}
                                                fill
                                                className='object-cover'
                                                unoptimized
                                            />
                                        ) : (
                                            <div className='fp-icon-tile flex h-8 w-8 items-center justify-center rounded-lg'>
                                                <TicketIcon className='h-4 w-4' />
                                            </div>
                                        )}
                                    </div>
                                )}
                                title={category.name}
                                subtitle={category.support_email}
                                description={
                                    <div className='text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1 text-sm'>
                                        {category.color && (
                                            <span className='inline-flex items-center gap-1.5'>
                                                <span
                                                    aria-hidden
                                                    className='h-2 w-2 rounded-full'
                                                    style={{ backgroundColor: category.color }}
                                                />
                                                <span className='font-mono text-xs'>{category.color}</span>
                                            </span>
                                        )}
                                        {category.open_hours && (
                                            <span>
                                                {t('admin.tickets.categories.form.open_hours')}: {category.open_hours}
                                            </span>
                                        )}
                                    </div>
                                }
                                actions={
                                    <div className='flex items-center gap-2'>
                                        <Button
                                            aria-label={t('common.edit')}
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => openEdit(category)}
                                        >
                                            <Pencil className='h-4 w-4' />
                                        </Button>
                                        <Button
                                            aria-label={t('common.delete')}
                                            size='sm'
                                            variant='ghost'
                                            className='hover:text-destructive hover:bg-destructive/10'
                                            onClick={() => handleDelete(category.id)}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    </div>
                                }
                            />
                        ))}
                    </ResourceTable>
                )}

                <Sheet open={createOpen} onOpenChange={setCreateOpen}>
                    <div className='space-y-6'>
                        <SheetHeader>
                            <SheetTitle>{t('admin.tickets.categories.create')}</SheetTitle>
                            <SheetDescription>{t('admin.tickets.categories.description')}</SheetDescription>
                        </SheetHeader>
                        <form onSubmit={handleCreate} className='space-y-4' data-fp-save-shortcut>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.name')}</Label>
                                <Input
                                    value={formData.name}
                                    onChange={(e) => setFormData({ ...formData, name: e.target.value })}
                                    required
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.icon')}</Label>
                                <Input type='file' accept='image/*' onChange={handleFileSelect} />
                                {iconPreview && (
                                    <div className='mt-2'>
                                        <Label className='text-muted-foreground text-xs'>{t('common.preview')}</Label>
                                        <div className='border-border/10 relative h-16 w-16 overflow-hidden rounded-lg border'>
                                            <Image
                                                src={resolveAttachmentUrl(iconPreview) ?? iconPreview}
                                                alt={t('common.preview')}
                                                fill
                                                className='object-cover'
                                                unoptimized
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.color')}</Label>
                                <div className='flex gap-2'>
                                    <Input
                                        type='color'
                                        value={formData.color}
                                        onChange={(e) => setFormData({ ...formData, color: e.target.value })}
                                        className='w-12 p-1'
                                    />
                                    <Input
                                        value={formData.color}
                                        onChange={(e) => setFormData({ ...formData, color: e.target.value })}
                                        className='flex-1'
                                    />
                                </div>
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.support_email')}</Label>
                                <Input
                                    type='email'
                                    value={formData.support_email}
                                    onChange={(e) => setFormData({ ...formData, support_email: e.target.value })}
                                    required
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.open_hours')}</Label>
                                <Input
                                    value={formData.open_hours}
                                    onChange={(e) => setFormData({ ...formData, open_hours: e.target.value })}
                                    placeholder={t('ui.admin.tickets.categories.monFri9AM5PM')}
                                />
                            </div>
                            <SheetFooter>
                                <Button type='submit' loading={isSubmitting}>
                                    {t('common.create')}
                                </Button>
                            </SheetFooter>
                        </form>
                    </div>
                </Sheet>

                <Sheet open={editOpen} onOpenChange={setEditOpen}>
                    <div className='space-y-6'>
                        <SheetHeader>
                            <SheetTitle>{t('admin.tickets.categories.edit')}</SheetTitle>
                            <SheetDescription>{t('admin.tickets.categories.description')}</SheetDescription>
                        </SheetHeader>
                        <form onSubmit={handleUpdate} className='space-y-4' data-fp-save-shortcut>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.name')}</Label>
                                <Input
                                    value={formData.name}
                                    onChange={(e) => setFormData({ ...formData, name: e.target.value })}
                                    required
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.icon')}</Label>
                                <Input type='file' accept='image/*' onChange={handleFileSelect} />
                                {iconPreview && (
                                    <div className='mt-2'>
                                        <Label className='text-muted-foreground text-xs'>{t('common.preview')}</Label>
                                        <div className='border-border/10 relative h-16 w-16 overflow-hidden rounded-lg border'>
                                            <Image
                                                src={resolveAttachmentUrl(iconPreview) ?? iconPreview}
                                                alt={t('common.preview')}
                                                fill
                                                className='object-cover'
                                                unoptimized
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.color')}</Label>
                                <div className='flex gap-2'>
                                    <Input
                                        type='color'
                                        value={formData.color}
                                        onChange={(e) => setFormData({ ...formData, color: e.target.value })}
                                        className='w-12 p-1'
                                    />
                                    <Input
                                        value={formData.color}
                                        onChange={(e) => setFormData({ ...formData, color: e.target.value })}
                                        className='flex-1'
                                    />
                                </div>
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.support_email')}</Label>
                                <Input
                                    type='email'
                                    value={formData.support_email}
                                    onChange={(e) => setFormData({ ...formData, support_email: e.target.value })}
                                    required
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label>{t('admin.tickets.categories.form.open_hours')}</Label>
                                <Input
                                    value={formData.open_hours}
                                    onChange={(e) => setFormData({ ...formData, open_hours: e.target.value })}
                                    placeholder={t('ui.admin.tickets.categories.monFri9AM5PM')}
                                />
                            </div>
                            <SheetFooter>
                                <Button type='submit' loading={isSubmitting}>
                                    {t('common.save')}
                                </Button>
                            </SheetFooter>
                        </form>
                    </div>
                </Sheet>

                <TipGrid>
                    <TipCard title={t('admin.tickets.categories.help.managing.title')} icon={Tags}>
                        <p className='text-muted-foreground text-sm leading-relaxed'>
                            {t('admin.tickets.categories.help.managing.description')}
                        </p>
                    </TipCard>
                    <TipCard title={t('admin.tickets.categories.help.emails.title')} icon={Info}>
                        <p className='text-muted-foreground text-sm leading-relaxed'>
                            {t('admin.tickets.categories.help.emails.description')}
                        </p>
                    </TipCard>
                    <TipCard title={t('admin.tickets.categories.help.icons.title')} icon={HelpCircle} variant='warning'>
                        <p className='text-muted-foreground text-sm leading-relaxed'>
                            {t('admin.tickets.categories.help.icons.description')}
                        </p>
                    </TipCard>
                </TipGrid>
            </div>
            <WidgetRenderer widgets={getWidgets('admin-tickets-categories', 'bottom-of-page')} />
        </>
    );
}
