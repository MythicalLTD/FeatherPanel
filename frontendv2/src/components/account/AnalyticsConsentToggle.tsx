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
import { toast } from 'sonner';
import { Switch } from '@/components/ui/switch';
import { useSettings } from '@/contexts/SettingsContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { ANALYTICS_CONSENT_EVENT, getAnalyticsChoice, setAnalyticsCookie } from '@/lib/analytics-cookie';

/** Lets a visitor change the answer they gave in the cookie banner. The choice is kept in this browser. */
export function AnalyticsConsentToggle() {
    const { t } = useTranslation();
    const { core } = useSettings();
    const [consent, setConsent] = useState<boolean | null>(null);
    const label = core?.telemetry === true ? t('account.analyticsEnabled') : t('account.optionalCookiesEnabled');

    useEffect(() => {
        const update = () => setConsent(getAnalyticsChoice());
        update();
        window.addEventListener(ANALYTICS_CONSENT_EVENT, update);
        return () => window.removeEventListener(ANALYTICS_CONSENT_EVENT, update);
    }, []);

    return (
        <div className='flex items-center justify-between gap-4'>
            <p className='text-muted-foreground text-xs leading-relaxed'>{label}</p>
            <Switch
                checked={consent === true}
                onCheckedChange={(next) => {
                    setAnalyticsCookie(next);
                    toast.success(next ? t('account.analyticsOn') : t('account.analyticsOff'));
                }}
                aria-label={label}
            />
        </div>
    );
}
