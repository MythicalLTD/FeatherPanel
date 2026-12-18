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
import { AdminPageTips } from '@/components/admin/AdminPageTips';
import { useState, useEffect } from 'react';
import axios from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { cn } from '@/lib/utils';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { TicketPriorityTag, TicketStatusPill } from '@/components/tickets/TicketBits';
import { Ticket, Trash2, RefreshCw, CalendarDays, Sun, MessagesSquare, Server, X } from 'lucide-react';
import { StatBand, type StatBandItem } from '@/components/featherui/StatBand';
import { PageHeader } from '@/components/featherui/PageHeader';
import { useRouter, useSearchParams } from 'next/navigation';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { getApiErrorMessage } from '@/lib/api-errors';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { Button } from '@/components/featherui/Button';
import { toast } from 'sonner';
import Link from 'next/link';
import { Select } from '@/components/ui/select-native';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { ListPagination } from '@/components/featherui/ListPagination';

interface User {
    id: number;
    username: string;
    email: string;
    avatar?: string;
}

interface Meta {
    id: number;
    name: string;
    color: string;
}

interface ApiTicket {
    id: number;
    uuid: string;
    title: string;
    user_id: number;
    category_id: number;
    priority_id: number;
    status_id: number;
    server_id: number | null;
    created_at: string;
    updated_at: string;
    user: User;
    category: Meta;
    priority: Meta;
    status: Meta;
    server?: { id: number; name: string } | null;
}

interface Pagination {
    page: number;
    pageSize: number;
    total: number;
    totalPages: number;
    hasNext: boolean;
    hasPrev: boolean;
}

const TICKETS_LIST_FILTERS_KEY = 'featherpanel_admin_tickets_filters_v1';
const TICKETS_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    statusFilter: 'all',
    categoryFilter: 'all',
    page: 1,
    pageSize: 10,
};

interface TicketVelocity {
    total: number;
    messages: number;
    today: number;
    thisWeek: number;
    lastWeek: number;
}

