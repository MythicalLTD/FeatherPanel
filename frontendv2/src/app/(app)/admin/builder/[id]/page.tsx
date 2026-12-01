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

import { Suspense, use } from 'react';
import { BuilderStudioEditor } from '@/components/admin/plugin-builder/BuilderStudioEditor';
import { useTranslation } from '@/contexts/TranslationContext';

function BuilderStudioEditorInner({ id }: { id: string }) {
    return (
        <Suspense fallback={<EditorFallback />}>
            <BuilderStudioEditor projectId={id} />
        </Suspense>
    );
}

function EditorFallback() {
    const { t } = useTranslation();
    return <div className='text-muted-foreground p-8 text-sm'>{t('admin.builder.loading')}</div>;
}

export default function BuilderStudioEditorPage({ params }: { params: Promise<{ id: string }> }) {
    const { id } = use(params);
    return <BuilderStudioEditorInner id={id} />;
}
