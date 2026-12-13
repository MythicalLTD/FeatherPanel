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

import { useCallback, useEffect, useRef, useState } from 'react';
import type { OnMount } from '@monaco-editor/react';
import axios from 'axios';
import { Monitor, Smartphone } from 'lucide-react';
import MailHtmlFrame from '@/components/common/MailHtmlFrame';
import { FeatherIDE } from '@/components/featherui/FeatherIDE';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Label } from '@/components/ui/label';
import { MailTemplateBuilder } from '@/components/admin/mail-templates/MailTemplateBuilder';
import { PlaceholderPicker } from '@/components/admin/mail-templates/PlaceholderPicker';
import {
    MailBlock,
    MailBlockType,
    MailComponentRow,
    MailPlaceholder,
    MailPreviewResult,
    createBlock,
    createComponentBlock,
    ensureBlockIds,
    newBlockId,
    insertAtCursor,
} from '@/lib/mail-templates';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

export type EditorMode = 'builder' | 'html';

interface MailTemplateEditorProps {
    name: string;
    subject: string;
    body: string;
    mode: EditorMode;
    blocks: MailBlock[];
    nameLocked?: boolean;
    placeholders: MailPlaceholder[];
    blockTypes?: MailBlockType[];
    preview: MailPreviewResult | null;
    previewLoading?: boolean;
    components?: MailComponentRow[];
    excludeComponentSlug?: string;
    hideNameAndSubject?: boolean;
    onNameChange: (value: string) => void;
    onSubjectChange: (value: string) => void;
    onBodyChange: (value: string) => void;
    onBlocksChange: (blocks: MailBlock[]) => void;
    onModeChange: (mode: EditorMode) => void;
    onRequestPreview: () => void;
    onEditComponent?: (slug: string) => void;
    onSaveAsComponent?: (block: MailBlock) => void;
}

