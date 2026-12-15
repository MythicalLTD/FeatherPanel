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

import { PageHeader } from '@/components/featherui/PageHeader';
import { useState, useEffect, useCallback } from 'react';
import Link from 'next/link';
import axios from 'axios';
import { Ticket as TicketIcon, Plus, Search, Trash2, MessageCircle, Inbox, Server as ServerIcon } from 'lucide-react';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { cn } from '@/lib/utils';
import { TicketPriorityTag, TicketStatusPill } from '@/components/tickets/TicketBits';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { Dialog, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';

import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { useSession } from '@/contexts/SessionContext';
import Permissions from '@/lib/permissions';
import { toast } from 'sonner';
import { getApiErrorMessage } from '@/lib/api-errors';
import { ListPagination } from '@/components/featherui/ListPagination';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';

interface Category {
    id: number;
    name: string;
}

interface Status {
    id: number;
    name: string;
}

interface ApiTicket {
    id: number;
    uuid: string;
    title: string;
    created_at: string;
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
    };
    server?: {
        id: number;
        name: string;
    };
    user?: {
        uuid: string;
        username: string;
        email?: string;
    };
    updated_at?: string;
    last_reply_at?: string;
    unread_count?: number;
    has_unread_messages_since_last_reply?: boolean;
}

interface PaginationState {
    page: number;
    pageSize: number;
    total: number;
    hasNext: boolean;
    hasPrev: boolean;
    from: number;
    to: number;
}

interface ApiPaginationResponse {
    success: boolean;
    data: {
        tickets: ApiTicket[];
        pagination: {
            total_records: number;
            has_next: boolean;
            has_prev: boolean;
            from: number;
            to: number;
            current_page: number;
        };
        is_admin_view?: boolean;
        scope?: string;
        open_tickets_count?: number;
    };
}

