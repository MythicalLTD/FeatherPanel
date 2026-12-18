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
import { Network, Pencil, Plus, Trash2, Unlink } from 'lucide-react';
import { AdminListToolbar } from '@/components/admin/AdminListToolbar';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { PageCard } from '@/components/featherui/PageCard';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { ListPagination } from '@/components/featherui/ListPagination';
import { Textarea } from '@/components/featherui/Textarea';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Checkbox } from '@/components/ui/checkbox';
import { Select } from '@/components/ui/select-native';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { NetworkRulesEditor } from '@/components/private-networks/NetworkRulesEditor';
import type { AdminPrivateNetwork, NetworkPolicy, NetworkRule, PushResult } from '@/components/private-networks/types';

const PAGE_SIZE = 20;
const SLICE_PREFIXES = [22, 23, 24, 25, 26, 27, 28, 29];

type Scope = 'shared' | 'user' | 'team';

interface PickOwner {
    uuid: string;
    label: string;
}

interface PickServer {
    id: number;
    name: string;
    uuidShort?: string;
}

interface SpellConfiguration {
    id: number;
    name: string;
    enabled: boolean;
}

const EMPTY_FORM = {
    name: '',
    slug: '',
    description: '',
    subnet: '',
    slice_prefix: 24,
    policy: 'allow' as NetworkPolicy,
    rules: [] as NetworkRule[],
    user_joinable: false,
    spell_configuration_ids: [] as number[],
    auto_alias: '',
    scope: 'shared' as Scope,
    owner: null as PickOwner | null,
};

/** Warn when a change could not be sent to every node right away. */
export function reportPush(
    push: PushResult[] | undefined,
    t: (key: string, params?: Record<string, string>) => string,
) {
    const failed = (push ?? []).filter((p) => !p.ok).length;
    if (failed > 0) toast.warning(t('admin.privateNetworks.pushPartial', { count: String(failed) }));
}

