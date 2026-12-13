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

import { useCallback, useEffect, useState, type RefObject } from 'react';

/**
 * Fullscreen for a console, terminal or remote screen.
 *
 * Uses the browser Fullscreen API where it exists. Where it does not (iPhone Safari only allows
 * video fullscreen) or the request is refused, falls back to a CSS "pseudo" fullscreen: the
 * element is pinned over the whole viewport (`.fp-pseudo-fullscreen`) and Escape closes it.
 * `onChange` runs after every switch so terminals can re-measure their cells.
 */
export function useElementFullscreen(ref: RefObject<HTMLElement | null>, onChange?: () => void) {
    const [native, setNative] = useState(false);
    const [pseudo, setPseudo] = useState(false);

    useEffect(() => {
        const handle = () => {
            setNative(Boolean(ref.current) && document.fullscreenElement === ref.current);
            requestAnimationFrame(() => onChange?.());
        };
        document.addEventListener('fullscreenchange', handle);
        return () => document.removeEventListener('fullscreenchange', handle);
    }, [ref, onChange]);

    useEffect(() => {
        const el = ref.current;
        if (!el) return;
        el.classList.toggle('fp-pseudo-fullscreen', pseudo);
        document.documentElement.classList.toggle('fp-has-pseudo-fullscreen', pseudo);
        requestAnimationFrame(() => onChange?.());
        if (!pseudo) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setPseudo(false);
        };
        window.addEventListener('keydown', onKey);
        return () => {
            window.removeEventListener('keydown', onKey);
            el.classList.remove('fp-pseudo-fullscreen');
            document.documentElement.classList.remove('fp-has-pseudo-fullscreen');
        };
    }, [pseudo, ref, onChange]);

    const toggle = useCallback(() => {
        const el = ref.current;
        if (!el) return;
        if (pseudo) {
            setPseudo(false);
            return;
        }
        if (document.fullscreenElement) {
            void document.exitFullscreen().catch(() => undefined);
            return;
        }
        if (typeof el.requestFullscreen === 'function' && document.fullscreenEnabled) {
            el.requestFullscreen().catch(() => setPseudo(true));
        } else {
            setPseudo(true);
        }
    }, [pseudo, ref]);

    return { isFullscreen: native || pseudo, toggle };
}
