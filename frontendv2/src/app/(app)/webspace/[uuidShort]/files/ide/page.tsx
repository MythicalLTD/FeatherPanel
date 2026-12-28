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
import { FileManagerApiProvider } from '@/contexts/FileManagerApiContext';
import { useWebSpacePermissions } from '@/hooks/useWebSpacePermissions';
import { webspaceFilesApi } from '@/lib/webspace-files-api';
import { WebSpaceSubuserPermissions } from '@/lib/webspace-permissions';

export default function WebSpaceFilesIDEPage({
    params,
    searchParams,
}: {
    params: Promise<{ uuidShort: string }>;
    searchParams: Promise<{ file?: string; directory?: string }>;
}) {
    const { uuidShort } = use(params);
    const { file, directory } = use(searchParams);
    const { hasPermission, loading } = useWebSpacePermissions(uuidShort);

    return (
        <FileManagerApiProvider value={webspaceFilesApi}>
            <FileIde
                uuidShort={uuidShort}
                filesBasePath={`/webspace/${uuidShort}/files`}
                widgetSlug='webspace-file-editor'
                initialFile={file}
                initialDirectory={directory}
                canRead={hasPermission(WebSpaceSubuserPermissions['file.read'])}
                canEdit={hasPermission(WebSpaceSubuserPermissions['file.update'])}
                permissionsLoading={loading}
            />
        </FileManagerApiProvider>
    );
}
