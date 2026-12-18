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
import { Network, Plus, X } from 'lucide-react';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';

interface AttachedNetwork {
    uuid: string;
    name: string;
    slug: string;
    description: string | null;
    subnet: string;
    ip: string;
    alias: string | null;
    automatic: boolean;
    gateway: string | null;
    hostnames: string[];
    manageable: boolean;
}

interface AvailableNetwork {
    uuid: string;
    name: string;
    slug: string;
    description: string | null;
    subnet: string;
    scope: 'personal' | 'team' | 'shared';
    team_name: string | null;
}

interface NetworksPayload {
    networks: AttachedNetwork[];
    available: AvailableNetwork[];
    supported: boolean;
    max: number;
    env: string[];
}

/**
 * Private networks of a server: the address and names it has on each network, and the
 * networks its owner can add it to. Hidden when the server is in none and none is offered.
 */
export function ServerPrivateNetworksCard({ uuidShort }: { uuidShort: string }) {
    const { t } = useTranslation();
    const base = `/api/user/servers/${encodeURIComponent(uuidShort)}/private-networks`;
    const [state, setState] = React.useState<NetworksPayload | null>(null);
    const [pick, setPick] = React.useState('');
    const [alias, setAlias] = React.useState('');
    const [busy, setBusy] = React.useState(false);

    const load = React.useCallback(async () => {
        try {
            const { data } = await axios.get(base);
            if (data?.success) setState(data.data as NetworksPayload);
        } catch {
            // Without network info the card stays hidden.
            setState(null);
        }
    }, [base]);

    React.useEffect(() => {
        void load();
    }, [load]);

    if (!state || (state.networks.length === 0 && state.available.length === 0)) return null;

    const done = (synced: boolean, key: string) => {
        if (!synced) toast.warning(t('serverPrivateNetworks.syncPending'));
        else toast.success(t(key));
    };

    const join = async () => {
        if (!pick) return;
        setBusy(true);
        try {
            const { data } = await axios.post(`${base}/${encodeURIComponent(pick)}`, {
                alias: alias.trim() || null,
            });
            done(data.data?.synced !== false, 'serverPrivateNetworks.joined');
            setPick('');
            setAlias('');
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'serverPrivateNetworks.saveFailed'));
        } finally {
            setBusy(false);
        }
    };

    const leave = async (network: AttachedNetwork) => {
        setBusy(true);
        try {
            const { data } = await axios.delete(`${base}/${encodeURIComponent(network.uuid)}`);
            done(data.data?.synced !== false, 'serverPrivateNetworks.left');
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'serverPrivateNetworks.saveFailed'));
        } finally {
            setBusy(false);
        }
    };

    const full = state.networks.length >= state.max;

    return (
        <PageCard
            title={t('serverPrivateNetworks.title')}
            description={t('serverPrivateNetworks.description')}
            icon={Network}
        >
            {!state.supported && (
                <p className='text-muted-foreground mb-3 text-xs'>{t('serverPrivateNetworks.unsupported')}</p>
            )}
            {state.networks.length > 0 && (
                <ul className='divide-border/50 divide-y' data-testid='server-private-networks'>
                    {state.networks.map((n) => (
                        <li key={n.uuid} className='flex items-start justify-between gap-4 py-3 first:pt-0 last:pb-0'>
                            <span className='min-w-0 space-y-0.5'>
                                <span className='block text-sm font-medium'>{n.name}</span>
                                <span className='text-muted-foreground block font-mono text-xs'>
                                    {n.ip} · {n.subnet}
                                </span>
                                {n.hostnames.map((h) => (
                                    <span key={h} className='text-muted-foreground block font-mono text-xs'>
                                        {h}
                                    </span>
                                ))}
                                {n.automatic && (
                                    <span className='text-muted-foreground block text-xs'>
                                        {t('serverPrivateNetworks.automatic')}
                                    </span>
                                )}
                            </span>
                            {n.manageable && !n.automatic && (
                                <Button
                                    size='sm'
                                    variant='ghost'
                                    disabled={busy}
                                    onClick={() => void leave(n)}
                                    title={t('serverPrivateNetworks.leave')}
                                    aria-label={t('serverPrivateNetworks.leave')}
                                >
                                    <X className='h-4 w-4' />
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {state.available.length > 0 && state.supported && !full && (
                <div className='mt-4 grid gap-2 sm:grid-cols-[1fr_12rem_auto] sm:items-end'>
                    <Select
                        label={t('serverPrivateNetworks.addLabel')}
                        value={pick}
                        onChange={(e) => setPick(e.target.value)}
                    >
                        <option value=''>{t('serverPrivateNetworks.choose')}</option>
                        {state.available.map((n) => (
                            <option key={n.uuid} value={n.uuid}>
                                {n.scope === 'team' && n.team_name
                                    ? t('serverPrivateNetworks.teamOption', { name: n.name, team: n.team_name })
                                    : n.scope === 'shared'
                                      ? t('serverPrivateNetworks.sharedOption', { name: n.name })
                                      : n.name}
                            </option>
                        ))}
                    </Select>
                    <Input
                        value={alias}
                        onChange={(e) => setAlias(e.target.value.toLowerCase())}
                        placeholder={t('serverPrivateNetworks.aliasPlaceholder')}
                        aria-label={t('serverPrivateNetworks.aliasPlaceholder')}
                        className='font-mono text-sm'
                    />
                    <Button size='sm' disabled={busy || !pick} onClick={() => void join()}>
                        <Plus className='mr-2 h-4 w-4' />
                        {t('serverPrivateNetworks.join')}
                    </Button>
                </div>
            )}
            {full && (
                <p className='text-muted-foreground mt-3 text-xs'>
                    {t('serverPrivateNetworks.limitReached', { max: String(state.max) })}
                </p>
            )}
            {state.networks.length > 0 && (
                <p className='text-muted-foreground mt-3 text-xs'>
                    {t('serverPrivateNetworks.envHint', { vars: state.env.join(', ') })}
                </p>
            )}
            <p className='text-muted-foreground mt-1 text-xs'>{t('serverPrivateNetworks.restartHint')}</p>
        </PageCard>
    );
}
