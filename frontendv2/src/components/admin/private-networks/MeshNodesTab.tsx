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
import { Copy, FileCode, Pencil, RefreshCw, Send, ServerCog } from 'lucide-react';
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
import { SensitiveBlock } from '@/components/common/Sensitive';
import type { MeshNode } from '@/components/private-networks/types';
import { reportPush } from './NetworksTab';

interface NodeConfig {
    config_yaml: string;
    path: string;
    wings_snippet: string;
}

const EMPTY_FORM = { endpoint: '', relay: false, via_node_id: '', keepalive: 25, public_key: '' };

/** Nodes of the WireGuard mesh: which take part, how they reach each other, and the agent setup. */
export function MeshNodesTab() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [nodes, setNodes] = useState<MeshNode[]>([]);
    const [revision, setRevision] = useState(0);
    const [busy, setBusy] = useState<number | null>(null);
    const [pushing, setPushing] = useState(false);

    const [editing, setEditing] = useState<MeshNode | null>(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);

    const [configNode, setConfigNode] = useState<MeshNode | null>(null);
    const [config, setConfig] = useState<NodeConfig | null>(null);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            setLoadError(null);
            const { data } = await axios.get('/api/admin/featherproxy/nodes');
            setNodes((data.data?.nodes || []) as MeshNode[]);
            setRevision(Number(data.data?.revision || 0));
        } catch (e) {
            setLoadError(getApiErrorMessage(e, t, 'admin.privateNetworks.nodes.fetchFailed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        void load();
    }, [load]);

    const setEnabled = async (node: MeshNode, enabled: boolean) => {
        setBusy(node.id);
        try {
            const body: Record<string, unknown> = { enabled };
            if (enabled && !node.mesh?.endpoint) body.endpoint = node.suggested_endpoint;
            const { data } = await axios.patch(`/api/admin/featherproxy/nodes/${node.id}`, body);
            if (enabled && data.data?.refresh && !data.data.refresh.ok) {
                toast.warning(t('admin.privateNetworks.nodes.agentUnreachable'));
            } else {
                toast.success(
                    enabled ? t('admin.privateNetworks.nodes.enabled') : t('admin.privateNetworks.nodes.disabled'),
                );
            }
            reportPush(data.data?.push, t);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.nodes.saveFailed'));
        } finally {
            setBusy(null);
        }
    };

    const refresh = async (node: MeshNode) => {
        setBusy(node.id);
        try {
            const { data } = await axios.post(`/api/admin/featherproxy/nodes/${node.id}/refresh`);
            toast.success(t('admin.privateNetworks.nodes.refreshed'));
            reportPush(data.data?.push, t);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.nodes.refreshFailed'));
        } finally {
            setBusy(null);
        }
    };

    const push = async () => {
        setPushing(true);
        try {
            const { data } = await axios.post('/api/admin/featherproxy/push');
            const failed = ((data.data?.push || []) as { ok: boolean }[]).filter((p) => !p.ok).length;
            if (failed > 0) {
                toast.warning(t('admin.privateNetworks.pushPartial', { count: String(failed) }));
            } else {
                toast.success(t('admin.privateNetworks.nodes.pushed'));
            }
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.nodes.pushFailed'));
        } finally {
            setPushing(false);
        }
    };

    const openEdit = (node: MeshNode) => {
        setEditing(node);
        setForm({
            endpoint: node.mesh?.endpoint || node.suggested_endpoint,
            relay: node.mesh?.relay ?? false,
            via_node_id: node.mesh?.via_node_id ? String(node.mesh.via_node_id) : '',
            keepalive: node.mesh?.keepalive ?? 25,
            public_key: node.mesh?.public_key || '',
        });
    };

    const save = async () => {
        if (!editing) return;
        setSaving(true);
        try {
            const { data } = await axios.patch(`/api/admin/featherproxy/nodes/${editing.id}`, {
                endpoint: form.endpoint.trim(),
                relay: form.relay,
                via_node_id: form.via_node_id === '' ? null : Number(form.via_node_id),
                keepalive: form.keepalive,
                public_key: form.public_key.trim(),
            });
            toast.success(t('admin.privateNetworks.nodes.saved'));
            reportPush(data.data?.push, t);
            setEditing(null);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.nodes.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const openConfig = async (node: MeshNode) => {
        setConfigNode(node);
        setConfig(null);
        try {
            const { data } = await axios.get(`/api/admin/featherproxy/nodes/${node.id}/config`);
            setConfig(data.data as NodeConfig);
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.nodes.configFailed'));
            setConfigNode(null);
        }
    };

    const copy = async (text: string) => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success(t('common.copiedToClipboard'));
        } catch {
            toast.error(t('common.error'));
        }
    };

    const relays = nodes.filter((n) => n.mesh?.enabled && n.mesh.relay && !n.mesh.via_node_id && n.id !== editing?.id);

    return (
        <div className='space-y-4'>
            <div className='flex flex-wrap items-center justify-between gap-2'>
                <p className='text-muted-foreground text-sm'>
                    {t('admin.privateNetworks.nodes.revision', { revision: String(revision) })}
                </p>
                <div className='flex gap-2'>
                    <Button variant='outline' size='sm' onClick={() => void load()} disabled={loading}>
                        <RefreshCw className={`mr-2 h-4 w-4 ${loading ? 'animate-spin' : ''}`} />
                        {t('common.refresh')}
                    </Button>
                    <Button size='sm' onClick={() => void push()} disabled={pushing}>
                        <Send className='mr-2 h-4 w-4' />
                        {t('admin.privateNetworks.nodes.push')}
                    </Button>
                </div>
            </div>

            {loading && nodes.length === 0 ? (
                <TableSkeleton count={3} />
            ) : loadError && nodes.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load()} />
            ) : nodes.length === 0 ? (
                <ListEmptyState
                    icon={ServerCog}
                    title={t('admin.privateNetworks.nodes.emptyTitle')}
                    description={t('admin.privateNetworks.nodes.emptyDescription')}
                />
            ) : (
                <ResourceTable>
                    {nodes.map((n) => {
                        const mesh = n.mesh;
                        const badges: ResourceBadge[] = [];
                        if (mesh?.enabled) {
                            badges.push({ label: mesh.mesh_ip, className: 'bg-muted text-muted-foreground font-mono' });
                            if (!mesh.public_key) {
                                badges.push({
                                    label: t('admin.privateNetworks.nodes.waitingForKey'),
                                    className: 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
                                });
                            } else if (mesh.last_error) {
                                badges.push({
                                    label: t('admin.privateNetworks.nodes.error'),
                                    className: 'bg-red-500/10 border-red-500/25 text-red-700 dark:text-red-400',
                                });
                            } else if (mesh.applied_revision >= revision && revision > 0) {
                                badges.push({
                                    label: t('admin.privateNetworks.nodes.inSync'),
                                    className:
                                        'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400',
                                });
                            } else {
                                badges.push({
                                    label: t('admin.privateNetworks.nodes.behind'),
                                    className: 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
                                });
                            }
                            if (mesh.relay) {
                                badges.push({
                                    label: t('admin.privateNetworks.nodes.relayBadge'),
                                    className: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                                });
                            }
                            if (mesh.via_node_id) {
                                const via = nodes.find((x) => x.id === mesh.via_node_id);
                                badges.push({
                                    label: t('admin.privateNetworks.nodes.viaBadge', { name: via?.name ?? '?' }),
                                    className: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                                });
                            }
                            if (mesh.agent_version) {
                                badges.push({
                                    label: `v${mesh.agent_version}`,
                                    className: 'bg-muted text-muted-foreground font-mono',
                                });
                            }
                        } else {
                            badges.push({
                                label: t('admin.privateNetworks.nodes.notInMesh'),
                                className: 'bg-zinc-500/10 text-zinc-600 border-[var(--fp-surface-border)]',
                            });
                        }
                        if (n.wings_supported === false) {
                            badges.push({
                                label: t('admin.privateNetworks.nodes.wingsOutdated'),
                                className: 'bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
                            });
                        }
                        return (
                            <ResourceCard
                                key={n.id}
                                title={n.name}
                                subtitle={mesh?.endpoint || n.fqdn}
                                icon={ServerCog}
                                badges={badges}
                                description={
                                    mesh?.last_error ? (
                                        <p className='mt-1 line-clamp-2 text-xs text-red-600'>{mesh.last_error}</p>
                                    ) : undefined
                                }
                                actions={
                                    <div className='flex items-center gap-2'>
                                        <Switch
                                            checked={mesh?.enabled ?? false}
                                            disabled={busy !== null}
                                            onCheckedChange={(v) => void setEnabled(n, v)}
                                            aria-label={t('admin.privateNetworks.nodes.toggle')}
                                        />
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => void openConfig(n)}
                                            title={t('admin.privateNetworks.nodes.config')}
                                            aria-label={t('admin.privateNetworks.nodes.config')}
                                        >
                                            <FileCode className='h-4 w-4' />
                                        </Button>
                                        {mesh?.enabled && (
                                            <>
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    disabled={busy !== null}
                                                    onClick={() => void refresh(n)}
                                                    title={t('admin.privateNetworks.nodes.refresh')}
                                                    aria-label={t('admin.privateNetworks.nodes.refresh')}
                                                >
                                                    <RefreshCw
                                                        className={`h-4 w-4 ${busy === n.id ? 'animate-spin' : ''}`}
                                                    />
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='ghost'
                                                    onClick={() => openEdit(n)}
                                                    title={t('common.edit')}
                                                    aria-label={t('common.edit')}
                                                >
                                                    <Pencil className='h-4 w-4' />
                                                </Button>
                                            </>
                                        )}
                                    </div>
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            <Sheet open={editing !== null} onOpenChange={(open) => !open && setEditing(null)}>
                <SheetContent className='overflow-y-auto sm:max-w-lg'>
                    <SheetHeader>
                        <SheetTitle>
                            {t('admin.privateNetworks.nodes.editTitle', { name: editing?.name ?? '' })}
                        </SheetTitle>
                        <SheetDescription>{t('admin.privateNetworks.nodes.editDescription')}</SheetDescription>
                    </SheetHeader>
                    <div className='mt-6 space-y-5'>
                        <div className='space-y-2'>
                            <Label htmlFor='mesh-endpoint'>{t('admin.privateNetworks.nodes.endpoint')}</Label>
                            <Input
                                id='mesh-endpoint'
                                value={form.endpoint}
                                className='font-mono text-sm'
                                placeholder={editing?.suggested_endpoint}
                                onChange={(e) => setForm((f) => ({ ...f, endpoint: e.target.value }))}
                            />
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.privateNetworks.nodes.endpointHelp')}
                            </p>
                        </div>
                        <div className='flex items-start justify-between gap-4'>
                            <div className='space-y-1 pr-2'>
                                <Label>{t('admin.privateNetworks.nodes.relay')}</Label>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.privateNetworks.nodes.relayHelp')}
                                </p>
                            </div>
                            <Switch
                                className='mt-1 shrink-0'
                                checked={form.relay}
                                disabled={form.via_node_id !== ''}
                                onCheckedChange={(v) => setForm((f) => ({ ...f, relay: v }))}
                                aria-label={t('admin.privateNetworks.nodes.relay')}
                            />
                        </div>
                        <Select
                            label={t('admin.privateNetworks.nodes.via')}
                            description={t('admin.privateNetworks.nodes.viaHelp')}
                            value={form.via_node_id}
                            disabled={form.relay}
                            onChange={(e) => setForm((f) => ({ ...f, via_node_id: e.target.value }))}
                        >
                            <option value=''>{t('admin.privateNetworks.nodes.direct')}</option>
                            {relays.map((r) => (
                                <option key={r.id} value={String(r.id)}>
                                    {r.name}
                                </option>
                            ))}
                        </Select>
                        <div className='space-y-2'>
                            <Label htmlFor='mesh-keepalive'>{t('admin.privateNetworks.nodes.keepalive')}</Label>
                            <Input
                                id='mesh-keepalive'
                                type='number'
                                min={0}
                                max={3600}
                                value={form.keepalive}
                                onChange={(e) => setForm((f) => ({ ...f, keepalive: Number(e.target.value) || 0 }))}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='mesh-key'>{t('admin.privateNetworks.nodes.publicKey')}</Label>
                            <Input
                                id='mesh-key'
                                value={form.public_key}
                                className='font-mono text-sm'
                                onChange={(e) => setForm((f) => ({ ...f, public_key: e.target.value }))}
                            />
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.privateNetworks.nodes.publicKeyHelp')}
                            </p>
                        </div>
                    </div>
                    <SheetFooter className='mt-6'>
                        <Button variant='outline' onClick={() => setEditing(null)}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={() => void save()} disabled={saving}>
                            {saving ? t('common.saving') : t('common.save')}
                        </Button>
                    </SheetFooter>
                </SheetContent>
            </Sheet>

            <Sheet open={configNode !== null} onOpenChange={(open) => !open && setConfigNode(null)}>
                <SheetContent className='overflow-y-auto sm:max-w-xl'>
                    <SheetHeader>
                        <SheetTitle>
                            {t('admin.privateNetworks.nodes.configTitle', { name: configNode?.name ?? '' })}
                        </SheetTitle>
                        <SheetDescription>{t('admin.privateNetworks.nodes.configDescription')}</SheetDescription>
                    </SheetHeader>
                    {config ? (
                        <div className='mt-6 space-y-5'>
                            <div className='space-y-2'>
                                <div className='flex items-center justify-between'>
                                    <Label>{config.path}</Label>
                                    <Button size='sm' variant='ghost' onClick={() => void copy(config.config_yaml)}>
                                        <Copy className='mr-2 h-4 w-4' />
                                        {t('common.copy')}
                                    </Button>
                                </div>
                                <SensitiveBlock>
                                    <pre className='bg-muted rounded-lg p-3 font-mono text-xs break-words whitespace-pre-wrap'>
                                        {config.config_yaml}
                                    </pre>
                                </SensitiveBlock>
                            </div>
                            <div className='space-y-2'>
                                <div className='flex items-center justify-between'>
                                    <Label>{t('admin.privateNetworks.nodes.wingsConfig')}</Label>
                                    <Button size='sm' variant='ghost' onClick={() => void copy(config.wings_snippet)}>
                                        <Copy className='mr-2 h-4 w-4' />
                                        {t('common.copy')}
                                    </Button>
                                </div>
                                <pre className='bg-muted rounded-lg p-3 font-mono text-xs break-words whitespace-pre-wrap'>
                                    {config.wings_snippet}
                                </pre>
                            </div>
                            <p className='text-muted-foreground text-xs'>
                                {t('admin.privateNetworks.nodes.configSteps')}
                            </p>
                        </div>
                    ) : (
                        <TableSkeleton count={2} />
                    )}
                </SheetContent>
            </Sheet>
        </div>
    );
}