export function MailTemplateEditor({
    name,
    subject,
    body,
    mode,
    blocks,
    nameLocked = false,
    placeholders,
    blockTypes,
    preview,
    previewLoading = false,
    components = [],
    excludeComponentSlug,
    hideNameAndSubject = false,
    onNameChange,
    onSubjectChange,
    onBodyChange,
    onBlocksChange,
    onModeChange,
    onRequestPreview,
    onEditComponent,
    onSaveAsComponent,
}: MailTemplateEditorProps) {
    const { t } = useTranslation();
    const [viewport, setViewport] = useState<'desktop' | 'mobile'>('desktop');
    const [customHtmlWarning, setCustomHtmlWarning] = useState(false);
    const focusPath = useRef(hideNameAndSubject ? (mode === 'html' ? 'html' : 'builder') : 'subject');
    const subjectRef = useRef<HTMLInputElement | null>(null);
    const monacoRef = useRef<Parameters<OnMount>[0] | null>(null);

    useEffect(() => {
        setCustomHtmlWarning(mode === 'html' && !preview?.builder_supported && blocks.length === 0);
    }, [mode, preview?.builder_supported, blocks.length]);

    const handleModeChange = (next: EditorMode) => {
        if (next === 'builder' && mode === 'html') {
            const reusableBlocks = preview?.builder_supported && preview.source_html === body ? preview.blocks : null;
            if (reusableBlocks && reusableBlocks.length > 0) {
                onBlocksChange(ensureBlockIds(reusableBlocks));
            } else {
                const confirmed = window.confirm(t('admin.mail_templates.editor.custom_html_confirm'));
                if (!confirmed) {
                    setCustomHtmlWarning(true);
                    return;
                }
                onBlocksChange([
                    createComponentBlock('default_header'),
                    { id: newBlockId(), type: 'heading', text: 'Hello {first_name}', align: 'left' },
                    {
                        id: newBlockId(),
                        type: 'text',
                        text: 'Write the message you want to send from {app_name}.',
                        align: 'left',
                    },
                    createBlock('button'),
                    createComponentBlock('default_footer'),
                ]);
            }
        }
        if (next === 'html' && mode === 'builder' && preview?.source_html) {
            onBodyChange(preview.source_html);
        }
        if (hideNameAndSubject) {
            focusPath.current = next === 'html' ? 'html' : 'builder';
        }
        onModeChange(next);
    };

    const insertToken = useCallback(
        (token: string) => {
            let path = focusPath.current;
            if (hideNameAndSubject && path === 'subject') {
                path = mode === 'html' ? 'html' : 'builder';
            }
            if (mode === 'builder' && path === 'html') {
                path = 'builder';
            }
            if (path === 'subject') {
                const field = subjectRef.current;
                const start = field?.selectionStart ?? subject.length;
                const end = field?.selectionEnd ?? start;
                const { next, caret } = insertAtCursor(subject, token, start, end);
                onSubjectChange(next);
                requestAnimationFrame(() => {
                    field?.focus();
                    field?.setSelectionRange(caret, caret);
                });
                return;
            }
            if (path === 'html' && mode === 'html') {
                const editor = monacoRef.current;
                if (editor) {
                    const selection = editor.getSelection();
                    if (selection) {
                        editor.executeEdits('placeholder', [
                            {
                                range: selection,
                                text: token,
                                forceMoveMarkers: true,
                            },
                        ]);
                        editor.focus();
                        onBodyChange(editor.getValue());
                        return;
                    }
                }
                onBodyChange(body + token);
                return;
            }
            if (
                token.startsWith('{component:') &&
                token.endsWith('}') &&
                !path.startsWith('block:') &&
                path !== 'html' &&
                path !== 'subject'
            ) {
                const slug = token.slice('{component:'.length, -1);
                if (slug) {
                    onBlocksChange([...blocks, createComponentBlock(slug)]);
                }
                return;
            }
            if (path.startsWith('block:')) {
                const parts = path.split(':');
                const target = parts[1];
                const field = parts.slice(2).join(':');
                const next = blocks.map((block, i) => {
                    const matches = block.id ? block.id === target : String(i) === target;
                    return matches ? insertIntoBlock(block, field, token) : block;
                });
                onBlocksChange(next);
                return;
            }
            if (path === 'builder' && mode === 'builder') {
                const index = [...blocks]
                    .map((block, i) => ({ block, i }))
                    .reverse()
                    .find(
                        ({ block }) =>
                            block.type === 'text' ||
                            block.type === 'heading' ||
                            block.type === 'alert' ||
                            block.type === 'footer',
                    )?.i;
                if (index !== undefined) {
                    const target = blocks[index];
                    onBlocksChange(
                        blocks.map((block, i) => (i === index ? insertIntoBlock(block, 'text', token) : block)),
                    );
                    focusPath.current = `block:${target.id ?? index}:text`;
                }
            }
        },
        [body, blocks, hideNameAndSubject, mode, onBlocksChange, onBodyChange, onSubjectChange, subject],
    );

    return (
        <div className='grid gap-6 lg:grid-cols-[minmax(0,1.1fr)_minmax(320px,0.9fr)]'>
            <div className='space-y-4'>
                {!hideNameAndSubject && (
                    <div className='grid gap-4 sm:grid-cols-2'>
                        <div className='space-y-2'>
                            <Label htmlFor='mail-template-name'>{t('admin.mail_templates.form.name')}</Label>
                            <Input
                                id='mail-template-name'
                                value={name}
                                disabled={nameLocked}
                                onChange={(event) => onNameChange(event.target.value)}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='mail-template-subject'>{t('admin.mail_templates.form.subject')}</Label>
                            <Input
                                id='mail-template-subject'
                                ref={subjectRef}
                                value={subject}
                                onChange={(event) => onSubjectChange(event.target.value)}
                                onFocus={() => {
                                    focusPath.current = 'subject';
                                }}
                            />
                        </div>
                    </div>
                )}

                <div className='flex flex-wrap items-center gap-2'>
                    <div className='bg-muted/40 inline-flex rounded-lg p-1'>
                        <Button
                            type='button'
                            size='sm'
                            variant={mode === 'builder' ? 'selected' : 'ghost'}
                            onClick={() => handleModeChange('builder')}
                        >
                            {t('admin.mail_templates.editor.visual')}
                        </Button>
                        <Button
                            type='button'
                            size='sm'
                            variant={mode === 'html' ? 'selected' : 'ghost'}
                            onClick={() => handleModeChange('html')}
                        >
                            {t('admin.mail_templates.editor.html')}
                        </Button>
                    </div>
                    <Button type='button' size='sm' variant='outline' onClick={onRequestPreview}>
                        {t('admin.mail_templates.editor.refresh_preview')}
                    </Button>
                </div>

                {(preview?.missing_components?.length ?? 0) > 0 && (
                    <div className='rounded-lg border px-3 py-2 text-sm'>
                        {t('admin.mail_templates.editor.missing_components', {
                            list: (preview?.missing_components ?? []).join(', '),
                        })}
                    </div>
                )}

                {customHtmlWarning && (
                    <div className='rounded-lg border border-amber-500/25 bg-amber-500/10 px-3 py-2 text-sm text-amber-700 dark:text-amber-400'>
                        {t('admin.mail_templates.editor.custom_html_warning')}
                    </div>
                )}

                {mode === 'builder' ? (
                    <MailTemplateBuilder
                        blocks={blocks}
                        blockTypes={blockTypes}
                        components={components}
                        excludeComponentSlug={excludeComponentSlug}
                        onChange={onBlocksChange}
                        onFocusField={(path) => {
                            focusPath.current = path;
                        }}
                        onEditComponent={onEditComponent}
                        onSaveAsComponent={onSaveAsComponent}
                    />
                ) : (
                    <div
                        onFocusCapture={() => {
                            focusPath.current = 'html';
                        }}
                    >
                        <FeatherIDE
                            height='520px'
                            defaultLanguage='html'
                            value={body}
                            onChange={(value) => onBodyChange(value || '')}
                            onMount={(editor) => {
                                monacoRef.current = editor;
                            }}
                            title={t('admin.mail_templates.editor.html')}
                        />
                    </div>
                )}

                <PlaceholderPicker
                    placeholders={placeholders}
                    unknown={preview?.unknown}
                    components={components}
                    onInsert={insertToken}
                />
            </div>

            <div className='space-y-3'>
                <div className='flex items-center justify-between gap-2'>
                    <div>
                        <p className='text-sm font-medium'>{t('admin.mail_templates.editor.live_preview')}</p>
                        <p className='text-muted-foreground text-xs'>
                            {t('admin.mail_templates.editor.live_preview_help')}
                            {previewLoading ? ` ${t('admin.mail_templates.editor.updating')}` : ''}
                        </p>
                    </div>
                    <div className='bg-muted/40 inline-flex rounded-lg p-1'>
                        <Button
                            type='button'
                            size='sm'
                            variant={viewport === 'desktop' ? 'selected' : 'ghost'}
                            aria-label={t('admin.mail_templates.editor.desktop')}
                            onClick={() => setViewport('desktop')}
                        >
                            <Monitor className='h-3.5 w-3.5' />
                        </Button>
                        <Button
                            type='button'
                            size='sm'
                            variant={viewport === 'mobile' ? 'selected' : 'ghost'}
                            aria-label={t('admin.mail_templates.editor.mobile')}
                            onClick={() => setViewport('mobile')}
                        >
                            <Smartphone className='h-3.5 w-3.5' />
                        </Button>
                    </div>
                </div>
                {preview?.subject && (
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.mail_templates.editor.subject_prefix')}{' '}
                        <span className='text-foreground font-medium'>{preview.subject}</span>
                    </p>
                )}
                <div className='overflow-hidden rounded-lg border' style={{ backgroundColor: '#f7f7f8' }}>
                    <div className={cn('mx-auto', viewport === 'mobile' ? 'max-w-[390px]' : 'w-full')}>
                        <MailHtmlFrame
                            html={
                                preview?.html ||
                                `<p style="padding:24px;color:#6b7280;">${t('admin.mail_templates.editor.empty_preview')}</p>`
                            }
                            title={t('admin.mail_templates.editor.frame_title')}
                            className='min-h-[520px]'
                        />
                    </div>
                </div>
            </div>
        </div>
    );
}

