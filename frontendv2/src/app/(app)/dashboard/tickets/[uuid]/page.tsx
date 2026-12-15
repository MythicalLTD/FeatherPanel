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

import { useState, useEffect, useRef, useMemo } from 'react';
import { useParams } from 'next/navigation';
import Link from 'next/link';
import Image from 'next/image';
import axios from 'axios';
import { ArrowLeft, AlertCircle, Lock, Plus, Server as ServerIcon } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import { RoleBadge, type RoleBadgeRole } from '@/components/RoleBadge';
import { Button } from '@/components/featherui/Button';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { toast } from 'sonner';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateInTz, formatDateTimeInTz, formatRelativeTime, parseApiDate } from '@/lib/dateUtils';
import { resolveAttachmentUrl } from '@/lib/utils';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { TicketThread, type TicketThreadEntry } from '@/components/tickets/TicketThread';
import { TicketComposer } from '@/components/tickets/TicketComposer';
import { TicketPriorityTag, TicketStatusPill } from '@/components/tickets/TicketBits';

interface ApiTicket {
    id: number;
    uuid: string;
    title: string;
    description: string;
    created_at: string;
    updated_at?: string;
    closed_at?: string;
    status?: {
        id: number;
        name: string;
        color?: string;
    };
    priority?: {
        id: number;
        name: string;
        color?: string;
    };
    category?: {
        id: number;
        name: string;
        icon?: string;
    };
    server?: {
        id: number;
        name: string;
        uuidShort?: string;
    };
    user?: {
        uuid: string;
        username: string;
        avatar?: string;
    };
}

interface ApiTicketMessage {
    id: number;
    message: string;
    is_internal: boolean | number;
    created_at: string;
    user?: {
        uuid: string;
        username: string;
        avatar?: string;
        first_name?: string;
        last_name?: string;
        role?: {
            id: number;
            name: string;
            color?: string;
        };
    };
    attachments?: Array<{
        id: number;
        file_name: string;
        file_size: number;
        url: string;
    }>;
}

interface TicketResponse {
    success: boolean;
    data: {
        ticket: ApiTicket;
        messages: ApiTicketMessage[];
    };
    message?: string;
}

interface ReplyResponse {
    success: boolean;
    data: {
        message_id: number;
    };
}

