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

import { isAnalyticsPreferenceCookie } from '@/lib/analytics-cookie';
import axios, { AxiosError, AxiosInstance, InternalAxiosRequestConfig } from 'axios';
import { getClientSyncHeaders } from '@/lib/clientIdentity';
import { isCloudflareChallengeAxios } from '@/lib/cloudflare-challenge';
import { acquireWingsSlot, isWingsAdminNodeRequest, releaseWingsSlot } from '@/lib/wingsRequestQueue';
import { attachPanelApiHistoryInterceptor } from '@/lib/panel-api-history';
import { attachPanelAnalyticsInterceptor } from '@/lib/panel-analytics';
import { attachRequestResilience } from '@/lib/request-resilience';
import { parseReauthMethods, REAUTH_REQUIRED_CODE, requestReauth } from '@/lib/reauth';

type WingsQueuedAxiosRequestConfig = InternalAxiosRequestConfig & {
    _wingsQueued?: boolean;
};

type ReauthRetryConfig = InternalAxiosRequestConfig & {
    _fpReauthRetried?: boolean;
};

// Same-origin panel API calls must include cookies (session). Default axios does not.
axios.defaults.withCredentials = true;

// API base configuration
const api = axios.create({
    baseURL: '/api',
    headers: {
        'Content-Type': 'application/json',
    },
    withCredentials: true,
});

/** Ban details for the login page, kept when a signed-in user is sent there because of a ban. */
export const BAN_NOTICE_KEY = 'fp_ban_notice';

const handleAuthStateFailure = (banNotice?: string) => {
    if (typeof window === 'undefined') return;

    // Several requests can fail at once: a later one must not wipe the notice.
    const keptBanNotice = banNotice ?? sessionStorage.getItem(BAN_NOTICE_KEY);

    const preservedClientSync = localStorage.getItem('fp:ui:pref:sync');

    // Clear all storage
    localStorage.clear();
    sessionStorage.clear();
    if (keptBanNotice) {
        sessionStorage.setItem(BAN_NOTICE_KEY, keptBanNotice);
    }

    if (preservedClientSync) {
        localStorage.setItem('fp:ui:pref:sync', preservedClientSync);
    }

    // Clear cookies
    document.cookie.split(';').forEach((cookie) => {
        const eqPos = cookie.indexOf('=');
        const name = eqPos > -1 ? cookie.substring(0, eqPos).trim() : cookie.trim();
        if (name === '_fp_ui_sid' || isAnalyticsPreferenceCookie(name)) {
            return;
        }
        document.cookie = `${name}=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/`;
    });

    // Redirect unauthenticated users directly to login.
    // Absolute URL: full reload is intentional after clearing auth storage.
    if (!window.location.pathname.startsWith('/auth')) {
        window.location.href = window.location.origin + '/auth/login';
    }
};