function insertIntoBlock(block: MailBlock, field: string, token: string): MailBlock {
    if (
        (block.type === 'heading' || block.type === 'text' || block.type === 'alert' || block.type === 'footer') &&
        field === 'text'
    ) {
        return { ...block, text: (block.text ?? '') + token } as MailBlock;
    }
    if (block.type === 'button' && (field === 'text' || field === 'url')) {
        return { ...block, [field]: (block[field] ?? '') + token };
    }
    if (block.type === 'code' && (field === 'label' || field === 'value')) {
        return { ...block, [field]: (block[field] ?? '') + token };
    }
    if (block.type === 'info' && field.startsWith('rows.')) {
        const [, indexText, key] = field.split('.');
        const rowIndex = Number(indexText);
        if ((key === 'label' || key === 'value') && !Number.isNaN(rowIndex)) {
            return {
                ...block,
                rows: block.rows.map((row, i) => (i === rowIndex ? { ...row, [key]: row[key] + token } : row)),
            };
        }
    }
    return block;
}

export async function fetchMailPreview(payload: {
    name?: string;
    id?: number;
    subject: string;
    body?: string;
    blocks?: MailBlock[];
    options?: { title?: string; preheader?: string };
}): Promise<MailPreviewResult> {
    const { data } = await axios.post('/api/admin/mail-templates/preview', payload);
    if (!data?.success || !data.data) {
        throw new Error(data?.message || 'Failed to render preview');
    }
    return data.data as MailPreviewResult;
}
