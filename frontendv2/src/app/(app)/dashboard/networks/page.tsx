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
import { Network, Pencil, Plus, Trash2 } from 'lucide-react';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select-native';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { NetworkRulesEditor } from '@/components/private-networks/NetworkRulesEditor';
import type { NetworkPolicy, NetworkRule } from '@/components/private-networks/types';
import { getApiErrorMessage } from '@/lib/api-errors';
import { useTranslation } from '@/contexts/TranslationContext';

interface MyNetwork {
    uuid: string;
    name: string;
    slug: string;
    domain: string;
    description: string | null;
    subnet: string;
    policy: NetworkPolicy;
    rule_count: number;
    scope: 'personal' | 'team';
    team_name: string | null;
    member_count: number;
}

interface MyNetworkDetail extends MyNetwork {
    rules: NetworkRule[];
    members: { server_uuid_short: string; server_name: string; alias: string | null; ip: string; automatic: boolean }[];
}

interface ManagedTeam {
    uuid: string;
    name: string;
}

const EMPTY_FORM = {
    name: '',
    description: '',
    policy: 'allow' as NetworkPolicy,
    rules: [] as NetworkRule[],
    team_uuid: '',
};

/**
 * Private networks the user owns or manages for a team. Servers join them from their
 * settings page; this page creates, changes and deletes the networks.
 */
