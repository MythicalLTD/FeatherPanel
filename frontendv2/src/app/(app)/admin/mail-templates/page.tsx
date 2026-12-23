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

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { Copy, Eye, Mail, Plus, RotateCcw, Search, Send, FileText, Scale, Pencil, Trash2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import {
    createBlock,
    blockContentEquals,
    createComponentBlock,
    ensureBlockIds,
    serializeBlocks,
    newBlockId,
    MailBlock,
    MailCategory,
    MailComponentRow,
    MailPlaceholder,
    MailPreviewResult,
    MailTemplateMeta,
    MailTemplateRow,
} from '@/lib/mail-templates';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TipCard } from '@/components/featherui/TipCard';
import { ListPagination } from '@/components/featherui/ListPagination';
import { Label } from '@/components/ui/label';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Sheet, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import MailHtmlFrame from '@/components/common/MailHtmlFrame';
import { FeatherIDE } from '@/components/featherui/FeatherIDE';
import { EditorMode, fetchMailPreview, MailTemplateEditor } from '@/components/admin/mail-templates/MailTemplateEditor';
import { MailComponentsPanel } from '@/components/admin/mail-templates/MailComponentsPanel';
import { MailDeliveryPanel } from '@/components/admin/mail-templates/MailDeliveryPanel';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { useFormBaseline } from '@/hooks/useFormBaseline';
import { useDiscardConfirm } from '@/hooks/useUnsavedChangesGuard';

interface Pagination {
    total: number;
    hasNext: boolean;
    hasPrev: boolean;
    from: number;
    to: number;
}

const FILTERS_KEY = 'featherpanel_admin_mail_templates_filters_v2';
const FILTERS_DEFAULTS = {
    searchQuery: '',
    category: '',
    page: 1,
    pageSize: 50,
};

const starterBlocks: MailBlock[] = [
    createComponentBlock('default_header'),
    { id: newBlockId(), type: 'heading', text: 'Hello {first_name}', align: 'left' },
    { id: newBlockId(), type: 'text', text: 'Write the message you want to send from {app_name}.', align: 'left' },
    createBlock('button'),
    createComponentBlock('default_footer'),
];

