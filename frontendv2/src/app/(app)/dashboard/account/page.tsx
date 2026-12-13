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

import { useState, useEffect } from 'react';
import { useSearchParams, useRouter } from 'next/navigation';
import NextImage from 'next/image';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateInTz } from '@/lib/dateUtils';
import { Tab } from '@headlessui/react';
import { cn } from '@/lib/utils';
import ProfileTab from '@/components/account/ProfileTab';
import SettingsTab from '@/components/account/SettingsTab';
import SshKeysTab from '@/components/account/SshKeysTab';
import StorageTab from '@/components/account/StorageTab';
import ApiKeysTab from '@/components/account/ApiKeysTab';
import McpTab from '@/components/account/McpTab';
import ActivityTab from '@/components/account/ActivityTab';
import MailTab from '@/components/account/MailTab';
import NotificationsTab from '@/components/account/NotificationsTab';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { Sensitive } from '@/components/common/Sensitive';
import { NavigationHubTabs } from '@/components/layout/NavigationHubTabs';

export default function AccountPage() {
    const { t } = useTranslation();
    const { user, isLoading } = useSession();
    const dateOpts = useDateFormatOptions();
    const searchParams = useSearchParams();
    const router = useRouter();

    const { getWidgets, fetchWidgets } = usePluginWidgets('dashboard-account');

    useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const tabs = [
        { id: 'profile', name: t('account.profile'), component: ProfileTab },
        { id: 'settings', name: t('account.settings'), component: SettingsTab },
        { id: 'notifications', name: t('account.notifications.title'), component: NotificationsTab },
        { id: 'ssh-keys', name: t('account.sshKeys.title'), component: SshKeysTab },
        { id: 'storage', name: t('account.storage.title'), component: StorageTab },
        { id: 'api-keys', name: t('account.apiKeys.title'), component: ApiKeysTab },
        { id: 'mcp', name: t('account.mcp.title'), component: McpTab },
        { id: 'activity', name: t('account.activity.title'), component: ActivityTab },
        { id: 'mail', name: t('account.mail.title'), component: MailTab },
    ];

    const initialTabIndex = tabs.findIndex((tab) => tab.id === searchParams.get('tab'));
    const [selectedIndex, setSelectedIndex] = useState(initialTabIndex >= 0 ? initialTabIndex : 0);

    const handleTabChange = (index: number) => {
        setSelectedIndex(index);
        router.replace(`/dashboard/account?tab=${tabs[index].id}`);
    };

    const formatDate = (dateString?: string) => {
        if (!dateString) return t('account.unknown');
        const formatted = formatDateInTz(dateString, dateOpts);
        return formatted === '-' ? t('account.unknown') : formatted;
    };

    const getUserInitials = () => {
        if (!user) return 'U';
        return (
            `${user.first_name?.[0] || ''}${user.last_name?.[0] || ''}`.toUpperCase() ||
            user.username?.[0]?.toUpperCase() ||
            'U'
        );
    };

    const showProfileSkeleton = isLoading && !user;

    return (
        <div className='space-y-6'>
            <WidgetRenderer widgets={getWidgets('dashboard-account', 'top-of-page')} />

            <div>
                {showProfileSkeleton ? (
                    <div className='flex items-center gap-4'>
                        <div className='bg-muted/50 h-12 w-12 shrink-0 animate-pulse rounded-full' />
                        <div className='flex w-full flex-col space-y-1.5'>
                            <div className='bg-muted/50 h-6 w-40 animate-pulse rounded-md' />
                            <div className='bg-muted/40 h-4 w-56 animate-pulse rounded-md' />
                        </div>
                    </div>
                ) : (
                    <div className='flex items-center gap-4'>
                        {user?.avatar ? (
                            <NextImage
                                src={user.avatar}
                                alt={user.username || 'User avatar'}
                                width={48}
                                height={48}
                                unoptimized
                                className='h-12 w-12 shrink-0 rounded-full object-cover'
                            />
                        ) : (
                            <div className='bg-muted flex h-12 w-12 shrink-0 items-center justify-center rounded-full'>
                                <span className='text-foreground/80 text-sm font-semibold'>{getUserInitials()}</span>
                            </div>
                        )}
                        <div className='min-w-0'>
                            <h1 className='text-foreground text-xl font-semibold tracking-tight sm:text-[1.375rem]'>
                                {user?.username}
                            </h1>
                            <p className='text-muted-foreground text-sm [overflow-wrap:anywhere]'>
                                <Sensitive>{user?.email}</Sensitive>
                                <span className='mx-1.5' aria-hidden>
                                    ·
                                </span>
                                {t('account.memberSince')}{' '}
                                {user?.first_seen ? (
                                    formatDate(user.first_seen)
                                ) : isLoading ? (
                                    <span className='bg-muted/40 inline-block h-3.5 w-28 animate-pulse rounded-md align-middle' />
                                ) : (
                                    formatDate(undefined)
                                )}
                            </p>
                        </div>
                    </div>
                )}
                <NavigationHubTabs className='mt-4' />
            </div>
            <WidgetRenderer widgets={getWidgets('dashboard-account', 'after-profile-card')} />

            <Tab.Group selectedIndex={selectedIndex} onChange={handleTabChange}>
                <div className='grid gap-6 lg:grid-cols-[12rem_minmax(0,1fr)] lg:gap-8'>
                    <div className='lg:hidden'>
                        <select
                            value={selectedIndex}
                            onChange={(e) => handleTabChange(Number(e.target.value))}
                            className='border-border bg-background focus:ring-primary/20 h-9 w-full rounded-md border px-3 text-sm focus:ring-2 focus:outline-none'
                        >
                            {tabs.map((tab, index) => (
                                <option key={tab.id} value={index}>
                                    {tab.name}
                                </option>
                            ))}
                        </select>
                    </div>

                    <Tab.List className='hidden flex-col gap-0.5 self-start lg:sticky lg:top-20 lg:flex'>
                        {tabs.map((tab) => (
                            <Tab
                                key={tab.id}
                                className={({ selected }) =>
                                    cn(
                                        'h-8 rounded-md px-3 text-left text-[13px] font-medium whitespace-nowrap transition-colors focus:outline-none',
                                        selected
                                            ? 'bg-foreground/[0.07] text-foreground'
                                            : 'text-muted-foreground hover:text-foreground hover:bg-foreground/[0.04]',
                                    )
                                }
                            >
                                {tab.name}
                            </Tab>
                        ))}
                    </Tab.List>

                    <Tab.Panels className='min-w-0'>
                        {tabs.map((tab) => (
                            <Tab.Panel key={tab.id} className='focus:outline-none'>
                                <tab.component />
                            </Tab.Panel>
                        ))}
                    </Tab.Panels>
                </div>
            </Tab.Group>
            <WidgetRenderer widgets={getWidgets('dashboard-account', 'after-tabs')} />
            <WidgetRenderer widgets={getWidgets('dashboard-account', 'bottom-of-page')} />
        </div>
    );
}
