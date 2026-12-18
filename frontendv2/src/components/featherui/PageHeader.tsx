/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studios
Copyright (C) 2025 FeatherPanel Contributors
Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Affero General Public License as published
    40|by the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

See the LICENSE file or <https://www.gnu.org/licenses/>.
*/

'use client';

import React, { ComponentType } from 'react';
import { usePathname } from 'next/navigation';
import { cn } from '@/lib/utils';
import { LucideIcon } from 'lucide-react';
import { AdminBreadcrumbs } from '@/components/admin/AdminBreadcrumbs';
import { NavigationHubTabs } from '@/components/layout/NavigationHubTabs';

interface PageHeaderProps {
    title: string;
    description?: React.ReactNode;
    /** Accepted for compatibility; headers no longer draw an icon tile. */
    icon?: LucideIcon | ComponentType<{ className?: string }>;
    actions?: React.ReactNode;
    className?: string;
}

export function PageHeader({ title, description, actions, className }: PageHeaderProps) {
    // The header is plain text on the page (no card): breadcrumbs, title, one line of context,
    // actions on the right and, when the page is part of a hub, its tabs underneath.
    const pathname = usePathname() ?? '';
    const withCrumbs = pathname.startsWith('/admin/');
    // Server, VDS and WebSpace pages draw their hub tabs in their own header.
    const withHubTabs = pathname === '/admin' || pathname.startsWith('/admin/') || pathname.startsWith('/dashboard');
    return (
        <header data-fp-page-header className={cn('w-full min-w-0', className)}>
            {withCrumbs ? <AdminBreadcrumbs className='mb-2' /> : null}
            <div className='flex flex-wrap items-end justify-between gap-x-6 gap-y-3'>
                <div className='max-w-full min-w-0 space-y-1'>
                    <h1 className='text-xl font-semibold tracking-tight [overflow-wrap:anywhere] sm:text-[1.375rem] sm:leading-8'>
                        {title}
                    </h1>
                    {description && (
                        <div className='text-muted-foreground max-w-2xl text-sm [overflow-wrap:anywhere]'>
                            {description}
                        </div>
                    )}
                </div>
                {actions && (
                    <div className='fp-page-header-actions flex max-w-full flex-wrap items-center gap-2 [&>div]:max-w-full [&>div]:flex-wrap'>
                        {actions}
                    </div>
                )}
            </div>
            {withHubTabs ? <NavigationHubTabs className='mt-4' /> : null}
        </header>
    );
}
