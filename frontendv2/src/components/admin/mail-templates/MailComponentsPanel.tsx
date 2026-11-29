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

import { useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { Copy, Layers, Pencil, Plus, RotateCcw, Search, Trash2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import {
    MailBlock,
    MailComponentRow,
    MailPlaceholder,
    MailPreviewResult,
    createBlock,
    ensureBlockIds,
    serializeBlocks,
} from '@/lib/mail-templates';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/featherui/Textarea';
import { Sheet, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { EditorMode, MailTemplateEditor } from '@/components/admin/mail-templates/MailTemplateEditor';

interface MailComponentsPanelProps {
    components: MailComponentRow[];
    loading: boolean;
    placeholders: MailPlaceholder[];
    openSlug?: string | null;
    onReload: () => Promise<void> | void;
    onCloseRequest?: () => void;
}

const starterComponentBlocks: MailBlock[] = [createBlock('text'), createBlock('button')];

export function MailComponentsPanel({
    components,
    loading,
    placeholders,
    openSlug,
    onReload,
    onCloseRequest,
}: MailComponentsPanelProps) {
    const { t } = useTranslation();
    const [query, setQuery] = useState('');
    const [editorOpen, setEditorOpen] = useState(false);
    const [editing, setEditing] = useState<MailComponentRow | null>(null);
    const [name, setName] = useState('');
    const [slug, setSlug] = useState('');
    const [description, setDescription] = useState('');
    const [blocks, setBlocks] = useState<MailBlock[]>(starterComponentBlocks);
    const [body, setBody] = useState('');
    const [mode, setMode] = useState<EditorMode>('builder');
    const [preview, setPreview] = useState<MailPreviewResult | null>(null);
    const [previewLoading, setPreviewLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const previewRequestId = useRef(0);
    const modeRef = useRef(mode);
    modeRef.current = mode;

    const filtered = useMemo(() => {
        const needle = query.trim().toLowerCase();
        if (!needle) return components;
        return components.filter((item) =>
            [item.name, item.slug, item.description].join(' ').toLowerCase().includes(needle),
        );
    }, [components, query]);

    const openCreate = () => {
        setEditing(null);
        setName('');
        setSlug('');
        setDescription('');
        setBlocks(ensureBlockIds(starterComponentBlocks));
        setBody('');
        setMode('builder');
        setPreview(null);
        setEditorOpen(true);
    };

    const openEdit = (item: MailComponentRow) => {
        setEditing(item);
        setName(item.name);
        setSlug(item.slug);
        setDescription(item.description);
        setBlocks(ensureBlockIds(item.blocks.length > 0 ? item.blocks : starterComponentBlocks));
        setBody(item.body);
        setMode(item.blocks.length > 0 ? 'builder' : 'html');
        setPreview(null);
        setEditorOpen(true);
    };

    useEffect(() => {
        if (!openSlug) return;
        const match = components.find((item) => item.slug === openSlug);
        if (match) {
            openEdit(match);
            onCloseRequest?.();
        }
    }, [openSlug, components, onCloseRequest]);

    const runPreview = async (nextBlocks = blocks, nextBody = body, nextMode = mode) => {
        const requestId = ++previewRequestId.current;
        setPreviewLoading(true);
        try {
            const { data } = await axios.post('/api/admin/mail-components/preview', {
                name,
                slug,
                body: nextMode === 'html' ? nextBody : undefined,
                blocks: nextMode === 'builder' ? serializeBlocks(nextBlocks) : undefined,
            });
            if (requestId !== previewRequestId.current || modeRef.current !== nextMode) {
                return;
            }
            if (data.success) {
                setPreview({
                    subject: name || slug,
                    html: data.data.html,
                    text: data.data.text,
                    source_html: data.data.source_html,
                    source_subject: '',
                    builder_supported: data.data.builder_supported,
                    blocks: data.data.blocks,
                    options: null,
                    placeholders: [],
                    unknown: [],
                    missing: [],
                    missing_components: data.data.missing_components,
                    component_cycles: data.data.component_cycles,
                });
                if (nextMode === 'builder' && modeRef.current === 'builder' && data.data.source_html) {
                    setBody(data.data.source_html);
                }
            }
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.components.preview_failed'));
        } finally {
            setPreviewLoading(false);
        }
    };

    useEffect(() => {
        if (!editorOpen) return;
        const timer = setTimeout(() => {
            void runPreview();
        }, 400);
        return () => clearTimeout(timer);
        // Intentionally depend on the editable fields only.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [editorOpen, blocks, body, mode, name, slug]);

    const handleSave = async () => {
        setSaving(true);
        try {
            if (mode === 'builder') {
                await runPreview();
            }
            const payload = {
                name,
                slug,
                description,
                blocks: mode === 'builder' ? serializeBlocks(blocks) : undefined,
                body: mode === 'html' ? body : undefined,
            };
            const request = editing
                ? axios.patch(`/api/admin/mail-components/${editing.id}`, payload)
                : axios.post('/api/admin/mail-components', payload);
            const { data } = await request;
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.components.save_failed'));
                return;
            }
            toast.success(
                t(editing ? 'admin.mail_templates.components.updated' : 'admin.mail_templates.components.created'),
            );
            setEditorOpen(false);
            await onReload();
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.components.save_failed'));
        } finally {
            setSaving(false);
        }
    };

    const handleDuplicate = async (item: MailComponentRow) => {
        try {
            const { data } = await axios.post(`/api/admin/mail-components/${item.id}/duplicate`);
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.components.duplicate_failed'));
                return;
            }
            toast.success(t('admin.mail_templates.components.duplicated'));
            await onReload();
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.components.duplicate_failed'));
        }
    };

    const handleReset = async (item: MailComponentRow) => {
        if (!window.confirm(t('admin.mail_templates.components.reset_confirm'))) return;
        try {
            const { data } = await axios.post(`/api/admin/mail-components/${item.id}/reset`);
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.components.reset_failed'));
                return;
            }
            toast.success(t('admin.mail_templates.components.reset'));
            await onReload();
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.components.reset_failed'));
        }
    };

    const handleDelete = async (item: MailComponentRow) => {
        if (item.locked) return;
        const used =
            item.used_by_count > 0
                ? t('admin.mail_templates.components.delete_in_use', {
                      count: String(item.used_by_count),
                      list: item.used_by.map((entry) => entry.name).join(', '),
                  })
                : t('admin.mail_templates.components.delete_confirm');
        if (!window.confirm(used)) return;
        try {
            const { data } = await axios.delete(`/api/admin/mail-components/${item.id}`, {
                params: item.used_by_count > 0 ? { force: 1 } : undefined,
                validateStatus: (status) => status < 500,
            });
            if (!data.success) {
                if (data.error_code === 'COMPONENT_IN_USE') {
                    const names = (data.data?.used_by ?? []).map((entry: { name: string }) => entry.name).join(', ');
                    const force = window.confirm(
                        t('admin.mail_templates.components.delete_in_use', {
                            count: String(data.data?.used_by?.length ?? 0),
                            list: names,
                        }),
                    );
                    if (!force) return;
                    const retry = await axios.delete(`/api/admin/mail-components/${item.id}`, { params: { force: 1 } });
                    if (!retry.data.success) {
                        toast.error(
                            getApiErrorMessageFromPayload(
                                retry.data,
                                t,
                                'admin.mail_templates.components.delete_failed',
                            ),
                        );
                        return;
                    }
                } else {
                    toast.error(
                        getApiErrorMessageFromPayload(data, t, 'admin.mail_templates.components.delete_failed'),
                    );
                    return;
                }
            }
            toast.success(t('admin.mail_templates.components.deleted'));
            await onReload();
        } catch (error: unknown) {
            toast.error(getApiErrorMessage(error, t, 'admin.mail_templates.components.delete_failed'));
        }
    };

    return (
        <div className='space-y-4'>
            <div className='fp-surface flex flex-col gap-4 rounded-2xl border p-4 sm:flex-row sm:items-center'>
                <div className='group relative w-full'>
                    <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                    <Input
                        className='h-11 w-full pl-10'
                        placeholder={t('admin.mail_templates.components.search')}
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                    />
                </div>
                <Button onClick={openCreate}>
                    <Plus className='mr-2 h-4 w-4' />
                    {t('admin.mail_templates.components.create')}
                </Button>
            </div>

            {loading ? (
                <TableSkeleton count={4} />
            ) : filtered.length > 0 ? (
                <ResourceTable>
                    {filtered.map((item) => (
                        <ResourceCard
                            key={item.id}
                            title={item.name}
                            subtitle={
                                <div className='text-muted-foreground flex flex-wrap items-center gap-2 text-xs'>
                                    <span className='font-mono'>{item.slug}</span>
                                    <span>{item.description}</span>
                                </div>
                            }
                            icon={Layers}
                            badges={[
                                {
                                    label: item.locked
                                        ? t('admin.mail_templates.components.builtin')
                                        : t('admin.mail_templates.components.custom'),
                                },
                                {
                                    label: t('admin.mail_templates.components.used_by', {
                                        count: String(item.used_by_count),
                                    }),
                                },
                            ]}
                            actions={
                                <div className='flex flex-wrap items-center gap-1'>
                                    <Button
                                        variant='ghost'
                                        size='sm'
                                        title={t('common.edit')}
                                        onClick={() => openEdit(item)}
                                    >
                                        <Pencil className='h-4 w-4' />
                                    </Button>
                                    <Button
                                        variant='ghost'
                                        size='sm'
                                        title={t('admin.mail_templates.duplicate')}
                                        onClick={() => void handleDuplicate(item)}
                                    >
                                        <Copy className='h-4 w-4' />
                                    </Button>
                                    {item.builtin && (
                                        <Button
                                            variant='ghost'
                                            size='sm'
                                            title={t('admin.mail_templates.reset_default')}
                                            onClick={() => void handleReset(item)}
                                        >
                                            <RotateCcw className='h-4 w-4' />
                                        </Button>
                                    )}
                                    {!item.locked && (
                                        <Button
                                            variant='ghost'
                                            size='sm'
                                            title={t('common.delete')}
                                            className='text-destructive hover:text-destructive hover:bg-destructive/10'
                                            onClick={() => void handleDelete(item)}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    )}
                                </div>
                            }
                        />
                    ))}
                </ResourceTable>
            ) : (
                <ListEmptyState
                    icon={Layers}
                    title={t('admin.mail_templates.components.empty')}
                    description={t('admin.mail_templates.components.empty_help')}
                    action={
                        <Button onClick={openCreate}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.mail_templates.components.create')}
                        </Button>
                    }
                    filtered={query.trim() !== ''}
                />
            )}

            <Sheet open={editorOpen} onOpenChange={setEditorOpen}>
                <SheetHeader>
                    <SheetTitle>
                        {editing
                            ? t('admin.mail_templates.components.edit_title', { name: editing.name })
                            : t('admin.mail_templates.components.create_title')}
                    </SheetTitle>
                    <SheetDescription>{t('admin.mail_templates.components.edit_description')}</SheetDescription>
                </SheetHeader>
                <div className='overflow-y-auto px-1 py-4'>
                    <div className='mb-4 grid gap-4 sm:grid-cols-2'>
                        <div className='space-y-2'>
                            <Label htmlFor='mail-component-name'>{t('admin.mail_templates.components.name')}</Label>
                            <Input
                                id='mail-component-name'
                                value={name}
                                onChange={(event) => setName(event.target.value)}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='mail-component-slug'>{t('admin.mail_templates.components.slug')}</Label>
                            <Input
                                id='mail-component-slug'
                                value={slug}
                                disabled={editing?.locked}
                                onChange={(event) => setSlug(event.target.value)}
                            />
                        </div>
                    </div>
                    <div className='mb-4 space-y-2'>
                        <Label htmlFor='mail-component-description'>
                            {t('admin.mail_templates.components.description')}
                        </Label>
                        <Textarea
                            id='mail-component-description'
                            value={description}
                            onChange={(event) => setDescription(event.target.value)}
                            rows={2}
                        />
                    </div>
                    <MailTemplateEditor
                        name={name}
                        subject=''
                        body={body}
                        mode={mode}
                        blocks={blocks}
                        hideNameAndSubject
                        placeholders={placeholders}
                        preview={preview}
                        previewLoading={previewLoading}
                        components={components}
                        excludeComponentSlug={editing?.slug ?? slug}
                        onNameChange={setName}
                        onSubjectChange={() => undefined}
                        onBodyChange={setBody}
                        onBlocksChange={setBlocks}
                        onModeChange={setMode}
                        onRequestPreview={() => void runPreview()}
                    />
                </div>
                <SheetFooter>
                    <Button variant='outline' onClick={() => setEditorOpen(false)}>
                        {t('common.cancel', { defaultValue: 'Cancel' })}
                    </Button>
                    <Button onClick={() => void handleSave()} disabled={saving || !name.trim()}>
                        {editing
                            ? t('admin.mail_templates.components.submit_update')
                            : t('admin.mail_templates.components.submit_create')}
                    </Button>
                </SheetFooter>
            </Sheet>
        </div>
    );
}
