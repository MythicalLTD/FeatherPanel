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

import axios, { type AxiosResponse } from 'axios';

let inflight: Promise<AxiosResponse> | null = null;
let fetchedAt = 0;

/** Callers within this window share the response; a PATCH from this tab clears it right away. */
const SHARE_WINDOW_MS = 30_000;

/**
 * GET /api/user/preferences, shared between callers on the same page load. Several providers and
 * hooks read preferences when the panel opens; they now share one request instead of each sending one.
 */
export function getUserPreferences(): Promise<AxiosResponse> {
    if (inflight && Date.now() - fetchedAt < SHARE_WINDOW_MS) return inflight;
    fetchedAt = Date.now();
    const request = axios.get('/api/user/preferences');
    inflight = request;
    request.catch(() => {
        if (inflight === request) inflight = null;
    });
    return request;
}

/** PATCH /api/user/preferences. Drops the shared GET so the next read sees the change. */
export function patchUserPreferences(body: Record<string, unknown>): Promise<AxiosResponse> {
    inflight = null;
    return axios.patch('/api/user/preferences', body);
}
