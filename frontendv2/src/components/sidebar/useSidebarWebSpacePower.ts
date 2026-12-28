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

import { useCallback, useContext, useEffect, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import type { SidebarServerPowerModel } from '@/components/sidebar/SidebarServerPower';
import { WebSpaceContext } from '@/contexts/WebSpaceContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { isOfflinePowerStatus, isRunningPowerStatus, POWER_OPTIMISTIC_STATUS } from '@/lib/server-power';
import type { ServerPowerAction } from '@/lib/server-power';
import { WebSpaceSubuserPermissions } from '@/lib/webspace-permissions';
import { displayWebSpaceStatus } from '@/lib/webspace-utils';

const POLL_MS = 15_000;
const UNAVAILABLE = new Set(['suspended', 'installing', 'reinstalling', 'transferring', 'failed']);

/**
 * Start, restart and stop for the WebSpace whose pages are open, or null when the controls should not show.
 * There is no live socket outside the overview page, so the state is polled from the web node.
 */
export function useSidebarWebSpacePower(pathname: string): SidebarServerPowerModel | null {
    const ctx = useContext(WebSpaceContext);
    const { t } = useTranslation();
    const [pending, setPending] = useState<ServerPowerAction | null>(null);
    const [polled, setPolled] = useState<string | null>(null);

    const webspace = ctx?.webspace ?? null;
    const uuidShort = webspace?.uuidShort ?? '';
    const onPage = Boolean(uuidShort) && pathname.startsWith(`/webspace/${uuidShort}`);

    const canStart = ctx?.hasPermission(WebSpaceSubuserPermissions['control.start']) ?? false;
    const canRestart = ctx?.hasPermission(WebSpaceSubuserPermissions['control.restart']) ?? false;
    const canStop = ctx?.hasPermission(WebSpaceSubuserPermissions['control.stop']) ?? false;

    const stored = webspace ? displayWebSpaceStatus(webspace) : 'unknown';
    const visible = onPage && ctx?.loading === false && !UNAVAILABLE.has(stored) && (canStart || canRestart || canStop);

    useEffect(() => {
        if (!visible || pending) return;
        let cancelled = false;
        const poll = () => {
            if (document.hidden) return;
            axios
                .get(`/api/user/webspaces/${uuidShort}/status`)
                .then(({ data }) => {
                    const state = data?.data?.webspace?.state;
                    if (!cancelled && typeof state === 'string' && state) setPolled(state);
                })
                // Node unreachable: keep the last known state.
                .catch(() => undefined);
        };
        poll();
        const id = window.setInterval(poll, POLL_MS);
        return () => {
            cancelled = true;
            window.clearInterval(id);
        };
    }, [visible, pending, uuidShort]);

    const status = polled ?? stored;
    const name = webspace?.name ?? uuidShort;

    const run = useCallback(
        async (action: ServerPowerAction) => {
            if (!uuidShort || pending) return;
            setPending(action);
            setPolled(POWER_OPTIMISTIC_STATUS[action]);
            try {
                const { data } = await axios.post(`/api/user/webspaces/${uuidShort}/power`, { action });
                setPolled(data?.data?.webspace?.state || null);
                toast.success(t(`dashboard.home.power.sent_${action}`, { name }));
            } catch (err) {
                setPolled(status);
                toast.error(getApiErrorMessage(err, t, 'webSpaces.overview.powerFailed'));
            } finally {
                setPending(null);
            }
        },
        [uuidShort, pending, t, name, status],
    );

    if (!visible) return null;
    const busy = pending !== null;
    return {
        status,
        statusLabel: t(`servers.status.${status}`, { defaultValue: status }),
        serverName: name,
        pending,
        canStart,
        canRestart,
        canStop,
        canKill: false,
        enabled: {
            start: !busy && isOfflinePowerStatus(status),
            restart: !busy && status === 'running',
            stop: !busy && isRunningPowerStatus(status),
            kill: false,
        },
        run,
    };
}
