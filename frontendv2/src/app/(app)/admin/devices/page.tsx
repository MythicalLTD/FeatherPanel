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

import { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { Cpu, Link2, Pencil, Plus, RefreshCw, Trash2, Unlink } from 'lucide-react';
import { AdminListToolbar } from '@/components/admin/AdminListToolbar';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ListPagination } from '@/components/featherui/ListPagination';
import { Textarea } from '@/components/featherui/Textarea';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Checkbox } from '@/components/ui/checkbox';
import { Select } from '@/components/ui/select-native';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Sensitive } from '@/components/common/Sensitive';

interface DeviceServer {
    id: number;
    uuidShort: string;
    name: string;
    node_id: number;
}

export interface AdminDevice {
    id: number;
    name: string;
    description: string | null;
    host_path: string;
    container_path: string;
    permissions: string;
    user_attachable: boolean;
    node_ids: number[];
    server_count?: number;
    servers?: DeviceServer[];
}

interface DevicePreset {
    name: string;
    host_path: string;
    container_path: string;
    permissions: string;
}

interface PickNode {
    id: number;
    name: string;
    fqdn: string;
}

interface PickServer {
    id: number;
    name: string;
    node_id: number;
    uuidShort?: string;
}

const PERMISSION_OPTIONS = ['r', 'rw', 'rm', 'rwm'];
const PAGE_SIZE = 20;
const EMPTY_FORM = {
    name: '',
    description: '',
    host_path: '',
    container_path: '',
    permissions: 'rwm',
    user_attachable: false,
};

async function fetchAllNodes(): Promise<PickNode[]> {
    const out: PickNode[] = [];
    for (let page = 1; page <= 100; page++) {
        const { data } = await axios.get('/api/admin/nodes', { params: { page, limit: 100 } });
        const batch = (data.data?.nodes || []) as PickNode[];
        out.push(...batch);
        if (!data.data?.pagination?.has_next || batch.length === 0) break;
    }
    return out;
}

