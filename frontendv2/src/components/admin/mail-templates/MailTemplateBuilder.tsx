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

import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select-native';
import {
    BLOCK_TYPES,
    MailBlock,
    MailBlockType,
    MailComponentRow,
    createBlock,
    createComponentBlock,
} from '@/lib/mail-templates';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

interface MailTemplateBuilderProps {
    blocks: MailBlock[];
    onChange: (blocks: MailBlock[]) => void;
    onFocusField: (path: string) => void;
    blockTypes?: MailBlockType[];
    components?: MailComponentRow[];
    excludeComponentSlug?: string;
    onEditComponent?: (slug: string) => void;
    onSaveAsComponent?: (block: MailBlock) => void;
}

export function MailTemplateBuilder({
    blocks,
    onChange,
    onFocusField,
    blockTypes = BLOCK_TYPES,
    components = [],
    excludeComponentSlug,
    onEditComponent,
    onSaveAsComponent,
}: MailTemplateBuilderProps) {
    const { t } = useTranslation();
    const update = (index: number, next: MailBlock) => {
        onChange(blocks.map((block, i) => (i === index ? next : block)));
    };

    const move = (index: number, direction: -1 | 1) => {
        const target = index + direction;
        if (target < 0 || target >= blocks.length) return;
        const next = [...blocks];
        const [item] = next.splice(index, 1);
        next.splice(target, 0, item);
        onChange(next);
    };

    const remove = (index: number) => {
        onChange(blocks.filter((_, i) => i !== index));
    };

    const insertableTypes = blockTypes.filter((type) => type.type !== 'component');
    const insertableComponents = components.filter((item) => item.slug !== excludeComponentSlug);

    return (
        <div className='space-y-3'>
            <div className='flex flex-wrap items-center gap-2'>
                <Label htmlFor='mail-add-block'>{t('admin.mail_templates.builder.add_block')}</Label>
                <Select
                    id='mail-add-block'
                    className='w-auto min-w-40'
                    value=''
                    onChange={(event) => {
                        const type = event.target.value;
                        if (type) {
                            onChange([...blocks, createBlock(type)]);
                            event.target.value = '';
                        }
                    }}
                >
                    <option value=''>{t('admin.mail_templates.builder.choose_block')}</option>
                    {insertableTypes.map((type) => (
                        <option key={type.type} value={type.type}>
                            {type.label}
                        </option>
                    ))}
                </Select>
                {insertableComponents.length > 0 && (
                    <Select
                        id='mail-add-component'
                        className='w-auto min-w-44'
                        value=''
                        aria-label={t('admin.mail_templates.builder.insert_component')}
                        onChange={(event) => {
                            const slug = event.target.value;
                            if (slug) {
                                onChange([...blocks, createComponentBlock(slug)]);
                                event.target.value = '';
                            }
                        }}
                    >
                        <option value=''>{t('admin.mail_templates.builder.insert_component')}</option>
                        {insertableComponents.map((item) => (
                            <option key={item.slug} value={item.slug}>
                                {item.name}
                            </option>
                        ))}
                    </Select>
                )}
                <Button
                    type='button'
                    variant='outline'
                    size='sm'
                    onClick={() => onChange([...blocks, createBlock('text')])}
                >
                    <Plus className='mr-1.5 h-3.5 w-3.5' />
                    {t('admin.mail_templates.builder.add_text')}
                </Button>
            </div>

            {blocks.length === 0 && (
                <div className='text-muted-foreground rounded-xl border border-dashed px-4 py-8 text-center text-sm'>
                    {t('admin.mail_templates.builder.empty')}
                </div>
            )}

            <div className='space-y-3'>
                {blocks.map((block, index) => (
                    <div
                        key={block.id ?? `${block.type}-${index}`}
                        className='border-border/70 bg-card rounded-xl border p-3'
                    >
                        <div className='mb-3 flex items-center justify-between gap-2'>
                            <p className='text-sm font-medium capitalize'>
                                {block.type === 'component'
                                    ? t('admin.mail_templates.builder.component_block')
                                    : block.type.replace('_', ' ')}
                            </p>
                            <div className='flex items-center gap-1'>
                                {onSaveAsComponent && block.type !== 'component' && (
                                    <Button
                                        type='button'
                                        variant='ghost'
                                        size='sm'
                                        onClick={() => onSaveAsComponent(block)}
                                    >
                                        {t('admin.mail_templates.builder.save_as_component')}
                                    </Button>
                                )}
                                <Button
                                    type='button'
                                    variant='ghost'
                                    size='sm'
                                    aria-label={t('admin.mail_templates.builder.move_up')}
                                    onClick={() => move(index, -1)}
                                    disabled={index === 0}
                                >
                                    <ArrowUp className='h-3.5 w-3.5' />
                                </Button>
                                <Button
                                    type='button'
                                    variant='ghost'
                                    size='sm'
                                    aria-label={t('admin.mail_templates.builder.move_down')}
                                    onClick={() => move(index, 1)}
                                    disabled={index === blocks.length - 1}
                                >
                                    <ArrowDown className='h-3.5 w-3.5' />
                                </Button>
                                <Button
                                    type='button'
                                    variant='ghost'
                                    size='sm'
                                    aria-label={t('admin.mail_templates.builder.remove_block')}
                                    onClick={() => remove(index)}
                                >
                                    <Trash2 className='h-3.5 w-3.5' />
                                </Button>
                            </div>
                        </div>
                        <BlockFields
                            block={block}
                            index={index}
                            components={components}
                            onChange={(next) => update(index, next)}
                            onFocusField={onFocusField}
                            onEditComponent={onEditComponent}
                        />
                    </div>
                ))}
            </div>
        </div>
    );
}

