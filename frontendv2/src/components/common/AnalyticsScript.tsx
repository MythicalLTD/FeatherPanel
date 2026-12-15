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
import { usePathname } from 'next/navigation';
import { useSettings } from '@/contexts/SettingsContext';
import {
    ANALYTICS_CONSENT_EVENT,
    getAnalyticsChoice,
    getAnalyticsConsent,
    isClientTelemetryEnvironment,
} from '@/lib/analytics-cookie';
import { PANEL_ANALYTICS_EVENT, PANEL_ANALYTICS_UI_EVENT, analyticsPage } from '@/lib/panel-analytics';
import AnalyticsConsentBanner from '@/components/common/AnalyticsConsentBanner';

export const UMAMI_SCRIPT_URL = 'https://dynhost.mythical.systems/script.js';
export const UMAMI_WEBSITE_ID = '71281b01-8c95-4fac-9f58-6d68aac179d7';
export const UMAMI_TRACKER_ID = 'featherpanel-umami-tracker';

type UmamiPayload = Record<string, unknown>;
type UmamiWindow = Window & { umami?: { track: (payload: (props: UmamiPayload) => UmamiPayload) => void } };

/**
 * Sends one pageview or event. The URL, title and referrer are replaced with a route template
 * (/server/[uuidShort]/files), so server IDs, names, query strings and page titles never leave the browser.
 */
function send(event?: { name: string; data: Record<string, string> }): void {
    if (getAnalyticsConsent() !== true) return;
    const umami = (window as UmamiWindow).umami;
    if (!umami) return;
    const page = analyticsPage(window.location.pathname);
    try {
        umami.track((props) => ({
            ...props,
            url: page,
            title: page,
            referrer: '',
            ...(event ? { name: event.name, data: { ...event.data, page } } : {}),
        }));
    } catch {
        /* Analytics must never interrupt the panel. */
    }
}

function stringData(detail: unknown): Record<string, string> {
    const data: Record<string, string> = {};
    if (!detail || typeof detail !== 'object') return data;
    for (const [key, value] of Object.entries(detail)) if (typeof value === 'string') data[key] = value;
    return data;
}

/**
 * Shows the cookie banner, and loads Umami only when the administrator left telemetry on and the visitor accepted.
 * Pageviews and the already sanitized panel events are sent by hand; Umami's own auto-tracking stays off.
 */
export default function AnalyticsScript() {
    const { core } = useSettings();
    const pathname = usePathname();
    const [choice, setChoice] = useState<boolean | null | undefined>(undefined);
    const enabled = core?.telemetry === true;
    // The banner also shows in development; the tracker only loads in production on a real host.
    const active = enabled && choice === true && isClientTelemetryEnvironment();

    useEffect(() => {
        const update = () => setChoice(getAnalyticsChoice());
        update();
        window.addEventListener(ANALYTICS_CONSENT_EVENT, update);
        return () => window.removeEventListener(ANALYTICS_CONSENT_EVENT, update);
    }, []);

    useEffect(() => {
        const existing = document.getElementById(UMAMI_TRACKER_ID);
        if (!active) {
            existing?.remove();
            delete (window as UmamiWindow).umami;
            return;
        }
        if (existing) return;
        const script = document.createElement('script');
        script.id = UMAMI_TRACKER_ID;
        script.src = UMAMI_SCRIPT_URL;
        script.defer = true;
        script.dataset.websiteId = UMAMI_WEBSITE_ID;
        script.dataset.autoTrack = 'false';
        script.dataset.doNotTrack = 'true';
        script.dataset.excludeSearch = 'true';
        script.dataset.excludeHash = 'true';
        script.addEventListener('load', () => send());
        document.head.appendChild(script);
    }, [active]);

    useEffect(() => {
        if (active) send();
    }, [active, pathname]);

    useEffect(() => {
        if (!active) return;
        const onAction = (event: Event) =>
            send({ name: 'panel.action', data: stringData((event as CustomEvent).detail) });
        const onInteraction = (event: Event) => {
            const data = stringData((event as CustomEvent).detail);
            if (data.event) send({ name: data.event, data: { category: data.category || 'other' } });
        };
        window.addEventListener(PANEL_ANALYTICS_EVENT, onAction);
        window.addEventListener(PANEL_ANALYTICS_UI_EVENT, onInteraction);
        return () => {
            window.removeEventListener(PANEL_ANALYTICS_EVENT, onAction);
            window.removeEventListener(PANEL_ANALYTICS_UI_EVENT, onInteraction);
        };
    }, [active]);

    // The banner asks about optional cookies even when usage stats are off; it then leaves them out.
    return choice === null ? <AnalyticsConsentBanner usageStats={enabled} /> : null;
}
