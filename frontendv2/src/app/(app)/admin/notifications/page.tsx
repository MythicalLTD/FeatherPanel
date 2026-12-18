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
import { TipCard, TipGrid } from '@/components/featherui/TipCard';
import { useState, useEffect, type ReactNode } from 'react';
import axios from 'axios';
import ReactMarkdown from 'react-markdown';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import {
    Bell,
    Plus,
    Eye,
    Pencil,
    Trash2,
    RefreshCw,
    Info,
    CheckCircle,
    AlertTriangle,
    XCircle,
    KeyRound,
    Pin,
    Lock,
} from 'lucide-react';
import { PageHeader } from '@/components/featherui/PageHeader';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Sheet, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import { SaveShortcutHint } from '@/components/featherui/SaveShortcutHint';
import { toast } from 'sonner';
import { TicketMarkdown } from '@/components/tickets/TicketBits';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { usePersistedListFilters } from '@/hooks/usePersistedListFilters';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { useFormBaseline } from '@/hooks/useFormBaseline';
import { useDiscardConfirm } from '@/hooks/useUnsavedChangesGuard';
import { Sensitive } from '@/components/common/Sensitive';
import { useIpMask } from '@/hooks/useIpMask';
import { ListPagination } from '@/components/featherui/ListPagination';
import { formatApiDate } from '@/lib/dateUtils';
import { cn } from '@/lib/utils';

interface Notification {
    id: number;
    user_id: number | null;
    server_id: number | null;
    title: string;
    message_markdown: string;
    type: 'info' | 'warning' | 'danger' | 'success' | 'error';
    is_dismissible: boolean;
    is_sticky: boolean;
    created_at: string;
    updated_at: string | null;
    dismissed_at: string | null;
}

interface AdminUserOption {
    id: number;
    uuid: string;
    username: string;
    email: string;
}

interface AdminServerOption {
    id: number;
    name: string;
    uuidShort: string;
}

interface Pagination {
    page: number;
    pageSize: number;
    total: number;
    totalPages: number;
    hasNext: boolean;
    hasPrev: boolean;
}

const NOTIFICATIONS_LIST_FILTERS_KEY = 'featherpanel_admin_notifications_filters_v1';
const NOTIFICATIONS_LIST_FILTERS_DEFAULTS = {
    searchQuery: '',
    page: 1,
    pageSize: 10,
};

