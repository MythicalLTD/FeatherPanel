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

/** Wire helpers for the daemon's collaborative editing events (FeatherWings and Calagopus share them). */

export const COLLAB_EVENTS = {
    subscribe: 'file collab subscribe',
    unsubscribe: 'file collab unsubscribe',
    update: 'file collab update',
    awareness: 'file collab awareness',
    save: 'file collab save',
    reload: 'file collab reload',
    sync: 'file collab sync',
    participants: 'file collab participants',
    saved: 'file collab saved',
    conflict: 'file collab conflict',
    error: 'file collab error',
} as const;

/** Raw bytes per websocket frame; the daemon caps a frame around 16 KiB of base64. */
export const COLLAB_CHUNK_BYTES = 9 * 1024;

export interface CollabParticipant {
    user: string;
    name: string;
    avatar: string | null;
}

export interface CollabConflict {
    hash: string | null;
    deleted: boolean;
}

export function bytesToBase64(bytes: Uint8Array): string {
    let binary = '';
    const step = 0x8000;
    for (let i = 0; i < bytes.length; i += step) {
        binary += String.fromCharCode(...bytes.subarray(i, i + step));
    }
    return btoa(binary);
}

export function base64ToBytes(value: string): Uint8Array {
    const binary = atob(value);
    const out = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) out[i] = binary.charCodeAt(i);
    return out;
}

/** Split an update into base64 chunks; each chunk decodes on its own on the daemon. */
export function chunkUpdate(update: Uint8Array, chunkBytes = COLLAB_CHUNK_BYTES): string[] {
    if (update.length === 0) return [];
    const chunks: string[] = [];
    for (let i = 0; i < update.length; i += chunkBytes) {
        chunks.push(bytesToBase64(update.subarray(i, i + chunkBytes)));
    }
    return chunks;
}

export function normalizeCollabPath(path: string): string {
    return (
        '/' +
        path
            .replace(/\\/g, '/')
            .replace(/^\/+/, '')
            .replace(/\/{2,}/g, '/')
    );
}

/** The daemon answers with its own session key; match it against the path we asked for. */
export function collabKeyMatches(key: unknown, path: string): boolean {
    if (typeof key !== 'string' || !key) return false;
    return normalizeCollabPath(key) === normalizeCollabPath(path);
}

export function parseJsonArg<T>(raw: unknown, fallback: T): T {
    if (typeof raw !== 'string') return (raw as T) ?? fallback;
    try {
        return JSON.parse(raw) as T;
    } catch {
        return fallback;
    }
}

const COLLAB_COLORS = ['#f97316', '#22c55e', '#3b82f6', '#a855f7', '#ec4899', '#14b8a6', '#eab308', '#ef4444'];

/** Stable cursor color per user. */
export function collabColorFor(seed: string): { color: string; colorLight: string } {
    let hash = 0;
    for (let i = 0; i < seed.length; i++) hash = (hash * 31 + seed.charCodeAt(i)) | 0;
    const color = COLLAB_COLORS[Math.abs(hash) % COLLAB_COLORS.length];
    return { color, colorLight: color + '33' };
}
