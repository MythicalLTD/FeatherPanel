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

import { useCallback, useEffect, useState } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';

/**
 * Open state for a dialog that can also be reached by URL (`?create=1`, `?edit=5`). Old links to
 * the former full pages redirect here, so bookmarks and plugin links keep working. Closing the
 * dialog removes the parameter again.
 */
export function useQueryDialog(param: string) {
    const router = useRouter();
    const pathname = usePathname();
    const searchParams = useSearchParams();
    const fromUrl = searchParams?.get(param) ?? null;
    const [value, setValue] = useState<string | null>(fromUrl);

    useEffect(() => {
        if (fromUrl !== null) setValue(fromUrl);
    }, [fromUrl]);

    const open = useCallback((next: string = '1') => setValue(next), []);
    const close = useCallback(() => {
        setValue(null);
        if (searchParams?.has(param)) {
            const rest = new URLSearchParams(searchParams.toString());
            rest.delete(param);
            const query = rest.toString();
            router.replace(query ? `${pathname}?${query}` : (pathname ?? '/'), { scroll: false });
        }
    }, [param, pathname, router, searchParams]);

    return {
        isOpen: value !== null,
        value,
        open,
        close,
        onOpenChange: (next: boolean) => (next ? open() : close()),
    };
}