function BlockFields({
    block,
    index,
    components,
    onChange,
    onFocusField,
    onEditComponent,
}: {
    block: MailBlock;
    index: number;
    components: MailComponentRow[];
    onChange: (block: MailBlock) => void;
    onFocusField: (path: string) => void;
    onEditComponent?: (slug: string) => void;
}) {
    const { t } = useTranslation();
    const fieldId = (field: string) => `mail-block-${block.id ?? index}-${field}`;
    const focus = (field: string) => () => onFocusField(`block:${block.id ?? index}:${field}`);

    if (block.type === 'component') {
        const match = components.find((item) => item.slug === block.slug);
        const missing = Boolean(block.slug) && !match;
        return (
            <div className='space-y-3'>
                <div className='space-y-2'>
                    <Label htmlFor={fieldId('slug')}>{t('admin.mail_templates.builder.component')}</Label>
                    <Select
                        id={fieldId('slug')}
                        value={block.slug}
                        onChange={(event) => onChange({ ...block, type: 'component', slug: event.target.value })}
                    >
                        <option value=''>{t('admin.mail_templates.builder.choose_component')}</option>
                        {components.map((item) => (
                            <option key={item.slug} value={item.slug}>
                                {item.name} ({item.slug})
                            </option>
                        ))}
                    </Select>
                </div>
                {missing && (
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.mail_templates.builder.missing_component', { slug: block.slug })}
                    </p>
                )}
                {match && (
                    <div className='bg-muted/30 rounded-lg px-3 py-2 text-xs'>
                        <p className='text-foreground font-medium'>{match.name}</p>
                        {match.description && <p className='text-muted-foreground mt-1'>{match.description}</p>}
                        <p className='text-muted-foreground mt-1'>
                            {t('admin.mail_templates.builder.component_summary', {
                                count: String(match.blocks.length),
                                types: match.blocks.map((item) => item.type).join(', ') || '—',
                            })}
                        </p>
                        {onEditComponent && (
                            <Button
                                type='button'
                                variant='link'
                                size='sm'
                                className='mt-1 h-auto px-0'
                                onClick={() => onEditComponent(match.slug)}
                            >
                                {t('admin.mail_templates.builder.edit_component')}
                            </Button>
                        )}
                    </div>
                )}
            </div>
        );
    }

    if (block.type === 'header') {
        return (
            <label className='flex items-center gap-2 text-sm'>
                <input
                    type='checkbox'
                    checked={block.show_logo !== false}
                    onChange={(event) => onChange({ ...block, show_logo: event.target.checked })}
                />
                {t('admin.mail_templates.builder.show_logo')}
            </label>
        );
    }

    if (block.type === 'heading' || block.type === 'text' || block.type === 'alert') {
        return (
            <div className='space-y-3'>
                {block.type === 'alert' && (
                    <div className='space-y-2'>
                        <Label htmlFor={fieldId('tone')}>{t('admin.mail_templates.builder.tone')}</Label>
                        <Select
                            id={fieldId('tone')}
                            value={block.tone ?? 'info'}
                            onChange={(event) =>
                                onChange({
                                    ...block,
                                    tone: event.target.value as 'info' | 'warning' | 'danger' | 'success',
                                })
                            }
                        >
                            <option value='info'>{t('admin.mail_templates.builder.tone_info')}</option>
                            <option value='success'>{t('admin.mail_templates.builder.tone_success')}</option>
                            <option value='warning'>{t('admin.mail_templates.builder.tone_warning')}</option>
                            <option value='danger'>{t('admin.mail_templates.builder.tone_danger')}</option>
                        </Select>
                    </div>
                )}
                <div className='space-y-2'>
                    <Label htmlFor={fieldId('text')}>
                        {block.type === 'alert'
                            ? t('admin.mail_templates.builder.message')
                            : t('admin.mail_templates.builder.content')}
                    </Label>
                    <Textarea
                        id={fieldId('text')}
                        value={block.text}
                        onChange={(event) => onChange({ ...block, text: event.target.value })}
                        onFocus={focus('text')}
                        rows={block.type === 'heading' ? 2 : 4}
                    />
                </div>
            </div>
        );
    }

    if (block.type === 'button') {
        return (
            <div className='grid gap-3 sm:grid-cols-2'>
                <div className='space-y-2'>
                    <Label htmlFor={fieldId('text')}>{t('admin.mail_templates.builder.button_label')}</Label>
                    <Input
                        id={fieldId('text')}
                        value={block.text}
                        onChange={(event) => onChange({ ...block, text: event.target.value })}
                        onFocus={focus('text')}
                    />
                </div>
                <div className='space-y-2'>
                    <Label htmlFor={fieldId('url')}>{t('admin.mail_templates.builder.url')}</Label>
                    <Input
                        id={fieldId('url')}
                        value={block.url}
                        onChange={(event) => onChange({ ...block, url: event.target.value })}
                        onFocus={focus('url')}
                    />
                </div>
            </div>
        );
    }

    if (block.type === 'info') {
        return (
            <div className='space-y-3'>
                {block.rows.map((row, rowIndex) => (
                    <div key={`${fieldId('row')}-${rowIndex}`} className='grid gap-2 sm:grid-cols-[1fr_1fr_auto]'>
                        <Input
                            aria-label={t('admin.mail_templates.builder.label')}
                            value={row.label}
                            onChange={(event) =>
                                onChange({
                                    ...block,
                                    rows: block.rows.map((item, i) =>
                                        i === rowIndex ? { ...item, label: event.target.value } : item,
                                    ),
                                })
                            }
                            onFocus={focus(`rows.${rowIndex}.label`)}
                        />
                        <Input
                            aria-label={t('admin.mail_templates.builder.value')}
                            value={row.value}
                            onChange={(event) =>
                                onChange({
                                    ...block,
                                    rows: block.rows.map((item, i) =>
                                        i === rowIndex ? { ...item, value: event.target.value } : item,
                                    ),
                                })
                            }
                            onFocus={focus(`rows.${rowIndex}.value`)}
                        />
                        <Button
                            type='button'
                            variant='ghost'
                            size='sm'
                            aria-label={t('admin.mail_templates.builder.remove_row')}
                            onClick={() => onChange({ ...block, rows: block.rows.filter((_, i) => i !== rowIndex) })}
                        >
                            <Trash2 className='h-3.5 w-3.5' />
                        </Button>
                    </div>
                ))}
                <Button
                    type='button'
                    variant='outline'
                    size='sm'
                    onClick={() => onChange({ ...block, rows: [...block.rows, { label: '', value: '' }] })}
                >
                    {t('admin.mail_templates.builder.add_row')}
                </Button>
            </div>
        );
    }

    if (block.type === 'code') {
        return (
            <div className='grid gap-3 sm:grid-cols-2'>
                <div className='space-y-2'>
                    <Label htmlFor={fieldId('label')}>{t('admin.mail_templates.builder.label')}</Label>
                    <Input
                        id={fieldId('label')}
                        value={block.label ?? ''}
                        onChange={(event) => onChange({ ...block, label: event.target.value })}
                        onFocus={focus('label')}
                    />
                </div>
                <div className='space-y-2'>
                    <Label htmlFor={fieldId('value')}>{t('admin.mail_templates.builder.value')}</Label>
                    <Input
                        id={fieldId('value')}
                        value={block.value}
                        onChange={(event) => onChange({ ...block, value: event.target.value })}
                        onFocus={focus('value')}
                    />
                </div>
            </div>
        );
    }

    if (block.type === 'spacer') {
        return (
            <div className='space-y-2'>
                <Label htmlFor={fieldId('height')}>{t('admin.mail_templates.builder.height')}</Label>
                <Input
                    id={fieldId('height')}
                    type='number'
                    min={4}
                    max={80}
                    value={block.height ?? 16}
                    onChange={(event) => onChange({ ...block, height: Number(event.target.value) || 16 })}
                />
            </div>
        );
    }

    if (block.type === 'footer') {
        return (
            <div className='space-y-2'>
                <Label htmlFor={fieldId('text')}>{t('admin.mail_templates.builder.footer_extra')}</Label>
                <Textarea
                    id={fieldId('text')}
                    value={block.text ?? ''}
                    onChange={(event) => onChange({ ...block, text: event.target.value })}
                    onFocus={focus('text')}
                    rows={2}
                    placeholder={t('admin.mail_templates.builder.footer_placeholder')}
                />
            </div>
        );
    }

    return <p className={cn('text-muted-foreground text-xs')}>{t('admin.mail_templates.builder.no_settings')}</p>;
}