export default function TicketsPage() {
    const router = useRouter();
    const searchParams = useSearchParams();
    const userUuidFilter = searchParams.get('user_uuid');
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-tickets');
    const [tickets, setTickets] = useState<ApiTicket[]>([]);
    const [velocity, setVelocity] = useState<TicketVelocity | null>(null);
    const [categories, setCategories] = useState<Meta[]>([]);
    const [statuses, setStatuses] = useState<Meta[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const { filters, patchFilters, hydrated, resetFilters, isFiltered } = usePersistedListFilters(
        TICKETS_LIST_FILTERS_KEY,
        TICKETS_LIST_FILTERS_DEFAULTS,
    );
    const { searchQuery, statusFilter, categoryFilter, page, pageSize } = filters;

    const [pagination, setPagination] = useState<Omit<Pagination, 'page' | 'pageSize'>>({
        total: 0,
        totalPages: 0,
        hasNext: false,
        hasPrev: false,
    });

    const [debouncedSearchQuery, setDebouncedSearchQuery] = useState('');
    const [refreshKey, setRefreshKey] = useState(0);
    const [isDeleting, setIsDeleting] = useState<number | null>(null);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearchQuery(searchQuery);
            if (searchQuery !== debouncedSearchQuery) {
                patchFilters({ page: 1 });
            }
        }, 500);

        return () => clearTimeout(timer);
    }, [searchQuery, debouncedSearchQuery, patchFilters]);

    useEffect(() => {
        const fetchDependencies = async () => {
            try {
                const [catRes, statusRes] = await Promise.all([
                    axios.get('/api/admin/tickets/categories'),
                    axios.get('/api/admin/tickets/statuses'),
                ]);
                setCategories(catRes.data.data.categories || []);
                setStatuses(statusRes.data.data.statuses || []);
            } catch (error) {
                console.error('Error fetching ticket dependencies:', error);
            }
        };
        fetchDependencies();
    }, []);

    useEffect(() => {
        if (!hydrated) {
            return;
        }

        const controller = new AbortController();
        const fetchTickets = async () => {
            setLoading(true);
            try {
                const { data } = await axios.get('/api/admin/tickets', {
                    params: {
                        page,
                        limit: pageSize,
                        search: debouncedSearchQuery || undefined,
                        status_id: statusFilter !== 'all' ? statusFilter : undefined,
                        category_id: categoryFilter !== 'all' ? categoryFilter : undefined,
                        user_uuid: userUuidFilter || undefined,
                    },
                    signal: controller.signal,
                });

                setTickets(data.data.tickets || []);
                setLoadError(null);
                const apiPagination = data.data.pagination;
                if (apiPagination) {
                    setPagination({
                        total: apiPagination.total_records,
                        totalPages: Math.ceil(apiPagination.total_records / apiPagination.per_page),
                        hasNext: apiPagination.has_next,
                        hasPrev: apiPagination.has_prev,
                    });
                }
            } catch (error) {
                if (!axios.isCancel(error)) {
                    console.error('Error fetching tickets:', error);
                    setLoadError(getApiErrorMessage(error, t, 'admin.tickets.messages.fetch_failed'));
                }
            } finally {
                if (!controller.signal.aborted) {
                    setLoading(false);
                }
            }
        };

        fetchTickets();
        fetchWidgets();
        return () => {
            controller.abort();
        };
    }, [
        page,
        pageSize,
        debouncedSearchQuery,
        statusFilter,
        categoryFilter,
        refreshKey,
        t,
        fetchWidgets,
        hydrated,
        userUuidFilter,
    ]);

    useEffect(() => {
        const controller = new AbortController();
        axios
            .get('/api/admin/analytics/tickets/dashboard', { signal: controller.signal })
            .then(({ data }) => {
                const d = data?.data;
                if (!data?.success || !d) return;
                setVelocity({
                    total: Number(d.tickets?.tickets) || 0,
                    messages: Number(d.tickets?.messages) || 0,
                    today: Number(d.velocity?.today) || 0,
                    thisWeek: Number(d.velocity?.this_week) || 0,
                    lastWeek: Number(d.velocity?.last_week) || 0,
                });
            })
            // Needs the dashboard permission; without it the list stands alone.
            .catch(() => undefined);
        return () => controller.abort();
    }, [refreshKey]);

    const weekDelta = velocity ? velocity.thisWeek - velocity.lastWeek : 0;
    const velocityBand: StatBandItem[] =
        !velocity || velocity.total === 0
            ? []
            : [
                  {
                      key: 'total',
                      label: t('admin.tickets.stats.total'),
                      icon: Ticket,
                      value: velocity.total.toLocaleString(),
                      sub: t('admin.tickets.stats.total_hint'),
                  },
                  {
                      key: 'today',
                      label: t('admin.tickets.stats.today'),
                      icon: Sun,
                      value: velocity.today.toLocaleString(),
                      sub:
                          velocity.today > 0
                              ? t('admin.tickets.stats.today_hint')
                              : t('admin.tickets.stats.today_none'),
                  },
                  {
                      key: 'week',
                      label: t('admin.tickets.stats.week'),
                      icon: CalendarDays,
                      value: velocity.thisWeek.toLocaleString(),
                      tone: velocity.lastWeek > 0 && velocity.thisWeek >= velocity.lastWeek * 2 ? 'warning' : 'default',
                      sub:
                          weekDelta === 0
                              ? t('admin.tickets.stats.week_same')
                              : weekDelta > 0
                                ? t('admin.tickets.stats.week_more', { count: String(weekDelta) })
                                : t('admin.tickets.stats.week_fewer', { count: String(-weekDelta) }),
                  },
                  {
                      key: 'messages',
                      label: t('admin.tickets.stats.replies'),
                      icon: MessagesSquare,
                      value: (velocity.messages / velocity.total).toFixed(1),
                      sub: t('admin.tickets.stats.replies_hint', { count: velocity.messages.toLocaleString() }),
                  },
              ];

    const handleDelete = async (uuid: string, id: number) => {
        if (!confirm(t('admin.tickets.messages.delete_confirm'))) return;

        setIsDeleting(id);
        try {
            await axios.delete(`/api/admin/tickets/${uuid}`);
            toast.success(t('admin.tickets.messages.delete_success'));
            setRefreshKey((prev) => prev + 1);
        } catch (error) {
            console.error('Error deleting ticket:', error);
            toast.error(t('admin.tickets.messages.delete_failed'));
        } finally {
            setIsDeleting(null);
        }
    };

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-tickets', 'top-of-page')} />
            <PageHeader title={t('admin.tickets.title')} description={t('admin.tickets.viewAndManage')} icon={Ticket} />

            {velocityBand.length > 0 && <StatBand items={velocityBand} />}

            {statuses.length > 0 && (
                <div
                    role='tablist'
                    aria-label={t('admin.tickets.table.status')}
                    className='custom-scrollbar -mx-1 flex items-center gap-1 overflow-x-auto px-1 pb-1'
                >
                    {[{ id: 'all', name: t('admin.tickets.filters.all_statuses'), color: '' }, ...statuses].map(
                        (status) => {
                            const value = String(status.id);
                            const active = statusFilter === value;
                            return (
                                <button
                                    key={value}
                                    type='button'
                                    role='tab'
                                    aria-selected={active}
                                    onClick={() => patchFilters({ statusFilter: value, page: 1 })}
                                    className={cn(
                                        'focus-visible:ring-ring inline-flex h-8 shrink-0 items-center gap-2 rounded-full border px-3 text-[13px] font-medium whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:outline-none',
                                        active
                                            ? 'border-foreground/20 bg-foreground/[0.08] text-foreground'
                                            : 'text-muted-foreground hover:text-foreground hover:bg-foreground/[0.04] border-transparent',
                                    )}
                                >
                                    {status.color && (
                                        <span
                                            aria-hidden
                                            className='h-1.5 w-1.5 rounded-full'
                                            style={{ backgroundColor: status.color }}
                                        />
                                    )}
                                    {status.name}
                                </button>
                            );
                        },
                    )}
                </div>
            )}

            <AdminListToolbar
                searchPlaceholder={t('admin.tickets.search_placeholder')}
                searchValue={searchQuery}
                onSearchChange={(value) => patchFilters({ searchQuery: value })}
            >
                <Select
                    value={categoryFilter}
                    onChange={(e) => {
                        patchFilters({ categoryFilter: e.target.value, page: 1 });
                    }}
                    aria-label={t('admin.tickets.table.category')}
                    className='h-9 w-full rounded-md sm:w-[180px]'
                >
                    <option value='all'>{t('admin.tickets.filters.all_categories')}</option>
                    {categories.map((category) => (
                        <option key={category.id} value={category.id.toString()}>
                            {category.name}
                        </option>
                    ))}
                </Select>
            </AdminListToolbar>

            {userUuidFilter && (
                <div className='flex items-center gap-2 text-sm'>
                    <span className='text-muted-foreground'>
                        {t('admin.tickets.filters.from_user', {
                            user: tickets[0]?.user?.username ?? userUuidFilter.slice(0, 8),
                        })}
                    </span>
                    <Button variant='ghost' size='sm' onClick={() => router.replace('/admin/tickets')}>
                        <X className='mr-1 h-3.5 w-3.5' />
                        {t('admin.tickets.filters.clear_user')}
                    </Button>
                </div>
            )}

            <WidgetRenderer widgets={getWidgets('admin-tickets', 'after-header')} />

            {loading ? (
                <TableSkeleton count={3} />
            ) : loadError && tickets.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => setRefreshKey((k) => k + 1)} />
            ) : tickets.length === 0 ? (
                <ListEmptyState
                    icon={Ticket}
                    title={t('emptyStates.tickets.title')}
                    description={t('emptyStates.tickets.description')}
                    filtered={isFiltered || Boolean(userUuidFilter)}
                    onClearFilters={() => {
                        resetFilters();
                        if (userUuidFilter) router.replace('/admin/tickets');
                    }}
                />
            ) : (
                <div className='space-y-4'>
                    <WidgetRenderer widgets={getWidgets('admin-tickets', 'before-list')} />
                    <ul className='fp-surface divide-border/50 divide-y overflow-hidden rounded-lg border'>
                        {tickets.map((ticket) => {
                            const activityAt = ticket.updated_at || ticket.created_at;
                            return (
                                <li key={ticket.id} className='group hover:bg-muted/40 relative transition-colors'>
                                    <Link
                                        href={`/admin/tickets/${ticket.uuid}`}
                                        className='focus-visible:ring-ring flex items-center gap-3 py-3 pr-12 pl-4 focus-visible:ring-2 focus-visible:outline-none focus-visible:ring-inset sm:gap-4 sm:pr-16'
                                    >
                                        <Avatar className='h-9 w-9 shrink-0'>
                                            <AvatarFallback name={ticket.user?.username} />
                                            {ticket.user?.avatar ? <AvatarImage src={ticket.user.avatar} /> : null}
                                        </Avatar>
                                        <div className='min-w-0 flex-1'>
                                            <p className='truncate text-sm font-medium'>{ticket.title}</p>
                                            <div className='text-muted-foreground mt-0.5 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1 text-xs'>
                                                <span className='text-foreground/80'>
                                                    {ticket.user?.username ?? t('common.unknown')}
                                                </span>
                                                <span aria-hidden>·</span>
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
                                                            <Server className='h-3 w-3 shrink-0' />
                                                            <span className='truncate'>{ticket.server.name}</span>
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
                                            <span className='flex w-32'>
                                                <TicketStatusPill status={ticket.status} />
                                            </span>
                                        </div>
                                        <time
                                            dateTime={activityAt}
                                            title={formatDateTimeInTz(activityAt, dateOpts)}
                                            className='text-muted-foreground hidden w-20 shrink-0 text-right text-xs sm:block'
                                        >
                                            {formatRelativeTime(activityAt, dateOpts)}
                                        </time>
                                    </Link>
                                    <Button
                                        size='icon'
                                        variant='ghost'
                                        className='text-muted-foreground hover:text-destructive hover:bg-destructive/10 absolute top-1/2 right-3 h-8 w-8 -translate-y-1/2 opacity-0 transition-opacity group-hover:opacity-100 focus-visible:opacity-100 pointer-coarse:opacity-100'
                                        onClick={() => handleDelete(ticket.uuid, ticket.id)}
                                        disabled={isDeleting === ticket.id}
                                        aria-label={t('common.delete')}
                                        title={t('common.delete')}
                                    >
                                        {isDeleting === ticket.id ? (
                                            <RefreshCw className='h-4 w-4 animate-spin' />
                                        ) : (
                                            <Trash2 className='h-4 w-4' />
                                        )}
                                    </Button>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}

            {!loading && tickets.length > 0 && pagination.totalPages > 1 && (
                <ListPagination
                    page={page}
                    totalPages={pagination.totalPages}
                    onPageChange={(nextPage) => patchFilters({ page: nextPage })}
                />
            )}
            <AdminPageTips page='tickets' />

            <WidgetRenderer widgets={getWidgets('admin-tickets', 'bottom-of-page')} />
        </div>
    );
}
