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

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { UserPlus, HardDrive, Download } from 'lucide-react';
import { useSession } from '@/contexts/SessionContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { cn } from '@/lib/utils';
import { Button } from '@/components/featherui/Button';
import { CreateServerAction } from './CreateServerAction';

export interface WelcomeChip {
    id: string;
    label: string;
    tone?: 'ok' | 'warn' | 'info' | 'neutral';
    icon?: 'ok' | 'warn' | 'info' | 'nodes';
}

interface WelcomeWidgetProps {
    version?: string;
    chips?: WelcomeChip[];
    updateAvailable?: boolean;
    latestVersion?: string;
}

// Status reads as a coloured dot plus text; no filled pills.
const chipDot = {
    ok: 'bg-emerald-500',
    warn: 'bg-amber-500',
    info: 'bg-sky-500',
    neutral: 'bg-muted-foreground/50',
};

const NAME_MARK = '\u0000';

function greetingKey(hour: number): string {
    if (hour >= 5 && hour < 12) return 'dashboard.home.greeting_morning';
    if (hour >= 12 && hour < 18) return 'dashboard.home.greeting_afternoon';
    return 'dashboard.home.greeting_evening';
}

/** Admin home hero: greeting, panel version and health chips, and the main admin shortcuts. */
export function WelcomeWidget({ version, chips = [], updateAvailable }: WelcomeWidgetProps) {
    const { user, isLoading: sessionLoading } = useSession();
    const { t } = useTranslation();
    const { settings } = useSettings();
    const [hour, setHour] = useState<number | null>(null);

    useEffect(() => {
        const update = () => setHour(new Date().getHours());
        update();
        const id = setInterval(update, 60_000);
        return () => clearInterval(id);
    }, []);

    const userLoading = sessionLoading && !user;
    const name = user?.first_name?.trim() || user?.username?.trim() || '';
    const [before, after] = name ? t(greetingKey(hour ?? 12), { name: NAME_MARK }).split(NAME_MARK) : ['', ''];
    const versionLoading = version === undefined;

    return (
        <section className='min-w-0'>
            <div className='flex min-w-0 flex-col gap-4 lg:flex-row lg:items-end lg:justify-between'>
                <div className='min-w-0'>
                    <h1 className='text-xl font-semibold tracking-tight wrap-break-word sm:text-[1.375rem] sm:leading-8'>
                        {userLoading || hour === null ? (
                            <span
                                className='bg-muted/50 inline-block h-7 w-56 animate-pulse rounded-md align-middle'
                                aria-busy='true'
                            />
                        ) : name ? (
                            <>
                                {before}
                                {name}
                                {after}
                            </>
                        ) : (
                            t('dashboard.home.greeting_fallback')
                        )}
                    </h1>
                    <ul className='text-muted-foreground mt-1.5 flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px]'>
                        <li>
                            {settings?.app_name || t('admin.dashboard.title')}
                            {' · '}
                            {t('admin.welcome.running_version', {
                                version: versionLoading ? t('common.loading') : version || t('common.unknown'),
                            })}
                        </li>
                        {chips.map((chip) => (
                            <li key={chip.id} className='inline-flex items-center gap-1.5'>
                                <span
                                    className={cn('h-1.5 w-1.5 shrink-0 rounded-full', chipDot[chip.tone || 'neutral'])}
                                    aria-hidden
                                />
                                <span>{chip.label}</span>
                            </li>
                        ))}
                    </ul>
                </div>

                <div className='flex shrink-0 flex-wrap items-center gap-2'>
                    {updateAvailable && (
                        <Button asChild variant='warning' className='gap-1.5'>
                            <Link href='/admin/updates'>
                                <Download className='h-3.5 w-3.5 shrink-0' />
                                <span className='truncate'>{t('admin.welcome.view_updates')}</span>
                            </Link>
                        </Button>
                    )}
                    <Button asChild variant='outline' className='gap-1.5'>
                        <Link href='/admin/nodes'>
                            <HardDrive className='h-3.5 w-3.5 shrink-0' />
                            <span className='truncate'>{t('admin.welcome.manage_nodes')}</span>
                        </Link>
                    </Button>
                    <Button asChild variant='outline' className='gap-1.5'>
                        <Link href='/admin/users/create'>
                            <UserPlus className='h-3.5 w-3.5 shrink-0' />
                            <span className='truncate'>{t('admin.welcome.add_user')}</span>
                        </Link>
                    </Button>
                    <CreateServerAction />
                </div>
            </div>
        </section>
    );
}