export default function AdminDevicesPage() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [devices, setDevices] = useState<AdminDevice[]>([]);
    const [presets, setPresets] = useState<DevicePreset[]>([]);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [page, setPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);

    const [sheetOpen, setSheetOpen] = useState(false);
    const [editing, setEditing] = useState<AdminDevice | null>(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [nodeIds, setNodeIds] = useState<number[]>([]);
    const [nodes, setNodes] = useState<PickNode[]>([]);
    const [nodeFilter, setNodeFilter] = useState('');
    const [saving, setSaving] = useState(false);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);

    const [serverQuery, setServerQuery] = useState('');
    const [serverResults, setServerResults] = useState<PickServer[]>([]);
    const [serverBusy, setServerBusy] = useState<number | null>(null);

    useEffect(() => {
        const tmr = setTimeout(() => {
            setDebouncedSearch(search);
            setPage(1);
        }, 300);
        return () => clearTimeout(tmr);
    }, [search]);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get('/api/admin/devices', {
                params: { page, limit: PAGE_SIZE, search: debouncedSearch || undefined },
            });
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.devices.fetchFailed'));
                return;
            }
            setDevices((data.data?.devices || []) as AdminDevice[]);
            setPresets((data.data?.presets || []) as DevicePreset[]);
            setTotalPages(data.data?.pagination?.total_pages || 1);
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.devices.fetchFailed'));
        } finally {
            setLoading(false);
        }
    }, [page, debouncedSearch, t]);

    useEffect(() => {
        void load();
    }, [load]);

    const nodeNames = useMemo(() => new Map(nodes.map((n) => [n.id, n.name])), [nodes]);
    const filteredNodes = useMemo(() => {
        const q = nodeFilter.trim().toLowerCase();
        return q ? nodes.filter((n) => n.name.toLowerCase().includes(q) || n.fqdn?.toLowerCase().includes(q)) : nodes;
    }, [nodes, nodeFilter]);

    const loadNodes = useCallback(async () => {
        try {
            setNodes(await fetchAllNodes());
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.devices.fetchFailed'));
        }
    }, [t]);

    const openCreate = () => {
        setEditing(null);
        setForm(EMPTY_FORM);
        setNodeIds([]);
        setNodeFilter('');
        setServerQuery('');
        setServerResults([]);
        setSheetOpen(true);
        void loadNodes();
    };

    const openEdit = async (device: AdminDevice) => {
        setEditing(device);
        setForm({
            name: device.name,
            description: device.description || '',
            host_path: device.host_path,
            container_path: device.container_path,
            permissions: device.permissions,
            user_attachable: device.user_attachable,
        });
        setNodeIds([...device.node_ids]);
        setNodeFilter('');
        setServerQuery('');
        setServerResults([]);
        setSheetOpen(true);
        void loadNodes();
        try {
            const { data } = await axios.get(`/api/admin/devices/${device.id}`);
            if (data.success) setEditing(data.data.device as AdminDevice);
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.devices.fetchFailed'));
        }
    };

    const applyPreset = (preset: DevicePreset) => {
        setForm((f) => ({
            ...f,
            name: f.name || preset.name,
            host_path: preset.host_path,
            container_path: preset.container_path,
            permissions: preset.permissions,
        }));
    };

    const save = async () => {
        if (!form.name.trim() || !form.host_path.trim()) {
            toast.error(t('admin.devices.formRequired'));
            return;
        }
        setSaving(true);
        const body = {
            name: form.name.trim(),
            description: form.description.trim() || null,
            host_path: form.host_path.trim(),
            container_path: form.container_path.trim() || form.host_path.trim(),
            permissions: form.permissions,
            user_attachable: form.user_attachable,
            node_ids: nodeIds,
        };
        try {
            const { data } = editing
                ? await axios.patch(`/api/admin/devices/${editing.id}`, body)
                : await axios.put('/api/admin/devices', body);
            if (!data.success) {
                toast.error(getApiErrorMessageFromPayload(data, t, 'admin.devices.saveFailed'));
                return;
            }
            toast.success(t('admin.devices.saved'));
            setSheetOpen(false);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.devices.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const remove = async (id: number) => {
        try {
            await axios.delete(`/api/admin/devices/${id}`);
            toast.success(t('admin.devices.deleted'));
            setConfirmDeleteId(null);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.devices.deleteFailed'));
        }
    };

    useEffect(() => {
        if (!sheetOpen || !editing || serverQuery.trim().length < 2) {
            setServerResults([]);
            return;
        }
        const tmr = setTimeout(async () => {
            try {
                const { data } = await axios.get('/api/admin/servers', {
                    params: { page: 1, limit: 10, search: serverQuery.trim() },
                });
                setServerResults((data.data?.servers || []) as PickServer[]);
            } catch {
                setServerResults([]);
            }
        }, 300);
        return () => clearTimeout(tmr);
    }, [serverQuery, sheetOpen, editing]);

    const attachServer = async (serverId: number) => {
        if (!editing) return;
        setServerBusy(serverId);
        try {
            const { data } = await axios.post(`/api/admin/devices/${editing.id}/servers`, { server_id: serverId });
            setEditing(data.data.device as AdminDevice);
            if (data.data?.supported === false) toast.warning(t('admin.devices.nodeUnsupported'));
            else toast.success(t('admin.devices.serverAttached'));
            setServerQuery('');
            void load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.devices.attachFailed'));
        } finally {
            setServerBusy(null);
        }
    };

    const detachServer = async (serverId: number) => {
        if (!editing) return;
        setServerBusy(serverId);
        try {
            const { data } = await axios.delete(`/api/admin/devices/${editing.id}/servers/${serverId}`);
            setEditing(data.data.device as AdminDevice);
            toast.success(t('admin.devices.serverDetached'));
            void load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.devices.detachFailed'));
        } finally {
            setServerBusy(null);
        }
    };

    const attachedIds = new Set((editing?.servers ?? []).map((s) => s.id));
    const savedNodeIds = new Set(editing?.node_ids ?? []);

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('admin.devices.title')}
                description={t('admin.devices.description')}
                icon={Cpu}
                actions={
                    <div className='flex gap-2'>
                        <Button variant='outline' size='sm' onClick={() => void load()} disabled={loading}>
                            <RefreshCw className={`mr-2 h-4 w-4 ${loading ? 'animate-spin' : ''}`} />
                            {t('navigation.items.refresh')}
                        </Button>
                        <Button size='sm' onClick={openCreate}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.devices.create')}
                        </Button>
                    </div>
                }
            />

            <AdminListToolbar
                searchPlaceholder={t('admin.devices.searchPlaceholder')}
                searchValue={search}
                onSearchChange={setSearch}
            />

            {loading && devices.length === 0 ? (
                <TableSkeleton count={4} />
            ) : devices.length === 0 ? (
                <ListEmptyState
                    icon={Cpu}
                    title={t('admin.devices.emptyTitle')}
                    description={t('admin.devices.emptyDescription')}
                    action={
                        <Button onClick={openCreate}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.devices.create')}
                        </Button>
                    }
                    filtered={debouncedSearch !== ''}
                    onClearFilters={() => setSearch('')}
                />
            ) : (
                <ResourceTable>
                    {devices.map((d) => {
                        const badges: ResourceBadge[] = [
                            { label: d.permissions, className: 'bg-muted text-muted-foreground font-mono' },
                            {
                                label: t('admin.devices.nodeCount', { count: String(d.node_ids.length) }),
                                className: 'bg-muted text-muted-foreground',
                            },
                            {
                                label: t('admin.devices.serverCount', { count: String(d.server_count ?? 0) }),
                                className: 'bg-muted text-muted-foreground',
                            },
                        ];
                        badges.push(
                            d.user_attachable
                                ? {
                                      label: t('admin.devices.userAttachable'),
                                      className:
                                          'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400',
                                  }
                                : {
                                      label: t('admin.devices.adminOnly'),
                                      className: 'bg-zinc-500/10 text-zinc-600 border-[var(--fp-surface-border)]',
                                  },
                        );
                        return (
                            <ResourceCard
                                key={d.id}
                                title={d.name}
                                subtitle={
                                    d.host_path === d.container_path
                                        ? d.host_path
                                        : `${d.host_path} → ${d.container_path}`
                                }
                                icon={Cpu}
                                badges={badges}
                                description={
                                    d.description ? (
                                        <p className='text-muted-foreground mt-1 line-clamp-2 text-sm'>
                                            {d.description}
                                        </p>
                                    ) : undefined
                                }
                                actions={
                                    <div className='flex items-center gap-2'>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => void openEdit(d)}
                                            title={t('common.edit')}
                                            aria-label={t('common.edit')}
                                        >
                                            <Pencil className='h-4 w-4' />
                                        </Button>
                                        {confirmDeleteId === d.id ? (
                                            <>
                                                <Button
                                                    size='sm'
                                                    variant='destructive'
                                                    onClick={() => void remove(d.id)}
                                                >
                                                    {t('common.delete')}
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='outline'
                                                    onClick={() => setConfirmDeleteId(null)}
                                                >
                                                    {t('common.cancel')}
                                                </Button>
                                            </>
                                        ) : (
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                className='hover:bg-destructive/10 hover:text-destructive'
                                                onClick={() => setConfirmDeleteId(d.id)}
                                                title={t('common.delete')}
                                                aria-label={t('common.delete')}
                                            >
                                                <Trash2 className='h-4 w-4' />
                                            </Button>
                                        )}
                                    </div>
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            {totalPages > 1 && <ListPagination page={page} totalPages={totalPages} onPageChange={setPage} />}

            <Sheet open={sheetOpen} onOpenChange={setSheetOpen}>
                <SheetContent className='overflow-y-auto sm:max-w-lg'>
                    <SheetHeader>
                        <SheetTitle>
                            {editing ? t('admin.devices.editTitle') : t('admin.devices.createTitle')}
                        </SheetTitle>
                        <SheetDescription>{t('admin.devices.sheetDescription')}</SheetDescription>
                    </SheetHeader>

                    <div className='mt-6 space-y-5'>
                        {!editing && presets.length > 0 && (
                            <div className='space-y-2'>
                                <Label>{t('admin.devices.presets')}</Label>
                                <div className='flex flex-wrap gap-2'>
                                    {presets.map((p) => (
                                        <Button
                                            key={p.host_path}
                                            size='sm'
                                            variant='outline'
                                            onClick={() => applyPreset(p)}
                                            data-testid={`device-preset-${p.name}`}
                                        >
                                            <span className='font-mono text-xs'>{p.host_path}</span>
                                        </Button>
                                    ))}
                                </div>
                            </div>
                        )}
                        <div className='space-y-2'>
                            <Label htmlFor='device-name'>{t('admin.devices.form.name')}</Label>
                            <Input
                                id='device-name'
                                value={form.name}
                                onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='device-host-path'>{t('admin.devices.form.hostPath')}</Label>
                            <Input
                                id='device-host-path'
                                value={form.host_path}
                                className='font-mono text-sm'
                                onChange={(e) => setForm((f) => ({ ...f, host_path: e.target.value }))}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='device-container-path'>{t('admin.devices.form.containerPath')}</Label>
                            <Input
                                id='device-container-path'
                                value={form.container_path}
                                className='font-mono text-sm'
                                placeholder={form.host_path || t('admin.devices.form.containerPathPlaceholder')}
                                onChange={(e) => setForm((f) => ({ ...f, container_path: e.target.value }))}
                            />
                        </div>
                        <Select
                            label={t('admin.devices.form.permissions')}
                            description={t('admin.devices.form.permissionsHelp')}
                            value={form.permissions}
                            onChange={(e) => setForm((f) => ({ ...f, permissions: e.target.value }))}
                        >
                            {PERMISSION_OPTIONS.map((p) => (
                                <option key={p} value={p}>
                                    {t(`admin.devices.permissionOptions.${p}`)}
                                </option>
                            ))}
                        </Select>
                        <div className='space-y-2'>
                            <Label htmlFor='device-description'>{t('admin.devices.form.description')}</Label>
                            <Textarea
                                id='device-description'
                                value={form.description}
                                className='min-h-[72px]'
                                onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
                            />
                        </div>
                        <div className='flex items-start justify-between gap-4'>
                            <div className='space-y-1 pr-2'>
                                <Label>{t('admin.devices.form.userAttachable')}</Label>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.devices.form.userAttachableHelp')}
                                </p>
                            </div>
                            <Switch
                                className='mt-1 shrink-0'
                                checked={form.user_attachable}
                                onCheckedChange={(v) => setForm((f) => ({ ...f, user_attachable: v }))}
                                aria-label={t('admin.devices.form.userAttachable')}
                            />
                        </div>

                        <PageCard title={t('admin.devices.nodesTitle')} description={t('admin.devices.nodesHelp')}>
                            <div className='space-y-2'>
                                <Input
                                    value={nodeFilter}
                                    onChange={(e) => setNodeFilter(e.target.value)}
                                    placeholder={t('admin.devices.nodeFilterPlaceholder')}
                                />
                                <div className='max-h-48 space-y-2 overflow-y-auto pr-1'>
                                    {filteredNodes.length === 0 ? (
                                        <p className='text-muted-foreground text-sm'>{t('admin.devices.noNodes')}</p>
                                    ) : (
                                        filteredNodes.map((n) => (
                                            <label
                                                key={n.id}
                                                className='border-border/60 flex cursor-pointer items-center gap-3 rounded-lg border p-2'
                                            >
                                                <Checkbox
                                                    checked={nodeIds.includes(n.id)}
                                                    onCheckedChange={() =>
                                                        setNodeIds((prev) =>
                                                            prev.includes(n.id)
                                                                ? prev.filter((x) => x !== n.id)
                                                                : [...prev, n.id],
                                                        )
                                                    }
                                                />
                                                <span className='text-sm'>
                                                    <span className='font-medium'>{n.name}</span>
                                                    <span className='text-muted-foreground block text-xs'>
                                                        <Sensitive>{n.fqdn}</Sensitive>
                                                    </span>
                                                </span>
                                            </label>
                                        ))
                                    )}
                                </div>
                            </div>
                        </PageCard>

                        {editing && (
                            <PageCard
                                title={t('admin.devices.serversTitle')}
                                description={t('admin.devices.serversHelp')}
                            >
                                <div className='space-y-3'>
                                    {(editing.servers ?? []).length === 0 ? (
                                        <p className='text-muted-foreground text-sm'>{t('admin.devices.noServers')}</p>
                                    ) : (
                                        <ul className='space-y-2' data-testid='device-servers'>
                                            {(editing.servers ?? []).map((s) => (
                                                <li
                                                    key={s.id}
                                                    className='border-border/60 flex items-center justify-between gap-3 rounded-lg border p-2'
                                                >
                                                    <span className='min-w-0 text-sm'>
                                                        <span className='block truncate font-medium'>{s.name}</span>
                                                        <span className='text-muted-foreground block text-xs'>
                                                            {nodeNames.get(s.node_id) ?? s.uuidShort}
                                                        </span>
                                                    </span>
                                                    <Button
                                                        size='sm'
                                                        variant='ghost'
                                                        onClick={() => void detachServer(s.id)}
                                                        loading={serverBusy === s.id}
                                                        title={t('admin.devices.detach')}
                                                        aria-label={t('admin.devices.detach')}
                                                    >
                                                        <Unlink className='h-4 w-4' />
                                                    </Button>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    <Input
                                        value={serverQuery}
                                        onChange={(e) => setServerQuery(e.target.value)}
                                        placeholder={t('admin.devices.serverSearchPlaceholder')}
                                    />
                                    {serverResults.length > 0 && (
                                        <ul className='space-y-2'>
                                            {serverResults
                                                .filter((s) => !attachedIds.has(s.id))
                                                .map((s) => {
                                                    const onNode = savedNodeIds.has(s.node_id);
                                                    return (
                                                        <li
                                                            key={s.id}
                                                            className='border-border/60 flex items-center justify-between gap-3 rounded-lg border p-2'
                                                        >
                                                            <span className='min-w-0 text-sm'>
                                                                <span className='block truncate font-medium'>
                                                                    {s.name}
                                                                </span>
                                                                <span className='text-muted-foreground block text-xs'>
                                                                    {onNode
                                                                        ? (nodeNames.get(s.node_id) ?? '')
                                                                        : t('admin.devices.serverNodeNotEnabled')}
                                                                </span>
                                                            </span>
                                                            <Button
                                                                size='sm'
                                                                variant='outline'
                                                                disabled={!onNode}
                                                                loading={serverBusy === s.id}
                                                                onClick={() => void attachServer(s.id)}
                                                            >
                                                                <Link2 className='mr-2 h-4 w-4' />
                                                                {t('admin.devices.attach')}
                                                            </Button>
                                                        </li>
                                                    );
                                                })}
                                        </ul>
                                    )}
                                </div>
                            </PageCard>
                        )}
                    </div>

                    <SheetFooter className='mt-8 gap-2 sm:gap-0'>
                        <Button variant='outline' onClick={() => setSheetOpen(false)} disabled={saving}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={() => void save()} loading={saving} data-fp-save-shortcut>
                            {t('common.save')}
                        </Button>
                    </SheetFooter>
                </SheetContent>
            </Sheet>
        </div>
    );
}
