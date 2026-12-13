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

import { useSettings } from '@/contexts/SettingsContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { FEATHERPANEL_MARKETING_URL, shouldShowPoweredBy } from '@/lib/branding';
import { cn } from '@/lib/utils';
import { PoweredByFeatherPanel } from '@/components/branding/PoweredByFeatherPanel';
import { ConfiguredLinks } from '@/components/branding/ConfiguredLinks';
import { getConfiguredLinks } from '@/lib/configured-links';

interface PanelBrandingFooterProps {
    appName?: string;
    className?: string;
    align?: 'left' | 'center';
}

export function PanelBrandingFooter({ appName, className, align = 'center' }: PanelBrandingFooterProps) {
    const { settings, core } = useSettings();
    const { t } = useTranslation();
    const showBranding = shouldShowPoweredBy(settings);
    const configuredLinks = getConfiguredLinks(settings, t);

    if (!showBranding && configuredLinks.length === 0) {
        return null;
    }

    const displayName = appName ?? settings?.app_name ?? 'Panel';
    const version = core?.version?.replace(/^v/i, '') ?? '';

    return (
        <div
            className={cn('text-muted-foreground text-xs', align === 'center' ? 'text-center' : 'text-left', className)}
        >
            <ConfiguredLinks
                variant='inline'
                className={cn('mb-3', align === 'center' ? 'justify-center' : 'justify-start')}
            />
            {showBranding ? (
                <p
                    className={cn(
                        'inline-flex flex-wrap items-center gap-x-2 gap-y-1',
                        align === 'center' ? 'justify-center' : 'justify-start',
                    )}
                >
                    <span>{t('branding.running_on', { name: displayName, version }).trim()}</span>
                    <span aria-hidden className='opacity-50'>
                        ·
                    </span>
                    <PoweredByFeatherPanel variant='inline' className='inline' />
                    <span aria-hidden className='opacity-50'>
                        ·
                    </span>
                    <a
                        href={FEATHERPANEL_MARKETING_URL}
                        target='_blank'
                        rel='noopener noreferrer'
                        className='hover:text-foreground underline-offset-4 transition-colors hover:underline'
                    >
                        {t('branding.copyright', { company: 'MythicalSystems' })}
                    </a>
                </p>
            ) : null}
        </div>
    );
}
