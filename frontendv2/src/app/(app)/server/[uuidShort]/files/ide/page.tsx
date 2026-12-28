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

import { use } from 'react';
import { FileIde } from '@/components/server/files/FileIde';
import { useServerPermissions } from '@/hooks/useServerPermissions';

export default function ServerFilesIDEPage({
    params,
    searchParams,
}: {
    params: Promise<{ uuidShort: string }>;
    searchParams: Promise<{ file?: string; directory?: string }>;
}) {
    const { uuidShort } = use(params);
    const { file, directory } = use(searchParams);
    const { hasPermission, loading } = useServerPermissions(uuidShort);

    return (
        <FileIde
            uuidShort={uuidShort}
            filesBasePath={`/server/${uuidShort}/files`}
            widgetSlug='server-file-editor'
            initialFile={file}
            initialDirectory={directory}
            canRead={hasPermission('file.read')}
            canEdit={hasPermission('file.update')}
            permissionsLoading={loading}
        />
    );
}
