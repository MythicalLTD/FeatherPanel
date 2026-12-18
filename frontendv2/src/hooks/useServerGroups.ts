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

import { useCallback, useEffect, useState } from 'react';
import { serverGroupsApi, type ServerGroup } from '@/lib/server-groups';

/**
 * Dashboard server groups stored on the panel (they follow the account across devices).
 */
export function useServerGroups(enabled = true) {
    const [groups, setGroups] = useState<ServerGroup[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadFailed, setLoadFailed] = useState(false);

    const reload = useCallback(async () => {
        if (!enabled) {
            setGroups([]);
            setLoading(false);
            return;
        }
        try {
            setGroups(await serverGroupsApi.list());
            setLoadFailed(false);
        } catch {
            setLoadFailed(true);
        } finally {
            setLoading(false);
        }
    }, [enabled]);

    useEffect(() => {
        void reload();
    }, [reload]);

    return { groups, setGroups, loading, loadFailed, reload };
}
