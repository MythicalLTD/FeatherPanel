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
import { toast } from 'sonner';
import { Cpu } from 'lucide-react';
import { PageCard } from '@/components/featherui/PageCard';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';

interface ServerDevice {
    id: number;
    name: string;
    description: string | null;
    container_path: string;
    permissions: string;
    user_attachable: boolean;
    attached: boolean;
    available: boolean;
}

/**
 * Host devices the admin lets users add to this server. Shown only when there is at
 * least one; changes apply the next time the server starts.
 */
export function ServerDevicesCard({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/devices`;
    const [devices, setDevices] = React.useState<ServerDevice[] | null>(null);
    const [supported, setSupported] = React.useState(true);
    const [busy, setBusy] = React.useState<number | null>(null);

    const load = React.useCallback(async () => {
        try {
            const { data } = await axios.get(base);
            if (data?.success) {
                setDevices(data.data.devices as ServerDevice[]);
                setSupported(Boolean(data.data.supported));
            }
        } catch {
            // Without device info the card stays hidden.
            setDevices([]);
        }
    }, [base]);

    React.useEffect(() => {
        void load();
    }, [load]);

    if (!devices || devices.length === 0) return null;

    const toggle = async (device: ServerDevice, attach: boolean) => {
        setBusy(device.id);
        try {
            const { data } = attach
                ? await axios.post(`${base}/${device.id}/attach`)
                : await axios.delete(`${base}/${device.id}/detach`);
            if (data.data?.synced === false) toast.warning(t('serverDevices.syncPending'));
            else toast.success(attach ? t('serverDevices.attached') : t('serverDevices.detached'));
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'serverDevices.saveFailed'));
        } finally {
            setBusy(null);
        }
    };

    return (
        <PageCard title={t('serverDevices.title')} description={t('serverDevices.description')} icon={Cpu}>
            {!supported && <p className='text-muted-foreground mb-3 text-xs'>{t('serverDevices.unsupported')}</p>}
            <ul className='divide-border/50 divide-y' data-testid='server-devices'>
                {devices.map((d) => {
                    const canToggle = d.attached || (d.user_attachable && d.available && supported);
                    return (
                        <li key={d.id} className='flex items-start justify-between gap-4 py-3 first:pt-0 last:pb-0'>
                            <span className='min-w-0'>
                                <span className='block text-sm font-medium'>{d.name}</span>
                                <span className='text-muted-foreground block font-mono text-xs'>
                                    {d.container_path} · {d.permissions}
                                </span>
                                {d.description && (
                                    <span className='text-muted-foreground block text-xs'>{d.description}</span>
                                )}
                                {!d.user_attachable && d.attached && (
                                    <span className='text-muted-foreground block text-xs'>
                                        {t('serverDevices.adminManaged')}
                                    </span>
                                )}
                            </span>
                            <Switch
                                checked={d.attached}
                                disabled={busy !== null || !canToggle || (!d.user_attachable && d.attached)}
                                onCheckedChange={(v) => void toggle(d, v)}
                                aria-label={d.name}
                            />
                        </li>
                    );
                })}
            </ul>
            <p className='text-muted-foreground mt-3 text-xs'>{t('serverDevices.restartHint')}</p>
        </PageCard>
    );
}
