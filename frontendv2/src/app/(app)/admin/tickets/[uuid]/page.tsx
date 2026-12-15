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

import MailHtmlFrame from '@/components/common/MailHtmlFrame';
import { useState, useEffect, useRef, useCallback, useMemo } from 'react';
import { useParams, useRouter } from 'next/navigation';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { ArrowLeft, CheckCircle2, Info, Lock, Pencil, RefreshCw, Unlock } from 'lucide-react';

import { HeadlessSelect } from '@/components/ui/headless-select';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { toast } from 'sonner';
import Link from 'next/link';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { TicketThread, type TicketThreadEntry } from '@/components/tickets/TicketThread';
import { TicketComposer } from '@/components/tickets/TicketComposer';
import { TicketPriorityTag, TicketStatusPill } from '@/components/tickets/TicketBits';
import { Sheet, SheetHeader, SheetTitle, SheetDescription } from '@/components/ui/sheet';
import { Label } from '@/components/ui/label';
import { TicketSidebar } from './components/TicketSidebar';

export interface UserData {
    id: number;
    uuid: string;
    username: string;
    email: string;
    avatar: string;
    first_name?: string;
    last_name?: string;
    role?: {
        name: string;
        display_name: string;
        color: string;
    };
    first_seen: string;
    last_seen: string;
    last_ip: string;
    first_ip?: string;
    banned?: string;
    two_fa_enabled?: string;
    mails?: UserMail[];
}

export interface UserMail {
    id: number;
    subject: string;
    body?: string;
    status: string;
    created_at: string;
}

export interface Message {
    id: number;
    message: string;
    user_uuid: string;
    admin_reply: boolean;
    is_internal: boolean;
    created_at: string;
    user?: {
        username: string;
        avatar: string;
        role?: {
            name: string;
            display_name: string;
            color: string;
        };
    };
    attachments?: Attachment[];
}

export interface Attachment {
    id: number;
    file_name: string;
    file_path: string;
    file_size: number;
    url: string;
}

export interface Meta {
    id: number;
    name: string;
    color: string;
}

export interface Ticket {
    id: number;
    uuid: string;
    title: string;
    description?: string;
    user_uuid: string;
    category_id: number;
    priority_id: number;
    status_id: number;
    server_id: number | null;
    created_at: string;
    updated_at: string;
    closed_at?: string | null;
    user: UserData;
    category: Meta;
    status: Meta;
    priority: Meta;
    messages: Message[];
    server?: {
        id: number;
        uuid: string;
        name: string;
    };
}