export default function NotificationsPage() {
    const { t } = useTranslation();
    const privacyMask = useIpMask();
    const { fetchWidgets, getWidgets } = usePluginWidgets('admin-notifications');
    const [notifications, setNotifications] = useState<Notification[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const { filters, patchFilters, hydrated, resetFilters, isFiltered } = usePersistedListFilters(
        NOTIFICATIONS_LIST_FILTERS_KEY,
        NOTIFICATIONS_LIST_FILTERS_DEFAULTS,
    );
    const { searchQuery, page, pageSize } = filters;

    const [pagination, setPagination] = useState<Omit<Pagination, 'page' | 'pageSize'>>({
        total: 0,
        totalPages: 0,
        hasNext: false,
        hasPrev: false,
    });

    const [viewOpen, setViewOpen] = useState(false);
    const [editOpen, setEditOpen] = useState(false);
    const [createOpen, setCreateOpen] = useState(false);

    const [selectedNotification, setSelectedNotification] = useState<Notification | null>(null);
    const [editingNotification, setEditingNotification] = useState<Notification | null>(null);

    const [newNotification, setNewNotification] = useState({
        title: '',
        message_markdown: '',
        type: 'warning' as Notification['type'],
        is_dismissible: true,
        is_sticky: false,
        audience: 'global' as 'global' | 'user',
        user_id: null as number | null,
        server_id: null as number | null,
        send_email: true,
    });
    const { dirty: editDirty, commit: commitEdit } = useFormBaseline(editingNotification);
    const { dirty: createDirty } = useFormBaseline(newNotification, { trackFromStart: true });
    const guardClose = useDiscardConfirm(
        (editOpen && editDirty) || (createOpen && createDirty),
        t('common.unsavedChanges.leaveConfirm'),
    );

    const [userSearch, setUserSearch] = useState('');
    const [userOptions, setUserOptions] = useState<AdminUserOption[]>([]);
    const [serverOptions, setServerOptions] = useState<AdminServerOption[]>([]);
    const [loadingUsers, setLoadingUsers] = useState(false);
    const [loadingServers, setLoadingServers] = useState(false);
    const [selectedUserLabel, setSelectedUserLabel] = useState('');

    const [isSubmitting, setIsSubmitting] = useState(false);

    const [debouncedSearchQuery, setDebouncedSearchQuery] = useState('');
    const [refreshKey, setRefreshKey] = useState(0);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearchQuery(searchQuery);
            if (searchQuery !== debouncedSearchQuery) {
                patchFilters({ page: 1 });
            }
        }, 500);

        return () => clearTimeout(timer);
    }, [debouncedSearchQuery, patchFilters, searchQuery]);

    useEffect(() => {
        if (!hydrated) {
            return;
        }

        const controller = new AbortController();
        const fetchNotifications = async () => {
            setLoading(true);
            try {
                const { data } = await axios.get('/api/admin/notifications', {
                    params: {
                        page,
                        limit: pageSize,
                        search: debouncedSearchQuery || undefined,
                    },
                    signal: controller.signal,
                });

                setNotifications(data.data.notifications || []);
                setLoadError(null);
                const apiPagination = data.data.pagination;
                setPagination({
                    total: apiPagination.total_records,
                    totalPages: Math.ceil(apiPagination.total_records / apiPagination.per_page),
                    hasNext: apiPagination.has_next,
                    hasPrev: apiPagination.has_prev,
                });
            } catch (error) {
                if (!axios.isCancel(error)) {
                    console.error('Error fetching notifications:', error);
                    setLoadError(getApiErrorMessage(error, t, 'admin.notifications.messages.fetch_failed'));
                }
            } finally {
                if (!controller.signal.aborted) {
                    setLoading(false);
                }
            }
        };

        fetchNotifications();
        fetchWidgets();
        return () => {
            controller.abort();
        };
    }, [page, pageSize, debouncedSearchQuery, refreshKey, t, fetchWidgets, hydrated]);

    useEffect(() => {
        if (!createOpen || newNotification.audience !== 'user') {
            return;
        }

        const timer = setTimeout(async () => {
            setLoadingUsers(true);
            try {
                const { data } = await axios.get('/api/admin/users', {
                    params: {
                        search: userSearch || undefined,
                        page: 1,
                        limit: 20,
                    },
                });
                setUserOptions(data.data.users || []);
            } catch (error) {
                console.error('Error fetching users:', error);
            } finally {
                setLoadingUsers(false);
            }
        }, 350);

        return () => clearTimeout(timer);
    }, [createOpen, newNotification.audience, userSearch]);

    useEffect(() => {
        if (!createOpen || !newNotification.user_id) {
            setServerOptions([]);
            return;
        }

        const selected = userOptions.find((u) => u.id === newNotification.user_id);
        if (!selected?.uuid) {
            setServerOptions([]);
            return;
        }

        const loadServers = async () => {
            setLoadingServers(true);
            try {
                const { data } = await axios.get(`/api/admin/users/${selected.uuid}/servers`, {
                    params: { page: 1, limit: 100 },
                });
                setServerOptions(
                    (data.data.servers || []).map((s: AdminServerOption) => ({
                        id: s.id,
                        name: s.name,
                        uuidShort: s.uuidShort,
                    })),
                );
            } catch (error) {
                console.error('Error fetching user servers:', error);
                setServerOptions([]);
            } finally {
                setLoadingServers(false);
            }
        };

        loadServers();
    }, [createOpen, newNotification.user_id, userOptions]);

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        if (newNotification.audience === 'user' && !newNotification.user_id) {
            toast.error(t('admin.notifications.messages.user_required'));
            return;
        }

        setIsSubmitting(true);
        try {
            await axios.put('/api/admin/notifications', {
                title: newNotification.title,
                message_markdown: newNotification.message_markdown,
                type: newNotification.type,
                is_dismissible: newNotification.is_dismissible,
                is_sticky: newNotification.is_sticky,
                user_id: newNotification.audience === 'user' ? newNotification.user_id : null,
                server_id: newNotification.audience === 'user' ? newNotification.server_id : null,
                send_email: newNotification.audience === 'user' ? newNotification.send_email : false,
            });
            toast.success(t('admin.notifications.messages.created'));
            setCreateOpen(false);
            resetNewNotification();
            setRefreshKey((prev) => prev + 1);
        } catch (error: unknown) {
            console.error('Error creating notification:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.notifications.messages.create_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleUpdate = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingNotification) return;

        setIsSubmitting(true);
        try {
            const payload = {
                title: editingNotification.title,
                message_markdown: editingNotification.message_markdown,
                type: editingNotification.type,
                is_dismissible: editingNotification.is_dismissible,
                is_sticky: editingNotification.is_sticky,
            };

            await axios.patch(`/api/admin/notifications/${editingNotification.id}`, payload);
            toast.success(t('admin.notifications.messages.updated'));
            setEditOpen(false);
            setEditingNotification(null);
            setRefreshKey((prev) => prev + 1);
        } catch (error: unknown) {
            console.error('Error updating notification:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.notifications.messages.update_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm(t('admin.notifications.messages.delete_confirm'))) return;

        setIsSubmitting(true);
        try {
            await axios.delete(`/api/admin/notifications/${id}`);
            toast.success(t('admin.notifications.messages.deleted'));
            setRefreshKey((prev) => prev + 1);
        } catch (error: unknown) {
            console.error('Error deleting notification:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.notifications.messages.delete_failed'));
        } finally {
            setIsSubmitting(false);
        }
    };

    const resetNewNotification = () => {
        setNewNotification({
            title: '',
            message_markdown: '',
            type: 'warning',
            is_dismissible: true,
            is_sticky: false,
            audience: 'global',
            user_id: null,
            server_id: null,
            send_email: true,
        });
        setUserSearch('');
        setSelectedUserLabel('');
        setUserOptions([]);
        setServerOptions([]);
    };

    const openEdit = (notification: Notification) => {
        setEditingNotification({ ...notification });
        commitEdit({ ...notification });
        setEditOpen(true);
    };

    const openView = (notification: Notification) => {
        setSelectedNotification(notification);
        setViewOpen(true);
    };

    const getTypeIcon = (type: string) => {
        switch (type) {
            case 'info':
                return Info;
            case 'warning':
                return AlertTriangle;
            case 'danger':
                return XCircle;
            case 'error':
                return XCircle;
            case 'success':
                return CheckCircle;
            default:
                return Bell;
        }
    };

    const getTypeTone = (type: string) => {
        switch (type) {
            case 'info':
                return 'text-sky-600 dark:text-sky-400';
            case 'warning':
                return 'text-amber-600 dark:text-amber-400';
            case 'danger':
            case 'error':
                return 'text-red-600 dark:text-red-400';
            case 'success':
                return 'text-emerald-600 dark:text-emerald-400';
            default:
                return 'text-muted-foreground';
        }
    };

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('admin-notifications', 'top-of-page')} />
            <PageHeader
                title={t('admin.notifications.title')}
                description={t('admin.notifications.subtitle')}
                icon={Bell}
                actions={
                    <Button
                        onClick={() => {
                            resetNewNotification();
                            setCreateOpen(true);
                        }}
                    >
                        <Plus className='mr-2 h-4 w-4' />
                        {t('admin.notifications.create')}
                    </Button>
                }
            />

            <WidgetRenderer widgets={getWidgets('admin-notifications', 'after-header')} />

            <AdminListToolbar
                searchPlaceholder={t('admin.notifications.search_placeholder')}
                searchValue={searchQuery}
                onSearchChange={(value) => patchFilters({ searchQuery: value })}
            />

            {loading ? (
                <TableSkeleton count={3} />
            ) : loadError && notifications.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => setRefreshKey((k) => k + 1)} />
            ) : notifications.length === 0 ? (
                <ListEmptyState
                    icon={Bell}
                    title={t('emptyStates.announcements.title')}
                    description={t('emptyStates.announcements.description')}
                    action={
                        <Button
                            onClick={() => {
                                resetNewNotification();
                                setCreateOpen(true);
                            }}
                        >
                            {t('admin.notifications.create')}
                        </Button>
                    }
                    filtered={isFiltered}
                    onClearFilters={resetFilters}
                />
            ) : (
                <ResourceTable>
                    <WidgetRenderer widgets={getWidgets('admin-notifications', 'before-list')} />
                    {notifications.map((notification) => {
                        const Icon = getTypeIcon(notification.type);
                        const audience = notification.user_id
                            ? notification.server_id
                                ? t('admin.notifications.target.server')
                                : t('admin.notifications.target.user')
                            : t('admin.notifications.target.global');
                        const subtitle = (
                            <span className='flex flex-wrap items-center gap-x-2 gap-y-0.5'>
                                <span>{t(`admin.notifications.types.${notification.type}`)}</span>
                                <span aria-hidden>·</span>
                                <span>{audience}</span>
                                <span aria-hidden>·</span>
                                <span>{formatApiDate(notification.created_at, 'datetime')}</span>
                                {notification.is_sticky && (
                                    <span className='inline-flex items-center gap-1'>
                                        <Pin className='h-3 w-3' aria-hidden />
                                        {t('admin.notifications.sticky')}
                                    </span>
                                )}
                                {!notification.is_dismissible && (
                                    <span className='inline-flex items-center gap-1'>
                                        <Lock className='h-3 w-3' aria-hidden />
                                        {t('admin.notifications.non_dismissible')}
                                    </span>
                                )}
                            </span>
                        );

                        return (
                            <ResourceCard
                                key={notification.id}
                                icon={Icon}
                                iconClassName={getTypeTone(notification.type)}
                                title={notification.title}
                                subtitle={subtitle}
                                description={
                                    <div className='text-muted-foreground mt-1 line-clamp-2 text-sm'>
                                        <ReactMarkdown allowedElements={['p', 'strong', 'em', 'code']}>
                                            {notification.message_markdown}
                                        </ReactMarkdown>
                                    </div>
                                }
                                actions={
                                    <div className='flex items-center gap-0.5'>
                                        <Button
                                            aria-label={t('common.view')}
                                            title={t('common.view')}
                                            size='icon'
                                            variant='ghost'
                                            onClick={() => openView(notification)}
                                        >
                                            <Eye className='h-4 w-4' />
                                        </Button>
                                        <Button
                                            aria-label={t('common.edit')}
                                            title={t('common.edit')}
                                            size='icon'
                                            variant='ghost'
                                            onClick={() => openEdit(notification)}
                                        >
                                            <Pencil className='h-4 w-4' />
                                        </Button>
                                        <Button
                                            aria-label={t('common.delete')}
                                            title={t('common.delete')}
                                            size='icon'
                                            variant='ghost'
                                            className='hover:text-destructive hover:bg-destructive/10'
                                            onClick={() => handleDelete(notification.id)}
                                            disabled={isSubmitting}
                                        >
                                            {isSubmitting ? (
                                                <RefreshCw className='h-4 w-4 animate-spin' />
                                            ) : (
                                                <Trash2 className='h-4 w-4' />
                                            )}
                                        </Button>
                                    </div>
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            {pagination.totalPages > 1 && !loading && (
                <ListPagination
                    page={page}
                    totalPages={pagination.totalPages}
                    onPageChange={(nextPage) => patchFilters({ page: nextPage })}
                />
            )}

            <TipGrid>
                <TipCard title={t('admin.notifications.help.alerts.title')} icon={Bell}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.notifications.help.alerts.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.notifications.help.markdown.title')} icon={Info}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.notifications.help.markdown.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.notifications.help.delivery.title')} icon={KeyRound} variant='danger'>
                    <ul className='text-muted-foreground list-inside list-disc space-y-1 text-sm'>
                        <li>{t('admin.notifications.help.delivery.item1')}</li>
                        <li>{t('admin.notifications.help.delivery.item2')}</li>
                        <li>{t('admin.notifications.help.delivery.item3')}</li>
                    </ul>
                </TipCard>
            </TipGrid>

            <Sheet open={createOpen} onOpenChange={guardClose(setCreateOpen)}>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>{t('admin.notifications.form.create_title')}</SheetTitle>
                        <SheetDescription>{t('admin.notifications.form.create_description')}</SheetDescription>
                    </SheetHeader>

                    <form onSubmit={handleCreate} className='space-y-4' data-fp-save-shortcut>
                        <div className='space-y-2'>
                            <Label htmlFor='create-title'>{t('admin.notifications.form.title')}</Label>
                            <Input
                                id='create-title'
                                value={newNotification.title}
                                onChange={(e) => setNewNotification({ ...newNotification, title: e.target.value })}
                                required
                                placeholder={t('admin.notifications.form.title')}
                            />
                        </div>

                        <div className='space-y-2'>
                            <Label htmlFor='create-type'>{t('admin.notifications.form.type')}</Label>
                            <select
                                id='create-type'
                                className='fp-field w-full'
                                value={newNotification.type}
                                onChange={(e) =>
                                    setNewNotification({
                                        ...newNotification,
                                        type: e.target.value as Notification['type'],
                                    })
                                }
                            >
                                <option value='info'>{t('admin.notifications.types.info')}</option>
                                <option value='warning'>{t('admin.notifications.types.warning')}</option>
                                <option value='danger'>{t('admin.notifications.types.danger')}</option>
                                <option value='success'>{t('admin.notifications.types.success')}</option>
                            </select>
                        </div>

                        <div className='space-y-2'>
                            <Label htmlFor='create-audience'>{t('admin.notifications.form.audience')}</Label>
                            <select
                                id='create-audience'
                                className='fp-field w-full'
                                value={newNotification.audience}
                                onChange={(e) =>
                                    setNewNotification({
                                        ...newNotification,
                                        audience: e.target.value as 'global' | 'user',
                                        user_id: null,
                                        server_id: null,
                                    })
                                }
                            >
                                <option value='global'>{t('admin.notifications.target.global')}</option>
                                <option value='user'>{t('admin.notifications.target.user')}</option>
                            </select>
                        </div>

                        {newNotification.audience === 'user' && (
                            <>
                                <div className='space-y-2'>
                                    <Label htmlFor='create-user-search'>
                                        {t('admin.notifications.form.target_user')}
                                    </Label>
                                    <Input
                                        id='create-user-search'
                                        value={userSearch}
                                        onChange={(e) => setUserSearch(e.target.value)}
                                        placeholder={t('admin.notifications.form.target_user_placeholder')}
                                    />
                                    {selectedUserLabel && (
                                        <p className='text-muted-foreground text-xs'>
                                            {t('admin.notifications.form.selected_user')}: {selectedUserLabel}
                                        </p>
                                    )}
                                    <div className='border-border max-h-40 overflow-y-auto rounded-md border'>
                                        {loadingUsers ? (
                                            <p className='text-muted-foreground p-3 text-sm'>{t('common.loading')}</p>
                                        ) : userOptions.length === 0 ? (
                                            <p className='text-muted-foreground p-3 text-sm'>
                                                {t('admin.notifications.form.no_users')}
                                            </p>
                                        ) : (
                                            userOptions.map((user) => (
                                                <button
                                                    key={user.id}
                                                    type='button'
                                                    className={`hover:bg-muted/60 flex w-full flex-col items-start px-3 py-2 text-left text-sm ${
                                                        newNotification.user_id === user.id ? 'bg-muted' : ''
                                                    }`}
                                                    onClick={() => {
                                                        setNewNotification({
                                                            ...newNotification,
                                                            user_id: user.id,
                                                            server_id: null,
                                                        });
                                                        setSelectedUserLabel(
                                                            `${user.username} (${privacyMask.text(user.email)})`,
                                                        );
                                                    }}
                                                >
                                                    <span className='font-medium'>{user.username}</span>
                                                    <span className='text-muted-foreground text-xs'>
                                                        <Sensitive>{user.email}</Sensitive>
                                                    </span>
                                                </button>
                                            ))
                                        )}
                                    </div>
                                </div>

                                <div className='space-y-2'>
                                    <Label htmlFor='create-server'>{t('admin.notifications.form.target_server')}</Label>
                                    <select
                                        id='create-server'
                                        className='fp-field w-full'
                                        value={newNotification.server_id ?? ''}
                                        disabled={!newNotification.user_id || loadingServers}
                                        onChange={(e) =>
                                            setNewNotification({
                                                ...newNotification,
                                                server_id: e.target.value ? Number(e.target.value) : null,
                                            })
                                        }
                                    >
                                        <option value=''>{t('admin.notifications.form.target_server_none')}</option>
                                        {serverOptions.map((server) => (
                                            <option key={server.id} value={server.id}>
                                                {server.name} ({server.uuidShort})
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div className='flex items-center space-x-2'>
                                    <Checkbox
                                        id='create-send-email'
                                        checked={newNotification.send_email}
                                        onCheckedChange={(checked) =>
                                            setNewNotification({
                                                ...newNotification,
                                                send_email: checked as boolean,
                                            })
                                        }
                                    />
                                    <Label htmlFor='create-send-email'>
                                        {t('admin.notifications.form.send_email')}
                                    </Label>
                                </div>
                            </>
                        )}

                        <div className='space-y-2'>
                            <Label htmlFor='create-message'>{t('admin.notifications.form.message')}</Label>
                            <Textarea
                                id='create-message'
                                value={newNotification.message_markdown}
                                onChange={(e) =>
                                    setNewNotification({ ...newNotification, message_markdown: e.target.value })
                                }
                                required
                                placeholder={t('admin.notifications.form.message')}
                                rows={6}
                            />
                        </div>

                        <div className='flex items-center space-x-2'>
                            <Checkbox
                                id='create-dismissible'
                                checked={newNotification.is_dismissible}
                                onCheckedChange={(checked) =>
                                    setNewNotification({ ...newNotification, is_dismissible: checked as boolean })
                                }
                            />
                            <Label htmlFor='create-dismissible'>{t('admin.notifications.form.dismissible')}</Label>
                        </div>

                        <div className='flex items-center space-x-2'>
                            <Checkbox
                                id='create-sticky'
                                checked={newNotification.is_sticky}
                                onCheckedChange={(checked) =>
                                    setNewNotification({ ...newNotification, is_sticky: checked as boolean })
                                }
                            />
                            <Label htmlFor='create-sticky'>{t('admin.notifications.form.sticky')}</Label>
                        </div>

                        <SheetFooter>
                            <Button type='submit' loading={isSubmitting}>
                                {t('admin.notifications.form.submit_create')}
                                <SaveShortcutHint />
                            </Button>
                        </SheetFooter>
                    </form>
                </div>
            </Sheet>

            <Sheet open={editOpen} onOpenChange={guardClose(setEditOpen)}>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>{t('admin.notifications.form.edit_title')}</SheetTitle>
                        <SheetDescription>{t('admin.notifications.form.edit_description')}</SheetDescription>
                    </SheetHeader>

                    {editingNotification && (
                        <form onSubmit={handleUpdate} className='space-y-4' data-fp-save-shortcut>
                            <div className='space-y-2'>
                                <Label htmlFor='edit-title'>{t('admin.notifications.form.title')}</Label>
                                <Input
                                    id='edit-title'
                                    value={editingNotification.title}
                                    onChange={(e) =>
                                        setEditingNotification({ ...editingNotification, title: e.target.value })
                                    }
                                    required
                                />
                            </div>

                            <div className='space-y-2'>
                                <Label htmlFor='edit-type'>{t('admin.notifications.form.type')}</Label>
                                <select
                                    id='edit-type'
                                    className='fp-field w-full'
                                    value={editingNotification.type}
                                    onChange={(e) =>
                                        setEditingNotification({
                                            ...editingNotification,
                                            type: e.target.value as Notification['type'],
                                        })
                                    }
                                >
                                    <option value='info'>{t('admin.notifications.types.info')}</option>
                                    <option value='warning'>{t('admin.notifications.types.warning')}</option>
                                    <option value='danger'>{t('admin.notifications.types.danger')}</option>
                                    <option value='success'>{t('admin.notifications.types.success')}</option>
                                </select>
                            </div>

                            <div className='space-y-2'>
                                <Label htmlFor='edit-message'>{t('admin.notifications.form.message')}</Label>
                                <Textarea
                                    id='edit-message'
                                    value={editingNotification.message_markdown}
                                    onChange={(e) =>
                                        setEditingNotification({
                                            ...editingNotification,
                                            message_markdown: e.target.value,
                                        })
                                    }
                                    required
                                    rows={6}
                                />
                            </div>

                            <div className='flex items-center space-x-2'>
                                <Checkbox
                                    id='edit-dismissible'
                                    checked={editingNotification.is_dismissible}
                                    onCheckedChange={(checked) =>
                                        setEditingNotification({
                                            ...editingNotification,
                                            is_dismissible: checked as boolean,
                                        })
                                    }
                                />
                                <Label htmlFor='edit-dismissible'>{t('admin.notifications.form.dismissible')}</Label>
                            </div>

                            <div className='flex items-center space-x-2'>
                                <Checkbox
                                    id='edit-sticky'
                                    checked={editingNotification.is_sticky}
                                    onCheckedChange={(checked) =>
                                        setEditingNotification({
                                            ...editingNotification,
                                            is_sticky: checked as boolean,
                                        })
                                    }
                                />
                                <Label htmlFor='edit-sticky'>{t('admin.notifications.form.sticky')}</Label>
                            </div>

                            <SheetFooter>
                                <Button type='submit' loading={isSubmitting}>
                                    {t('admin.notifications.form.submit_update')}
                                    <SaveShortcutHint />
                                </Button>
                            </SheetFooter>
                        </form>
                    )}
                </div>
            </Sheet>

            <Sheet open={viewOpen} onOpenChange={setViewOpen}>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>{t('admin.notifications.form.view_title')}</SheetTitle>
                    </SheetHeader>

                    {selectedNotification &&
                        (() => {
                            const TypeIcon = getTypeIcon(selectedNotification.type);
                            const rows: { label: string; value: ReactNode }[] = [
                                {
                                    label: t('admin.notifications.type'),
                                    value: (
                                        <span className='inline-flex items-center gap-1.5'>
                                            <TypeIcon
                                                className={cn('h-4 w-4', getTypeTone(selectedNotification.type))}
                                                aria-hidden
                                            />
                                            {t(`admin.notifications.types.${selectedNotification.type}`)}
                                        </span>
                                    ),
                                },
                                {
                                    label: t('admin.notifications.audience'),
                                    value: selectedNotification.user_id
                                        ? selectedNotification.server_id
                                            ? t('admin.notifications.target.server')
                                            : t('admin.notifications.target.user')
                                        : t('admin.notifications.target.global'),
                                },
                                {
                                    label: t('admin.notifications.created_at'),
                                    value: formatApiDate(selectedNotification.created_at, 'datetime'),
                                },
                                {
                                    label: t('admin.notifications.behaviour'),
                                    value: [
                                        selectedNotification.is_dismissible
                                            ? t('admin.notifications.dismissible')
                                            : t('admin.notifications.non_dismissible'),
                                        selectedNotification.is_sticky
                                            ? t('admin.notifications.sticky')
                                            : t('admin.notifications.not_sticky'),
                                    ].join(' · '),
                                },
                            ];
                            return (
                                <div className='space-y-6'>
                                    <h3 className='text-lg font-semibold tracking-tight'>
                                        {selectedNotification.title}
                                    </h3>
                                    <dl className='divide-border/60 border-border/60 divide-y rounded-lg border text-sm'>
                                        {rows.map((row) => (
                                            <div
                                                key={row.label}
                                                className='flex items-center justify-between gap-4 px-4 py-2.5'
                                            >
                                                <dt className='text-muted-foreground'>{row.label}</dt>
                                                <dd className='text-right font-medium'>{row.value}</dd>
                                            </div>
                                        ))}
                                    </dl>
                                    <div className='space-y-2'>
                                        <p className='text-muted-foreground text-xs font-medium'>
                                            {t('admin.notifications.message')}
                                        </p>
                                        <div className='fp-surface-inset text-foreground/90 rounded-lg border p-4 text-sm'>
                                            <TicketMarkdown>{selectedNotification.message_markdown}</TicketMarkdown>
                                        </div>
                                    </div>
                                </div>
                            );
                        })()}
                </div>
            </Sheet>
            <WidgetRenderer widgets={getWidgets('admin-notifications', 'bottom-of-page')} />
        </div>
    );
}