export default function TicketViewPage() {
    const { uuid } = useParams();
    const { t } = useTranslation();
    const { user: currentUser } = useSession();
    const dateOpts = useDateFormatOptions();

    const [loading, setLoading] = useState(true);
    const [ticket, setTicket] = useState<ApiTicket | null>(null);
    const [messages, setMessages] = useState<ApiTicketMessage[]>([]);
    const [error, setError] = useState<string | null>(null);

    const [replyMessage, setReplyMessage] = useState('');
    const [replying, setReplying] = useState(false);
    const [files, setFiles] = useState<File[]>([]);

    const scrollRef = useRef<HTMLDivElement>(null);

    const fetchTicketDetails = async () => {
        try {
            const { data } = await axios.get<TicketResponse>(`/api/user/tickets/${uuid}`);
            if (data.success) {
                setTicket(data.data.ticket);

                const sortedMessages = [...(data.data.messages || [])].sort((a, b) => {
                    return (parseApiDate(a.created_at)?.getTime() ?? 0) - (parseApiDate(b.created_at)?.getTime() ?? 0);
                });
                setMessages(sortedMessages);
            } else {
                setError(getApiErrorMessageFromPayload(data, t, 'tickets.failedToLoad'));
            }
        } catch (err: unknown) {
            console.error('Failed to load ticket', err);
            setError(getApiErrorMessage(err, t, 'tickets.failedToLoad'));
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        if (uuid) {
            fetchTicketDetails();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [uuid]);

    useEffect(() => {
        // Scroll only the conversation; scrollIntoView would also move the page and hide the header.
        const list = scrollRef.current;
        if (list) list.scrollTo({ top: list.scrollHeight, behavior: 'smooth' });
    }, [messages]);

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
        if (!replyMessage.trim() && files.length === 0) return;

        setReplying(true);
        try {
            const { data } = await axios.post<ReplyResponse>(`/api/user/tickets/${uuid}/reply`, {
                message: replyMessage,
            });

            const messageId = data.data?.message_id;

            if (files.length > 0 && messageId) {
                for (const file of files) {
                    const formData = new FormData();
                    formData.append('file', file);
                    formData.append('message_id', String(messageId));
                    await axios.post(`/api/user/tickets/${uuid}/attachments`, formData);
                }
            }

            toast.success(t('tickets.replySent'));
            setReplyMessage('');
            setFiles([]);
            if (typeof window !== 'undefined') {
                window.dispatchEvent(
                    new CustomEvent('featherpanel:ticket-replied', {
                        detail: { ticketUuid: String(uuid) },
                    }),
                );
            }
            fetchTicketDetails();
        } catch (err: unknown) {
            console.error('Failed to send reply', err);
            toast.error(getApiErrorMessage(err, t, 'tickets.failedToSendReply'));
        } finally {
            setReplying(false);
        }
    };

    const { getWidgets, fetchWidgets } = usePluginWidgets('dashboard-tickets-view');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const deleteMessage = async (messageId: number) => {
        if (!confirm(t('tickets.deleteMessageConfirm'))) return;

        try {
            await axios.delete(`/api/user/tickets/${uuid}/messages/${messageId}`);
            toast.success(t('tickets.messageDeleted'));
            fetchTicketDetails();
        } catch (err) {
            console.error('Failed to delete message', err);
            toast.error(getApiErrorMessage(err, t, 'tickets.failedToDeleteMessage'));
        }
    };

    const entries = useMemo<TicketThreadEntry[]>(() => {
        if (!ticket) return [];
        const ownerUuid = ticket.user?.uuid ?? currentUser?.uuid ?? 'owner';
        const ownerIsMe = !ticket.user || ticket.user.uuid === currentUser?.uuid;
        const list: TicketThreadEntry[] = [];
        if (ticket.description?.trim()) {
            list.push({
                id: 'original',
                body: ticket.description,
                createdAt: ticket.created_at,
                authorKey: ownerUuid,
                authorName: ownerIsMe
                    ? t('tickets.thread.you')
                    : (ticket.user?.username ?? currentUser?.username ?? ''),
                avatarName: ownerIsMe ? currentUser?.username : ticket.user?.username,
                authorAvatar: ownerIsMe ? currentUser?.avatar : ticket.user?.avatar,
                side: ownerIsMe ? 'end' : 'start',
                tone: ownerIsMe ? 'accent' : 'neutral',
                label: t('tickets.originalRequest'),
            });
        }
        for (const msg of messages) {
            const isMe = Boolean(currentUser && msg.user && currentUser.uuid === msg.user.uuid);
            const isInternal = msg.is_internal === 1 || msg.is_internal === true;
            list.push({
                id: msg.id,
                body: msg.message,
                createdAt: msg.created_at,
                authorKey: msg.user?.uuid ?? 'system',
                authorName: isMe ? t('tickets.thread.you') : msg.user?.username || t('tickets.system'),
                avatarName: msg.user?.username,
                authorAvatar: msg.user?.avatar,
                authorRole: isMe ? null : msg.user?.role,
                side: isMe ? 'end' : 'start',
                tone: isInternal ? 'internal' : isMe ? 'accent' : 'neutral',
                attachments: msg.attachments?.map((att) => ({
                    id: att.id,
                    name: att.file_name,
                    size: att.file_size,
                    url: resolveAttachmentUrl(att.url) ?? att.url,
                })),
                onDelete: isMe && !ticket.closed_at ? () => void deleteMessage(msg.id) : undefined,
            });
        }
        return list;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ticket, messages, currentUser, t]);

    const participants = useMemo(() => {
        const seen = new Map<string, { name: string; avatar?: string; role?: RoleBadgeRole | null; count: number }>();
        for (const msg of messages) {
            if (!msg.user) continue;
            const existing = seen.get(msg.user.uuid);
            if (existing) existing.count += 1;
            else
                seen.set(msg.user.uuid, {
                    name: msg.user.username,
                    avatar: msg.user.avatar,
                    role: msg.user.role,
                    count: 1,
                });
        }
        return Array.from(seen.entries());
    }, [messages]);

    if (loading) {
        return (
            <div className='flex h-[50vh] items-center justify-center'>
                <div className='border-primary h-8 w-8 animate-spin rounded-full border-2 border-t-transparent' />
            </div>
        );
    }

    if (error || !ticket) {
        return (
            <div className='flex h-[50vh] flex-col items-center justify-center space-y-4'>
                <AlertCircle className='text-destructive h-12 w-12 opacity-50' />
                <h3 className='text-base font-medium'>{error || t('tickets.ticketNotFound')}</h3>
                <Link href='/dashboard/tickets'>
                    <Button variant='outline'>{t('tickets.backToTickets')}</Button>
                </Link>
            </div>
        );
    }

    const lastActivity = messages.length > 0 ? messages[messages.length - 1].created_at : ticket.created_at;

    return (
        <div className='flex w-full flex-col gap-4 pt-2 pb-6 xl:h-[calc(100dvh-6rem)]'>
            <WidgetRenderer widgets={getWidgets('dashboard-tickets-view', 'top-of-page')} />

            <div className='flex shrink-0 items-start gap-3'>
                <Button
                    asChild
                    aria-label={t('tickets.backToTickets')}
                    variant='ghost'
                    size='icon'
                    className='-ml-1 shrink-0'
                >
                    <Link href='/dashboard/tickets'>
                        <ArrowLeft className='h-4 w-4' />
                    </Link>
                </Button>
                <div className='min-w-0 flex-1'>
                    <h1 className='text-xl font-semibold tracking-tight wrap-break-word sm:text-2xl'>{ticket.title}</h1>
                    <div className='text-muted-foreground mt-2 flex flex-wrap items-center gap-x-3 gap-y-2 text-xs'>
                        <TicketStatusPill status={ticket.status} />
                        <TicketPriorityTag priority={ticket.priority} />
                        {ticket.category && <span>{ticket.category.name}</span>}
                        <span className='font-mono'>#{ticket.id}</span>
                        <span title={formatDateTimeInTz(ticket.created_at, dateOpts)}>
                            {t('tickets.detail.opened', { time: formatRelativeTime(ticket.created_at, dateOpts) })}
                        </span>
                    </div>
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('dashboard-tickets-view', 'after-header')} />

            <div className='grid gap-4 xl:min-h-0 xl:flex-1 xl:grid-cols-[minmax(0,1fr)_18rem]'>
                <section className='fp-surface flex h-[75dvh] min-h-[28rem] flex-col overflow-hidden rounded-lg border xl:h-full xl:min-h-0'>
                    <div ref={scrollRef} className='custom-scrollbar flex-1 overflow-y-auto px-4 py-5 sm:px-6'>
                        <TicketThread entries={entries} />
                    </div>

                    <div className='border-border/60 shrink-0 border-t p-3 sm:p-4'>
                        {ticket.closed_at ? (
                            <div className='fp-surface-inset flex flex-col gap-3 rounded-xl border px-4 py-3 sm:flex-row sm:items-center'>
                                <div className='flex min-w-0 flex-1 items-center gap-3'>
                                    <Lock className='text-muted-foreground h-4 w-4 shrink-0' />
                                    <div className='min-w-0'>
                                        <p className='text-sm font-medium'>{t('tickets.detail.closed_title')}</p>
                                        <p className='text-muted-foreground text-xs'>
                                            {t('tickets.detail.closed_desc', {
                                                date: formatDateTimeInTz(ticket.closed_at, dateOpts),
                                            })}
                                        </p>
                                    </div>
                                </div>
                                <Button asChild variant='outline' size='sm'>
                                    <Link href='/dashboard/tickets/create'>
                                        <Plus className='mr-1.5 h-3.5 w-3.5' />
                                        {t('tickets.detail.new_ticket')}
                                    </Link>
                                </Button>
                            </div>
                        ) : (
                            <TicketComposer
                                value={replyMessage}
                                onChange={setReplyMessage}
                                onSubmit={() => void handleReply()}
                                files={files}
                                onAddFiles={addFiles}
                                onRemoveFile={removeFile}
                                submitting={replying}
                            />
                        )}
                    </div>
                    <WidgetRenderer widgets={getWidgets('dashboard-tickets-view', 'after-messages')} />
                </section>

                <aside className='custom-scrollbar space-y-4 xl:min-h-0 xl:overflow-y-auto'>
                    <WidgetRenderer widgets={getWidgets('dashboard-tickets-view', 'sidebar-top')} />

                    <div className='fp-surface rounded-lg border'>
                        <h2 className='border-border/60 border-b px-4 py-3 text-sm font-medium'>
                            {t('tickets.details')}
                        </h2>
                        <dl className='space-y-3 px-4 py-3.5 text-sm'>
                            <div className='flex items-center justify-between gap-3'>
                                <dt className='text-muted-foreground'>{t('tickets.statusLabel')}</dt>
                                <dd>
                                    <TicketStatusPill status={ticket.status} />
                                </dd>
                            </div>
                            <div className='flex items-center justify-between gap-3'>
                                <dt className='text-muted-foreground'>{t('tickets.priority')}</dt>
                                <dd>
                                    {ticket.priority ? (
                                        <TicketPriorityTag priority={ticket.priority} muted={false} />
                                    ) : (
                                        '—'
                                    )}
                                </dd>
                            </div>
                            <div className='flex items-center justify-between gap-3'>
                                <dt className='text-muted-foreground'>{t('tickets.category')}</dt>
                                <dd className='flex min-w-0 items-center gap-2 font-medium'>
                                    {ticket.category?.icon && (
                                        <span className='relative h-4 w-4 shrink-0 opacity-75'>
                                            <Image
                                                src={resolveAttachmentUrl(ticket.category.icon) ?? ticket.category.icon}
                                                alt=''
                                                fill
                                                className='object-contain'
                                                sizes='16px'
                                                unoptimized
                                            />
                                        </span>
                                    )}
                                    <span className='truncate'>{ticket.category?.name ?? '—'}</span>
                                </dd>
                            </div>
                            {ticket.server && (
                                <div className='flex items-center justify-between gap-3'>
                                    <dt className='text-muted-foreground'>{t('tickets.server')}</dt>
                                    <dd className='flex min-w-0 items-center gap-1.5 font-medium'>
                                        <ServerIcon className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                                        {ticket.server.uuidShort ? (
                                            <Link
                                                href={`/server/${ticket.server.uuidShort}`}
                                                className='truncate hover:underline'
                                                title={ticket.server.name}
                                            >
                                                {ticket.server.name}
                                            </Link>
                                        ) : (
                                            <span className='truncate' title={ticket.server.name}>
                                                {ticket.server.name}
                                            </span>
                                        )}
                                    </dd>
                                </div>
                            )}
                        </dl>
                        <dl className='border-border/60 grid grid-cols-2 border-t text-sm'>
                            <div className='border-border/60 border-r px-4 py-3'>
                                <dt className='text-muted-foreground text-xs'>{t('tickets.created')}</dt>
                                <dd
                                    className='mt-0.5 truncate font-medium'
                                    title={formatDateTimeInTz(ticket.created_at, dateOpts)}
                                >
                                    {formatDateInTz(ticket.created_at, dateOpts)}
                                </dd>
                            </div>
                            <div className='px-4 py-3'>
                                <dt className='text-muted-foreground text-xs'>{t('tickets.detail.last_activity')}</dt>
                                <dd
                                    className='mt-0.5 truncate font-medium'
                                    title={formatDateTimeInTz(lastActivity, dateOpts)}
                                >
                                    {formatRelativeTime(lastActivity, dateOpts)}
                                </dd>
                            </div>
                        </dl>
                    </div>

                    {participants.length > 0 && (
                        <div className='fp-surface rounded-lg border'>
                            <h2 className='border-border/60 border-b px-4 py-3 text-sm font-medium'>
                                {t('tickets.detail.people')}
                            </h2>
                            <ul className='space-y-3 px-4 py-3.5'>
                                {participants.map(([key, person]) => (
                                    <li key={key} className='flex items-center gap-2.5'>
                                        <Avatar className='h-7 w-7'>
                                            <AvatarFallback name={person.name} />
                                            {person.avatar ? <AvatarImage src={person.avatar} /> : null}
                                        </Avatar>
                                        <div className='min-w-0 flex-1'>
                                            <div className='flex min-w-0 items-center gap-1.5'>
                                                <span className='truncate text-sm font-medium'>{person.name}</span>
                                                {person.role && <RoleBadge role={person.role} size='xs' />}
                                            </div>
                                            <p className='text-muted-foreground text-xs'>
                                                {t('tickets.detail.message_count', { count: String(person.count) })}
                                            </p>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                    <WidgetRenderer widgets={getWidgets('dashboard-tickets-view', 'sidebar-bottom')} />
                </aside>
            </div>
            <WidgetRenderer widgets={getWidgets('dashboard-tickets-view', 'bottom-of-page')} />
        </div>
    );
}