export default function TicketViewPage() {
    const { uuid } = useParams();
    const router = useRouter();
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const [ticket, setTicket] = useState<Ticket | null>(null);
    const [loading, setLoading] = useState(true);
    const [reply, setReply] = useState('');
    const [isInternal, setIsInternal] = useState(false);
    const [files, setFiles] = useState<File[]>([]);

    const [isSubmitting, setIsSubmitting] = useState(false);
    const [mobileDetailsOpen, setMobileDetailsOpen] = useState(false);
    const scrollRef = useRef<HTMLDivElement>(null);

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const [userServers, setUserServers] = useState<any[]>([]);
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const [userTickets, setUserTickets] = useState<any[]>([]);
    const [userDetails, setUserDetails] = useState<UserData | null>(null);
    const [loadingSidebar, setLoadingSidebar] = useState(false);

    const [editOpen, setEditOpen] = useState(false);
    const [editForm, setEditForm] = useState({
        title: '',
        description: '',
        category_id: '',
        priority_id: '',
        status_id: '',
    });
    const [categories, setCategories] = useState<Meta[]>([]);
    const [priorities, setPriorities] = useState<Meta[]>([]);
    const [statuses, setStatuses] = useState<Meta[]>([]);

    const [mailPreviewOpen, setMailPreviewOpen] = useState(false);
    const [mailPreview, setMailPreview] = useState<UserMail | null>(null);

    const { getWidgets, fetchWidgets } = usePluginWidgets('admin-tickets-view');

    const fetchTicket = useCallback(async () => {
        try {
            const { data } = await axios.get<{ data: { ticket: Ticket; messages: Message[] } }>(
                `/api/admin/tickets/${uuid}`,
            );

            const ticketData = { ...data.data.ticket, messages: data.data.messages || [] };

            if (ticketData.messages && Array.isArray(ticketData.messages)) {
                ticketData.messages.sort((a, b) => a.created_at.localeCompare(b.created_at));
            }

            setTicket(ticketData);

            setEditForm({
                title: ticketData.title || '',
                description: ticketData.description || '',
                category_id: ticketData.category_id?.toString() || '',
                priority_id: ticketData.priority_id?.toString() || '',
                status_id: ticketData.status_id?.toString() || '',
            });

            if (ticketData.user_uuid) {
                fetchUserData(ticketData.user_uuid);
            }
        } catch (error) {
            console.error('Error fetching ticket:', error);
            toast.error(t('admin.tickets.messages.fetch_failed'));
            router.push('/admin/tickets');
        } finally {
            setLoading(false);
        }
    }, [uuid, t, router]);

    const openMailPreview = async (mail: UserMail) => {
        setMailPreview({ ...mail, body: undefined });
        setMailPreviewOpen(true);
        if (!userDetails?.uuid) return;
        try {
            const { data } = await axios.get(`/api/admin/users/${userDetails.uuid}/mails/${mail.id}`);
            const body = data?.data?.mail?.body;
            if (typeof body === 'string') {
                setMailPreview((current) => (current && current.id === mail.id ? { ...current, body } : current));
            }
        } catch (e) {
            console.error('Error fetching mail:', e);
        }
    };

    const fetchUserData = async (userUuid: string) => {
        setLoadingSidebar(true);
        try {
            const userRes = await axios.get(`/api/admin/users/${userUuid}`);
            if (userRes.data?.data?.user) {
                setUserDetails(userRes.data.data.user);
            }

            try {
                const serversRes = await axios.get(`/api/admin/users/${userUuid}/servers`);
                setUserServers(serversRes.data.data.servers || []);
            } catch (e) {
                console.error('Error fetching user servers:', e);
            }

            try {
                const ticketsRes = await axios.get('/api/admin/tickets', {
                    params: { user_uuid: userUuid, limit: 10 },
                });
                setUserTickets(ticketsRes.data.data.tickets || []);
            } catch (e) {
                console.error('Error fetching user tickets:', e);
            }
        } catch (error) {
            console.error('Error fetching data:', error);
        } finally {
            setLoadingSidebar(false);
        }
    };

    const fetchDependencies = async () => {
        try {
            const [catRes, prioRes, statusRes] = await Promise.all([
                axios.get('/api/admin/tickets/categories'),
                axios.get('/api/admin/tickets/priorities'),
                axios.get('/api/admin/tickets/statuses'),
            ]);
            setCategories(catRes.data.data.categories || []);
            setPriorities(prioRes.data.data.priorities || []);
            setStatuses(statusRes.data.data.statuses || []);
        } catch (error) {
            console.error('Error fetching dependencies:', error);
        }
    };

    useEffect(() => {
        fetchTicket();
        fetchDependencies();
        fetchWidgets();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [uuid]);

    useEffect(() => {
        if (ticket?.user_uuid) {
            fetchUserData(ticket.user_uuid);
        }
    }, [ticket?.user_uuid]);

    useEffect(() => {
        if (scrollRef.current) {
            scrollRef.current.scrollTop = scrollRef.current.scrollHeight;
        }
    }, [ticket?.messages]);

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

    const handleReply = async () => {
        if (!reply.trim() && files.length === 0) return;

        setIsSubmitting(true);
        try {
            let finalMessage = reply;

            if (files.length > 0) {
                const uploadedLinks: string[] = [];

                for (const file of files) {
                    const formData = new FormData();
                    formData.append('file', file);

                    try {
                        const { data } = await axios.post(`/api/admin/tickets/${uuid}/attachments`, formData);
                        if (data.success && data.data.url) {
                            uploadedLinks.push(`\n**Attachment:** [${file.name}](${data.data.url})`);
                        }
                    } catch (err) {
                        toast.error(t('tickets.uploadError').replace('{name}', file.name));
                        console.error('Upload failed', err);
                    }
                }

                if (uploadedLinks.length > 0) {
                    finalMessage += '\n' + uploadedLinks.join('\n');
                }
            }

            await axios.post(`/api/admin/tickets/${uuid}/reply`, {
                message: finalMessage,
                is_internal: isInternal,
            });

            toast.success(t('admin.tickets.view.reply_success'));
            setReply('');
            setFiles([]);
            setIsInternal(false);
            fetchTicket();
        } catch (error) {
            console.error(error);
            toast.error(t('admin.tickets.view.reply_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleClose = async () => {
        if (!confirm(t('admin.tickets.messages.close_confirm'))) return;
        try {
            await axios.post(`/api/admin/tickets/${uuid}/close`);
            toast.success(t('admin.tickets.messages.close_success'));
            fetchTicket();
        } catch {
            toast.error(t('admin.tickets.messages.close_failed'));
        }
    };

    const handleReopen = async () => {
        try {
            await axios.post(`/api/admin/tickets/${uuid}/reopen`);
            toast.success(t('admin.tickets.messages.reopen_success'));
            fetchTicket();
        } catch {
            toast.error(t('admin.tickets.messages.reopen_failed'));
        }
    };

    const handleUpdate = async (e: React.FormEvent) => {
        e.preventDefault();
        try {
            await axios.patch(`/api/admin/tickets/${uuid}`, editForm);
            toast.success(t('admin.tickets.messages.update_success'));
            setEditOpen(false);
            fetchTicket();
        } catch {
            toast.error(t('admin.tickets.messages.update_failed'));
        }
    };

    const entries = useMemo<TicketThreadEntry[]>(() => {
        if (!ticket) return [];
        const list: TicketThreadEntry[] = [];
        if (ticket.description?.trim()) {
            list.push({
                id: 'original',
                body: ticket.description,
                createdAt: ticket.created_at,
                authorKey: ticket.user_uuid,
                authorName: ticket.user?.username ?? t('admin.tickets.view.user'),
                authorAvatar: ticket.user?.avatar,
                authorRole: ticket.user?.role,
                side: 'start',
                tone: 'neutral',
                label: t('admin.tickets.view.original_request'),
            });
        }
        for (const msg of ticket.messages) {
            const isStaff = Boolean(msg.admin_reply);
            list.push({
                id: msg.id,
                body: msg.message,
                createdAt: msg.created_at,
                authorKey: msg.user_uuid ?? (isStaff ? 'staff' : 'user'),
                authorName:
                    msg.user?.username || (isStaff ? t('admin.tickets.view.staff') : t('admin.tickets.view.user')),
                authorAvatar: msg.user?.avatar,
                authorRole: msg.user?.role,
                side: isStaff ? 'end' : 'start',
                tone: msg.is_internal ? 'internal' : isStaff ? 'accent' : 'neutral',
                attachments: msg.attachments?.map((att) => ({
                    id: att.id,
                    name: att.file_name,
                    size: att.file_size,
                    url: att.url,
                })),
            });
        }
        return list;
    }, [ticket, t]);

    const handleQuickUpdate = async (patch: Partial<typeof editForm>) => {
        const next = { ...editForm, ...patch };
        setEditForm(next);
        try {
            await axios.patch(`/api/admin/tickets/${uuid}`, next);
            toast.success(t('admin.tickets.messages.update_success'));
            fetchTicket();
        } catch {
            toast.error(t('admin.tickets.messages.update_failed'));
        }
    };

    if (loading) {
        return (
            <div className='flex min-h-[400px] items-center justify-center'>
                <RefreshCw className='text-primary h-8 w-8 animate-spin' />
            </div>
        );
    }

    if (!ticket) return null;

    const isClosed = Boolean(ticket.closed_at) || ticket.status?.id === 3;

    return (
        <div className='mx-auto flex h-[calc(100vh-6rem)] w-full max-w-[1800px] flex-col px-2 pt-2 pb-6 sm:px-4'>
            <WidgetRenderer widgets={getWidgets('admin-tickets-view', 'top-of-page')} />

            <div className='mb-4 flex shrink-0 flex-col gap-3 sm:flex-row sm:items-start'>
                <div className='flex min-w-0 flex-1 items-start gap-3'>
                    <Button
                        asChild
                        aria-label={t('common.back')}
                        variant='ghost'
                        size='icon'
                        className='-ml-1 shrink-0'
                    >
                        <Link href='/admin/tickets'>
                            <ArrowLeft className='h-4 w-4' />
                        </Link>
                    </Button>
                    <div className='min-w-0 flex-1'>
                        <h1 className='text-xl font-semibold tracking-tight wrap-break-word sm:text-2xl'>
                            {ticket.title}
                        </h1>
                        <div className='text-muted-foreground mt-2 flex flex-wrap items-center gap-x-3 gap-y-2 text-xs'>
                            <TicketStatusPill status={ticket.status} />
                            <TicketPriorityTag priority={ticket.priority} />
                            {ticket.category && <span>{ticket.category.name}</span>}
                            <span className='font-mono'>#{ticket.id}</span>
                            <span title={formatDateTimeInTz(ticket.created_at, dateOpts)}>
                                {t('admin.tickets.view.opened_by', {
                                    user: ticket.user?.username ?? t('admin.tickets.view.user'),
                                    time: formatRelativeTime(ticket.created_at, dateOpts),
                                })}
                            </span>
                        </div>
                    </div>
                </div>

                <div className='flex shrink-0 flex-wrap items-center gap-2 pl-10 sm:pl-0'>
                    <Button
                        variant='outline'
                        size='sm'
                        className='xl:hidden'
                        onClick={() => setMobileDetailsOpen(true)}
                    >
                        <Info className='mr-1.5 h-3.5 w-3.5' />
                        {t('admin.tickets.view.info')}
                    </Button>
                    <Button variant='outline' size='sm' onClick={() => setEditOpen(true)}>
                        <Pencil className='mr-1.5 h-3.5 w-3.5' />
                        {t('admin.tickets.view.edit')}
                    </Button>
                    {isClosed ? (
                        <Button variant='outline' size='sm' onClick={handleReopen}>
                            <Unlock className='mr-1.5 h-3.5 w-3.5' />
                            {t('admin.tickets.view.reopen')}
                        </Button>
                    ) : (
                        <Button variant='outline' size='sm' onClick={handleClose}>
                            <CheckCircle2 className='mr-1.5 h-3.5 w-3.5' />
                            {t('admin.tickets.view.close')}
                        </Button>
                    )}
                </div>
            </div>

            <Sheet open={mobileDetailsOpen} onOpenChange={setMobileDetailsOpen} className='w-full sm:w-[400px]'>
                <SheetHeader className='mb-0 border-b p-0 pb-4'>
                    <SheetTitle>{t('admin.tickets.view.info')}</SheetTitle>
                </SheetHeader>
                <div className='safe-padding-bottom h-[calc(100vh-100px)] overflow-hidden pt-4'>
                    <TicketSidebar
                        ticket={ticket}
                        userDetails={userDetails}
                        userServers={userServers}
                        userTickets={userTickets}
                        loadingSidebar={loadingSidebar}
                        onOpenMailPreview={openMailPreview}
                        statuses={statuses}
                        priorities={priorities}
                        categories={categories}
                        onQuickUpdate={handleQuickUpdate}
                        widgets={getWidgets('admin-tickets-view', 'sidebar-bottom')}
                        WidgetRenderer={WidgetRenderer}
                    />
                </div>
            </Sheet>

            <WidgetRenderer widgets={getWidgets('admin-tickets-view', 'after-header')} />

            <div className='grid min-h-0 flex-1 grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_20rem]'>
                <section className='fp-surface flex h-full min-h-0 flex-col overflow-hidden rounded-lg border'>
                    <div className='custom-scrollbar flex-1 overflow-y-auto px-4 py-5 sm:px-6' ref={scrollRef}>
                        <TicketThread entries={entries} />
                    </div>

                    <div className='border-border/60 shrink-0 border-t p-3 sm:p-4'>
                        {isClosed && (
                            <p className='text-muted-foreground mb-2 flex items-center gap-1.5 px-1 text-xs'>
                                <Lock className='h-3 w-3' />
                                {t('admin.tickets.view.closed_hint')}
                            </p>
                        )}
                        <TicketComposer
                            value={reply}
                            onChange={setReply}
                            onSubmit={() => void handleReply()}
                            files={files}
                            onAddFiles={addFiles}
                            onRemoveFile={removeFile}
                            submitting={isSubmitting}
                            placeholder={
                                isInternal
                                    ? t('admin.tickets.view.note_placeholder')
                                    : t('admin.tickets.view.reply_placeholder')
                            }
                            mode={isInternal ? 'internal' : 'reply'}
                            onModeChange={(mode) => setIsInternal(mode === 'internal')}
                        />
                    </div>
                    <WidgetRenderer widgets={getWidgets('admin-tickets-view', 'after-messages')} />
                </section>

                <div className='hidden h-full min-h-0 overflow-hidden xl:block'>
                    <TicketSidebar
                        ticket={ticket}
                        userDetails={userDetails}
                        userServers={userServers}
                        userTickets={userTickets}
                        loadingSidebar={loadingSidebar}
                        onOpenMailPreview={openMailPreview}
                        statuses={statuses}
                        priorities={priorities}
                        categories={categories}
                        onQuickUpdate={handleQuickUpdate}
                        widgets={getWidgets('admin-tickets-view', 'sidebar-top')}
                        WidgetRenderer={WidgetRenderer}
                    />
                </div>
            </div>

            <Sheet open={editOpen} onOpenChange={setEditOpen}>
                <SheetHeader>
                    <SheetTitle>{t('admin.tickets.view.edit')}</SheetTitle>
                    <SheetDescription>{t('admin.tickets.view.edit_description')}</SheetDescription>
                </SheetHeader>

                <form onSubmit={handleUpdate} className='mt-6 space-y-6' data-fp-save-shortcut>
                    <div className='space-y-2'>
                        <Label>{t('admin.tickets.table.title')}</Label>
                        <Input
                            value={editForm.title}
                            onChange={(e) => setEditForm({ ...editForm, title: e.target.value })}
                        />
                    </div>

                    <div className='space-y-2'>
                        <Label>{t('admin.tickets.table.description')}</Label>
                        <Textarea
                            value={editForm.description}
                            onChange={(e) => setEditForm({ ...editForm, description: e.target.value })}
                            rows={4}
                        />
                    </div>

                    <HeadlessSelect
                        label={t('admin.tickets.table.category')}
                        value={editForm.category_id}
                        onChange={(value) => setEditForm({ ...editForm, category_id: String(value) })}
                        options={categories.map((c) => ({ id: c.id.toString(), name: c.name }))}
                    />

                    <HeadlessSelect
                        label={t('admin.tickets.table.priority')}
                        value={editForm.priority_id}
                        onChange={(value) => setEditForm({ ...editForm, priority_id: String(value) })}
                        options={priorities.map((p) => ({ id: p.id.toString(), name: p.name }))}
                    />

                    <HeadlessSelect
                        label={t('admin.tickets.table.status')}
                        value={editForm.status_id}
                        onChange={(value) => setEditForm({ ...editForm, status_id: String(value) })}
                        options={statuses.map((s) => ({ id: s.id.toString(), name: s.name }))}
                    />

                    <div className='flex justify-end border-t pt-4'>
                        <Button type='submit'>{t('common.save')}</Button>
                    </div>
                </form>
            </Sheet>

            <Sheet
                open={mailPreviewOpen}
                onOpenChange={(v) => {
                    setMailPreviewOpen(v);
                    if (!v) setMailPreview(null);
                }}
                className='w-full sm:max-w-xl'
            >
                <div>
                    <SheetHeader>
                        <SheetTitle>{mailPreview?.subject || t('admin.tickets.view.mail_preview_title')}</SheetTitle>
                        <SheetDescription>
                            {mailPreview?.created_at && formatDateTimeInTz(mailPreview.created_at, dateOpts)}
                        </SheetDescription>
                    </SheetHeader>
                    <div className='mt-6 h-[calc(100vh-140px)] overflow-hidden rounded-lg border p-0'>
                        <MailHtmlFrame
                            html={mailPreview?.body || t('common.no_content')}
                            className='h-full text-black'
                            title={t('admin.tickets.view.email_body')}
                        />
                    </div>
                </div>
            </Sheet>
        </div>
    );
}
