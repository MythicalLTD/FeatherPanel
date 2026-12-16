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

import Link from 'next/link';
import { Archive, Calendar, Database, Folder, Package, PlayCircle, Settings, Users, UserRound } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { isEnabled, isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { useServerPermissions } from '@/hooks/useServerPermissions';

interface ServerQuickActionsProps {
    uuidShort: string;
}

export function ServerQuickActions({ uuidShort }: ServerQuickActionsProps) {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const { hasPermission } = useServerPermissions(uuidShort);

    const actions = [
        { key: 'files', href: 'files', permission: 'file.read', icon: Folder },
        { key: 'backups', href: 'backups', permission: 'backup.read', icon: Archive },
        { key: 'databases', href: 'databases', permission: 'database.read', icon: Database },
        { key: 'schedules', href: 'schedules', permission: 'schedule.read', icon: Calendar },
        { key: 'startup', href: 'startup', permission: 'startup.read', icon: PlayCircle },
        { key: 'settings', href: 'settings', permission: 'settings.reinstall', icon: Settings },
        { key: 'players', href: 'players', permission: 'control.console', icon: Users },
        { key: 'software', href: 'software', permission: 'file.read', icon: Package },
        { key: 'users', href: 'users', permission: 'user.read', icon: UserRound },
    ] as const;

    const available = actions.filter((action) => {
        if (!hasPermission(action.permission)) return false;
        if (action.key === 'schedules' && !isEnabledUnlessExplicitlyFalse(settings?.server_allow_schedules)) return false;
        if (action.key === 'users' && !isEnabled(settings?.server_allow_subusers)) return false;
        return true;
    });

    if (available.length === 0) return null;

    return (
        <section className='fp-surface rounded-lg border p-4'>
            <h2 className='mb-3 text-sm font-semibold'>{t('serverQuickActions.title')}</h2>
            <div className='flex flex-wrap gap-2'>
                {available.map(({ key, href, icon: Icon }) => (
                    <Button key={key} asChild size='sm' variant='outline'>
                        <Link href={`/server/${uuidShort}/${href}`}>
                            <Icon className='mr-1.5 h-3.5 w-3.5' />
                            {t(`navigation.items.${key}`)}
                        </Link>
                    </Button>
                ))}
            </div>
        </section>
    );
}
