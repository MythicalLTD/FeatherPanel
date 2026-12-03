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

import * as React from 'react';
import axios from 'axios';
import { AlertTriangle } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/TranslationContext';

export type KeepBackupsInfo = {
    /** null when the node could not be asked */
    node_keeps: boolean | null;
    node_backups: number;
    remote_backups: number;
};

/**
 * What keeping backups would do for a server, loaded while a delete dialog is open.
 * Pass null to skip loading (dialog closed, or a delete without the option).
 */
export function useKeepBackupsInfo(url: string | null): KeepBackupsInfo | null {
    const [info, setInfo] = React.useState<KeepBackupsInfo | null>(null);

    React.useEffect(() => {
        setInfo(null);
        if (!url) return;
        let cancelled = false;
        axios
            .get(url)
            .then(({ data }) => {
                if (!cancelled && data?.data) {
                    setInfo({
                        node_keeps: data.data.node_keeps ?? null,
                        node_backups: Number(data.data.node_backups ?? 0),
                        remote_backups: Number(data.data.remote_backups ?? 0),
                    });
                }
            })
            .catch(() => {
                // Without the information the option keeps its general hint.
            });
        return () => {
            cancelled = true;
        };
    }, [url]);

    return info;
}

/** True when keeping backups would keep nothing, so the option can be turned off. */
export function nothingToKeep(info: KeepBackupsInfo | null): boolean {
    if (!info) return false;
    const fromNode = info.node_keeps === false ? 0 : info.node_backups;
    return fromNode + info.remote_backups === 0;
}

/** Warns when backups stored on the node cannot be kept. Renders nothing otherwise. */
export function KeepBackupsNotice({ info, checked }: { info: KeepBackupsInfo | null; checked: boolean }) {
    const { t } = useTranslation();
    if (!info || !checked || info.node_backups === 0 || info.node_keeps === true) return null;

    return (
        <Alert variant='warning'>
            <AlertTriangle className='h-4 w-4' />
            <AlertDescription>
                {info.node_keeps === null
                    ? t('keptBackups.nodeUnreachableWarning', { count: String(info.node_backups) })
                    : t('keptBackups.nodeCannotKeepWarning', {
                          count: String(info.node_backups),
                          remote: String(info.remote_backups),
                      })}
            </AlertDescription>
        </Alert>
    );
}
