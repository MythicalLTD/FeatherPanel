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

import { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { ArrowRightLeft, Plus, Trash2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Select } from '@/components/ui/select-native';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import type { AdminPrivateNetwork, MeshNode, NetworkProxy } from '@/components/private-networks/types';
import { reportPush } from './NetworksTab';

const EMPTY_FORM = {
    node_id: '',
    protocol: 'tcp' as 'tcp' | 'udp',
    listen_ip: '0.0.0.0',
    listen_port: '',
    network_id: '',
    server_id: '',
    target_port: '',
    proxy_protocol: false,
};

/** Public ports on a node that forward to a server's private address. */
export function ProxiesTab() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [proxies, setProxies] = useState<NetworkProxy[]>([]);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);

    const [open, setOpen] = useState(false);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [nodes, setNodes] = useState<MeshNode[]>([]);
    const [networks, setNetworks] = useState<AdminPrivateNetwork[]>([]);
    const [members, setMembers] = useState<{ server_id: number; server_name: string; ip: string }[]>([]);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            setLoadError(null);
            const { data } = await axios.get('/api/admin/featherproxy/proxies');
            setProxies((data.data?.proxies || []) as NetworkProxy[]);
        } catch (e) {
            setLoadError(getApiErrorMessage(e, t, 'admin.privateNetworks.proxies.fetchFailed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        void load();
    }, [load]);

    const openCreate = async () => {
        setForm(EMPTY_FORM);
        setMembers([]);
        setOpen(true);
        try {
            const [n, w] = await Promise.all([
                axios.get('/api/admin/featherproxy/nodes'),
                axios.get('/api/admin/private-networks', { params: { page: 1, limit: 100 } }),
            ]);
            setNodes(((n.data.data?.nodes || []) as MeshNode[]).filter((x) => x.mesh?.enabled));
            setNetworks((w.data.data?.networks || []) as AdminPrivateNetwork[]);
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.proxies.fetchFailed'));
        }
    };

    useEffect(() => {
        if (!open || form.network_id === '') {
            setMembers([]);
            return;
        }
        let cancelled = false;
        void (async () => {
            try {
                const { data } = await axios.get(`/api/admin/private-networks/${form.network_id}`);
                if (!cancelled)
                    setMembers(((data.data?.network as AdminPrivateNetwork).members ?? []) as typeof members);
            } catch {
                if (!cancelled) setMembers([]);
            }
        })();
        return () => {
            cancelled = true;
        };
    }, [form.network_id, open]);

    const save = async () => {
        if (!form.node_id || !form.listen_port || !form.network_id || !form.server_id || !form.target_port) {
            toast.error(t('admin.privateNetworks.proxies.formRequired'));
            return;
        }
        setSaving(true);
        try {
            const { data } = await axios.put('/api/admin/featherproxy/proxies', {
                node_id: Number(form.node_id),
                protocol: form.protocol,
                listen_ip: form.listen_ip.trim() || '0.0.0.0',
                listen_port: Number(form.listen_port),
                network_id: Number(form.network_id),
                server_id: Number(form.server_id),
                target_port: Number(form.target_port),
                proxy_protocol: form.proxy_protocol,
            });
            toast.success(t('admin.privateNetworks.proxies.created'));
            reportPush(data.data?.push, t);
            setOpen(false);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.proxies.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const remove = async (id: number) => {
        try {
            const { data } = await axios.delete(`/api/admin/featherproxy/proxies/${id}`);
            toast.success(t('admin.privateNetworks.proxies.deleted'));
            reportPush(data.data?.push, t);
            setConfirmDeleteId(null);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.proxies.deleteFailed'));
        }
    };

    return (
        <div className='space-y-4'>
            <div className='flex items-center justify-between gap-2'>
                <p className='text-muted-foreground text-sm'>{t('admin.privateNetworks.proxies.help')}</p>
                <Button size='sm' onClick={() => void openCreate()}>
                    <Plus className='mr-2 h-4 w-4' />
                    {t('admin.privateNetworks.proxies.create')}
                </Button>
            </div>

            {loading && proxies.length === 0 ? (
                <TableSkeleton count={3} />
            ) : loadError && proxies.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load()} />
            ) : proxies.length === 0 ? (
                <ListEmptyState
                    icon={ArrowRightLeft}
                    title={t('admin.privateNetworks.proxies.emptyTitle')}
                    description={t('admin.privateNetworks.proxies.emptyDescription')}
                />
            ) : (
                <ResourceTable>
                    {proxies.map((p) => {
                        const badges: ResourceBadge[] = [
                            { label: p.protocol.toUpperCase(), className: 'bg-muted text-muted-foreground font-mono' },
                            { label: p.node_name, className: 'bg-muted text-muted-foreground' },
                        ];
                        if (p.proxy_protocol) {
                            badges.push({
                                label: t('admin.privateNetworks.proxies.proxyProtocolBadge'),
                                className: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                            });
                        }
                        return (
                            <ResourceCard
                                key={p.id}
                                title={`${p.listen_ip}:${p.listen_port}`}
                                subtitle={t('admin.privateNetworks.proxies.target', {
                                    server: p.server_name,
                                    port: String(p.target_port),
                                    network: p.network_name,
                                })}
                                icon={ArrowRightLeft}
                                badges={badges}
                                actions={
                                    confirmDeleteId === p.id ? (
                                        <div className='flex gap-2'>
                                            <Button size='sm' variant='destructive' onClick={() => void remove(p.id)}>
                                                {t('common.delete')}
                                            </Button>
                                            <Button
                                                size='sm'
                                                variant='outline'
                                                onClick={() => setConfirmDeleteId(null)}
                                            >
                                                {t('common.cancel')}
                                            </Button>
                                        </div>
                                    ) : (
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            className='hover:bg-destructive/10 hover:text-destructive'
                                            onClick={() => setConfirmDeleteId(p.id)}
                                            title={t('common.delete')}
                                            aria-label={t('common.delete')}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    )
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className='overflow-y-auto sm:max-w-lg'>
                    <SheetHeader>
                        <SheetTitle>{t('admin.privateNetworks.proxies.createTitle')}</SheetTitle>
                        <SheetDescription>{t('admin.privateNetworks.proxies.sheetDescription')}</SheetDescription>
                    </SheetHeader>
                    <div className='mt-6 space-y-5'>
                        <Select
                            label={t('admin.privateNetworks.proxies.node')}
                            value={form.node_id}
                            onChange={(e) => setForm((f) => ({ ...f, node_id: e.target.value }))}
                        >
                            <option value=''>{t('common.select')}</option>
                            {nodes.map((n) => (
                                <option key={n.id} value={String(n.id)}>
                                    {n.name}
                                </option>
                            ))}
                        </Select>
                        <div className='grid gap-4 sm:grid-cols-[7rem_1fr_7rem]'>
                            <Select
                                label={t('admin.privateNetworks.proxies.protocol')}
                                value={form.protocol}
                                onChange={(e) => setForm((f) => ({ ...f, protocol: e.target.value as 'tcp' | 'udp' }))}
                            >
                                <option value='tcp'>{t('privateNetworks.rules.protocols.tcp')}</option>
                                <option value='udp'>{t('privateNetworks.rules.protocols.udp')}</option>
                            </Select>
                            <div className='space-y-2'>
                                <Label htmlFor='proxy-listen-ip'>{t('admin.privateNetworks.proxies.listenIp')}</Label>
                                <Input
                                    id='proxy-listen-ip'
                                    value={form.listen_ip}
                                    className='font-mono text-sm'
                                    onChange={(e) => setForm((f) => ({ ...f, listen_ip: e.target.value }))}
                                />
                            </div>
                            <div className='space-y-2'>
                                <Label htmlFor='proxy-listen-port'>
                                    {t('admin.privateNetworks.proxies.listenPort')}
                                </Label>
                                <Input
                                    id='proxy-listen-port'
                                    type='number'
                                    min={1}
                                    max={65535}
                                    value={form.listen_port}
                                    onChange={(e) => setForm((f) => ({ ...f, listen_port: e.target.value }))}
                                />
                            </div>
                        </div>
                        <Select
                            label={t('admin.privateNetworks.proxies.network')}
                            value={form.network_id}
                            onChange={(e) => setForm((f) => ({ ...f, network_id: e.target.value, server_id: '' }))}
                        >
                            <option value=''>{t('common.select')}</option>
                            {networks.map((n) => (
                                <option key={n.id} value={String(n.id)}>
                                    {n.name}
                                </option>
                            ))}
                        </Select>
                        <div className='grid gap-4 sm:grid-cols-[1fr_7rem]'>
                            <Select
                                label={t('admin.privateNetworks.proxies.server')}
                                value={form.server_id}
                                disabled={members.length === 0}
                                onChange={(e) => setForm((f) => ({ ...f, server_id: e.target.value }))}
                            >
                                <option value=''>{t('common.select')}</option>
                                {members.map((m) => (
                                    <option key={m.server_id} value={String(m.server_id)}>
                                        {`${m.server_name} (${m.ip})`}
                                    </option>
                                ))}
                            </Select>
                            <div className='space-y-2'>
                                <Label htmlFor='proxy-target-port'>
                                    {t('admin.privateNetworks.proxies.targetPort')}
                                </Label>
                                <Input
                                    id='proxy-target-port'
                                    type='number'
                                    min={1}
                                    max={65535}
                                    value={form.target_port}
                                    onChange={(e) => setForm((f) => ({ ...f, target_port: e.target.value }))}
                                />
                            </div>
                        </div>
                        <div className='flex items-start justify-between gap-4'>
                            <div className='space-y-1 pr-2'>
                                <Label>{t('admin.privateNetworks.proxies.proxyProtocol')}</Label>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.privateNetworks.proxies.proxyProtocolHelp')}
                                </p>
                            </div>
                            <Switch
                                className='mt-1 shrink-0'
                                checked={form.proxy_protocol}
                                onCheckedChange={(v) => setForm((f) => ({ ...f, proxy_protocol: v }))}
                                aria-label={t('admin.privateNetworks.proxies.proxyProtocol')}
                            />
                        </div>
                    </div>
                    <SheetFooter className='mt-6'>
                        <Button variant='outline' onClick={() => setOpen(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={() => void save()} disabled={saving}>
                            {saving ? t('common.saving') : t('common.create')}
                        </Button>
                    </SheetFooter>
                </SheetContent>
            </Sheet>
        </div>
    );
}
