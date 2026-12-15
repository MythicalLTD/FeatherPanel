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

import { useLayoutEffect, useRef, useState } from 'react';
import { Lock, MessageSquare, Paperclip, Send, Upload, X } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';

export type TicketComposerMode = 'reply' | 'internal';

interface TicketComposerProps {
    value: string;
    onChange: (value: string) => void;
    onSubmit: () => void;
    files: File[];
    onAddFiles: (files: File[]) => void;
    onRemoveFile: (index: number) => void;
    submitting?: boolean;
    placeholder?: string;
    /** Pass both to let staff switch between a public reply and an internal note. */
    mode?: TicketComposerMode;
    onModeChange?: (mode: TicketComposerMode) => void;
}

const MIN_HEIGHT = 44;
const MAX_HEIGHT = 260;

/** Reply box under a ticket conversation: grows with the text, takes dropped files, Enter sends. */
export function TicketComposer({
    value,
    onChange,
    onSubmit,
    files,
    onAddFiles,
    onRemoveFile,
    submitting = false,
    placeholder,
    mode = 'reply',
    onModeChange,
}: TicketComposerProps) {
    const { t } = useTranslation();
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);
    const internal = mode === 'internal';
    const canSend = !submitting && (value.trim() !== '' || files.length > 0);

    useLayoutEffect(() => {
        const el = textareaRef.current;
        if (!el) return;
        el.style.height = `${MIN_HEIGHT}px`;
        el.style.height = `${Math.min(el.scrollHeight, MAX_HEIGHT)}px`;
    }, [value]);

    const submit = () => {
        if (canSend) onSubmit();
    };

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                submit();
            }}
            data-fp-save-shortcut
            onDragOver={(e) => {
                if (!e.dataTransfer.types.includes('Files')) return;
                e.preventDefault();
                setDragging(true);
            }}
            onDragLeave={(e) => {
                if (e.currentTarget.contains(e.relatedTarget as Node | null)) return;
                setDragging(false);
            }}
            onDrop={(e) => {
                e.preventDefault();
                setDragging(false);
                if (e.dataTransfer.files?.length) onAddFiles(Array.from(e.dataTransfer.files));
            }}
            className={cn(
                'fp-surface-field relative rounded-xl border transition-colors focus-within:ring-2',
                internal
                    ? 'border-amber-500/45 bg-amber-500/[0.04] focus-within:ring-amber-500/20'
                    : 'focus-within:border-primary/50 focus-within:ring-primary/15',
            )}
        >
            {onModeChange && (
                <div className='flex items-center gap-1 px-2 pt-2' role='tablist'>
                    {(
                        [
                            ['reply', MessageSquare, t('tickets.composer.reply')],
                            ['internal', Lock, t('tickets.composer.note')],
                        ] as const
                    ).map(([key, Icon, label]) => {
                        const active = mode === key;
                        return (
                            <button
                                key={key}
                                type='button'
                                role='tab'
                                aria-selected={active}
                                onClick={() => onModeChange(key)}
                                className={cn(
                                    'focus-visible:ring-ring inline-flex h-7 items-center gap-1.5 rounded-md px-2.5 text-xs font-medium transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                    active
                                        ? key === 'internal'
                                            ? 'bg-amber-500/15 text-amber-700 dark:text-amber-400'
                                            : 'bg-foreground/[0.08] text-foreground'
                                        : 'text-muted-foreground hover:text-foreground hover:bg-foreground/[0.05]',
                                )}
                            >
                                <Icon className='h-3.5 w-3.5' />
                                {label}
                            </button>
                        );
                    })}
                    {internal && (
                        <span className='text-muted-foreground ml-1 hidden truncate text-xs sm:inline'>
                            {t('tickets.composer.note_hint')}
                        </span>
                    )}
                </div>
            )}

            <label htmlFor='ticket-composer' className='sr-only'>
                {placeholder ?? t('tickets.typeReply')}
            </label>
            <textarea
                id='ticket-composer'
                ref={textareaRef}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
                        e.preventDefault();
                        submit();
                    }
                }}
                placeholder={placeholder ?? t('tickets.typeReply')}
                rows={1}
                style={{ height: MIN_HEIGHT }}
                className='placeholder:text-muted-foreground/70 custom-scrollbar block w-full resize-none bg-transparent px-3.5 py-3 text-base outline-none md:text-sm'
            />

            {files.length > 0 && (
                <ul className='flex flex-wrap gap-1.5 px-3 pb-2'>
                    {files.map((file, idx) => (
                        <li
                            key={`${file.name}-${idx}`}
                            className='bg-background/60 border-border/70 flex max-w-full items-center gap-2 rounded-lg border py-1 pr-1 pl-2.5 text-xs'
                        >
                            <Paperclip className='text-muted-foreground h-3 w-3 shrink-0' />
                            <span className='max-w-[12rem] truncate font-medium'>{file.name}</span>
                            <span className='text-muted-foreground shrink-0'>{formatBytes(file.size, 1)}</span>
                            <button
                                type='button'
                                onClick={() => onRemoveFile(idx)}
                                className='text-muted-foreground hover:text-foreground hover:bg-foreground/[0.06] rounded p-0.5'
                                aria-label={t('tickets.composer.remove_file', { name: file.name })}
                            >
                                <X className='h-3 w-3' />
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            <div className='flex items-center gap-2 px-2 pb-2'>
                <Button
                    type='button'
                    variant='ghost'
                    size='icon'
                    className='text-muted-foreground h-8 w-8'
                    onClick={() => fileInputRef.current?.click()}
                    title={t('tickets.attachFiles')}
                    aria-label={t('tickets.attachFiles')}
                >
                    <Paperclip className='h-4 w-4' />
                </Button>
                <span className='text-muted-foreground hidden min-w-0 flex-1 truncate text-xs md:block'>
                    {t('tickets.composer.hint')}
                </span>
                <span className='flex-1 md:hidden' />
                <Button
                    type='submit'
                    size='sm'
                    variant={internal ? 'warning' : 'default'}
                    loading={submitting}
                    disabled={!canSend}
                >
                    {!submitting && <Send className='mr-1.5 h-3.5 w-3.5' />}
                    {internal ? t('tickets.composer.add_note') : t('tickets.composer.send')}
                </Button>
            </div>

            <input
                type='file'
                ref={fileInputRef}
                className='hidden'
                multiple
                onChange={(e) => {
                    if (e.target.files?.length) onAddFiles(Array.from(e.target.files));
                    e.target.value = '';
                }}
            />

            {dragging && (
                <div className='border-primary/60 bg-background/90 text-foreground pointer-events-none absolute inset-0 flex items-center justify-center gap-2 rounded-xl border-2 border-dashed text-sm font-medium'>
                    <Upload className='h-4 w-4' />
                    {t('tickets.composer.drop')}
                </div>
            )}
        </form>
    );
}
