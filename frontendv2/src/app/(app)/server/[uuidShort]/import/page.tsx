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

import * as React from 'react';
import { useParams, useRouter } from 'next/navigation';
import { DownloadCloud, Loader2, Clock, CheckCircle, XCircle, Plus, RefreshCw } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ResourceCard } from '@/components/featherui/ResourceCard';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { formatDate } from '@/lib/utils';
import axios from 'axios';
import { toast } from 'sonner';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { cn, isEnabled } from '@/lib/utils';
import { supportsDaemonFeature } from '@/lib/daemonCapabilities';
import type { ImportItem, ImportsResponse } from '@/types/server';

export default function ServerImportPage() {
    const { uuidShort } = useParams();
    const router = useRouter();
    const { t } = useTranslation();
    const { settings, loading: settingsLoading } = useSettings();
    const { hasPermission, loading: permissionsLoading, server } = useServerPermissions(uuidShort as string);
    const canManage = hasPermission('settings.import') || hasPermission('file.create');

    const [imports, setImports] = React.useState<ImportItem[]>([]);
    const [loading, setLoading] = React.useState(true);

    const { getWidgets, fetchWidgets } = usePluginWidgets('server-import');

    const fetchImports = React.useCallback(async () => {
        try {
            setLoading(true);
            const { data } = await axios.get<ImportsResponse>(`/api/user/servers/${uuidShort}/imports`);
            if (data.success) {
                setImports(data.data.imports);
            }
        } catch (error) {
            console.error('Failed to fetch imports:', error);
            toast.error(t('serverImport.fetchFailed'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, t]);

    const isImportEnabled =
        isEnabled(settings?.server_allow_user_made_import) &&
        supportsDaemonFeature(server?.node?.capabilities, 'import', server?.node?.daemon_type);

    React.useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    // Only ask for imports once we know the feature is on, so a disabled panel shows no error toast.
    React.useEffect(() => {
        if (settingsLoading || permissionsLoading || !isImportEnabled) return;
        fetchImports();
    }, [settingsLoading, permissionsLoading, isImportEnabled, fetchImports]);

    const getStatusConfig = (status: ImportItem['status']) => {
        switch (status) {
            case 'completed':
                return {
                    icon: CheckCircle,
                    color: 'text-emerald-500',
                    bg: 'bg-emerald-500/10',
                    border: 'border-emerald-500/20',
                    label: t('common.completed'),
                    wrapperClass: 'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400',
                };
            case 'failed':
                return {
                    icon: XCircle,
                    color: 'text-red-500',
                    bg: 'bg-red-500/10',
                    border: 'border-red-500/20',
                    label: t('common.failed'),
                    wrapperClass: 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400',
                };
            case 'importing':
                return {
                    icon: Loader2,
                    color: 'text-sky-500',
                    bg: 'bg-sky-500/10',
                    border: 'border-sky-500/20',
                    label: t('common.importing'),
                    spin: true,
                    wrapperClass: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                };
            default:
                return {
                    icon: Clock,
                    color: 'text-amber-600 dark:text-amber-400',
                    bg: 'bg-amber-500/10',
                    border: 'border-amber-500/20',
                    label: t('common.pending'),
                    wrapperClass: 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
                };
        }
    };

    const showHeaderCreateAction = isImportEnabled && canManage && imports.length > 0;

    if (permissionsLoading || settingsLoading) {
        return (
            <div className='flex items-center justify-center p-12'>
                <Loader2 className='text-primary h-8 w-8 animate-spin' />
            </div>
        );
    }

    if (!isImportEnabled) {
        return (
            <div className='space-y-6'>
                <ServerPageHeader title={t('serverImport.title')} description={t('serverImport.description')} />
                <EmptyState
                    title={t('serverImport.featureDisabled')}
                    description={t('serverImport.featureDisabledDescription')}
                    icon={DownloadCloud}
                    action={
                        <Button variant='secondary' onClick={() => router.back()}>
                            {t('common.goBack')}
                        </Button>
                    }
                />
            </div>
        );
    }

    return (
        <div className='space-y-6 pb-12'>
            <WidgetRenderer widgets={getWidgets('server-import', 'top-of-page')} />
            <ServerPageHeader
                title={t('serverImport.title')}
                description={t('serverImport.description')}
                actions={
                    <div className='flex w-full flex-wrap gap-2 sm:w-auto sm:flex-nowrap sm:items-center sm:gap-3'>
                        {showHeaderCreateAction && (
                            <Button
                                size='default'
                                variant='default'
                                onClick={() => router.push(`/server/${uuidShort}/import/new`)}
                                className='order-1 min-w-0 flex-1 sm:order-2 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('serverImport.createImport')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={fetchImports}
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
            <WidgetRenderer widgets={getWidgets('server-import', 'after-header')} />

            <WidgetRenderer widgets={getWidgets('server-import', 'before-imports-list')} />

            {imports.length === 0 ? (
                <EmptyState
                    title={t('serverImport.noImports')}
                    description={t('serverImport.noImportsDescription')}
                    icon={DownloadCloud}
                    action={
                        canManage && (
                            <Button
                                size='default'
                                variant='default'
                                onClick={() => router.push(`/server/${uuidShort}/import/new`)}
                            >
                                <Plus className='mr-2 h-6 w-6' />
                                {t('serverImport.createImport')}
                            </Button>
                        )
                    }
                />
            ) : (
                <div className='grid grid-cols-1 gap-4'>
                    {imports.map((item) => {
                        const statusConfig = getStatusConfig(item.status);

                        return (
                            <ResourceCard
                                key={item.id}
                                icon={statusConfig.icon}
                                iconWrapperClassName={statusConfig.wrapperClass}
                                iconClassName={statusConfig.spin ? 'animate-spin' : ''}
                                title={item.host}
                                description={
                                    <div className='flex flex-col gap-1'>
                                        <span className='text-muted-foreground text-xs font-medium'>
                                            {item.user} @ {item.type.toUpperCase()} ({item.port})
                                        </span>
                                        {item.error && (
                                            <span className='text-xs font-medium text-red-500/80'>{item.error}</span>
                                        )}
                                    </div>
                                }
                                badges={[
                                    {
                                        label: statusConfig.label,
                                        className: cn(statusConfig.bg, statusConfig.border, statusConfig.color),
                                    },
                                    {
                                        label: formatDate(item.created_at),
                                        className: 'bg-background/50 border border-border/40 text-muted-foreground',
                                    },
                                ]}
                                actions={
                                    <div className='text-muted-foreground flex items-center gap-4 text-xs'>
                                        <div className='flex flex-col items-end'>
                                            <span className='text-foreground/80 font-medium'>
                                                {item.source_location}
                                            </span>
                                            <span className='text-muted-foreground text-xs'>
                                                {t('serverImport.source')}
                                            </span>
                                        </div>
                                        <span className='text-muted-foreground/30'>→</span>
                                        <div className='flex flex-col items-start'>
                                            <span className='text-foreground/80 font-medium'>
                                                {item.destination_location}
                                            </span>
                                            <span className='text-muted-foreground text-xs'>
                                                {t('serverImport.destination')}
                                            </span>
                                        </div>
                                    </div>
                                }
                            />
                        );
                    })}
                </div>
            )}

            <WidgetRenderer widgets={getWidgets('server-import', 'after-imports-list')} />
            <WidgetRenderer widgets={getWidgets('server-import', 'bottom-of-page')} />
        </div>
    );
}
