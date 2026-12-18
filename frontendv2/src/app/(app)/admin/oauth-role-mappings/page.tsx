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
import { GitBranch, Loader2, Pencil, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { Switch } from '@/components/ui/switch';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { getApiErrorMessage } from '@/lib/api-errors';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSession } from '@/contexts/SessionContext';
import Permissions from '@/lib/permissions';

interface RoleMapping {
    id: number;
    provider: string;
    claim_key: string;
    claim_value: string;
    role_id: number;
    priority: number;
    sync_on_login: boolean;
    enabled: boolean;
    manageable: boolean;
    role: { id: number; name: string; display_name: string; color: string } | null;
}

interface ProviderOption {
    value: string;
    label: string;
}

interface RoleOption {
    id: number;
    name: string;
    display_name: string;
    color: string;
    assignable: boolean;
}

interface MappingForm {
    provider: string;
    claim_key: string;
    claim_value: string;
    role_id: number;
    priority: string;
    sync_on_login: boolean;
    enabled: boolean;
}

const EMPTY_FORM: MappingForm = {
    provider: '*',
    claim_key: 'groups',
    claim_value: '',
    role_id: 0,
    priority: '0',
    sync_on_login: false,
    enabled: true,
};

export default function OAuthRoleMappingsPage() {
    const { t } = useTranslation();
    const { hasPermission } = useSession();
    const canEdit = hasPermission(Permissions.ADMIN_SETTINGS_EDIT);

    const [mappings, setMappings] = useState<RoleMapping[]>([]);
    const [providers, setProviders] = useState<ProviderOption[]>([]);
    const [roles, setRoles] = useState<RoleOption[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [editingId, setEditingId] = useState<number | 'new' | null>(null);
    const [form, setForm] = useState<MappingForm>(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [toDelete, setToDelete] = useState<RoleMapping | null>(null);
    const [deleting, setDeleting] = useState(false);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            setLoadError(null);
            const { data } = await axios.get('/api/admin/oauth-role-mappings');
            setMappings(data?.data?.mappings ?? []);
            setProviders(data?.data?.providers ?? []);
            setRoles(data?.data?.roles ?? []);
        } catch (error) {
            setLoadError(getApiErrorMessage(error, t, 'admin.oauthRoleMappings.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        void load();
    }, [load]);

    const providerLabel = useCallback(
        (value: string) => {
            if (value === '*') return t('admin.oauthRoleMappings.anyProvider');
            return providers.find((provider) => provider.value === value)?.label ?? value;
        },
        [providers, t],
    );

    const providerOptions = useMemo(
        () => providers.map((provider) => ({ id: provider.value, name: providerLabel(provider.value) })),
        [providers, providerLabel],
    );

    const roleOptions = useMemo(
        () =>
            roles
                .filter((role) => role.assignable || role.id === form.role_id)
                .map((role) => ({ id: role.id, name: role.display_name || role.name })),
        [roles, form.role_id],
    );

    const openCreate = () => {
        const firstRole = roles.find((role) => role.assignable);
        setForm({ ...EMPTY_FORM, role_id: firstRole?.id ?? 0 });
        setEditingId('new');
    };

    const openEdit = (mapping: RoleMapping) => {
        setForm({
            provider: mapping.provider,
            claim_key: mapping.claim_key,
            claim_value: mapping.claim_value,
            role_id: mapping.role_id,
            priority: String(mapping.priority),
            sync_on_login: mapping.sync_on_login,
            enabled: mapping.enabled,
        });
        setEditingId(mapping.id);
    };

    const save = async () => {
        if (editingId === null) return;
        const payload = {
            provider: form.provider,
            claim_key: form.claim_key.trim(),
            claim_value: form.claim_value.trim(),
            role_id: form.role_id,
            priority: Number.parseInt(form.priority, 10) || 0,
            sync_on_login: form.sync_on_login,
            enabled: form.enabled,
        };
        setSaving(true);
        try {
            if (editingId === 'new') {
                await axios.post('/api/admin/oauth-role-mappings', payload);
                toast.success(t('admin.oauthRoleMappings.created'));
            } else {
                await axios.patch(`/api/admin/oauth-role-mappings/${editingId}`, payload);
                toast.success(t('admin.oauthRoleMappings.updated'));
            }
            setEditingId(null);
            void load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.oauthRoleMappings.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const toggleEnabled = async (mapping: RoleMapping, enabled: boolean) => {
        try {
            await axios.patch(`/api/admin/oauth-role-mappings/${mapping.id}`, { enabled });
            setMappings((prev) => prev.map((item) => (item.id === mapping.id ? { ...item, enabled } : item)));
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.oauthRoleMappings.saveFailed'));
        }
    };

    const remove = async () => {
        if (!toDelete) return;
        setDeleting(true);
        try {
            await axios.delete(`/api/admin/oauth-role-mappings/${toDelete.id}`);
            toast.success(t('admin.oauthRoleMappings.deleted'));
            setToDelete(null);
            void load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.oauthRoleMappings.deleteFailed'));
        } finally {
            setDeleting(false);
        }
    };

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('admin.oauthRoleMappings.title')}
                description={t('admin.oauthRoleMappings.description')}
                icon={GitBranch}
                actions={
                    <div className='flex items-center gap-2'>
                        <Button variant='outline' size='icon' onClick={() => void load()} title={t('common.refresh')}>
                            <RefreshCw className='h-4 w-4' />
                        </Button>
                        {canEdit && (
                            <Button onClick={openCreate} data-testid='oauth-mapping-create'>
                                <Plus className='mr-2 h-4 w-4' />
                                {t('admin.oauthRoleMappings.create')}
                            </Button>
                        )}
                    </div>
                }
            />

            <div className='fp-surface text-muted-foreground space-y-1 rounded-lg border p-4 text-sm'>
                <p>{t('admin.oauthRoleMappings.howItWorks')}</p>
                <p>{t('admin.oauthRoleMappings.howSync')}</p>
            </div>

            {loading ? (
                <TableSkeleton count={4} />
            ) : loadError && mappings.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load()} />
            ) : mappings.length === 0 ? (
                <EmptyState
                    icon={GitBranch}
                    title={t('admin.oauthRoleMappings.emptyTitle')}
                    description={t('admin.oauthRoleMappings.emptyDescription')}
                />
            ) : (
                <ResourceTable>
                    {mappings.map((mapping) => {
                        const badges: ResourceBadge[] = [
                            { label: providerLabel(mapping.provider) },
                            {
                                label: t('admin.oauthRoleMappings.priorityBadge', {
                                    priority: String(mapping.priority),
                                }),
                                className: 'bg-muted text-muted-foreground',
                            },
                        ];
                        if (mapping.sync_on_login) {
                            badges.push({
                                label: t('admin.oauthRoleMappings.syncBadge'),
                                className: 'bg-sky-500/10 text-sky-700 dark:text-sky-400',
                            });
                        }
                        if (!mapping.enabled) {
                            badges.push({
                                label: t('admin.oauthRoleMappings.disabledBadge'),
                                className: 'bg-destructive/15 text-destructive',
                            });
                        }
                        const roleName = mapping.role?.display_name || mapping.role?.name || String(mapping.role_id);
                        const editable = canEdit && mapping.manageable;
                        return (
                            <ResourceCard
                                key={mapping.id}
                                icon={GitBranch}
                                title={t('admin.oauthRoleMappings.ruleTitle', {
                                    claim: mapping.claim_key,
                                    value:
                                        mapping.claim_value === '*'
                                            ? t('admin.oauthRoleMappings.anyValue')
                                            : mapping.claim_value,
                                })}
                                subtitle={t('admin.oauthRoleMappings.ruleRole', { role: roleName })}
                                badges={badges}
                                actions={
                                    editable ? (
                                        <div className='flex items-center gap-2' data-testid='oauth-mapping-row'>
                                            <Switch
                                                checked={mapping.enabled}
                                                onCheckedChange={(checked) => void toggleEnabled(mapping, checked)}
                                                aria-label={t('admin.oauthRoleMappings.enabled')}
                                            />
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                onClick={() => openEdit(mapping)}
                                                title={t('common.edit')}
                                                data-testid='oauth-mapping-edit'
                                            >
                                                <Pencil className='h-4 w-4' />
                                            </Button>
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                className='hover:bg-destructive/10 hover:text-destructive'
                                                onClick={() => setToDelete(mapping)}
                                                title={t('common.delete')}
                                                aria-label={t('common.delete')}
                                                data-testid='oauth-mapping-delete'
                                            >
                                                <Trash2 className='h-4 w-4' />
                                            </Button>
                                        </div>
                                    ) : (
                                        <span className='text-muted-foreground text-xs' data-testid='oauth-mapping-row'>
                                            {t('admin.oauthRoleMappings.locked')}
                                        </span>
                                    )
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            <Dialog open={editingId !== null} onClose={() => !saving && setEditingId(null)} className='max-w-xl'>
                <form
                    className='space-y-5 p-2'
                    data-fp-save-shortcut
                    data-testid='oauth-mapping-form'
                    onSubmit={(e) => {
                        e.preventDefault();
                        void save();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>
                            {editingId === 'new'
                                ? t('admin.oauthRoleMappings.createTitle')
                                : t('admin.oauthRoleMappings.editTitle')}
                        </DialogTitle>
                        <DialogDescription>{t('admin.oauthRoleMappings.formDescription')}</DialogDescription>
                    </DialogHeader>
                    <div className='space-y-4'>
                        <HeadlessSelect
                            label={t('admin.oauthRoleMappings.provider')}
                            value={form.provider}
                            onChange={(value) => setForm((prev) => ({ ...prev, provider: String(value) }))}
                            options={providerOptions}
                            placeholder={t('admin.oauthRoleMappings.provider')}
                        />
                        <Input
                            label={t('admin.oauthRoleMappings.claimKey')}
                            description={t('admin.oauthRoleMappings.claimKeyHelp')}
                            value={form.claim_key}
                            onChange={(e) => setForm((prev) => ({ ...prev, claim_key: e.target.value }))}
                            maxLength={191}
                            data-testid='oauth-mapping-claim-key'
                        />
                        <Input
                            label={t('admin.oauthRoleMappings.claimValue')}
                            description={t('admin.oauthRoleMappings.claimValueHelp')}
                            value={form.claim_value}
                            onChange={(e) => setForm((prev) => ({ ...prev, claim_value: e.target.value }))}
                            maxLength={255}
                            data-testid='oauth-mapping-claim-value'
                        />
                        <HeadlessSelect
                            label={t('admin.oauthRoleMappings.role')}
                            value={form.role_id}
                            onChange={(value) => setForm((prev) => ({ ...prev, role_id: Number(value) }))}
                            options={roleOptions}
                            placeholder={t('admin.oauthRoleMappings.pickRole')}
                        />
                        <Input
                            type='number'
                            label={t('admin.oauthRoleMappings.priority')}
                            description={t('admin.oauthRoleMappings.priorityHelp')}
                            value={form.priority}
                            onChange={(e) => setForm((prev) => ({ ...prev, priority: e.target.value }))}
                            data-testid='oauth-mapping-priority'
                        />
                        <div className='border-border/60 flex items-start justify-between gap-4 rounded-lg border p-3'>
                            <div>
                                <p className='text-sm font-medium'>{t('admin.oauthRoleMappings.syncOnLogin')}</p>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.oauthRoleMappings.syncOnLoginHelp')}
                                </p>
                            </div>
                            <Switch
                                checked={form.sync_on_login}
                                onCheckedChange={(checked) => setForm((prev) => ({ ...prev, sync_on_login: checked }))}
                                aria-label={t('admin.oauthRoleMappings.syncOnLogin')}
                            />
                        </div>
                        <div className='border-border/60 flex items-start justify-between gap-4 rounded-lg border p-3'>
                            <div>
                                <p className='text-sm font-medium'>{t('admin.oauthRoleMappings.enabled')}</p>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.oauthRoleMappings.enabledHelp')}
                                </p>
                            </div>
                            <Switch
                                checked={form.enabled}
                                onCheckedChange={(checked) => setForm((prev) => ({ ...prev, enabled: checked }))}
                                aria-label={t('admin.oauthRoleMappings.enabled')}
                            />
                        </div>
                    </div>
                    <DialogFooter className='gap-2'>
                        <Button type='button' variant='ghost' onClick={() => setEditingId(null)} disabled={saving}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            type='submit'
                            disabled={saving || form.claim_value.trim() === '' || form.role_id <= 0}
                            data-testid='oauth-mapping-save'
                        >
                            {saving && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('common.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </Dialog>

            <Dialog open={toDelete !== null} onClose={() => !deleting && setToDelete(null)} className='max-w-md'>
                <div className='space-y-5 p-2'>
                    <DialogHeader>
                        <DialogTitle>{t('admin.oauthRoleMappings.deleteTitle')}</DialogTitle>
                        <DialogDescription>
                            {toDelete
                                ? t('admin.oauthRoleMappings.deleteConfirm', {
                                      claim: toDelete.claim_key,
                                      value: toDelete.claim_value,
                                  })
                                : ''}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setToDelete(null)} disabled={deleting}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            variant='destructive'
                            onClick={() => void remove()}
                            disabled={deleting}
                            data-testid='oauth-mapping-delete-confirm'
                        >
                            {deleting && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('common.delete')}
                        </Button>
                    </DialogFooter>
                </div>
            </Dialog>
        </div>
    );
}