export default function MailTemplatesPage() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [templates, setTemplates] = useState<MailTemplateRow[]>([]);
    const [categories, setCategories] = useState<MailCategory[]>([]);
    const [meta, setMeta] = useState<MailTemplateMeta | null>(null);
    const [section, setSection] = useState<'templates' | 'components' | 'delivery'>('templates');
    const [components, setComponents] = useState<MailComponentRow[]>([]);
    const [componentsLoading, setComponentsLoading] = useState(false);
    const [editComponentSlug, setEditComponentSlug] = useState<string | null>(null);
    const [saveAsBlock, setSaveAsBlock] = useState<MailBlock | null>(null);
    const [saveAsName, setSaveAsName] = useState('');
    const [saveAsSlug, setSaveAsSlug] = useState('');
    const [saveAsSaving, setSaveAsSaving] = useState(false);
    const { filters, patchFilters, hydrated, resetFilters, isFiltered } = usePersistedListFilters(
        FILTERS_KEY,
        FILTERS_DEFAULTS,
    );
    const { searchQuery, category, page, pageSize } = filters;
    const [pagination, setPagination] = useState<Pagination>({
        total: 0,
        hasNext: false,
        hasPrev: false,
        from: 0,
        to: 0,
    });
    const [debouncedSearchQuery, setDebouncedSearchQuery] = useState('');

    const [editorOpen, setEditorOpen] = useState(false);
    const [editorReady, setEditorReady] = useState(false);
    const [previewOpen, setPreviewOpen] = useState(false);
    const [massEmailOpen, setMassEmailOpen] = useState(false);
    const [testEmailOpen, setTestEmailOpen] = useState(false);
    const [selectedTemplate, setSelectedTemplate] = useState<MailTemplateRow | null>(null);

    const [formData, setFormData] = useState({ name: '', subject: '', body: '' });
    const [mode, setMode] = useState<EditorMode>('builder');
    const modeRef = useRef<EditorMode>(mode);
    modeRef.current = mode;
    const previewRequestId = useRef(0);
    const [blocks, setBlocks] = useState<MailBlock[]>(starterBlocks);
    const [preview, setPreview] = useState<MailPreviewResult | null>(null);
    const [previewLoading, setPreviewLoading] = useState(false);
    const { dirty: templateFormDirty, commit: commitTemplateForm } = useFormBaseline({ ...formData, mode, blocks });
    const guardClose = useDiscardConfirm(templateFormDirty, t('admin.mail_templates.messages.unsaved_confirm'));

    const [massEmailData, setMassEmailData] = useState({ subject: '', body: '' });
    const [testEmailData, setTestEmailData] = useState({ email: '', subject: '', body: '', name: '' });
    const [processing, setProcessing] = useState(false);
    const [refreshKey, setRefreshKey] = useState(0);
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-mail-templates');

    useEffect(() => {
        const timer = setTimeout(() => setDebouncedSearchQuery(searchQuery), 250);
        return () => clearTimeout(timer);
    }, [searchQuery]);

    const totalPages = Math.ceil(pagination.total / pageSize) || 1;

    const fetchTemplates = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get('/api/admin/mail-templates', {
                params: {
                    page,
                    limit: pageSize,
                    search: debouncedSearchQuery,
                    category: category || undefined,
                },
            });
            setLoadError(null);
            if (data.success) {
                setTemplates(data.data.templates || []);
                setCategories(data.data.categories || []);
                const apiPag = data.data.pagination;
                setPagination({
                    total: apiPag.total_records ?? 0,
                    hasNext: !!apiPag.has_next,
                    hasPrev: !!apiPag.has_prev,
                    from: apiPag.from ?? 0,
                    to: apiPag.to ?? 0,
                });
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.messages.fetch_failed'));
            }
        } catch (error: unknown) {
            setLoadError(getApiErrorMessage(error, t, 'admin.mail_templates.messages.fetch_failed'));
        } finally {
            setLoading(false);
        }
    }, [category, debouncedSearchQuery, page, pageSize, t]);

    useEffect(() => {
        if (!hydrated) return;
        void fetchTemplates();
    }, [fetchTemplates, hydrated, refreshKey]);

    const fetchComponents = useCallback(async () => {
        setComponentsLoading(true);
        try {
            const { data } = await axios.get('/api/admin/mail-components');
            if (data.success) {
                setComponents(data.data.components || []);
            }
        } catch {
            // The components tab can still be opened; actions will show errors.
        } finally {
            setComponentsLoading(false);
        }
    }, []);

    useEffect(() => {
        void fetchWidgets();
        void fetchComponents();
        void axios
            .get('/api/admin/mail-templates/meta')
            .then(({ data }) => {
                if (data.success) setMeta(data.data);
            })
            .catch(() => undefined);
    }, [fetchWidgets, fetchComponents]);

    const placeholdersFor = useCallback(
        (name: string): MailPlaceholder[] => {
            const match = meta?.templates.find((item) => item.name === name);
            return match?.placeholders ?? meta?.globals ?? [];
        },
        [meta],
    );

    const currentPlaceholders = useMemo(
        () => placeholdersFor(formData.name || selectedTemplate?.name || ''),
        [formData.name, placeholdersFor, selectedTemplate?.name],
    );

    const runPreview = useCallback(
        async (next?: { subject?: string; body?: string; blocks?: MailBlock[]; name?: string; mode?: EditorMode }) => {
            const nextMode = next?.mode ?? mode;
            const nextSubject = next?.subject ?? formData.subject;
            const nextBody = next?.body ?? formData.body;
            const nextBlocks = next?.blocks ?? blocks;
            const nextName = next?.name ?? formData.name;
            const requestId = ++previewRequestId.current;
            setPreviewLoading(true);
            try {
                const result = await fetchMailPreview({
                    name: nextName || undefined,
                    id: selectedTemplate?.id,
                    subject: nextSubject,
                    body: nextMode === 'html' ? nextBody : undefined,
                    blocks: nextMode === 'builder' ? serializeBlocks(nextBlocks) : undefined,
                    options: { title: nextSubject || '{app_name}' },
                });
                if (requestId !== previewRequestId.current) {
                    return result;
                }
                setPreview(result);
                if (nextMode === 'builder' && modeRef.current === 'builder' && result.source_html) {
                    setFormData((current) => ({ ...current, body: result.source_html }));
                }
                return result;
            } catch (error: unknown) {
                if (requestId === previewRequestId.current) {
                    toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.messages.preview_failed'));
                }
                return null;
            } finally {
                if (requestId === previewRequestId.current) {
                    setPreviewLoading(false);
                }
            }
        },
        [blocks, formData.body, formData.name, formData.subject, mode, selectedTemplate?.id, t],
    );

    useEffect(() => {
        if (!editorOpen || !editorReady) return;
        const timer = setTimeout(() => {
            void runPreview();
        }, 350);
        return () => clearTimeout(timer);
    }, [blocks, editorOpen, editorReady, formData.body, formData.subject, formData.name, mode, runPreview]);

    const closeEditor = (nextOpen: boolean) => {
        const guarded = guardClose((open: boolean) => {
            setEditorOpen(open);
            if (!open) {
                previewRequestId.current += 1;
                setSelectedTemplate(null);
                setPreview(null);
                setEditorReady(false);
            }
        });
        guarded(nextOpen);
    };

    const openCreate = () => {
        const empty = { name: '', subject: 'A message from {app_name}', body: '' };
        setSelectedTemplate(null);
        setFormData(empty);
        setBlocks(starterBlocks);
        setMode('builder');
        setPreview(null);
        commitTemplateForm({ ...empty, mode: 'builder', blocks: starterBlocks });
        setEditorReady(true);
        setEditorOpen(true);
    };

    const openEdit = async (template: MailTemplateRow) => {
        const loaded = { name: template.name, subject: template.subject, body: template.body };
        previewRequestId.current += 1;
        setSelectedTemplate(template);
        setFormData(loaded);
        setPreview(null);
        setEditorReady(false);
        setEditorOpen(true);
        try {
            const result = await fetchMailPreview({
                name: template.name,
                id: template.id,
                subject: template.subject,
                body: template.body,
            });
            setPreview(result);
            if (result.builder_supported && result.blocks && result.blocks.length > 0) {
                const nextBlocks = ensureBlockIds(result.blocks);
                setBlocks(nextBlocks);
                setMode('builder');
                commitTemplateForm({ ...loaded, mode: 'builder', blocks: nextBlocks });
            } else {
                setBlocks([]);
                setMode('html');
                commitTemplateForm({ ...loaded, mode: 'html', blocks: [] });
            }
        } catch {
            setBlocks([]);
            setMode('html');
            commitTemplateForm({ ...loaded, mode: 'html', blocks: [] });
        } finally {
            setEditorReady(true);
        }
    };

    const openPreview = async (template: MailTemplateRow) => {
        setSelectedTemplate(template);
        setPreviewOpen(true);
        try {
            const result = await fetchMailPreview({
                name: template.name,
                id: template.id,
                subject: template.subject,
                body: template.body,
            });
            setPreview(result);
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.messages.preview_failed'));
        }
    };

    const compiledBody = async (): Promise<string | null> => {
        if (mode === 'html') return formData.body;
        const result = await runPreview({
            mode: 'builder',
            blocks,
            subject: formData.subject,
            body: formData.body,
            name: formData.name,
        });
        return result?.source_html ?? null;
    };

    const handleSave = async (event: React.FormEvent) => {
        event.preventDefault();
        setProcessing(true);
        try {
            const body = await compiledBody();
            if (!body) {
                toast.error(t('admin.mail_templates.messages.save_failed'));
                return;
            }
            const payload = { ...formData, body };
            if (selectedTemplate) {
                const { data } = await axios.patch(`/api/admin/mail-templates/${selectedTemplate.id}`, payload);
                if (!data.success) {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.messages.update_failed'));
                    return;
                }
                toast.success(t('admin.mail_templates.messages.updated'));
            } else {
                const { data } = await axios.post('/api/admin/mail-templates', payload);
                if (!data.success) {
                    toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.messages.create_failed'));
                    return;
                }
                toast.success(t('admin.mail_templates.messages.created'));
            }
            commitTemplateForm({ ...formData, body, mode, blocks });
            setEditorOpen(false);
            setRefreshKey((value) => value + 1);
        } catch (error: unknown) {
            toast.error(
                getApiErrorMessage(
                    error,
                    t,
                    selectedTemplate
                        ? 'admin.mail_templates.messages.update_failed'
                        : 'admin.mail_templates.messages.create_failed',
                ),
            );
        } finally {
            setProcessing(false);
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm(t('admin.mail_templates.messages.delete_confirm'))) return;
        try {
            const { data } = await axios.delete(`/api/admin/mail-templates/${id}`);
            if (data.success) {
                toast.success(t('admin.mail_templates.messages.deleted'));
                setRefreshKey((value) => value + 1);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.messages.delete_failed'));
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.messages.delete_failed'));
        }
    };

    const handleReset = async (template: MailTemplateRow) => {
        if (!confirm(t('admin.mail_templates.messages.reset_confirm'))) return;
        try {
            const { data } = await axios.post(`/api/admin/mail-templates/${template.id}/reset`);
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.messages.reset_failed'));
                return;
            }
            toast.success(t('admin.mail_templates.messages.reset'));
            setRefreshKey((value) => value + 1);
            if (editorOpen && selectedTemplate?.id === template.id && data.data?.template) {
                const next = data.data.template as MailTemplateRow;
                setSelectedTemplate(next);
                setFormData({ name: next.name, subject: next.subject, body: next.body });
                const result = await fetchMailPreview({
                    name: next.name,
                    id: next.id,
                    subject: next.subject,
                    body: next.body,
                });
                setPreview(result);
                setBlocks(ensureBlockIds(result.blocks ?? []));
                setMode(result.builder_supported ? 'builder' : 'html');
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.messages.reset_failed'));
        }
    };

    const handleDuplicate = async (template: MailTemplateRow) => {
        try {
            const { data } = await axios.post(`/api/admin/mail-templates/${template.id}/duplicate`);
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.messages.duplicate_failed'));
                return;
            }
            toast.success(t('admin.mail_templates.messages.duplicated'));
            setRefreshKey((value) => value + 1);
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.messages.duplicate_failed'));
        }
    };

    const handleSendMassEmail = async (event: React.FormEvent) => {
        event.preventDefault();
        setProcessing(true);
        try {
            const { data } = await axios.post('/api/admin/mail-templates/mass-email', massEmailData);
            if (data.success) {
                toast.success(t('admin.mail_templates.messages.mass_email_queued', { count: data.data.queued_count }));
                setMassEmailOpen(false);
                setMassEmailData({ subject: '', body: '' });
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.messages.mass_email_failed'));
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.messages.mass_email_failed'));
        } finally {
            setProcessing(false);
        }
    };

    const handleSendTestEmail = async (event: React.FormEvent) => {
        event.preventDefault();
        setProcessing(true);
        try {
            const payload = editorOpen
                ? {
                      email: testEmailData.email,
                      subject: formData.subject,
                      body: (await compiledBody()) ?? formData.body,
                      name: formData.name,
                  }
                : testEmailData;
            const { data } = await axios.post('/api/admin/mail-templates/test-email', payload);
            if (data.success) {
                toast.success(t('admin.mail_templates.messages.test_email_sent'));
                setTestEmailOpen(false);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.messages.test_email_failed'));
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.messages.test_email_failed'));
        } finally {
            setProcessing(false);
        }
    };

    return (
        <div className='space-y-6 duration-500'>
            <WidgetRenderer widgets={getWidgets('admin-mail-templates', 'top-of-page')} />
            <PageHeader
                title={t('admin.mail_templates.title')}
                description={t('admin.mail_templates.subtitle')}
                icon={Mail}
                actions={
                    <div className='flex flex-wrap gap-2'>
                        <Button variant='outline' onClick={() => setTestEmailOpen(true)}>
                            <Mail className='mr-2 h-4 w-4' />
                            {t('admin.mail_templates.send_test_email')}
                        </Button>
                        <Button variant='outline' onClick={() => setMassEmailOpen(true)}>
                            <Send className='mr-2 h-4 w-4' />
                            {t('admin.mail_templates.send_mass_email')}
                        </Button>
                        <Button onClick={openCreate}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.mail_templates.create')}
                        </Button>
                    </div>
                }
            />
            <WidgetRenderer widgets={getWidgets('admin-mail-templates', 'after-header')} />

            <div className='bg-muted/40 inline-flex rounded-lg p-1'>
                <Button
                    type='button'
                    size='sm'
                    variant={section === 'templates' ? 'selected' : 'ghost'}
                    onClick={() => setSection('templates')}
                >
                    {t('admin.mail_templates.tabs.templates')}
                </Button>
                <Button
                    type='button'
                    size='sm'
                    variant={section === 'components' ? 'selected' : 'ghost'}
                    onClick={() => setSection('components')}
                >
                    {t('admin.mail_templates.tabs.components')}
                </Button>
                <Button
                    type='button'
                    size='sm'
                    variant={section === 'delivery' ? 'selected' : 'ghost'}
                    onClick={() => setSection('delivery')}
                >
                    {t('admin.mail_templates.tabs.delivery')}
                </Button>
            </div>

            {section === 'delivery' ? (
                <MailDeliveryPanel />
            ) : section === 'components' ? (
                <MailComponentsPanel
                    components={components}
                    loading={componentsLoading}
                    placeholders={meta?.globals ?? []}
                    openSlug={editComponentSlug}
                    onReload={fetchComponents}
                    onCloseRequest={() => setEditComponentSlug(null)}
                />
            ) : (
                <>
                    <div className='flex flex-col gap-3'>
                        <div className='group relative w-full'>
                            <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                            <Input
                                className='w-full pl-9'
                                placeholder={t('admin.mail_templates.search_placeholder')}
                                aria-label={t('admin.mail_templates.search_placeholder')}
                                value={searchQuery}
                                onChange={(event) => patchFilters({ searchQuery: event.target.value, page: 1 })}
                            />
                        </div>
                        {categories.length > 0 && (
                            <div className='flex flex-wrap gap-2'>
                                <Button
                                    size='sm'
                                    variant={category === '' ? 'selected' : 'outline'}
                                    onClick={() => patchFilters({ category: '', page: 1 })}
                                >
                                    {t('admin.mail_templates.all_categories')}
                                </Button>
                                {categories.map((item) => (
                                    <Button
                                        key={item.id}
                                        size='sm'
                                        variant={category === item.id ? 'selected' : 'outline'}
                                        onClick={() => patchFilters({ category: item.id, page: 1 })}
                                    >
                                        {item.label}
                                    </Button>
                                ))}
                            </div>
                        )}
                    </div>

                    <WidgetRenderer widgets={getWidgets('admin-mail-templates', 'before-list')} />

                    {pagination.total > pageSize && !loading && (
                        <ListPagination
                            page={page}
                            totalPages={totalPages}
                            onPageChange={(nextPage) => patchFilters({ page: nextPage })}
                            className='mb-4'
                        />
                    )}

                    {loading ? (
                        <TableSkeleton count={5} />
                    ) : templates.length > 0 ? (
                        <ResourceTable>
                            {templates.map((template) => (
                                <ResourceCard
                                    key={template.id}
                                    title={template.label || template.name}
                                    subtitle={
                                        <div className='text-muted-foreground flex flex-wrap items-center gap-2 text-xs'>
                                            <span className='font-mono'>{template.name}</span>
                                            <span>{template.subject}</span>
                                        </div>
                                    }
                                    icon={Mail}
                                    badges={[
                                        {
                                            label: template.category || 'custom',
                                            className: 'bg-primary/10 text-primary border-primary/20 capitalize',
                                        },
                                        ...(template.unknown_placeholders && template.unknown_placeholders.length > 0
                                            ? [
                                                  {
                                                      label: t('admin.mail_templates.unknown_badge'),
                                                      className:
                                                          'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
                                                  },
                                              ]
                                            : []),
                                    ]}
                                    actions={
                                        <div className='flex flex-wrap items-center gap-1'>
                                            <Button
                                                variant='ghost'
                                                size='sm'
                                                title={t('common.preview')}
                                                onClick={() => void openPreview(template)}
                                            >
                                                <Eye className='h-4 w-4' />
                                            </Button>
                                            <Button
                                                variant='ghost'
                                                size='sm'
                                                title={t('common.edit')}
                                                onClick={() => void openEdit(template)}
                                            >
                                                <Pencil className='h-4 w-4' />
                                            </Button>
                                            <Button
                                                variant='ghost'
                                                size='sm'
                                                title={t('admin.mail_templates.duplicate')}
                                                onClick={() => void handleDuplicate(template)}
                                            >
                                                <Copy className='h-4 w-4' />
                                            </Button>
                                            {template.has_default && (
                                                <Button
                                                    variant='ghost'
                                                    size='sm'
                                                    title={t('admin.mail_templates.reset_default')}
                                                    onClick={() => void handleReset(template)}
                                                >
                                                    <RotateCcw className='h-4 w-4' />
                                                </Button>
                                            )}
                                            <Button
                                                variant='ghost'
                                                size='sm'
                                                title={t('common.delete')}
                                                className='hover:text-destructive hover:bg-destructive/10'
                                                onClick={() => void handleDelete(template.id)}
                                            >
                                                <Trash2 className='h-4 w-4' />
                                            </Button>
                                        </div>
                                    }
                                    description={
                                        <p className='text-muted-foreground mt-2 line-clamp-2 text-sm'>
                                            {template.description}
                                        </p>
                                    }
                                />
                            ))}
                        </ResourceTable>
                    ) : loadError ? (
                        <ErrorState message={loadError} onRetry={() => void fetchTemplates()} />
                    ) : (
                        <ListEmptyState
                            icon={Mail}
                            title={t('emptyStates.mailTemplates.title')}
                            description={t('emptyStates.mailTemplates.description')}
                            action={
                                <Button onClick={openCreate}>
                                    <Plus className='mr-2 h-4 w-4' />
                                    {t('admin.mail_templates.create')}
                                </Button>
                            }
                            filtered={isFiltered}
                            onClearFilters={resetFilters}
                        />
                    )}

                    {pagination.total > pageSize && !loading && (
                        <ListPagination
                            page={page}
                            totalPages={totalPages}
                            onPageChange={(nextPage) => patchFilters({ page: nextPage })}
                        />
                    )}

                    <div className='border-border/50 grid grid-cols-1 gap-6 border-t pt-6 md:grid-cols-2 lg:grid-cols-3'>
                        <TipCard title={t('admin.mail_templates.help.what_is.title')} icon={FileText}>
                            <p className='text-muted-foreground text-sm leading-relaxed'>
                                {t('admin.mail_templates.help.what_is.description')}
                            </p>
                        </TipCard>
                        <TipCard title={t('admin.mail_templates.help.mass_email.title')} icon={Send}>
                            <p className='text-muted-foreground text-sm leading-relaxed'>
                                {t('admin.mail_templates.help.mass_email.description')}
                            </p>
                        </TipCard>
                        <TipCard title={t('admin.mail_templates.help.legal.title')} icon={Scale}>
                            <p className='text-muted-foreground text-sm leading-relaxed'>
                                {t('admin.mail_templates.help.legal.description')}
                            </p>
                        </TipCard>
                    </div>
                </>
            )}

            <Sheet open={editorOpen} onOpenChange={closeEditor} className='max-w-7xl'>
                <form onSubmit={(event) => void handleSave(event)} className='flex h-full flex-col'>
                    <SheetHeader>
                        <SheetTitle>
                            {selectedTemplate
                                ? t('admin.mail_templates.form.edit_title')
                                : t('admin.mail_templates.form.create_title')}
                        </SheetTitle>
                        <SheetDescription>
                            {selectedTemplate
                                ? t('admin.mail_templates.form.edit_description', { name: selectedTemplate.name })
                                : t('admin.mail_templates.form.create_description')}
                        </SheetDescription>
                    </SheetHeader>
                    <div className='flex-1 overflow-y-auto px-1 py-4'>
                        <MailTemplateEditor
                            name={formData.name}
                            subject={formData.subject}
                            body={formData.body}
                            mode={mode}
                            blocks={blocks}
                            nameLocked={!!selectedTemplate?.has_default}
                            placeholders={currentPlaceholders}
                            blockTypes={meta?.block_types}
                            preview={preview}
                            previewLoading={previewLoading}
                            components={components}
                            onEditComponent={(slug) => {
                                setSection('components');
                                setEditComponentSlug(slug);
                            }}
                            onSaveAsComponent={(block) => {
                                setSaveAsBlock(block);
                                setSaveAsName(
                                    block.type === 'text' || block.type === 'heading'
                                        ? (block.text || '').slice(0, 40) || block.type
                                        : block.type,
                                );
                                setSaveAsSlug('');
                            }}
                            onNameChange={(value) => setFormData((current) => ({ ...current, name: value }))}
                            onSubjectChange={(value) => setFormData((current) => ({ ...current, subject: value }))}
                            onBodyChange={(value) => setFormData((current) => ({ ...current, body: value }))}
                            onBlocksChange={(next) => setBlocks(ensureBlockIds(next))}
                            onModeChange={setMode}
                            onRequestPreview={() => void runPreview()}
                        />
                    </div>
                    <SheetFooter className='mt-0 gap-2 pt-4'>
                        <Button type='button' variant='outline' onClick={() => setTestEmailOpen(true)}>
                            {t('admin.mail_templates.send_test_email')}
                        </Button>
                        {selectedTemplate?.has_default && (
                            <Button type='button' variant='outline' onClick={() => void handleReset(selectedTemplate)}>
                                {t('admin.mail_templates.reset_default')}
                            </Button>
                        )}
                        <Button type='submit' disabled={processing}>
                            {selectedTemplate
                                ? t('admin.mail_templates.form.submit_update')
                                : t('admin.mail_templates.form.submit_create')}
                        </Button>
                    </SheetFooter>
                </form>
            </Sheet>

            <Sheet open={previewOpen} onOpenChange={setPreviewOpen} className='max-w-4xl'>
                <SheetHeader>
                    <SheetTitle>
                        {t('admin.mail_templates.form.preview_title', {
                            name: selectedTemplate?.label || selectedTemplate?.name || '',
                        })}
                    </SheetTitle>
                    <SheetDescription>{preview?.subject || selectedTemplate?.subject}</SheetDescription>
                </SheetHeader>
                <div className='py-4'>
                    <MailHtmlFrame
                        html={preview?.html || selectedTemplate?.body || ''}
                        title={t('admin.mail_templates.preview_frame')}
                        className='min-h-[480px] rounded-lg'
                    />
                </div>
            </Sheet>

            <Sheet open={massEmailOpen} onOpenChange={setMassEmailOpen} className='max-w-4xl'>
                <form onSubmit={(event) => void handleSendMassEmail(event)}>
                    <SheetHeader>
                        <SheetTitle>{t('admin.mail_templates.form.mass_email_title')}</SheetTitle>
                        <SheetDescription>{t('admin.mail_templates.form.mass_email_description')}</SheetDescription>
                    </SheetHeader>
                    <div className='space-y-4 py-4'>
                        <Alert>
                            <AlertTitle>{t('admin.mail_templates.messages.mass_email_warning_title')}</AlertTitle>
                            <AlertDescription>{t('admin.mail_templates.messages.mass_email_warning')}</AlertDescription>
                        </Alert>
                        <div className='space-y-2'>
                            <Label htmlFor='mass-subject'>{t('admin.mail_templates.form.subject')}</Label>
                            <Input
                                id='mass-subject'
                                value={massEmailData.subject}
                                onChange={(event) =>
                                    setMassEmailData({ ...massEmailData, subject: event.target.value })
                                }
                                required
                            />
                        </div>
                        <FeatherIDE
                            height='360px'
                            defaultLanguage='html'
                            value={massEmailData.body}
                            onChange={(value) => setMassEmailData({ ...massEmailData, body: value || '' })}
                            title={t('admin.mail_templates.editor.html')}
                        />
                    </div>
                    <SheetFooter>
                        <Button type='submit' disabled={processing}>
                            {t('admin.mail_templates.form.send')}
                        </Button>
                    </SheetFooter>
                </form>
            </Sheet>

            <Sheet open={testEmailOpen} onOpenChange={setTestEmailOpen}>
                <form onSubmit={(event) => void handleSendTestEmail(event)}>
                    <SheetHeader>
                        <SheetTitle>{t('admin.mail_templates.form.test_email_title')}</SheetTitle>
                        <SheetDescription>{t('admin.mail_templates.form.test_email_description')}</SheetDescription>
                    </SheetHeader>
                    <div className='space-y-4 py-4'>
                        <div className='space-y-2'>
                            <Label htmlFor='test-email'>{t('admin.mail_templates.form.test_email_address')}</Label>
                            <Input
                                id='test-email'
                                type='email'
                                value={testEmailData.email}
                                onChange={(event) => setTestEmailData({ ...testEmailData, email: event.target.value })}
                                required
                            />
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.mail_templates.form.test_email_help')}
                            </p>
                        </div>
                        {!editorOpen && (
                            <>
                                <div className='space-y-2'>
                                    <Label htmlFor='test-subject'>{t('admin.mail_templates.form.subject')}</Label>
                                    <Input
                                        id='test-subject'
                                        value={testEmailData.subject}
                                        onChange={(event) =>
                                            setTestEmailData({ ...testEmailData, subject: event.target.value })
                                        }
                                        required
                                    />
                                </div>
                                <FeatherIDE
                                    height='280px'
                                    defaultLanguage='html'
                                    value={testEmailData.body}
                                    onChange={(value) => setTestEmailData({ ...testEmailData, body: value || '' })}
                                    title={t('admin.mail_templates.editor.html')}
                                />
                            </>
                        )}
                    </div>
                    <SheetFooter>
                        <Button type='submit' disabled={processing}>
                            {t('admin.mail_templates.form.send_test')}
                        </Button>
                    </SheetFooter>
                </form>
            </Sheet>

            <Sheet
                open={!!saveAsBlock}
                onOpenChange={(open) => {
                    if (!open) setSaveAsBlock(null);
                }}
                className='max-w-md'
            >
                <SheetHeader>
                    <SheetTitle>{t('admin.mail_templates.builder.save_as_component')}</SheetTitle>
                    <SheetDescription>{t('admin.mail_templates.components.save_as_help')}</SheetDescription>
                </SheetHeader>
                <div className='space-y-4 px-1 py-4'>
                    <div className='space-y-2'>
                        <Label htmlFor='save-as-component-name'>{t('admin.mail_templates.components.name')}</Label>
                        <Input
                            id='save-as-component-name'
                            value={saveAsName}
                            onChange={(event) => setSaveAsName(event.target.value)}
                        />
                    </div>
                    <div className='space-y-2'>
                        <Label htmlFor='save-as-component-slug'>{t('admin.mail_templates.components.slug')}</Label>
                        <Input
                            id='save-as-component-slug'
                            value={saveAsSlug}
                            onChange={(event) => setSaveAsSlug(event.target.value)}
                            placeholder={t('admin.mail_templates.components.slug_placeholder')}
                        />
                    </div>
                </div>
                <SheetFooter>
                    <Button type='button' variant='outline' onClick={() => setSaveAsBlock(null)}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type='button'
                        disabled={saveAsSaving || !saveAsName.trim() || !saveAsBlock}
                        onClick={async () => {
                            if (!saveAsBlock) return;
                            setSaveAsSaving(true);
                            try {
                                const { data } = await axios.post('/api/admin/mail-components', {
                                    name: saveAsName.trim(),
                                    slug: saveAsSlug.trim(),
                                    blocks: serializeBlocks([saveAsBlock]),
                                });
                                if (!data.success) {
                                    toast.error(
                                        getApiErrorMessageFromPayload(
                                            data,
                                            t,
                                            'admin.mail_templates.components.save_failed',
                                        ),
                                    );
                                    return;
                                }
                                const slug = data.data.component.slug as string;
                                const sourceBlock = saveAsBlock;
                                const sourceId = sourceBlock.id;
                                const replaced = Boolean(
                                    sourceId &&
                                    blocks.some(
                                        (block) => block.id === sourceId && blockContentEquals(block, sourceBlock),
                                    ),
                                );
                                if (replaced) {
                                    setBlocks((current) => {
                                        const match = current.find((block) => sourceId && block.id === sourceId);
                                        if (!match || !blockContentEquals(match, sourceBlock)) {
                                            return current;
                                        }
                                        return current.map((block) =>
                                            sourceId && block.id === sourceId
                                                ? { id: block.id, type: 'component' as const, slug }
                                                : block,
                                        );
                                    });
                                }
                                toast.success(
                                    t(
                                        replaced
                                            ? 'admin.mail_templates.components.created'
                                            : 'admin.mail_templates.components.created_not_replaced',
                                    ),
                                );
                                setSaveAsBlock(null);
                                await fetchComponents();
                            } catch (error: unknown) {
                                toast.error(
                                    getApiErrorMessage(error, t, 'admin.mail_templates.components.save_failed'),
                                );
                            } finally {
                                setSaveAsSaving(false);
                            }
                        }}
                    >
                        {t('admin.mail_templates.components.submit_create')}
                    </Button>
                </SheetFooter>
            </Sheet>
        </div>
    );
}
