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

import { Cookie } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { useSettings } from '@/contexts/SettingsContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { setAnalyticsCookie } from '@/lib/analytics-cookie';

/** Asks once about optional cookies (device recognition, and usage stats when enabled). Declining is as easy as accepting. */
export default function AnalyticsConsentBanner({ usageStats }: { usageStats: boolean }) {
    const { t } = useTranslation();
    const { settings } = useSettings();
    const panel = settings?.app_name?.trim() || 'FeatherPanel';
    const privacyUrl = settings?.legal_privacy?.trim();

    return (
        <div
            role='region'
            aria-label={t('account.analyticsConsent.title')}
            className='animate-in fade-in slide-in-from-bottom-2 fixed inset-x-3 bottom-3 z-[60] duration-200 sm:inset-x-auto sm:right-4 sm:bottom-4 sm:w-[22rem]'
        >
            <div className='fp-surface space-y-2.5 rounded-lg border p-3 shadow-lg'>
                <p className='text-foreground flex items-center gap-2 text-xs font-semibold'>
                    <Cookie className='text-primary h-3.5 w-3.5 shrink-0' aria-hidden='true' />
                    {t('account.analyticsConsent.title')}
                </p>
                <p className='text-muted-foreground text-xs leading-relaxed'>
                    {t(
                        usageStats
                            ? 'account.analyticsConsent.description'
                            : 'account.analyticsConsent.descriptionNoStats',
                        { panel },
                    )}{' '}
                    {privacyUrl ? (
                        <a
                            href={privacyUrl}
                            target='_blank'
                            rel='noopener noreferrer'
                            className='text-primary underline-offset-4 hover:underline'
                        >
                            {t('account.analyticsConsent.privacyPolicy')}
                        </a>
                    ) : (
                        t('account.analyticsConsent.changeLater')
                    )}
                </p>
                <div className='flex gap-2'>
                    <Button
                        variant='outline'
                        size='sm'
                        className='h-7 flex-1 text-xs'
                        onClick={() => setAnalyticsCookie(false)}
                    >
                        {t('account.analyticsConsent.decline')}
                    </Button>
                    <Button size='sm' className='h-7 flex-1 text-xs' onClick={() => setAnalyticsCookie(true)}>
                        {t('account.analyticsConsent.accept')}
                    </Button>
                </div>
            </div>
        </div>
    );
}
