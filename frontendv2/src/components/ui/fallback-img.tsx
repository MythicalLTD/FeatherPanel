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

import { useState, type ImgHTMLAttributes, type ReactNode } from 'react';

interface FallbackImgProps extends Omit<ImgHTMLAttributes<HTMLImageElement>, 'src'> {
    src?: string | null;
    /** Shown when there is no src, or when the image fails to load (dead link, provider down, blocked host). */
    fallback: ReactNode;
}

/**
 * Plain <img> for avatars and icons that come from other hosts. Those links break (a provider
 * goes down, a plugin's icon moves), so a failed load swaps in the fallback instead of the
 * browser's broken-image icon.
 */
export function FallbackImg({ src, fallback, onError, alt = '', ...props }: FallbackImgProps) {
    // Remember which src failed, so a new src gets a fresh try without an effect to reset state.
    const [failedSrc, setFailedSrc] = useState<string | null>(null);
    const url = typeof src === 'string' ? src.trim() : '';

    if (!url || failedSrc === url) return <>{fallback}</>;

    return (
        // eslint-disable-next-line @next/next/no-img-element
        <img
            {...props}
            src={url}
            alt={alt}
            onError={(e) => {
                setFailedSrc(url);
                onError?.(e);
            }}
        />
    );
}
