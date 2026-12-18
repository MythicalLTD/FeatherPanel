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

import { BlockedState } from '@/components/featherui/BlockedState';
import * as React from 'react';
import { useParams, useRouter, usePathname } from 'next/navigation';
import axios, { AxiosError } from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { ResourceCard, ResourceTable } from '@/components/featherui/ResourceCard';
import { Globe, Plus, Trash2, RefreshCw, AlertTriangle } from 'lucide-react';

import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Button } from '@/components/featherui/Button';
import { Dialog, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { toast } from 'sonner';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { useSettings } from '@/contexts/SettingsContext';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { cn, formatDate, isEnabled } from '@/lib/utils';
import type { SubdomainOverview, SubdomainEntry } from '@/types/server';
import { safeBack } from '@/lib/safe-back';
import { PageLoading } from '@/components/featherui/PageLoading';
import { getApiErrorMessage } from '@/lib/api-errors';
import { useQueryDialog } from '@/hooks/useQueryDialog';
import { SubdomainCreateDialog } from './SubdomainCreateDialog';

export default function ServerSubdomainsPage() {
    const { uuidShort } = useParams() as { uuidShort: string };
    const router = useRouter();
    const pathname = usePathname();
    const { t } = useTranslation();
    const { settings, loading: settingsLoading } = useSettings();
    // The sidebar hides this page when admins turn the feature off; reached by URL it says so instead of erroring.
    const subdomainsEnabled = isEnabled(settings?.server_allow_user_made_subdomains);
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const { getWidgets } = usePluginWidgets('server-subdomains');

    const canManage = hasPermission('subdomains.manage') || hasPermission('control.start');
    const canDelete = hasPermission('subdomains.delete') || canManage;

    const [overview, setOverview] = React.useState<SubdomainOverview | null>(null);
    const [loading, setLoading] = React.useState(true);
    const [subdomains, setSubdomains] = React.useState<SubdomainEntry[]>([]);

    const [isDeleteOpen, setIsDeleteOpen] = React.useState(false);
    const [selectedSubdomain, setSelectedSubdomain] = React.useState<SubdomainEntry | null>(null);
    const [deleting, setDeleting] = React.useState(false);
    const createDialog = useQueryDialog('create');

    const [loadError, setLoadError] = React.useState<string | null>(null);

    const fetchData = React.useCallback(async () => {
        if (!uuidShort) return;
        setLoading(true);
        try {
            const { data } = await axios.get<{ data: { overview: SubdomainOverview; subdomains: SubdomainEntry[] } }>(
                `/api/user/servers/${uuidShort}/subdomains`,
            );
            setLoadError(null);
            if (data?.data?.overview) {
                setOverview(data.data.overview);
                if (data.data.overview.subdomains) {
                    setSubdomains(data.data.overview.subdomains);
                }
            }
        } catch (error) {
            console.error('Failed to fetch subdomains:', error);
            setLoadError(getApiErrorMessage(error, t, 'serverSubdomains.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, t]);

    React.useEffect(() => {
        if (settingsLoading) return;
        if (canManage && subdomainsEnabled) {
            fetchData();
        } else {
            setLoading(false);
        }
    }, [fetchData, canManage, subdomainsEnabled, settingsLoading]);

    const handleDelete = async () => {
        if (!selectedSubdomain) return;
        setDeleting(true);
        try {
            await axios.delete(`/api/user/servers/${uuidShort}/subdomains/${selectedSubdomain.uuid}`);
            toast.success(t('serverSubdomains.deleted'));
            setIsDeleteOpen(false);
            fetchData();
        } catch (error) {
            const axiosError = error as AxiosError<{ message: string }>;
            const msg = getApiErrorMessage(axiosError, t, 'serverSubdomains.deleteFailed');
            toast.error(msg);
        } finally {
            setDeleting(false);
        }
    };

    if (permissionsLoading || settingsLoading) {
        return <PageLoading />;
    }

    if (!subdomainsEnabled) {
        return (
            <div className='space-y-6'>
                <ServerPageHeader title={t('serverSubdomains.title')} description={t('serverSubdomains.description')} />
                <EmptyState
                    icon={Globe}
                    title={t('serverSubdomains.disabled')}
                    description={t('serverSubdomains.disabledDescription')}
                    action={
                        <Button variant='outline' onClick={() => safeBack(router)}>
                            {t('common.goBack')}
                        </Button>
                    }
                />
            </div>
        );
    }

    if (loading && subdomains.length === 0) {
        return <PageLoading />;
    }

    if (!canManage) {
        return (
            <BlockedState
                title={t('common.accessDenied')}
                description={t('common.noPermission')}
                actionLabel={t('common.goBack')}
                onAction={() => safeBack(router)}
            />
        );
    }

    const limitReached = (overview?.current_total ?? 0) >= (overview?.max_allowed ?? 0);
    const showHeaderCreateAction = !limitReached && subdomains.length > 0;

    return (
        <div key={pathname} className='space-y-6 pb-12'>
            <WidgetRenderer widgets={getWidgets('server-subdomains', 'top-of-page')} />

            <ServerPageHeader
                title={t('serverSubdomains.title')}
                description={t('serverSubdomains.description')}
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto sm:flex-nowrap sm:items-center sm:gap-3'>
                        {showHeaderCreateAction && (
                            <Button
                                size='default'
                                variant='default'
                                onClick={() => createDialog.open()}
                                disabled={loading}
                                className='order-1 min-w-0 flex-1 sm:order-2 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverSubdomains.createButton')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={fetchData}
                            disabled={loading}
                            className='order-2 sm:order-1'
                            aria-label={t('common.refresh')}
                        >
                            <RefreshCw className={cn('h-4 w-4 sm:mr-2', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('common.refresh')}</span>
                        </Button>
                    </div>
                }
            />
            <WidgetRenderer widgets={getWidgets('server-subdomains', 'after-header')} />

            {limitReached && (
                <div className='fp-surface-inset flex items-start gap-3 rounded-lg border px-4 py-3'>
                    <AlertTriangle className='mt-0.5 h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400' />
                    <div className='space-y-0.5 text-sm'>
                        <p className='text-foreground font-medium'>{t('serverSubdomains.limitReached')}</p>
                        <p className='text-muted-foreground'>
                            {t('serverSubdomains.limitReachedDescription', {
                                limit: String(overview?.max_allowed),
                            })}
                        </p>
                    </div>
                </div>
            )}

            <WidgetRenderer widgets={getWidgets('server-subdomains', 'before-subdomains-list')} />

            {loadError && subdomains.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => fetchData()} />
            ) : subdomains.length === 0 ? (
                <EmptyState
                    title={t('serverSubdomains.noSubdomains')}
                    description={t('serverSubdomains.noSubdomainsDescription')}
                    icon={Globe}
                    action={
                        <Button
                            size='default'
                            variant='default'
                            onClick={() => createDialog.open()}
                            disabled={limitReached}
                        >
                            <Plus className='mr-2 h-6 w-6' />
                            {t('serverSubdomains.createButton')}
                        </Button>
                    }
                />
            ) : (
                <ResourceTable>
                    {subdomains.map((sub) => (
                        <ResourceCard
                            key={sub.uuid}
                            icon={Globe}
                            iconWrapperClassName='bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400'
                            title={sub.subdomain + '.' + sub.domain}
                            description={
                                <div className='flex flex-col gap-1'>
                                    <span className='text-muted-foreground text-xs font-medium'>{sub.record_type}</span>
                                </div>
                            }
                            badges={[
                                ...(sub.port
                                    ? [
                                          {
                                              label: `Port ${sub.port}`,
                                              className:
                                                  'bg-background/50 border border-border/40 text-muted-foreground',
                                          },
                                      ]
                                    : []),
                                {
                                    label: formatDate(sub.created_at),
                                    className: 'bg-background/50 border border-border/40 text-muted-foreground',
                                },
                            ]}
                            actions={
                                canDelete && (
                                    <div className='flex items-center gap-3'>
                                        <Button
                                            aria-label={t('common.delete')}
                                            size='sm'
                                            variant='ghost'
                                            className='hover:bg-destructive/10 hover:text-destructive h-8 w-8 p-0'
                                            onClick={() => {
                                                setSelectedSubdomain(sub);
                                                setIsDeleteOpen(true);
                                            }}
                                        >
                                            <Trash2 className='h-3.5 w-3.5' />
                                        </Button>
                                    </div>
                                )
                            }
                        />
                    ))}
                </ResourceTable>
            )}
            <WidgetRenderer widgets={getWidgets('server-subdomains', 'after-subdomains-list')} />

            <SubdomainCreateDialog
                uuidShort={uuidShort}
                open={createDialog.isOpen}
                onOpenChange={createDialog.onOpenChange}
                overview={overview}
                onCreated={fetchData}
            />

            <Dialog
                open={isDeleteOpen}
                onClose={() => setIsDeleteOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsDeleteOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('serverSubdomains.deleteTitle')}</DialogTitle>
                    <DialogDescription>
                        {t('serverSubdomains.deleteDescription', {
                            subdomain: selectedSubdomain
                                ? `${selectedSubdomain.subdomain}.${selectedSubdomain.domain}`
                                : '',
                        })}
                    </DialogDescription>
                </DialogHeader>
                <div className='flex justify-end gap-2 pt-4'>
                    <Button variant='outline' onClick={() => setIsDeleteOpen(false)} disabled={deleting}>
                        {t('common.cancel')}
                    </Button>
                    <Button variant='destructive' onClick={handleDelete} disabled={deleting}>
                        {deleting ? (
                            <RefreshCw className='mr-2 h-4 w-4 animate-spin' />
                        ) : (
                            <Trash2 className='mr-2 h-4 w-4' />
                        )}
                        {t('common.delete')}
                    </Button>
                </div>
            </Dialog>
            <WidgetRenderer widgets={getWidgets('server-subdomains', 'bottom-of-page')} />
        </div>
    );
}
