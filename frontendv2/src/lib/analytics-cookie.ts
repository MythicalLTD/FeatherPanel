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

export const ANALYTICS_COOKIE_NAME = 'featherpanel_analytics';
export const ANALYTICS_CONSENT_COOKIE_NAME = 'featherpanel_analytics_consent_v2';
/** Choices made while browser analytics was disabled are not treated as consent to the new tracker. */
const LEGACY_CONSENT_COOKIE_NAME = 'featherpanel_analytics_consent_v1';
export const ANALYTICS_CONSENT_EVENT = 'featherpanel:analytics-consent';
/** Optional device recognition (UserDeviceTracker): a random ID kept only after the visitor accepts. */
export const DEVICE_ID_COOKIE_NAME = '_fp_ui_sid';
export const DEVICE_ID_STORAGE_KEY = 'fp:ui:pref:sync';
/** A choice is asked again after six months. */
const CONSENT_MAX_AGE = 180 * 24 * 60 * 60;

function readCookie(name: string): string | null {
    if (typeof document === 'undefined') return null;
    for (const part of document.cookie.split(';')) {
        const index = part.indexOf('=');
        if (index > -1 && part.slice(0, index).trim() === name) return part.slice(index + 1).trim();
    }
    return null;
}

/**
 * Stores the visitor's choice for optional cookies and usage stats. Declining is stored as well, so the banner
 * does not return, and removes the device ID.
 */
export function setAnalyticsCookie(enabled: boolean): void {
    if (typeof document === 'undefined') return;
    const secure = window.location?.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `${ANALYTICS_CONSENT_COOKIE_NAME}=${enabled ? 'granted' : 'denied'}; path=/; max-age=${CONSENT_MAX_AGE}; SameSite=Lax${secure}`;
    const removed = enabled
        ? [ANALYTICS_COOKIE_NAME, LEGACY_CONSENT_COOKIE_NAME]
        : [ANALYTICS_COOKIE_NAME, LEGACY_CONSENT_COOKIE_NAME, DEVICE_ID_COOKIE_NAME];
    for (const name of removed) {
        document.cookie = `${name}=; path=/; max-age=0; SameSite=Lax`;
    }
    if (!enabled) {
        try {
            window.localStorage?.removeItem(DEVICE_ID_STORAGE_KEY);
        } catch {
            /* Storage can be blocked; the cookie is already gone. */
        }
    }
    window.dispatchEvent(new Event(ANALYTICS_CONSENT_EVENT));
}

function globalPrivacyControl(): boolean {
    return (
        typeof navigator !== 'undefined' &&
        (navigator as { globalPrivacyControl?: boolean }).globalPrivacyControl === true
    );
}

/**
 * The visitor's answer, whatever the environment: true accepted, false declined or blocked by
 * Global Privacy Control, null not asked yet. Drives the banner and the profile switch.
 */
export function getAnalyticsChoice(): boolean | null {
    if (typeof document === 'undefined') return null;
    if (globalPrivacyControl()) return false;
    const value = readCookie(ANALYTICS_CONSENT_COOKIE_NAME);
    if (value === 'granted') return true;
    if (value === 'denied') return false;
    return null;
}

/** Optional cookies (device recognition) are allowed in every environment once the visitor accepted. */
export function hasOptionalCookieConsent(): boolean {
    return getAnalyticsChoice() === true;
}

/** Whether usage stats may be sent: the visitor accepted and this is a production build on a real host. */
export function getAnalyticsConsent(): boolean | null {
    if (typeof document === 'undefined') return null;
    if (!isClientTelemetryEnvironment()) return false;
    return getAnalyticsChoice();
}

export function getAnalyticsCookie(): boolean {
    return getAnalyticsConsent() === true;
}

export function isAnalyticsPreferenceCookie(name: string): boolean {
    return (
        name === ANALYTICS_COOKIE_NAME || name === ANALYTICS_CONSENT_COOKIE_NAME || name === LEGACY_CONSENT_COOKIE_NAME
    );
}

/** Development builds and local hosts never load the tracker, so test traffic stays out of the statistics.
 * The banner still shows there, so it can be checked while developing. */
export function isClientTelemetryEnvironment(): boolean {
    if (typeof window === 'undefined') return false;
    if (process.env.NODE_ENV !== 'production') return false;
    const host = window.location?.hostname || '';
    return !(
        host === 'localhost' ||
        host.endsWith('.localhost') ||
        host === '127.0.0.1' ||
        host === '[::1]' ||
        host === '::1'
    );
}
