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

import { useCallback, useEffect, useRef, useState } from 'react';
import * as Y from 'yjs';
import { Awareness, applyAwarenessUpdate, encodeAwarenessUpdate, removeAwarenessStates } from 'y-protocols/awareness';
import { useServerWingsReachability, type WingsSocketMessage } from '@/contexts/ServerWingsReachabilityContext';
import {
    COLLAB_EVENTS,
    base64ToBytes,
    bytesToBase64,
    chunkUpdate,
    collabColorFor,
    collabKeyMatches,
    parseJsonArg,
    type CollabConflict,
    type CollabParticipant,
} from '@/lib/file-collab';

export type FileCollabStatus = 'idle' | 'connecting' | 'synced' | 'offline' | 'error';

export interface FileCollabSession {
    doc: Y.Doc;
    text: Y.Text;
    awareness: Awareness;
    /** Bumps when a fresh document is loaded (first sync or resync), so editors remount. */
    generation: number;
}

interface Options {
    enabled: boolean;
    path: string;
    user: { uuid: string; name: string };
    /** Milliseconds to wait for the first sync before giving up. */
    syncTimeoutMs?: number;
}

const REMOTE = 'fp-remote';

export function useFileCollaboration({ enabled, path, user, syncTimeoutMs = 8000 }: Options) {
    const { sendEvent, subscribe, connectionStatus } = useServerWingsReachability();
    const [status, setStatus] = useState<FileCollabStatus>('idle');
    const [session, setSession] = useState<FileCollabSession | null>(null);
    const [participants, setParticipants] = useState<CollabParticipant[]>([]);
    const [dirty, setDirty] = useState(false);
    const [conflict, setConflict] = useState<CollabConflict | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [lastSavedAt, setLastSavedAt] = useState<number | null>(null);
    const [resyncToken, setResyncToken] = useState(0);

    const [editorId] = useState(
        () =>
            'web-' +
            Array.from(crypto.getRandomValues(new Uint8Array(6)), (b) => b.toString(16).padStart(2, '0')).join(''),
    );
    const keyRef = useRef<string>(path);
    const sendRef = useRef(sendEvent);
    useEffect(() => {
        sendRef.current = sendEvent;
    }, [sendEvent]);

    const connected = connectionStatus === 'connected';

    useEffect(() => {
        if (!enabled || !path) {
            setStatus('idle');
            setSession(null);
            return;
        }
        if (!connected) {
            setStatus('offline');
            return;
        }

        const doc = new Y.Doc();
        const text = doc.getText('content');
        const awareness = new Awareness(doc);
        const colors = collabColorFor(user.uuid || user.name);
        awareness.setLocalStateField('user', { name: user.name, color: colors.color, colorLight: colors.colorLight });
        keyRef.current = path;
        let synced = false;
        let disposed = false;
        setStatus('connecting');
        setError(null);
        setConflict(null);
        setParticipants([]);

        const sendUpdate = (update: Uint8Array) => {
            const chunks = chunkUpdate(update);
            chunks.forEach((chunk, index) => {
                sendRef.current(COLLAB_EVENTS.update, [
                    keyRef.current,
                    index === chunks.length - 1 ? '1' : '0',
                    chunk,
                    editorId,
                ]);
            });
        };

        const onDocUpdate = (update: Uint8Array, origin: unknown) => {
            if (origin === REMOTE || !synced) return;
            setDirty(true);
            sendUpdate(update);
        };
        doc.on('update', onDocUpdate);

        const onAwarenessUpdate = (
            changes: { added: number[]; updated: number[]; removed: number[] },
            origin: unknown,
        ) => {
            if (origin === REMOTE || !synced) return;
            const changed = [...changes.added, ...changes.updated, ...changes.removed];
            if (changed.length === 0) return;
            sendRef.current(COLLAB_EVENTS.awareness, [
                keyRef.current,
                bytesToBase64(encodeAwarenessUpdate(awareness, changed)),
            ]);
        };
        awareness.on('update', onAwarenessUpdate);

        const announceSelf = () => {
            sendRef.current(COLLAB_EVENTS.awareness, [
                keyRef.current,
                bytesToBase64(encodeAwarenessUpdate(awareness, [doc.clientID])),
            ]);
        };

        const handle = (message: WingsSocketMessage) => {
            if (disposed || typeof message.event !== 'string' || !message.event.startsWith('file collab')) return;
            const args = message.args ?? [];
            const key = args[0];
            if (!collabKeyMatches(key, keyRef.current) && !collabKeyMatches(key, path)) return;
            if (typeof key === 'string') keyRef.current = key;

            switch (message.event) {
                case COLLAB_EVENTS.sync: {
                    if (synced) {
                        // A second sync means the daemon rebuilt the document: start over cleanly.
                        setResyncToken((n) => n + 1);
                        return;
                    }
                    if (typeof args[1] === 'string' && args[1]) {
                        Y.applyUpdate(doc, base64ToBytes(args[1]), REMOTE);
                    }
                    const meta = parseJsonArg<{ dirty?: boolean; conflict?: CollabConflict | null }>(args[2], {});
                    synced = true;
                    setDirty(Boolean(meta.dirty));
                    setConflict(meta.conflict ?? null);
                    setStatus('synced');
                    setSession((prev) => ({ doc, text, awareness, generation: (prev?.generation ?? 0) + 1 }));
                    announceSelf();
                    break;
                }
                case COLLAB_EVENTS.update:
                    if (synced && typeof args[1] === 'string') {
                        Y.applyUpdate(doc, base64ToBytes(args[1]), REMOTE);
                        setDirty(true);
                    }
                    break;
                case COLLAB_EVENTS.awareness:
                    if (synced && typeof args[1] === 'string') {
                        applyAwarenessUpdate(awareness, base64ToBytes(args[1]), REMOTE);
                    }
                    break;
                case COLLAB_EVENTS.participants: {
                    const list = parseJsonArg<CollabParticipant[]>(args[1], []);
                    setParticipants(Array.isArray(list) ? list : []);
                    if (synced) announceSelf();
                    break;
                }
                case COLLAB_EVENTS.saved:
                    setDirty(false);
                    setConflict(null);
                    setLastSavedAt(Date.now());
                    break;
                case COLLAB_EVENTS.conflict:
                    setConflict(parseJsonArg<CollabConflict | null>(args[1], null));
                    break;
                case COLLAB_EVENTS.error: {
                    const reason = typeof args[1] === 'string' ? args[1] : 'error';
                    if (reason === 'resync') {
                        setResyncToken((n) => n + 1);
                        return;
                    }
                    setError(reason);
                    if (!synced) setStatus('error');
                    break;
                }
            }
        };

        const unsubscribe = subscribe(handle);
        sendRef.current(COLLAB_EVENTS.subscribe, [path, editorId]);
        const timer = window.setTimeout(() => {
            if (!synced && !disposed) {
                setStatus('error');
                setError((prev) => prev ?? 'timeout');
            }
        }, syncTimeoutMs);

        return () => {
            disposed = true;
            window.clearTimeout(timer);
            unsubscribe();
            doc.off('update', onDocUpdate);
            awareness.off('update', onAwarenessUpdate);
            if (synced) {
                removeAwarenessStates(awareness, [doc.clientID], 'local');
            }
            sendRef.current(COLLAB_EVENTS.unsubscribe, [keyRef.current, editorId]);
            awareness.destroy();
            doc.destroy();
            setSession(null);
        };
    }, [enabled, path, connected, subscribe, user.uuid, user.name, syncTimeoutMs, resyncToken, editorId]);

    const save = useCallback(
        (force = false) => {
            if (status !== 'synced') return false;
            return sendRef.current(COLLAB_EVENTS.save, [keyRef.current, force ? '1' : '0', '']);
        },
        [status],
    );

    const reload = useCallback(() => {
        if (status !== 'synced') return false;
        return sendRef.current(COLLAB_EVENTS.reload, [keyRef.current]);
    }, [status]);

    return { status, session, participants, dirty, conflict, error, lastSavedAt, save, reload };
}
