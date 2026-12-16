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

import { use, useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { AlertTriangle, Ban, Check, Circle, Loader2, RefreshCw, ShieldCheck, UserRound, Users, X } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { BlockedState } from '@/components/featherui/BlockedState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ServerPageHeader } from '@/components/server/ServerPageHeader';
import { useServerPermissions } from '@/hooks/useServerPermissions';
import { useTranslation } from '@/contexts/TranslationContext';
import { useWingsWebSocket } from '@/hooks/useWingsWebSocket';

interface PlayerStatusData {
    player_count: number;
    max_players: number;
    players: string[];
    game_type: string | null;
    last_updated: string;
    is_stale: boolean;
    server_name: string;
    address: string;
    version?: string | null;
}

type PlayerAction = 'kick' | 'ban' | 'pardon' | 'whitelist-add' | 'whitelist-remove';

const JAVA_PLAYER_NAME = /^[A-Za-z0-9_]{1,16}$/;
const BEDROCK_PLAYER_NAME = /^[A-Za-z0-9_. -]{1,32}$/;
const SAFE_REASON = /^[A-Za-z0-9 .,!?_'-]{1,80}$/;

export default function ServerPlayersPage({ params }: { params: Promise<{ uuidShort: string }> }) {
    const { uuidShort } = use(params);
    const { t } = useTranslation();
    const { hasPermission, loading: permissionsLoading } = useServerPermissions(uuidShort);
    const canConnect = hasPermission('websocket.connect');
    const canSendCommands = hasPermission('control.console');
    const canManagePlayers = canConnect && canSendCommands;

    const [status, setStatus] = useState<PlayerStatusData | null>(null);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [target, setTarget] = useState('');
    const [reason, setReason] = useState('');
    const [action, setAction] = useState<PlayerAction>('kick');
    const [sending, setSending] = useState(false);

    const { isConnected, connectionStatus, sendEvent } = useWingsWebSocket({
        serverUuid: uuidShort,
        connect: canManagePlayers,
    });

    const loadPlayers = useCallback(async (quiet = false) => {
        if (!uuidShort) return;
        if (quiet) setRefreshing(true);
        else setLoading(true);
        try {
            const response = await axios.get<{ success: boolean; data: PlayerStatusData }>(
                `/api/user/servers/${uuidShort}/players`,
            );
            if (!response.data.success || !response.data.data) {
                throw new Error(t('serverPlayers.loadFailed'));
            }
            setStatus(response.data.data);
        } catch {
            if (!quiet) toast.error(t('serverPlayers.loadFailed'));
        } finally {
            setLoading(false);
            setRefreshing(false);
        }
    }, [uuidShort, t]);

    useEffect(() => {
        void loadPlayers();
        const interval = window.setInterval(() => void loadPlayers(true), 20000);
        return () => window.clearInterval(interval);
    }, [loadPlayers]);

    const isMinecraft = status?.game_type === 'minecraft' || status?.game_type === 'minecraftbe';
    const isBedrock = status?.game_type === 'minecraftbe';
    const onlinePlayers = useMemo(() => status?.players ?? [], [status?.players]);

    const selectPlayer = (name: string) => {
        setTarget(name);
        setAction('kick');
    };

    const runAction = async () => {
        const player = target.trim();
        if (!(isBedrock ? BEDROCK_PLAYER_NAME : JAVA_PLAYER_NAME).test(player)) {
            toast.error(t('serverPlayers.invalidName'));
            return;
        }
        if (!isMinecraft) {
            toast.error(t('serverPlayers.minecraftOnly'));
            return;
        }
        if (!canManagePlayers || !isConnected) {
            toast.error(t('serverPlayers.consoleUnavailable'));
            return;
        }
        if (isBedrock && (action === 'ban' || action === 'pardon')) {
            toast.error(t('serverPlayers.bedrockBanUnsupported'));
            return;
        }

        const playerArgument = isBedrock ? `"${player}"` : player;
        const cleanReason = reason.trim();
        if ((action === 'kick' || action === 'ban') && cleanReason && !SAFE_REASON.test(cleanReason)) {
            toast.error(t('serverPlayers.invalidReason'));
            return;
        }

        const defaultReason = t('serverPlayers.defaultReason');
        const finalReason = cleanReason || defaultReason;
        const whitelistCommand = isBedrock ? 'allowlist' : 'whitelist';
        let command = '';
        switch (action) {
            case 'kick':
                command = `kick ${playerArgument} ${finalReason}`;
                break;
            case 'ban':
                command = isBedrock ? `ban ${playerArgument}` : `ban ${playerArgument} ${finalReason}`;
                break;
            case 'pardon':
                command = `pardon ${playerArgument}`;
                break;
            case 'whitelist-add':
                command = `${whitelistCommand} add ${playerArgument}`;
                break;
            case 'whitelist-remove':
                command = `${whitelistCommand} remove ${playerArgument}`;
                break;
        }

        setSending(true);
        try {
            if (!sendEvent('send command', [command])) {
                toast.error(t('serverPlayers.commandFailed'));
                return;
            }
            toast.success(t('serverPlayers.commandSent'));
            setReason('');
            await loadPlayers(true);
        } catch {
            toast.error(t('serverPlayers.commandFailed'));
        } finally {
            setSending(false);
        }
    };

    if (permissionsLoading) {
        return <div className='flex min-h-64 items-center justify-center'><Loader2 className='text-muted-foreground h-6 w-6 animate-spin' /></div>;
    }

    if (!canSendCommands) {
        return (
            <BlockedState
                title={t('serverPlayers.noPermission')}
                description={t('serverPlayers.noPermissionDescription')}
                icon={ShieldCheck}
            />
        );
    }

    return (
        <div className='space-y-6'>
            <ServerPageHeader
                title={t('serverPlayers.title')}
                description={t('serverPlayers.description')}
                actions={
                    <Button variant='outline' size='sm' onClick={() => void loadPlayers(true)} disabled={refreshing}>
                        {refreshing ? <Loader2 className='mr-2 h-4 w-4 animate-spin' /> : <RefreshCw className='mr-2 h-4 w-4' />}
                        {t('common.refresh')}
                    </Button>
                }
            />

            <div className='grid gap-4 md:grid-cols-[minmax(0,1.3fr)_minmax(18rem,0.7fr)]'>
                <section className='fp-surface min-w-0 rounded-lg border p-5'>
                    <div className='mb-4 flex flex-wrap items-center justify-between gap-3'>
                        <div>
                            <h2 className='flex items-center gap-2 text-sm font-semibold'>
                                <Users className='h-4 w-4' />
                                {t('serverPlayers.onlineNow')}
                            </h2>
                            <p className='text-muted-foreground mt-1 text-xs'>
                                {status ? t('serverPlayers.playerCount', { count: status.player_count, max: status.max_players }) : t('serverPlayers.loadingStatus')}
                            </p>
                        </div>
                        <div className='flex items-center gap-2 text-xs'>
                            <Circle className={`h-2.5 w-2.5 fill-current ${status?.player_count ? 'text-emerald-500' : 'text-muted-foreground'}`} />
                            <span className='text-muted-foreground'>
                                {status?.is_stale ? t('serverPlayers.stale') : status?.version || t('serverPlayers.live')}
                            </span>
                        </div>
                    </div>

                    {loading ? (
                        <div className='flex min-h-40 items-center justify-center'>
                            <Loader2 className='text-muted-foreground h-6 w-6 animate-spin' />
                        </div>
                    ) : !status?.game_type ? (
                        <EmptyState title={t('serverPlayers.statusUnavailable')} description={t('serverPlayers.statusUnavailableDescription')} icon={AlertTriangle} />
                    ) : onlinePlayers.length === 0 ? (
                        <EmptyState title={t('serverPlayers.noPlayers')} description={t('serverPlayers.noPlayersDescription')} icon={Users} />
                    ) : (
                        <div className='grid gap-2 sm:grid-cols-2'>
                            {onlinePlayers.map((name) => (
                                <button
                                    key={name}
                                    type='button'
                                    onClick={() => selectPlayer(name)}
                                    className={`flex min-w-0 items-center gap-3 rounded-md border px-3 py-2.5 text-left transition-colors hover:bg-foreground/[0.04] ${target === name ? 'border-primary/50 bg-primary/[0.05]' : 'border-border'}`}
                                >
                                    <span className='fp-icon-tile flex h-8 w-8 shrink-0 items-center justify-center rounded-md'>
                                        <UserRound className='h-4 w-4' />
                                    </span>
                                    <span className='min-w-0 flex-1 truncate text-sm font-medium'>{name}</span>
                                    {target === name && <Check className='h-4 w-4 shrink-0 text-primary' />}
                                </button>
                            ))}
                        </div>
                    )}
                </section>

                <section className='fp-surface min-w-0 rounded-lg border p-5'>
                    <h2 className='text-sm font-semibold'>{t('serverPlayers.actionsTitle')}</h2>
                    <p className='text-muted-foreground mt-1 text-xs'>{t('serverPlayers.actionsDescription')}</p>

                    <div className='mt-4 space-y-3'>
                        <Input
                            value={target}
                            onChange={(event) => setTarget(event.target.value)}
                            placeholder={t('serverPlayers.playerName')}
                            aria-label={t('serverPlayers.playerName')}
                            maxLength={isBedrock ? 32 : 16}
                            autoComplete='off'
                        />
                        <Input
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                            placeholder={t('serverPlayers.reasonOptional')}
                            aria-label={t('serverPlayers.reasonOptional')}
                            maxLength={80}
                        />
                        <div className='grid grid-cols-2 gap-2'>
                            <Button variant={action === 'kick' ? 'selected' : 'outline'} size='sm' onClick={() => setAction('kick')}>
                                <X className='mr-1.5 h-3.5 w-3.5' />{t('serverPlayers.kick')}
                            </Button>
                            {!isBedrock && (
                                <>
                                    <Button variant={action === 'ban' ? 'selected' : 'outline'} size='sm' onClick={() => setAction('ban')}>
                                        <Ban className='mr-1.5 h-3.5 w-3.5' />{t('serverPlayers.ban')}
                                    </Button>
                                    <Button variant={action === 'pardon' ? 'selected' : 'outline'} size='sm' onClick={() => setAction('pardon')}>
                                        <ShieldCheck className='mr-1.5 h-3.5 w-3.5' />{t('serverPlayers.unban')}
                                    </Button>
                                </>
                            )}
                            <Button variant={action === 'whitelist-add' ? 'selected' : 'outline'} size='sm' onClick={() => setAction('whitelist-add')}>
                                <Check className='mr-1.5 h-3.5 w-3.5' />{t(isBedrock ? 'serverPlayers.allowlistAdd' : 'serverPlayers.whitelistAdd')}
                            </Button>
                            <Button variant={action === 'whitelist-remove' ? 'selected' : 'outline'} size='sm' className='col-span-2' onClick={() => setAction('whitelist-remove')}>
                                <X className='mr-1.5 h-3.5 w-3.5' />{t(isBedrock ? 'serverPlayers.allowlistRemove' : 'serverPlayers.whitelistRemove')}
                            </Button>
                        </div>
                        {!isConnected && (
                            <p className='text-muted-foreground rounded-md border border-dashed p-2.5 text-xs'>
                                {connectionStatus === 'connecting' ? t('serverPlayers.connecting') : t('serverPlayers.consoleUnavailable')}
                            </p>
                        )}
                        <Button className='w-full' onClick={() => void runAction()} loading={sending} disabled={!isConnected || !isMinecraft || !target.trim()}>
                            {t('serverPlayers.sendAction')}
                        </Button>
                        <p className='text-muted-foreground text-xs leading-relaxed'>{t('serverPlayers.commandNotice')}</p>
                        {isBedrock && <p className='text-muted-foreground text-xs leading-relaxed'>{t('serverPlayers.bedrockAllowlistNotice')}</p>}
                    </div>
                </section>
            </div>
        </div>
    );
}
