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
import { useState, useEffect, useRef, useCallback } from 'react';
import { useRouter } from 'next/navigation';
import Link from 'next/link';
import axios from 'axios';
import Image from 'next/image';
import {
    ArrowLeft,
    Check,
    ChevronsUpDown,
    Flag,
    Paperclip,
    Send,
    Server as ServerIcon,
    Tag,
    Upload,
    X,
} from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/featherui/Textarea';
import { ServerSelectionModal } from '@/components/dashboard/ServerSelectionModal';
import { toast } from 'sonner';

import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { cn, resolveAttachmentUrl } from '@/lib/utils';
import { formatBytes } from '@/lib/format';
import { TicketPriorityTag } from '@/components/tickets/TicketBits';

interface Category {
    id: number;
    name: string;
    icon?: string;
}

interface Priority {
    id: number;
    name: string;
    color?: string;
}

interface Server {
    id: number;
    uuid: string;
    uuidShort: string;
    name: string;
}

interface CreateTicketResponse {
    success: boolean;
    data: {
        ticket: {
            uuid: string;
        };
        message_id: number;
    };
    message?: string;
}

interface ServerResponse {
    success: boolean;
    data: {
        servers: Server[];
    };

    items?: Server[];
}

export default function CreateTicketPage() {
    const { t } = useTranslation();
    const router = useRouter();

    const [isLoading, setIsLoading] = useState(true);
    const [creating, setCreating] = useState(false);
    const [categories, setCategories] = useState<Category[]>([]);
    const [priorities, setPriorities] = useState<Priority[]>([]);
    const [servers, setServers] = useState<Server[]>([]);

    const [title, setTitle] = useState('');
    const [description, setDescription] = useState('');
    const [categoryId, setCategoryId] = useState<string | number>('');
    const [priorityId, setPriorityId] = useState<string | number>('');
    const [serverId, setServerId] = useState<string | number>('');

    const [files, setFiles] = useState<File[]>([]);
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [isDragging, setIsDragging] = useState(false);
    const [serverModalOpen, setServerModalOpen] = useState(false);

    const { getWidgets, fetchWidgets } = usePluginWidgets('dashboard-tickets-create');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const [serversLoading, setServersLoading] = useState(false);

    const fetchServers = useCallback(async (query = '') => {
        setServersLoading(true);
        try {
            const params = query ? { search: query } : {};
            const res = await axios.get<ServerResponse>('/api/user/tickets/servers', { params });
            const data = res.data;
            const items =
                data.data?.servers ||
                (data.data as unknown as { items: Server[] })?.items ||
                (data as { items: Server[] })?.items ||
                [];
            setServers(items);
        } catch (error) {
            console.error('Failed to search servers', error);
        } finally {
            setServersLoading(false);
        }
    }, []);

    useEffect(() => {
        const fetchData = async () => {
            try {
                const [catsRes, priosRes] = await Promise.all([
                    axios.get('/api/user/tickets/categories').catch(() => ({ data: { data: { categories: [] } } })),
                    axios.get('/api/user/tickets/priorities').catch(() => ({ data: { data: { priorities: [] } } })),
                ]);

                fetchServers();

                const cats = (catsRes.data as { data: { categories: Category[] } })?.data?.categories || [];
                const prios = (priosRes.data as { data: { priorities: Priority[] } })?.data?.priorities || [];

                setCategories(cats);
                setPriorities(prios);
            } catch (error: unknown) {
                console.error('Failed to fetch form data', error);
                toast.error(getApiErrorMessage(error, t, 'tickets.failedToLoadCategories'));
            } finally {
                setIsLoading(false);
            }
        };
        fetchData();
    }, [t, fetchServers]);

    const handleFileSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        if (e.target.files) {
            addFiles(Array.from(e.target.files));
        }
    };

    const addFiles = (newFiles: File[]) => {
        const maxSize = 50 * 1024 * 1024;
        const validFiles = newFiles.filter((file) => {
            if (file.size > maxSize) {
                toast.error(t('tickets.fileTooLarge').replace('{name}', file.name));
                return false;
            }
            return true;
        });
        setFiles((prev) => [...prev, ...validFiles]);
    };

    const removeFile = (index: number) => {
        setFiles((prev) => prev.filter((_, i) => i !== index));
    };

    const handleDragOver = (e: React.DragEvent) => {
        e.preventDefault();
        setIsDragging(true);
    };

    const handleDragLeave = (e: React.DragEvent) => {
        e.preventDefault();
        setIsDragging(false);
    };

    const handleDrop = (e: React.DragEvent) => {
        e.preventDefault();
        setIsDragging(false);
        if (e.dataTransfer.files) {
            addFiles(Array.from(e.dataTransfer.files));
        }
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!title.trim() || !description.trim() || !categoryId || !priorityId) {
            toast.error(t('tickets.fillRequiredFields'));
            return;
        }

        setCreating(true);
        try {
            const payload = {
                title: title.trim(),
                description: description.trim(),
                category_id: Number(categoryId),
                priority_id: Number(priorityId),
                server_id: serverId ? Number(serverId) : undefined,
            };

            const { data } = await axios.put<CreateTicketResponse>('/api/user/tickets', payload);

            if (data.success && data.data.ticket) {
                const ticketUuid = data.data.ticket.uuid;
                const messageId = data.data.message_id;

                if (files.length > 0 && messageId) {
                    for (const file of files) {
                        const formData = new FormData();
                        formData.append('file', file);
                        formData.append('message_id', String(messageId));

                        try {
                            await axios.post(`/api/user/tickets/${ticketUuid}/attachments`, formData, {
                                headers: { 'Content-Type': 'multipart/form-data' },
                            });
                        } catch (err: unknown) {
                            console.error('Failed to upload attachment', err);
                            toast.error(getApiErrorMessage(err, t, 'tickets.uploadError'));
                        }
                    }
                }

                toast.success(t('tickets.ticketCreated'));
                router.push(`/dashboard/tickets/${ticketUuid}`);
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'tickets.failedToCreate'));
            }
        } catch (error: unknown) {
            console.error('Failed to create ticket', error);
            toast.error(getApiErrorMessage(error, t, 'tickets.failedToCreate'));
        } finally {
            setCreating(false);
        }
    };

    const selectedCategory = categories.find((c) => String(c.id) === String(categoryId));
    const selectedPriority = priorities.find((p) => String(p.id) === String(priorityId));
    const selectedServer = servers.find((srv) => srv.id === Number(serverId));

    return (
        <div className='w-full max-w-6xl min-w-0 pb-12'>
            <WidgetRenderer widgets={getWidgets('dashboard-tickets-create', 'top-of-page')} />
            <div className='mb-6 flex items-start gap-3'>
                <Button asChild aria-label={t('common.back')} variant='ghost' size='icon' className='-ml-1 shrink-0'>
                    <Link href='/dashboard/tickets'>
                        <ArrowLeft className='h-4 w-4' />
                    </Link>
                </Button>
                <div className='min-w-0'>
                    <h1 className='text-foreground text-xl font-semibold tracking-tight sm:text-2xl'>
                        {t('tickets.createTicket')}
                    </h1>
                    <p className='text-muted-foreground mt-1 text-sm'>{t('tickets.createTicketDescription')}</p>
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('dashboard-tickets-create', 'after-header')} />

            <div className='grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]'>
                <form
                    onSubmit={handleSubmit}
                    className='fp-surface divide-border/60 min-w-0 divide-y overflow-hidden rounded-lg border'
                    data-fp-save-shortcut
                >
                    <div className='space-y-2 p-4 sm:p-6'>
                        <Input
                            id='title'
                            label={t('tickets.titleLabel')}
                            description={t('tickets.titleDescription')}
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            placeholder={t('tickets.titlePlaceholder')}
                            maxLength={255}
                            required
                        />
                    </div>

                    <fieldset className='space-y-3 p-4 sm:p-6'>
                        <legend className='sr-only'>{t('tickets.categoryLabel')}</legend>
                        <div>
                            <p className='text-sm font-medium'>{t('tickets.categoryLabel')}</p>
                            <p className='text-muted-foreground text-sm'>{t('tickets.categoryDescription')}</p>
                        </div>
                        {isLoading ? (
                            <div className='grid grid-cols-2 gap-2 sm:grid-cols-3'>
                                {[1, 2, 3].map((i) => (
                                    <div key={i} className='bg-muted/50 h-14 animate-pulse rounded-lg' />
                                ))}
                            </div>
                        ) : (
                            <div role='radiogroup' className='grid grid-cols-2 gap-2 sm:grid-cols-3'>
                                {categories.map((category) => {
                                    const checked = String(category.id) === String(categoryId);
                                    return (
                                        <button
                                            key={category.id}
                                            type='button'
                                            role='radio'
                                            aria-checked={checked}
                                            onClick={() => setCategoryId(category.id)}
                                            className={cn(
                                                'focus-visible:ring-ring flex min-w-0 items-center gap-3 rounded-lg border px-3 py-3 text-left text-sm transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                                checked
                                                    ? 'border-primary/60 bg-primary/[0.07] text-foreground'
                                                    : 'border-border/70 hover:border-foreground/25 hover:bg-foreground/[0.03]',
                                            )}
                                        >
                                            <span
                                                className={cn(
                                                    'flex h-8 w-8 shrink-0 items-center justify-center rounded-md border',
                                                    checked
                                                        ? 'border-primary/30 bg-primary/10 text-primary'
                                                        : 'border-border/70 text-muted-foreground',
                                                )}
                                            >
                                                {category.icon ? (
                                                    <span className='relative h-4 w-4'>
                                                        <Image
                                                            src={resolveAttachmentUrl(category.icon) ?? category.icon}
                                                            alt=''
                                                            fill
                                                            className='object-contain'
                                                            sizes='16px'
                                                            unoptimized
                                                        />
                                                    </span>
                                                ) : (
                                                    <Tag className='h-4 w-4' />
                                                )}
                                            </span>
                                            <span className='min-w-0 flex-1 truncate font-medium'>{category.name}</span>
                                            {checked && <Check className='text-primary h-4 w-4 shrink-0' />}
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </fieldset>

                    <fieldset className='space-y-3 p-4 sm:p-6'>
                        <legend className='sr-only'>{t('tickets.priorityLabel')}</legend>
                        <div>
                            <p className='text-sm font-medium'>{t('tickets.priorityLabel')}</p>
                            <p className='text-muted-foreground text-sm'>{t('tickets.priorityDescription')}</p>
                        </div>
                        <div role='radiogroup' className='flex flex-wrap gap-2'>
                            {priorities.map((priority) => {
                                const checked = String(priority.id) === String(priorityId);
                                return (
                                    <button
                                        key={priority.id}
                                        type='button'
                                        role='radio'
                                        aria-checked={checked}
                                        onClick={() => setPriorityId(priority.id)}
                                        className={cn(
                                            'focus-visible:ring-ring inline-flex h-9 items-center gap-2 rounded-lg border px-3.5 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                            checked
                                                ? 'border-foreground/25 bg-foreground/[0.08] text-foreground'
                                                : 'border-border/70 text-muted-foreground hover:text-foreground hover:border-foreground/25',
                                        )}
                                    >
                                        <Flag
                                            className='h-3.5 w-3.5'
                                            style={{ color: priority.color || undefined }}
                                            aria-hidden
                                        />
                                        {priority.name}
                                    </button>
                                );
                            })}
                        </div>
                    </fieldset>

                    <div className='space-y-2 p-4 sm:p-6'>
                        <Textarea
                            id='description'
                            label={t('tickets.descriptionLabel')}
                            description={t('tickets.descriptionDetail')}
                            value={description}
                            onChange={(e) => setDescription(e.target.value)}
                            placeholder={t('tickets.descriptionPlaceholder')}
                            rows={8}
                            required
                            className='min-h-[180px] resize-y'
                        />
                        <div className='text-muted-foreground flex items-center justify-between text-xs'>
                            <span>{t('tickets.create.markdown')}</span>
                            <span>{t('tickets.create.chars', { count: String(description.length) })}</span>
                        </div>
                    </div>

                    <div className='grid gap-6 p-4 sm:p-6 md:grid-cols-2'>
                        <div className='min-w-0 space-y-2'>
                            <div className='flex items-center justify-between'>
                                <Label className='text-sm font-medium'>{t('tickets.serverLabel')}</Label>
                                <span className='text-muted-foreground text-xs'>{t('common.optional')}</span>
                            </div>
                            <div className='flex gap-2'>
                                <Button
                                    type='button'
                                    variant='outline'
                                    className='h-10 min-w-0 flex-1 justify-between font-normal'
                                    onClick={() => setServerModalOpen(true)}
                                >
                                    <span className='flex min-w-0 items-center gap-2'>
                                        <ServerIcon className='text-muted-foreground h-4 w-4 shrink-0' />
                                        <span
                                            className={cn(
                                                'truncate',
                                                selectedServer ? 'font-medium' : 'text-muted-foreground',
                                            )}
                                        >
                                            {selectedServer?.name ?? t('tickets.selectServer')}
                                        </span>
                                    </span>
                                    <ChevronsUpDown className='text-muted-foreground ml-2 h-4 w-4 shrink-0' />
                                </Button>
                                {serverId && (
                                    <Button
                                        type='button'
                                        variant='ghost'
                                        size='icon'
                                        className='text-muted-foreground h-10 w-10'
                                        onClick={() => setServerId('')}
                                        title={t('tickets.clearServerSelection')}
                                        aria-label={t('tickets.clearServerSelection')}
                                    >
                                        <X className='h-4 w-4' />
                                    </Button>
                                )}
                            </div>
                            <p className='text-muted-foreground text-xs'>{t('tickets.serverHint')}</p>
                        </div>

                        <div className='min-w-0 space-y-2'>
                            <div className='flex items-center justify-between'>
                                <Label className='text-sm font-medium'>{t('tickets.attachmentsOptional')}</Label>
                                <span className='text-muted-foreground text-xs'>{t('tickets.maxFileSize')}</span>
                            </div>
                            <div
                                role='button'
                                tabIndex={0}
                                onKeyDown={activateOnKey}
                                className={cn(
                                    'flex h-10 cursor-pointer items-center justify-center gap-2 rounded-lg border border-dashed px-3 text-sm transition-colors',
                                    isDragging
                                        ? 'border-primary bg-primary/5 text-foreground'
                                        : 'border-border text-muted-foreground hover:border-foreground/30 hover:text-foreground',
                                )}
                                onDragOver={handleDragOver}
                                onDragLeave={handleDragLeave}
                                onDrop={handleDrop}
                                onClick={() => fileInputRef.current?.click()}
                            >
                                <Upload className='h-4 w-4 shrink-0' />
                                <span className='truncate'>
                                    <span className='text-foreground font-medium'>{t('tickets.clickToUpload')}</span>{' '}
                                    {t('tickets.orDragAndDrop')}
                                </span>
                                <input
                                    type='file'
                                    ref={fileInputRef}
                                    className='hidden'
                                    multiple
                                    onChange={handleFileSelect}
                                />
                            </div>
                            {files.length > 0 && (
                                <ul className='flex flex-wrap gap-1.5'>
                                    {files.map((file, idx) => (
                                        <li
                                            key={`${file.name}-${idx}`}
                                            className='bg-background/60 border-border/70 flex max-w-full items-center gap-2 rounded-lg border py-1 pr-1 pl-2.5 text-xs'
                                        >
                                            <Paperclip className='text-muted-foreground h-3 w-3 shrink-0' />
                                            <span className='max-w-[10rem] truncate font-medium'>{file.name}</span>
                                            <span className='text-muted-foreground shrink-0'>
                                                {formatBytes(file.size, 1)}
                                            </span>
                                            <button
                                                type='button'
                                                onClick={() => removeFile(idx)}
                                                className='text-muted-foreground hover:text-foreground hover:bg-foreground/[0.06] rounded p-0.5'
                                                aria-label={t('tickets.composer.remove_file', { name: file.name })}
                                            >
                                                <X className='h-3 w-3' />
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>

                    <div className='bg-muted/20 flex flex-col-reverse gap-2 px-4 py-4 sm:flex-row sm:items-center sm:justify-end sm:px-6'>
                        <Button asChild type='button' variant='ghost'>
                            <Link href='/dashboard/tickets'>{t('common.cancel')}</Link>
                        </Button>
                        <Button type='submit' loading={creating} disabled={isLoading}>
                            {!creating && <Send className='mr-1.5 h-4 w-4' />}
                            {creating ? t('tickets.creating') : t('tickets.createTicketButton')}
                        </Button>
                    </div>
                </form>

                <aside className='space-y-4 lg:sticky lg:top-6 lg:self-start'>
                    <section className='fp-surface overflow-hidden rounded-lg border'>
                        <h2 className='border-border/60 border-b px-4 py-3 text-sm font-medium'>
                            {t('tickets.create.preview')}
                        </h2>
                        <div className='flex items-center gap-3 px-4 py-3.5'>
                            <span aria-hidden className='bg-primary h-2 w-2 shrink-0 rounded-full' />
                            <div className='min-w-0 flex-1'>
                                <p
                                    className={cn(
                                        'truncate text-sm font-semibold',
                                        !title.trim() && 'text-muted-foreground font-normal',
                                    )}
                                >
                                    {title.trim() || t('tickets.create.preview_empty')}
                                </p>
                                <div className='text-muted-foreground mt-1 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-xs'>
                                    {selectedPriority && <TicketPriorityTag priority={selectedPriority} />}
                                    {selectedCategory && <span>{selectedCategory.name}</span>}
                                    {selectedServer && (
                                        <span className='inline-flex min-w-0 items-center gap-1'>
                                            <ServerIcon className='h-3 w-3 shrink-0' />
                                            <span className='truncate'>{selectedServer.name}</span>
                                        </span>
                                    )}
                                    {files.length > 0 && (
                                        <span className='inline-flex items-center gap-1'>
                                            <Paperclip className='h-3 w-3' />
                                            {files.length}
                                        </span>
                                    )}
                                </div>
                            </div>
                        </div>
                    </section>

                    <section className='fp-surface overflow-hidden rounded-lg border'>
                        <h2 className='border-border/60 border-b px-4 py-3 text-sm font-medium'>
                            {t('tickets.create.tips_title')}
                        </h2>
                        <ul className='space-y-3 px-4 py-3.5 text-sm'>
                            {(['tip_error', 'tip_steps', 'tip_when'] as const).map((key) => (
                                <li key={key} className='flex gap-2.5'>
                                    <Check className='text-muted-foreground mt-0.5 h-4 w-4 shrink-0' />
                                    <span className='text-muted-foreground'>{t(`tickets.create.${key}`)}</span>
                                </li>
                            ))}
                        </ul>
                    </section>
                </aside>
            </div>

            <ServerSelectionModal
                isOpen={serverModalOpen}
                onClose={() => setServerModalOpen(false)}
                servers={servers}
                selectedServerId={serverId}
                onSelect={(server) => setServerId(server.id)}
                loading={serversLoading}
                onSearch={fetchServers}
            />
            <WidgetRenderer widgets={getWidgets('dashboard-tickets-create', 'bottom-of-page')} />
        </div>
    );
}