export function NetworksTab() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [networks, setNetworks] = useState<AdminPrivateNetwork[]>([]);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [page, setPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);

    const [sheetOpen, setSheetOpen] = useState(false);
    const [editing, setEditing] = useState<AdminPrivateNetwork | null>(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [spellConfigs, setSpellConfigs] = useState<SpellConfiguration[]>([]);

    const [ownerQuery, setOwnerQuery] = useState('');
    const [ownerResults, setOwnerResults] = useState<PickOwner[]>([]);

    const [serverQuery, setServerQuery] = useState('');
    const [serverResults, setServerResults] = useState<PickServer[]>([]);
    const [serverAlias, setServerAlias] = useState('');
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
            setLoadError(null);
            const { data } = await axios.get('/api/admin/private-networks', {
                params: { page, limit: PAGE_SIZE, search: debouncedSearch || undefined },
            });
            setNetworks((data.data?.networks || []) as AdminPrivateNetwork[]);
            setTotalPages(data.data?.pagination?.total_pages || 1);
        } catch (e) {
            setLoadError(getApiErrorMessage(e, t, 'admin.privateNetworks.fetchFailed'));
        } finally {
            setLoading(false);
        }
    }, [page, debouncedSearch, t]);

    useEffect(() => {
        void load();
    }, [load]);

    const loadSpellConfigs = useCallback(async () => {
        try {
            const { data } = await axios.get('/api/admin/spell-configurations');
            setSpellConfigs((data.data?.configurations || []) as SpellConfiguration[]);
        } catch {
            setSpellConfigs([]);
        }
    }, []);

    const resetPickers = () => {
        setOwnerQuery('');
        setOwnerResults([]);
        setServerQuery('');
        setServerResults([]);
        setServerAlias('');
    };

    const openCreate = () => {
        setEditing(null);
        setForm(EMPTY_FORM);
        resetPickers();
        setSheetOpen(true);
        void loadSpellConfigs();
    };

    const fillForm = (n: AdminPrivateNetwork) => {
        setForm({
            name: n.name,
            slug: n.slug,
            description: n.description || '',
            subnet: n.subnet,
            slice_prefix: n.slice_prefix,
            policy: n.policy,
            rules: n.rules ?? [],
            user_joinable: n.user_joinable,
            spell_configuration_ids: n.spell_configuration_ids ?? [],
            auto_alias: n.auto_alias || '',
            scope: n.team ? 'team' : n.owner ? 'user' : 'shared',
            owner: n.team
                ? { uuid: n.team.uuid, label: n.team.name }
                : n.owner
                  ? { uuid: n.owner.uuid, label: n.owner.username }
                  : null,
        });
    };

    const openEdit = async (n: AdminPrivateNetwork) => {
        setEditing(n);
        fillForm(n);
        resetPickers();
        setSheetOpen(true);
        void loadSpellConfigs();
        try {
            const { data } = await axios.get(`/api/admin/private-networks/${n.id}`);
            const full = data.data.network as AdminPrivateNetwork;
            setEditing(full);
            fillForm(full);
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.fetchFailed'));
        }
    };

    // Search users or teams for the owner picker.
    useEffect(() => {
        if (!sheetOpen || form.scope === 'shared' || ownerQuery.trim().length < 2) {
            setOwnerResults([]);
            return;
        }
        const tmr = setTimeout(async () => {
            try {
                if (form.scope === 'team') {
                    const { data } = await axios.get('/api/admin/teams', {
                        params: { page: 1, limit: 10, search: ownerQuery.trim() },
                    });
                    const teams = (data.data?.teams || []) as { uuid: string; name: string }[];
                    setOwnerResults(teams.map((tm) => ({ uuid: tm.uuid, label: tm.name })));
                } else {
                    const { data } = await axios.get('/api/admin/users', {
                        params: { page: 1, limit: 10, search: ownerQuery.trim() },
                    });
                    const users = (data.data?.users || []) as { uuid: string; username: string }[];
                    setOwnerResults(users.map((u) => ({ uuid: u.uuid, label: u.username })));
                }
            } catch {
                setOwnerResults([]);
            }
        }, 300);
        return () => clearTimeout(tmr);
    }, [ownerQuery, form.scope, sheetOpen]);

    const save = async () => {
        if (!form.name.trim()) {
            toast.error(t('admin.privateNetworks.nameRequired'));
            return;
        }
        if (form.scope !== 'shared' && !form.owner) {
            toast.error(t('admin.privateNetworks.ownerRequired'));
            return;
        }
        setSaving(true);
        const body: Record<string, unknown> = {
            name: form.name.trim(),
            description: form.description.trim() || null,
            slice_prefix: form.slice_prefix,
            policy: form.policy,
            rules: form.rules,
            user_joinable: form.user_joinable,
            spell_configuration_ids: form.spell_configuration_ids,
            auto_alias: form.auto_alias.trim() || null,
            owner_id: null,
            team_id: null,
        };
        if (form.slug.trim()) body.slug = form.slug.trim();
        if (form.subnet.trim()) body.subnet = form.subnet.trim();
        if (form.scope === 'user' && form.owner) {
            delete body.owner_id;
            body.owner_uuid = form.owner.uuid;
        }
        if (form.scope === 'team' && form.owner) {
            delete body.team_id;
            body.team_uuid = form.owner.uuid;
        }
        try {
            const { data } = editing
                ? await axios.patch(`/api/admin/private-networks/${editing.id}`, body)
                : await axios.put('/api/admin/private-networks', body);
            toast.success(t('admin.privateNetworks.saved'));
            reportPush(data.data?.push, t);
            if (editing) {
                setEditing(data.data.network as AdminPrivateNetwork);
            } else {
                setSheetOpen(false);
            }
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const remove = async (id: number) => {
        try {
            const { data } = await axios.delete(`/api/admin/private-networks/${id}`);
            toast.success(t('admin.privateNetworks.deleted'));
            reportPush(data.data?.push, t);
            setConfirmDeleteId(null);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.deleteFailed'));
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
            const { data } = await axios.post(`/api/admin/private-networks/${editing.id}/servers`, {
                server_id: serverId,
                alias: serverAlias.trim() || null,
            });
            setEditing(data.data.network as AdminPrivateNetwork);
            if (data.data?.mesh_ready === false) toast.warning(t('admin.privateNetworks.nodeNotInMesh'));
            else toast.success(t('admin.privateNetworks.serverAttached'));
            reportPush(data.data?.push, t);
            setServerQuery('');
            setServerAlias('');
            void load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.attachFailed'));
        } finally {
            setServerBusy(null);
        }
    };

    const detachServer = async (serverId: number) => {
        if (!editing) return;
        setServerBusy(serverId);
        try {
            const { data } = await axios.delete(`/api/admin/private-networks/${editing.id}/servers/${serverId}`);
            setEditing(data.data.network as AdminPrivateNetwork);
            toast.success(t('admin.privateNetworks.serverDetached'));
            reportPush(data.data?.push, t);
            void load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'admin.privateNetworks.detachFailed'));
        } finally {
            setServerBusy(null);
        }
    };

    const memberIds = new Set((editing?.members ?? []).map((m) => m.server_id));
    const toggleSpell = (id: number) =>
        setForm((f) => ({
            ...f,
            spell_configuration_ids: f.spell_configuration_ids.includes(id)
                ? f.spell_configuration_ids.filter((x) => x !== id)
                : [...f.spell_configuration_ids, id],
        }));

    return (
        <div className='space-y-4'>
            <div className='flex flex-wrap items-center justify-between gap-2'>
                <div className='min-w-0 flex-1'>
                    <AdminListToolbar
                        searchPlaceholder={t('admin.privateNetworks.searchPlaceholder')}
                        searchValue={search}
                        onSearchChange={setSearch}
                    />
                </div>
                <Button size='sm' onClick={openCreate}>
                    <Plus className='mr-2 h-4 w-4' />
                    {t('admin.privateNetworks.create')}
                </Button>
            </div>

            {loading && networks.length === 0 ? (
                <TableSkeleton count={4} />
            ) : loadError && networks.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load()} />
            ) : networks.length === 0 ? (
                <ListEmptyState
                    icon={Network}
                    title={t('admin.privateNetworks.emptyTitle')}
                    description={t('admin.privateNetworks.emptyDescription')}
                    action={
                        <Button onClick={openCreate}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.privateNetworks.create')}
                        </Button>
                    }
                    filtered={debouncedSearch !== ''}
                    onClearFilters={() => setSearch('')}
                />
            ) : (
                <ResourceTable>
                    {networks.map((n) => {
                        const badges: ResourceBadge[] = [
                            {
                                label: t(`privateNetworks.policy.${n.policy}`),
                                className: 'bg-muted text-muted-foreground',
                            },
                            {
                                label: t('admin.privateNetworks.memberCount', { count: String(n.member_count ?? 0) }),
                                className: 'bg-muted text-muted-foreground',
                            },
                            n.team_name
                                ? {
                                      label: t('admin.privateNetworks.teamBadge', { name: n.team_name }),
                                      className: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                                  }
                                : n.owner_username
                                  ? {
                                        label: t('admin.privateNetworks.userBadge', { name: n.owner_username }),
                                        className: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                                    }
                                  : {
                                        label: t('admin.privateNetworks.sharedBadge'),
                                        className: 'bg-zinc-500/10 text-zinc-600 border-[var(--fp-surface-border)]',
                                    },
                        ];
                        if (n.user_joinable) {
                            badges.push({
                                label: t('admin.privateNetworks.joinableBadge'),
                                className:
                                    'bg-emerald-500/10 border-emerald-500/25 text-emerald-700 dark:text-emerald-400',
                            });
                        }
                        if ((n.spell_configuration_ids ?? []).length > 0) {
                            badges.push({
                                label: t('admin.privateNetworks.automaticBadge'),
                                className: 'bg-violet-500/10 text-violet-600 border-violet-500/20',
                            });
                        }
                        return (
                            <ResourceCard
                                key={n.id}
                                title={n.name}
                                subtitle={`${n.subnet} · ${n.domain}`}
                                icon={Network}
                                badges={badges}
                                description={
                                    n.description ? (
                                        <p className='text-muted-foreground mt-1 line-clamp-2 text-sm'>
                                            {n.description}
                                        </p>
                                    ) : undefined
                                }
                                actions={
                                    <div className='flex items-center gap-2'>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => void openEdit(n)}
                                            title={t('common.edit')}
                                            aria-label={t('common.edit')}
                                        >
                                            <Pencil className='h-4 w-4' />
                                        </Button>
                                        {confirmDeleteId === n.id ? (
                                            <>
                                                <Button
                                                    size='sm'
                                                    variant='destructive'
                                                    onClick={() => void remove(n.id)}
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
                                                onClick={() => setConfirmDeleteId(n.id)}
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
                <SheetContent className='overflow-y-auto sm:max-w-xl'>
                    <SheetHeader>
                        <SheetTitle>
                            {editing ? t('admin.privateNetworks.editTitle') : t('admin.privateNetworks.createTitle')}
                        </SheetTitle>
                        <SheetDescription>{t('admin.privateNetworks.sheetDescription')}</SheetDescription>
                    </SheetHeader>

                    <div className='mt-6 space-y-5'>
                        <div className='space-y-2'>
                            <Label htmlFor='pn-name'>{t('admin.privateNetworks.form.name')}</Label>
                            <Input
                                id='pn-name'
                                value={form.name}
                                onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='pn-slug'>{t('admin.privateNetworks.form.slug')}</Label>
                            <Input
                                id='pn-slug'
                                value={form.slug}
                                className='font-mono text-sm'
                                placeholder={t('admin.privateNetworks.form.slugPlaceholder')}
                                onChange={(e) => setForm((f) => ({ ...f, slug: e.target.value.toLowerCase() }))}
                            />
                            <p className='text-muted-foreground text-xs'>{t('admin.privateNetworks.form.slugHelp')}</p>
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='pn-description'>{t('admin.privateNetworks.form.description')}</Label>
                            <Textarea
                                id='pn-description'
                                value={form.description}
                                className='min-h-[64px]'
                                onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
                            />
                        </div>
                        <div className='grid gap-4 sm:grid-cols-[1fr_9rem]'>
                            <div className='space-y-2'>
                                <Label htmlFor='pn-subnet'>{t('admin.privateNetworks.form.subnet')}</Label>
                                <Input
                                    id='pn-subnet'
                                    value={form.subnet}
                                    className='font-mono text-sm'
                                    placeholder={t('admin.privateNetworks.form.subnetPlaceholder')}
                                    onChange={(e) => setForm((f) => ({ ...f, subnet: e.target.value }))}
                                />
                            </div>
                            <Select
                                label={t('admin.privateNetworks.form.slicePrefix')}
                                value={String(form.slice_prefix)}
                                onChange={(e) => setForm((f) => ({ ...f, slice_prefix: Number(e.target.value) }))}
                            >
                                {SLICE_PREFIXES.map((p) => (
                                    <option key={p} value={p}>
                                        {`/${p}`}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <p className='text-muted-foreground -mt-3 text-xs'>
                            {t('admin.privateNetworks.form.subnetHelp')}
                        </p>
                        {editing?.capacity && (
                            <p className='text-muted-foreground -mt-3 text-xs'>
                                {t('admin.privateNetworks.capacity', {
                                    nodes: String(editing.capacity.nodes),
                                    perNode: String(editing.capacity.per_node),
                                })}
                            </p>
                        )}

                        <NetworkRulesEditor
                            policy={form.policy}
                            rules={form.rules}
                            onPolicyChange={(policy) => setForm((f) => ({ ...f, policy }))}
                            onRulesChange={(rules) => setForm((f) => ({ ...f, rules }))}
                        />

                        <div className='space-y-2'>
                            <Select
                                label={t('admin.privateNetworks.form.scope')}
                                value={form.scope}
                                onChange={(e) => {
                                    setForm((f) => ({ ...f, scope: e.target.value as Scope, owner: null }));
                                    setOwnerQuery('');
                                }}
                            >
                                <option value='shared'>{t('admin.privateNetworks.form.scopeShared')}</option>
                                <option value='user'>{t('admin.privateNetworks.form.scopeUser')}</option>
                                <option value='team'>{t('admin.privateNetworks.form.scopeTeam')}</option>
                            </Select>
                            {form.scope !== 'shared' && (
                                <div className='space-y-2'>
                                    {form.owner && (
                                        <p className='text-sm'>
                                            {t('admin.privateNetworks.form.ownerSelected', { name: form.owner.label })}
                                        </p>
                                    )}
                                    <Input
                                        value={ownerQuery}
                                        onChange={(e) => setOwnerQuery(e.target.value)}
                                        placeholder={
                                            form.scope === 'team'
                                                ? t('admin.privateNetworks.form.searchTeams')
                                                : t('admin.privateNetworks.form.searchUsers')
                                        }
                                    />
                                    {ownerResults.length > 0 && (
                                        <div className='max-h-40 space-y-1 overflow-y-auto'>
                                            {ownerResults.map((o) => (
                                                <Button
                                                    key={o.uuid}
                                                    size='sm'
                                                    variant='outline'
                                                    className='w-full justify-start'
                                                    onClick={() => {
                                                        setForm((f) => ({ ...f, owner: o }));
                                                        setOwnerQuery('');
                                                        setOwnerResults([]);
                                                    }}
                                                >
                                                    {o.label}
                                                </Button>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>

                        {form.scope === 'shared' && (
                            <div className='flex items-start justify-between gap-4'>
                                <div className='space-y-1 pr-2'>
                                    <Label>{t('admin.privateNetworks.form.userJoinable')}</Label>
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.privateNetworks.form.userJoinableHelp')}
                                    </p>
                                </div>
                                <Switch
                                    className='mt-1 shrink-0'
                                    checked={form.user_joinable}
                                    onCheckedChange={(v) => setForm((f) => ({ ...f, user_joinable: v }))}
                                    aria-label={t('admin.privateNetworks.form.userJoinable')}
                                />
                            </div>
                        )}

                        <PageCard
                            title={t('admin.privateNetworks.form.spellTitle')}
                            description={t('admin.privateNetworks.form.spellHelp')}
                        >
                            <div className='space-y-3'>
                                {spellConfigs.length === 0 ? (
                                    <p className='text-muted-foreground text-sm'>
                                        {t('admin.privateNetworks.form.noSpellConfigurations')}
                                    </p>
                                ) : (
                                    <div className='max-h-40 space-y-2 overflow-y-auto pr-1'>
                                        {spellConfigs.map((c) => (
                                            <label
                                                key={c.id}
                                                className='border-border/60 flex cursor-pointer items-center gap-3 rounded-lg border p-2'
                                            >
                                                <Checkbox
                                                    checked={form.spell_configuration_ids.includes(c.id)}
                                                    onCheckedChange={() => toggleSpell(c.id)}
                                                />
                                                <span className='text-sm'>{c.name}</span>
                                                {!c.enabled && (
                                                    <span className='text-muted-foreground text-xs'>
                                                        {t('common.disabled')}
                                                    </span>
                                                )}
                                            </label>
                                        ))}
                                    </div>
                                )}
                                <div className='space-y-2'>
                                    <Label htmlFor='pn-auto-alias'>{t('admin.privateNetworks.form.autoAlias')}</Label>
                                    <Input
                                        id='pn-auto-alias'
                                        value={form.auto_alias}
                                        className='font-mono text-sm'
                                        placeholder='{spell}-{short}'
                                        onChange={(e) =>
                                            setForm((f) => ({ ...f, auto_alias: e.target.value.toLowerCase() }))
                                        }
                                    />
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.privateNetworks.form.autoAliasHelp', {
                                            short: '{short}',
                                            spell: '{spell}',
                                            name: '{name}',
                                        })}
                                    </p>
                                </div>
                            </div>
                        </PageCard>

                        {editing && (
                            <PageCard
                                title={t('admin.privateNetworks.membersTitle')}
                                description={t('admin.privateNetworks.membersHelp')}
                            >
                                <div className='space-y-3'>
                                    {(editing.members ?? []).length === 0 ? (
                                        <p className='text-muted-foreground text-sm'>
                                            {t('admin.privateNetworks.noMembers')}
                                        </p>
                                    ) : (
                                        <ul className='divide-border/50 divide-y'>
                                            {(editing.members ?? []).map((m) => (
                                                <li
                                                    key={m.server_id}
                                                    className='flex items-start justify-between gap-3 py-2'
                                                >
                                                    <span className='min-w-0'>
                                                        <span className='block text-sm font-medium'>
                                                            {m.server_name}
                                                        </span>
                                                        <span className='text-muted-foreground block font-mono text-xs'>
                                                            {m.ip}
                                                            {m.alias ? ` · ${m.alias}.${editing.domain}` : ''}
                                                        </span>
                                                        <span className='text-muted-foreground block text-xs'>
                                                            {m.node_name}
                                                            {m.automatic
                                                                ? ` · ${t('admin.privateNetworks.automaticMember')}`
                                                                : ''}
                                                            {!m.mesh_ready
                                                                ? ` · ${t('admin.privateNetworks.nodeNotInMeshShort')}`
                                                                : ''}
                                                        </span>
                                                    </span>
                                                    <Button
                                                        size='sm'
                                                        variant='ghost'
                                                        disabled={serverBusy !== null}
                                                        onClick={() => void detachServer(m.server_id)}
                                                        title={t('admin.privateNetworks.detach')}
                                                        aria-label={t('admin.privateNetworks.detach')}
                                                    >
                                                        <Unlink className='h-4 w-4' />
                                                    </Button>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    <div className='grid gap-2 sm:grid-cols-[1fr_9rem]'>
                                        <Input
                                            value={serverQuery}
                                            onChange={(e) => setServerQuery(e.target.value)}
                                            placeholder={t('admin.privateNetworks.searchServers')}
                                        />
                                        <Input
                                            value={serverAlias}
                                            className='font-mono text-sm'
                                            onChange={(e) => setServerAlias(e.target.value.toLowerCase())}
                                            placeholder={t('admin.privateNetworks.aliasPlaceholder')}
                                            aria-label={t('admin.privateNetworks.aliasPlaceholder')}
                                        />
                                    </div>
                                    {serverResults
                                        .filter((s) => !memberIds.has(s.id))
                                        .map((s) => (
                                            <div key={s.id} className='flex items-center justify-between gap-2'>
                                                <span className='text-sm'>{s.name}</span>
                                                <Button
                                                    size='sm'
                                                    variant='outline'
                                                    disabled={serverBusy !== null}
                                                    onClick={() => void attachServer(s.id)}
                                                >
                                                    {t('admin.privateNetworks.attach')}
                                                </Button>
                                            </div>
                                        ))}
                                </div>
                            </PageCard>
                        )}
                    </div>

                    <SheetFooter className='mt-6'>
                        <Button variant='outline' onClick={() => setSheetOpen(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={() => void save()} disabled={saving}>
                            {saving ? t('common.saving') : t('common.save')}
                        </Button>
                    </SheetFooter>
                </SheetContent>
            </Sheet>
        </div>
    );
}