const attachClientSyncRequestInterceptor = (client: AxiosInstance) => {
    client.interceptors.request.use((config) => {
        // Never attach panel identity headers to cross-origin Wings/node URLs -
        // those hosts do not allow X-FP-UI-* in Access-Control-Allow-Headers.
        const absoluteUrl = (() => {
            const url = String(config.url || '');
            if (/^https?:\/\//i.test(url)) return url;
            const base = String(config.baseURL || '');
            if (/^https?:\/\//i.test(base)) {
                try {
                    return new URL(url || '', base).href;
                } catch {
                    return '';
                }
            }
            return '';
        })();
        if (absoluteUrl && typeof window !== 'undefined' && !absoluteUrl.startsWith(window.location.origin)) {
            return config;
        }

        const syncHeaders = getClientSyncHeaders();
        if (syncHeaders) {
            config.headers = config.headers ?? {};
            Object.assign(config.headers, syncHeaders);
        }
        return config;
    });
};

const releaseWingsQueueSlot = (config?: InternalAxiosRequestConfig) => {
    const wingsConfig = config as WingsQueuedAxiosRequestConfig | undefined;
    if (!wingsConfig?._wingsQueued) {
        return;
    }

    wingsConfig._wingsQueued = false;
    releaseWingsSlot();
};

const attachWingsQueueInterceptor = (client: AxiosInstance) => {
    client.interceptors.request.use(async (config) => {
        const url = String(config.url || '');
        const baseUrl = String(config.baseURL || '');
        const requestPath = url.startsWith('http') ? url : `${baseUrl}${url}`;

        if (!isWingsAdminNodeRequest(url) && !isWingsAdminNodeRequest(requestPath)) {
            return config;
        }

        await acquireWingsSlot();
        (config as WingsQueuedAxiosRequestConfig)._wingsQueued = true;
        return config;
    });

    client.interceptors.response.use(
        (response) => {
            releaseWingsQueueSlot(response.config);
            return response;
        },
        (error: AxiosError) => {
            releaseWingsQueueSlot(error.config);
            return Promise.reject(error);
        },
    );
};

const attachCommonResponseInterceptor = (client: AxiosInstance) => {
    client.interceptors.response.use(
        (response) => response,
        (error: AxiosError<{ error_code?: string; error_message?: string; data?: unknown }>) => {
            // Never treat Cloudflare challenges as a logout cookie may still be valid.
            if (isCloudflareChallengeAxios(error)) {
                return Promise.reject(error);
            }

            // Handle common auth state errors
            const errorCode = error.response?.data?.error_code;
            const status = error.response?.status;
            const requestUrl = String(error.config?.url || '');
            // Only force logout on explicit session/auth failures.
            // Some non-auth endpoints (e.g. FeatherCloud integration) can also return 401
            // for external credential issues and should not clear the user's panel session.
            const isSessionEndpoint = requestUrl.includes('/api/user/session') || requestUrl.includes('/user/session');
            const isAuthEndpoint = requestUrl.includes('/api/user/auth/') || requestUrl.includes('/user/auth/');
            // Guest probes on /auth/* (e.g. GET /user/session while logging in) often 400/401.
            // Clearing cookies there races with a concurrent successful login Set-Cookie and
            // leaves the SPA on the dashboard with a null session until a hard refresh.
            const onAuthPage = typeof window !== 'undefined' && window.location.pathname.startsWith('/auth');
            const shouldForceLogout =
                !onAuthPage &&
                (errorCode === 'INVALID_ACCOUNT_TOKEN' ||
                    errorCode === 'USER_BANNED' ||
                    (status === 401 && (isSessionEndpoint || isAuthEndpoint) && errorCode !== 'TWO_FACTOR_REQUIRED'));

            if (shouldForceLogout) {
                handleAuthStateFailure(
                    errorCode === 'USER_BANNED' ? JSON.stringify(error.response?.data?.data ?? {}) : undefined,
                );
            }
            return Promise.reject(error);
        },
    );
};

/**
 * Sensitive actions answer 403 REAUTH_REQUIRED until the session confirms the account again.
 * Show the shared re-auth dialog and retry the original request once after confirmation.
 */
const attachReauthInterceptor = (client: AxiosInstance) => {
    client.interceptors.response.use(
        (response) => response,
        async (
            error: AxiosError<{
                error_code?: string;
                data?: {
                    methods?: unknown;
                    action?: string;
                    sign_in_again?: boolean;
                    sign_in_again_seconds?: number;
                } | null;
            }>,
        ) => {
            const config = error.config as ReauthRetryConfig | undefined;
            const body = error.response?.data;
            if (
                !config ||
                config._fpReauthRetried ||
                error.response?.status !== 403 ||
                body?.error_code !== REAUTH_REQUIRED_CODE
            ) {
                return Promise.reject(error);
            }
            const confirmed = await requestReauth({
                action: typeof body?.data?.action === 'string' ? body.data.action : undefined,
                methods: parseReauthMethods(body?.data?.methods),
                signInAgain: body?.data?.sign_in_again === true,
                signInAgainMinutes:
                    typeof body?.data?.sign_in_again_seconds === 'number'
                        ? Math.max(1, Math.round(body.data.sign_in_again_seconds / 60))
                        : 5,
            });
            if (!confirmed) {
                return Promise.reject(error);
            }
            config._fpReauthRetried = true;
            return client.request(config);
        },
    );
};

// Attach to both the custom API client and the global axios instance used across the app.
attachRequestResilience(api);
attachRequestResilience(axios);
attachClientSyncRequestInterceptor(api);
attachClientSyncRequestInterceptor(axios);
attachWingsQueueInterceptor(api);
attachWingsQueueInterceptor(axios);
attachCommonResponseInterceptor(api);
attachCommonResponseInterceptor(axios);
attachPanelApiHistoryInterceptor(api);
attachPanelApiHistoryInterceptor(axios);
attachPanelAnalyticsInterceptor(api);
attachPanelAnalyticsInterceptor(axios);
attachReauthInterceptor(api);
attachReauthInterceptor(axios);

export type FeatherpanelApiErrorBody = {
    success?: boolean;
    message?: string;
    error_message?: string;
    error_code?: string | null;
};

/** Human-readable message from panel JSON errors (e.g. ApiResponse::error). */
export function getFeatherpanelApiErrorMessage(error: unknown): string | null {
    if (!axios.isAxiosError(error)) {
        return null;
    }
    const d = error.response?.data;
    if (!d || typeof d !== 'object') {
        return null;
    }
    const body = d as FeatherpanelApiErrorBody & {
        errors?: Array<{ detail?: string | null; code?: string | null } | null> | null;
    };
    const msg = body.message ?? body.error_message;
    if (typeof msg === 'string' && msg.trim() !== '') {
        return msg.trim();
    }
    const detail = body.errors?.[0]?.detail;
    if (typeof detail === 'string' && detail.trim() !== '') {
        return detail.trim();
    }
    return null;
}

export function getFeatherpanelApiErrorCode(error: unknown): string | null {
    if (!axios.isAxiosError(error)) {
        return null;
    }
    const d = error.response?.data;
    if (!d || typeof d !== 'object') {
        return null;
    }
    const code = (d as FeatherpanelApiErrorBody).error_code;
    return typeof code === 'string' && code !== '' ? code : null;
}

export default api;