export default function TicketsPage() {
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const { hasPermission, user, isLoading: sessionLoading } = useSession();
    const canViewAllTickets = hasPermission(Permissions.ADMIN_TICKETS_VIEW);

    const [loading, setLoading] = useState(true);
    const [tickets, setTickets] = useState<ApiTicket[]>([]);
    const [categories, setCategories] = useState<Category[]>([]);
    const [statuses, setStatuses] = useState<Status[]>([]);
    const [isAdminView, setIsAdminView] = useState(false);
    const [openTicketsCount, setOpenTicketsCount] = useState(0);
    const [ticketScope, setTicketScope] = useState<'all_open' | 'mine' | 'all'>('mine');

    const [filterStatus, setFilterStatus] = useState<string | number>('all');
    const [filterCategory, setFilterCategory] = useState<string | number>('all');
    const [searchQuery, setSearchQuery] = useState('');

    const [pagination, setPagination] = useState<PaginationState>({
        page: 1,
        pageSize: 10,
        total: 0,
        hasNext: false,
        hasPrev: false,
        from: 0,
        to: 0,
    });

    const [showDeleteDialog, setShowDeleteDialog] = useState(false);
    const [ticketToDelete, setTicketToDelete] = useState<ApiTicket | null>(null);
    const [deleting, setDeleting] = useState(false);

    const { getWidgets, fetchWidgets } = usePluginWidgets('dashboard-tickets-list');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    useEffect(() => {
        const fetchFilters = async () => {
            try {
                const [catsRes, statsRes] = await Promise.all([
                    axios.get('/api/user/tickets/categories').catch(() => ({ data: { data: { categories: [] } } })),
                    axios.get('/api/user/tickets/statuses').catch(() => ({ data: { data: { statuses: [] } } })),
                ]);

                const cats = (catsRes.data as { data: { categories: Category[] } })?.data?.categories || [];
                const stats = (statsRes.data as { data: { statuses: Status[] } })?.data?.statuses || [];

                setCategories(cats);
                setStatuses(stats);
            } catch (error: unknown) {
                console.error('Failed to fetch filters', error);
            }
        };
        fetchFilters();
    }, []);

    // Pick the default tab once the session is known, so the list is fetched once with the right scope
    // instead of once per permission change.
    const [scopeReady, setScopeReady] = useState(false);
    useEffect(() => {
        if (scopeReady || sessionLoading || !user) return;
        if (canViewAllTickets) {
            setTicketScope('all_open');
        }
        setScopeReady(true);
    }, [scopeReady, sessionLoading, user, canViewAllTickets]);

    const [loadError, setLoadError] = useState<string | null>(null);

    const fetchTickets = useCallback(async () => {
        setLoading(true);
        try {
            const params: Record<string, string | number> = {
                page: pagination.page,
                limit: pagination.pageSize,
            };
            if (searchQuery) params.search = searchQuery;
            if (filterStatus !== 'all') params.status_id = filterStatus;
            if (filterCategory !== 'all') params.category_id = filterCategory;
            if (canViewAllTickets) params.scope = ticketScope;

            const response = await axios.get<ApiPaginationResponse>('/api/user/tickets', { params });

            setLoadError(null);
            if (response.data.success) {
                setTickets(response.data.data.tickets || []);
                setIsAdminView(Boolean(response.data.data.is_admin_view));
                setOpenTicketsCount(response.data.data.open_tickets_count ?? 0);
                const meta = response.data.data.pagination;
                setPagination((prev) => ({
                    ...prev,
                    total: meta.total_records,
                    hasNext: meta.has_next,
                    hasPrev: meta.has_prev,
                    from: meta.from,
                    to: meta.to,
                    page: meta.current_page,
                }));
            }
        } catch (error: unknown) {
            console.error('Failed to fetch tickets', error);
            setTickets([]);
            setLoadError(getApiErrorMessage(error, t, 'tickets.failedToLoadList'));
        } finally {
            setLoading(false);
        }
    }, [
        pagination.page,
        pagination.pageSize,
        searchQuery,
        filterStatus,
        filterCategory,
        canViewAllTickets,
        ticketScope,
        t,
    ]);

    useEffect(() => {
        if (!scopeReady) return;
        void fetchTickets();
    }, [fetchTickets, scopeReady]);

    useEffect(() => {
        const onTicketReplied = () => {
            void fetchTickets();
        };

        if (typeof window !== 'undefined') {
            window.addEventListener('featherpanel:ticket-replied', onTicketReplied);
        }

        return () => {
            if (typeof window !== 'undefined') {
                window.removeEventListener('featherpanel:ticket-replied', onTicketReplied);
            }
        };
    }, [fetchTickets]);

    const handleSearch = (e: React.FormEvent) => {
        e.preventDefault();
        setPagination((prev) => ({ ...prev, page: 1 }));
        fetchTickets();
    };

    const confirmDeleteTicket = async () => {
        if (!ticketToDelete) return;
        setDeleting(true);
        try {
            await axios.delete(`/api/user/tickets/${ticketToDelete.uuid}`);
            setShowDeleteDialog(false);
            setTicketToDelete(null);
            fetchTickets();
        } catch (error: unknown) {
            console.error('Failed to delete ticket', error);
            toast.error(getApiErrorMessage(error, t, 'tickets.failedToDelete'));
        } finally {
            setDeleting(false);
        }
    };

    const statusOptions = [
        { id: 'all', name: t('tickets.allStatuses') },
        ...statuses.map((s) => ({ id: s.id, name: s.name })),
    ];

    const categoryOptions = [
        { id: 'all', name: t('tickets.allCategories') },
        ...categories.map((c) => ({ id: c.id, name: c.name })),
    ];
    const unreadTicketsCount = tickets.filter((ticket) => ticket.has_unread_messages_since_last_reply).length;
    const unreadMessagesCount = tickets.reduce((sum, ticket) => sum + (ticket.unread_count ?? 0), 0);
    const ticketBand: StatBandItem[] =
        pagination.total === 0 && openTicketsCount === 0
            ? []
            : [
                  {
                      key: 'total',
                      label: t('tickets.stats.total'),
                      icon: TicketIcon,
                      value: String(pagination.total),
                      sub: t('tickets.stats.total_hint'),
                  },
                  {
                      key: 'replies',
                      label: t('tickets.stats.replies'),
                      icon: MessageCircle,
                      value: String(unreadTicketsCount),
                      tone: unreadTicketsCount > 0 ? 'warning' : 'default',
                      sub:
                          unreadTicketsCount > 0
                              ? t('tickets.stats.unread_messages', { count: String(unreadMessagesCount) })
                              : t('tickets.stats.all_read'),
                  },
                  ...(isAdminView
                      ? [
                            {
                                key: 'open',
                                label: t('tickets.adminOpenTicketsTitle'),
                                icon: Inbox,
                                value: String(openTicketsCount),
                                tone: openTicketsCount > 0 ? ('warning' as const) : ('default' as const),
                                sub: t('tickets.stats.open_hint'),
                            },
                        ]
                      : []),
              ];

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('dashboard-tickets', 'top-of-page')} />
            <PageHeader
                title={t('tickets.title')}
                icon={TicketIcon}
                description={isAdminView ? t('tickets.adminViewAndManage') : t('tickets.viewAndManage')}
                actions={
                    <Link href='/dashboard/tickets/create'>
                        <Button>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('tickets.createTicket')}
                        </Button>
                    </Link>
                }
            />
            <WidgetRenderer widgets={getWidgets('dashboard-tickets', 'after-header')} />

            {ticketBand.length > 0 && <StatBand items={ticketBand} />}

            <div className='flex flex-col gap-2 lg:flex-row lg:items-center'>
                {canViewAllTickets && (
                    <div
                        role='tablist'
                        aria-label={t('tickets.title')}
                        className='bg-muted/40 border-border/60 flex shrink-0 items-center gap-0.5 self-start rounded-lg border p-0.5'
                    >
                        {(
                            [
                                ['all_open', t('tickets.adminScopeOpen')],
                                ['all', t('tickets.adminScopeAll')],
                                ['mine', t('tickets.adminScopeMine')],
                            ] as const
                        ).map(([scope, label]) => (
                            <button
                                key={scope}
                                type='button'
                                role='tab'
                                aria-selected={ticketScope === scope}
                                onClick={() => {
                                    setTicketScope(scope);
                                    setPagination((prev) => ({ ...prev, page: 1 }));
                                }}
                                className={cn(
                                    'focus-visible:ring-ring h-8 rounded-md px-3 text-[13px] font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                    ticketScope === scope
                                        ? 'bg-background text-foreground shadow-sm'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                )}
                <form onSubmit={handleSearch} className='min-w-0 flex-1'>
                    <Input
                        placeholder={t('tickets.searchTickets')}
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        icon={<Search className='h-4 w-4' />}
                        aria-label={t('tickets.searchTickets')}
                    />
                </form>
                <div className='grid grid-cols-2 gap-2 lg:flex'>
                    <div className='z-20 min-w-0 lg:w-44'>
                        <HeadlessSelect
                            value={filterStatus}
                            onChange={(value) => {
                                setFilterStatus(value);
                                setPagination((prev) => ({ ...prev, page: 1 }));
                            }}
                            options={statusOptions}
                            placeholder={t('tickets.allStatuses')}
                        />
                    </div>
                    <div className='z-10 min-w-0 lg:w-44'>
                        <HeadlessSelect
                            value={filterCategory}
                            onChange={(value) => {
                                setFilterCategory(value);
                                setPagination((prev) => ({ ...prev, page: 1 }));
                            }}
                            options={categoryOptions}
                            placeholder={t('tickets.allCategories')}
                        />
                    </div>
                </div>
            </div>
            <WidgetRenderer widgets={getWidgets('dashboard-tickets', 'after-filters')} />

            <WidgetRenderer widgets={getWidgets('dashboard-tickets', 'before-tickets-list')} />
            {loading ? (
                <div className='fp-surface divide-border/50 divide-y overflow-hidden rounded-lg border'>
                    {[1, 2, 3, 4].map((i) => (
                        <div key={i} className='flex items-center gap-4 px-4 py-4'>
                            <div className='min-w-0 flex-1 space-y-2'>
                                <div className='bg-muted h-3.5 w-1/3 animate-pulse rounded' />
                                <div className='bg-muted/60 h-3 w-1/5 animate-pulse rounded' />
                            </div>
                            <div className='bg-muted/60 hidden h-6 w-24 animate-pulse rounded-full sm:block' />
                        </div>
                    ))}
                </div>
            ) : loadError ? (
                <ErrorState message={loadError} onRetry={() => void fetchTickets()} />
            ) : tickets.length === 0 ? (
                <EmptyState
                    icon={TicketIcon}
                    title={
                        searchQuery || filterStatus !== 'all' || filterCategory !== 'all'
                            ? t('tickets.noMatchingTickets')
                            : ticketScope === 'all_open'
                              ? t('tickets.noOpenTickets')
                              : ticketScope === 'all'
                                ? t('tickets.noTicketsOnPanel')
                                : t('tickets.noTicketsFound')
                    }
                    description={
                        searchQuery || filterStatus !== 'all' || filterCategory !== 'all'
                            ? t('tickets.noMatchingTicketsDesc')
                            : ticketScope === 'all_open'
                              ? t('tickets.noOpenTicketsDesc')
                              : ticketScope === 'all'
                                ? t('tickets.noTicketsOnPanelDesc')
                                : t('tickets.createFirstTicket')
                    }
                    action={
                        <Link href='/dashboard/tickets/create'>
                            <Button variant='default' size='sm'>
                                <Plus className='mr-2 h-4 w-4' />
                                {t('tickets.createTicket')}
                            </Button>
                        </Link>
                    }
                />
            ) : (
                <div className='fp-surface overflow-hidden rounded-lg border'>
                    <ul className='divide-border/50 divide-y'>
                        {tickets.map((ticket) => {
                            const unread = Boolean(ticket.has_unread_messages_since_last_reply);
                            const href =
                                isAdminView && ticket.user
                                    ? `/admin/tickets/${ticket.uuid}`
                                    : `/dashboard/tickets/${ticket.uuid}`;
                            const activityAt = ticket.last_reply_at || ticket.updated_at || ticket.created_at;
                            return (
                                <li key={ticket.uuid} className='group hover:bg-muted/40 relative transition-colors'>
                                    <Link
                                        href={href}
                                        className='focus-visible:ring-ring flex items-center gap-3 py-3.5 pr-12 pl-4 focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset sm:gap-4 sm:pr-16'
                                    >
                                        <span
                                            aria-hidden
                                            className={cn(
                                                'h-2 w-2 shrink-0 rounded-full',
                                                unread ? 'bg-primary' : 'bg-transparent',
                                            )}
                                        />
                                        <div className='min-w-0 flex-1'>
                                            <div className='flex min-w-0 items-center gap-2'>
                                                <h3
                                                    className={cn(
                                                        'truncate text-sm',
                                                        unread ? 'text-foreground font-semibold' : 'font-medium',
                                                    )}
                                                >
                                                    {ticket.title}
                                                </h3>
                                                {unread && (ticket.unread_count ?? 0) > 0 && (
                                                    <span
                                                        className='bg-primary text-primary-foreground inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full px-1.5 text-[11px] font-semibold'
                                                        title={t('tickets.newMessages', {
                                                            count: String(ticket.unread_count ?? ''),
                                                        })}
                                                    >
                                                        {ticket.unread_count}
                                                    </span>
                                                )}
                                            </div>
                                            <div className='text-muted-foreground mt-1 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-xs'>
                                                <span className='font-mono'>#{ticket.id}</span>
                                                {ticket.category && (
                                                    <>
                                                        <span aria-hidden>·</span>
                                                        <span>{ticket.category.name}</span>
                                                    </>
                                                )}
                                                {ticket.server && (
                                                    <>
                                                        <span aria-hidden>·</span>
                                                        <span className='inline-flex min-w-0 items-center gap-1'>
                                                            <ServerIcon className='h-3 w-3 shrink-0' />
                                                            <span className='truncate'>{ticket.server.name}</span>
                                                        </span>
                                                    </>
                                                )}
                                                {isAdminView && ticket.user && (
                                                    <>
                                                        <span aria-hidden>·</span>
                                                        <span className='text-foreground/80'>
                                                            {ticket.user.username}
                                                        </span>
                                                    </>
                                                )}
                                                <span className='sm:hidden'>
                                                    {formatRelativeTime(activityAt, dateOpts)}
                                                </span>
                                                <span className='sm:hidden'>
                                                    <TicketStatusPill status={ticket.status} className='h-5 px-2' />
                                                </span>
                                            </div>
                                        </div>
                                        <div className='hidden shrink-0 items-center gap-4 sm:flex'>
                                            <span className='hidden w-20 md:block'>
                                                <TicketPriorityTag priority={ticket.priority} />
                                            </span>
                                            <span className='flex w-32 justify-start'>
                                                <TicketStatusPill status={ticket.status} />
                                            </span>
                                        </div>
                                        <time
                                            dateTime={activityAt}
                                            title={formatDateTimeInTz(activityAt, dateOpts)}
                                            className={cn(
                                                'hidden w-20 shrink-0 text-right text-xs sm:block',
                                                unread ? 'text-foreground font-medium' : 'text-muted-foreground',
                                            )}
                                        >
                                            {formatRelativeTime(activityAt, dateOpts)}
                                        </time>
                                    </Link>
                                    <Button
                                        aria-label={t('tickets.deleteTicket')}
                                        title={t('tickets.deleteTicket')}
                                        variant='ghost'
                                        size='icon'
                                        className='text-muted-foreground hover:text-destructive hover:bg-destructive/10 absolute top-1/2 right-3 h-8 w-8 -translate-y-1/2 opacity-0 transition-opacity group-hover:opacity-100 focus-visible:opacity-100 pointer-coarse:opacity-100'
                                        onClick={() => {
                                            setTicketToDelete(ticket);
                                            setShowDeleteDialog(true);
                                        }}
                                    >
                                        <Trash2 className='h-4 w-4' />
                                    </Button>
                                </li>
                            );
                        })}
                    </ul>

                    {(pagination.hasNext || pagination.hasPrev) && (
                        <div className='border-border/60 flex flex-col items-center justify-between gap-3 border-t px-4 py-3 sm:flex-row'>
                            <p className='text-muted-foreground text-xs'>
                                {t('tickets.showingTickets')
                                    .replace('{from}', String(pagination.from))
                                    .replace('{to}', String(pagination.to))
                                    .replace('{total}', String(pagination.total))}
                            </p>
                            <ListPagination
                                page={pagination.page}
                                totalPages={Math.ceil(pagination.total / pagination.pageSize) || 1}
                                onPageChange={(nextPage) => setPagination((prev) => ({ ...prev, page: nextPage }))}
                            />
                        </div>
                    )}
                </div>
            )}
            <WidgetRenderer widgets={getWidgets('dashboard-tickets', 'after-tickets-list')} />

            <Dialog
                open={showDeleteDialog}
                onClose={() => setShowDeleteDialog(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setShowDeleteDialog(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('tickets.deleteTicketTitle')}</DialogTitle>
                    <DialogDescription>{t('tickets.deleteTicketWarning')}</DialogDescription>
                </DialogHeader>
                <div>
                    <p className='text-muted-foreground mb-6 text-sm'>{t('tickets.deleteTicketConfirm')}</p>
                    <div className='flex justify-end gap-2'>
                        <Button variant='outline' onClick={() => setShowDeleteDialog(false)} disabled={deleting}>
                            {t('common.cancel')}
                        </Button>
                        <Button variant='destructive' onClick={confirmDeleteTicket} loading={deleting}>
                            {t('tickets.deleteTicket')}
                        </Button>
                    </div>
                </div>
            </Dialog>
            <WidgetRenderer widgets={getWidgets('dashboard-tickets', 'bottom-of-page')} />
        </div>
    );
}
