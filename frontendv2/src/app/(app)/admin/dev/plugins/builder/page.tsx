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

import { useEffect } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { Suspense } from 'react';

function LegacyBuilderRedirectInner() {
    const router = useRouter();
    const searchParams = useSearchParams();

    useEffect(() => {
        const query = searchParams.toString();
        // Preserve plugin/preset query while moving into Studio hub; editor opens via new project flow.
        router.replace(query ? `/admin/builder?${query}` : '/admin/builder');
    }, [router, searchParams]);

    return <div className='text-muted-foreground p-8 text-sm'>Redirecting…</div>;
}

export default function LegacyPluginBuilderPage() {
    return (
        <Suspense fallback={<div className='text-muted-foreground p-8 text-sm'>Redirecting…</div>}>
            <LegacyBuilderRedirectInner />
        </Suspense>
    );
}
