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

import { reportPanelInteraction } from '@/lib/panel-analytics';
import { isTouchDevice, TOUCH_DEVICE_QUERY } from '@/lib/touch-device';

import { useCallback, useEffect, useState } from 'react';

export type FileEditorEngine = 'monaco' | 'codemirror';

const STORAGE_KEY = 'featherpanel-file-editor-engine';
// Separate from the desktop choice: Monaco does not support touch, so phones only get it when picked there.
const TOUCH_STORAGE_KEY = 'featherpanel-file-editor-engine-touch';

function readEngine(touch: boolean): FileEditorEngine {
    if (typeof window !== 'undefined') {
        const stored = localStorage.getItem(touch ? TOUCH_STORAGE_KEY : STORAGE_KEY);
        if (stored === 'monaco' || stored === 'codemirror') return stored;
    }
    return touch ? 'codemirror' : 'monaco';
}

export function useFileEditorEngine() {
    const [isMobile, setIsMobile] = useState(isTouchDevice);
    const [engine, setEngineState] = useState<FileEditorEngine>(() => readEngine(isTouchDevice()));

    useEffect(() => {
        const mediaQuery = window.matchMedia(TOUCH_DEVICE_QUERY);
        const update = () => {
            setIsMobile(mediaQuery.matches);
            setEngineState(readEngine(mediaQuery.matches));
        };

        update();
        mediaQuery.addEventListener('change', update);
        return () => mediaQuery.removeEventListener('change', update);
    }, []);

    const setEngine = useCallback(
        (next: FileEditorEngine) => {
            reportPanelInteraction('panel.editor.change', next);
            setEngineState(next);
            localStorage.setItem(isMobile ? TOUCH_STORAGE_KEY : STORAGE_KEY, next);
        },
        [isMobile],
    );

    const toggleEngine = useCallback(() => {
        setEngine(engine === 'monaco' ? 'codemirror' : 'monaco');
    }, [engine, setEngine]);

    return { engine, isMobile, setEngine, toggleEngine };
}