export default function MyPrivateNetworksPage() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [networks, setNetworks] = useState<MyNetwork[]>([]);
    const [teams, setTeams] = useState<ManagedTeam[]>([]);
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<MyNetworkDetail | null>(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [confirmDelete, setConfirmDelete] = useState<string | null>(null);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get('/api/user/private-networks');
            setNetworks((data.data?.networks || []) as MyNetwork[]);
            setTeams((data.data?.teams || []) as ManagedTeam[]);
            setLoadError(null);
        } catch (e) {
            setLoadError(getApiErrorMessage(e, t, 'privateNetworks.fetchFailed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        void load();
    }, [load]);

    const openCreate = () => {
        setEditing(null);
        setForm(EMPTY_FORM);
        setOpen(true);
    };

    const openEdit = async (n: MyNetwork) => {
        try {
            const { data } = await axios.get(`/api/user/private-networks/${encodeURIComponent(n.uuid)}`);
            const detail = data.data.network as MyNetworkDetail;
            setEditing(detail);
            setForm({
                name: detail.name,
                description: detail.description || '',
                policy: detail.policy,
                rules: detail.rules ?? [],
                team_uuid: '',
            });
            setOpen(true);
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'privateNetworks.fetchFailed'));
        }
    };

    const save = async () => {
        if (!form.name.trim()) {
            toast.error(t('privateNetworks.nameRequired'));
            return;
        }
        setSaving(true);
        const body: Record<string, unknown> = {
            name: form.name.trim(),
            description: form.description.trim() || null,
            policy: form.policy,
            rules: form.rules,
        };
        try {
            if (editing) {
                await axios.patch(`/api/user/private-networks/${encodeURIComponent(editing.uuid)}`, body);
            } else {
                if (form.team_uuid) body.team_uuid = form.team_uuid;
                await axios.put('/api/user/private-networks', body);
            }
            toast.success(t('privateNetworks.saved'));
            setOpen(false);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'privateNetworks.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const remove = async (uuid: string) => {
        try {
            await axios.delete(`/api/user/private-networks/${encodeURIComponent(uuid)}`);
            toast.success(t('privateNetworks.deleted'));
            setConfirmDelete(null);
            await load();
        } catch (e) {
            toast.error(getApiErrorMessage(e, t, 'privateNetworks.deleteFailed'));
        }
    };

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('privateNetworks.title')}
                description={t('privateNetworks.description')}
                icon={Network}
                actions={
                    <Button size='sm' onClick={openCreate}>
                        <Plus className='mr-2 h-4 w-4' />
                        {t('privateNetworks.create')}
                    </Button>
                }
            />

            {loading && networks.length === 0 ? (
                <TableSkeleton count={3} />
            ) : loadError && networks.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load()} />
            ) : networks.length === 0 ? (
                <EmptyState
                    icon={Network}
                    title={t('privateNetworks.emptyTitle')}
                    description={t('privateNetworks.emptyDescription')}
                    action={
                        <Button onClick={openCreate}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('privateNetworks.create')}
                        </Button>
                    }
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
                                label: t('privateNetworks.memberCount', { count: String(n.member_count) }),
                                className: 'bg-muted text-muted-foreground',
                            },
                        ];
                        if (n.scope === 'team' && n.team_name) {
                            badges.push({
                                label: t('privateNetworks.teamBadge', { name: n.team_name }),
                                className: 'bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
                            });
                        }
                        return (
                            <ResourceCard
                                key={n.uuid}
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
                                        {confirmDelete === n.uuid ? (
                                            <>
                                                <Button
                                                    size='sm'
                                                    variant='destructive'
                                                    onClick={() => void remove(n.uuid)}
                                                >
                                                    {t('common.delete')}
                                                </Button>
                                                <Button
                                                    size='sm'
                                                    variant='outline'
                                                    onClick={() => setConfirmDelete(null)}
                                                >
                                                    {t('common.cancel')}
                                                </Button>
                                            </>
                                        ) : (
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                className='hover:bg-destructive/10 hover:text-destructive'
                                                onClick={() => setConfirmDelete(n.uuid)}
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

            <p className='text-muted-foreground text-xs'>{t('privateNetworks.joinHint')}</p>

            <Sheet open={open} onOpenChange={setOpen}>
                <SheetContent className='overflow-y-auto sm:max-w-lg'>
                    <SheetHeader>
                        <SheetTitle>
                            {editing ? t('privateNetworks.editTitle') : t('privateNetworks.createTitle')}
                        </SheetTitle>
                        <SheetDescription>{t('privateNetworks.sheetDescription')}</SheetDescription>
                    </SheetHeader>
                    <div className='mt-6 space-y-5'>
                        <div className='space-y-2'>
                            <Label htmlFor='my-net-name'>{t('privateNetworks.form.name')}</Label>
                            <Input
                                id='my-net-name'
                                value={form.name}
                                onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='my-net-description'>{t('privateNetworks.form.description')}</Label>
                            <Textarea
                                id='my-net-description'
                                value={form.description}
                                className='min-h-[64px]'
                                onChange={(e) => setForm((f) => ({ ...f, description: e.target.value }))}
                            />
                        </div>
                        {!editing && teams.length > 0 && (
                            <Select
                                label={t('privateNetworks.form.owner')}
                                description={t('privateNetworks.form.ownerHelp')}
                                value={form.team_uuid}
                                onChange={(e) => setForm((f) => ({ ...f, team_uuid: e.target.value }))}
                            >
                                <option value=''>{t('privateNetworks.form.ownerMe')}</option>
                                {teams.map((tm) => (
                                    <option key={tm.uuid} value={tm.uuid}>
                                        {tm.name}
                                    </option>
                                ))}
                            </Select>
                        )}
                        <NetworkRulesEditor
                            policy={form.policy}
                            rules={form.rules}
                            onPolicyChange={(policy) => setForm((f) => ({ ...f, policy }))}
                            onRulesChange={(rules) => setForm((f) => ({ ...f, rules }))}
                        />
                        {editing && (
                            <div className='space-y-2'>
                                <Label>{t('privateNetworks.membersTitle')}</Label>
                                {editing.members.length === 0 ? (
                                    <p className='text-muted-foreground text-sm'>{t('privateNetworks.noMembers')}</p>
                                ) : (
                                    <ul className='divide-border/50 divide-y'>
                                        {editing.members.map((m) => (
                                            <li key={m.server_uuid_short} className='py-2'>
                                                <span className='block text-sm font-medium'>{m.server_name}</span>
                                                <span className='text-muted-foreground block font-mono text-xs'>
                                                    {m.ip}
                                                    {m.alias ? ` · ${m.alias}.${editing.domain}` : ''}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        )}
                    </div>
                    <SheetFooter className='mt-6'>
                        <Button variant='outline' onClick={() => setOpen(false)}>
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
