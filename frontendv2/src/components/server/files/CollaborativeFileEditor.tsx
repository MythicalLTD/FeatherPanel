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

import { useEffect, useRef } from 'react';
import { EditorState } from '@codemirror/state';
import { EditorView } from '@codemirror/view';
import { basicSetup } from '@uiw/react-codemirror';
import { oneDark } from '@codemirror/theme-one-dark';
import * as Y from 'yjs';
import { yCollab } from 'y-codemirror.next';
import { getCodeMirrorExtensions } from '@/lib/codemirror-languages';
import { APP_MONO_FONT_STACK } from '@/lib/mono-font';
import type { FileCollabSession } from '@/hooks/useFileCollaboration';

interface CollaborativeFileEditorProps {
    session: FileCollabSession;
    fileName: string;
    canEdit: boolean;
    theme: string;
    onTextChange?: (value: string) => void;
}

/** CodeMirror bound to the shared Yjs document, with remote cursors and selections. */
export function CollaborativeFileEditor({
    session,
    fileName,
    canEdit,
    theme,
    onTextChange,
}: CollaborativeFileEditorProps) {
    const hostRef = useRef<HTMLDivElement>(null);
    const onTextChangeRef = useRef(onTextChange);
    useEffect(() => {
        onTextChangeRef.current = onTextChange;
    }, [onTextChange]);

    const isDark = theme === 'dark';

    useEffect(() => {
        const host = hostRef.current;
        if (!host) return;
        const { text, awareness } = session;
        const undoManager = new Y.UndoManager(text);
        const view = new EditorView({
            parent: host,
            state: EditorState.create({
                doc: text.toString(),
                extensions: [
                    basicSetup({ lineNumbers: true, highlightActiveLine: true, foldGutter: true }),
                    ...getCodeMirrorExtensions(fileName),
                    isDark ? oneDark : [],
                    EditorView.editable.of(canEdit),
                    EditorState.readOnly.of(!canEdit),
                    EditorView.theme({
                        '&': { height: '100%' },
                        '.cm-scroller': { fontFamily: APP_MONO_FONT_STACK },
                        '.cm-ySelectionInfo': { fontFamily: 'inherit', fontSize: '11px', opacity: '1' },
                    }),
                    yCollab(text, awareness, { undoManager }),
                ],
            }),
        });
        const observer = () => onTextChangeRef.current?.(text.toString());
        text.observe(observer);
        onTextChangeRef.current?.(text.toString());

        return () => {
            text.unobserve(observer);
            view.destroy();
            undoManager.destroy();
        };
    }, [session, fileName, canEdit, isDark]);

    return (
        <div
            ref={hostRef}
            className='h-full w-full overflow-hidden [&_.cm-editor]:h-full [&_.cm-editor]:outline-none'
        />
    );
}
