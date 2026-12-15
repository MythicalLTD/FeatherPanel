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

import { BlockedState } from '@/components/featherui/BlockedState';
import { PageLoading } from '@/components/featherui/PageLoading';
import { SubuserInviteManager } from '@/components/server/SubuserInviteManager';
import { SubuserPresetPicker } from '@/components/server/SubuserPresetPicker';
import { WEBSPACE_SUBUSER_PRESETS } from '@/lib/subuser-presets';
import { useCallback, useEffect, useState } from 'react';
import { useParams } from 'next/navigation';
import axios from 'axios';
import { toast } from 'sonner';
import { Plus, Trash2, Users, Mail, RefreshCw, Shield } from 'lucide-react';
import { ListPagination } from '@/components/featherui/ListPagination';
import { useClientPagination } from '@/hooks/useClientPagination';
import { WebSpacePageHeader as PageHeader } from '@/components/webspace/WebSpacePageHeader';
import { WebSpacePageTips } from '@/components/webspace/WebSpacePageTips';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Dialog, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { useWebSpacePermissions } from '@/hooks/useWebSpacePermissions';
import { WebSpaceSubuserPermissions } from '@/lib/webspace-permissions';
import { useTranslation } from '@/contexts/TranslationContext';
import { WebSpacePageWidgets } from '@/components/webspace/WebSpacePageWidgets';
import { getApiErrorMessage } from '@/lib/api-errors';
import { Sensitive } from '@/components/common/Sensitive';

interface SubuserRow {
    id: number;
    email?: string;
    username?: string;
    permissions?: string[];
}

export default function WebSpaceUsersPage() {
    const params = useParams();
    const uuidShort = String(params.uuidShort || '');
    const { t } = useTranslation();
    const { hasPermission, loading: permissionsLoading } = useWebSpacePermissions(uuidShort);
    const canUpdate = !permissionsLoading && hasPermission(WebSpaceSubuserPermissions['user.update']);
    const canCreate = !permissionsLoading && hasPermission(WebSpaceSubuserPermissions['user.create']);
    const canDelete = !permissionsLoading && hasPermission(WebSpaceSubuserPermissions['user.delete']);
    const canRead = !permissionsLoading && hasPermission(WebSpaceSubuserPermissions['user.read']);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [subusers, setSubusers] = useState<SubuserRow[]>([]);
    const [email, setEmail] = useState('');
    const [busy, setBusy] = useState(false);
    const [allPermissions, setAllPermissions] = useState<string[]>([]);
    const [selectedPermissions, setSelectedPermissions] = useState<string[]>([]);
    const [editUser, setEditUser] = useState<SubuserRow | null>(null);
    const [editPermissions, setEditPermissions] = useState<string[]>([]);
    const [isAddOpen, setIsAddOpen] = useState(false);

    const load = useCallback(async () => {
        if (!canRead) {
            setLoading(false);
            return;
        }
        try {
            const { data } = await axios.get(`/api/user/webspaces/${uuidShort}/users`);
            setLoadError(null);
            setSubusers((data.data?.subusers || []) as SubuserRow[]);
            const perms = (data.data?.permissions || []) as string[];
            setAllPermissions(perms);
            setSelectedPermissions((prev) =>
                prev.length
                    ? prev
                    : ['file.read', 'file.read-content'].filter((p) => perms.includes(p) || perms.length === 0),
            );
        } catch (err) {
            setLoadError(getApiErrorMessage(err, t, 'webSpaces.users.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, t, canRead]);

    useEffect(() => {
        if (permissionsLoading) return;
        void load();
    }, [load, permissionsLoading]);

    const addUser = async () => {
        if (!email.includes('@')) {
            toast.error(t('webSpaces.users.invalidEmail'));
            return;
        }
        setBusy(true);
        try {
            await axios.post(`/api/user/webspaces/${uuidShort}/users`, {
                email: email.trim(),
                permissions: selectedPermissions.length ? selectedPermissions : ['file.read'],
            });
            toast.success(t('webSpaces.users.added'));
            setEmail('');
            setIsAddOpen(false);
            await load();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'webSpaces.users.addFailed'));
        } finally {
            setBusy(false);
        }
    };

    const removeUser = async (id: number) => {
        if (!confirm(t('webSpaces.users.removeConfirm'))) return;
        try {
            await axios.delete(`/api/user/webspaces/${uuidShort}/users/${id}`);
            toast.success(t('webSpaces.users.removed'));
            await load();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'webSpaces.users.deleteFailed'));
        }
    };

    const togglePermission = (perm: string) => {
        setSelectedPermissions((prev) => (prev.includes(perm) ? prev.filter((p) => p !== perm) : [...prev, perm]));
    };

    const openEdit = (su: SubuserRow) => {
        setEditUser(su);
        setEditPermissions([...(su.permissions || [])]);
    };

    const saveEdit = async () => {
        if (!editUser) return;
        setBusy(true);
        try {
            await axios.put(`/api/user/webspaces/${uuidShort}/users/${editUser.id}`, {
                permissions: editPermissions,
            });
            toast.success(t('webSpaces.users.permissionsUpdated'));
            setEditUser(null);
            await load();
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'webSpaces.users.updateFailed'));
        } finally {
            setBusy(false);
        }
    };

    const toggleEditPermission = (perm: string) => {
        setEditPermissions((prev) => (prev.includes(perm) ? prev.filter((p) => p !== perm) : [...prev, perm]));
    };

    const pageSubusers = useClientPagination(subusers);
    if (loading || permissionsLoading) {
        return <PageLoading />;
    }

    if (!canRead) {
        return <BlockedState title={t('common.accessDenied')} description={t('common.noPermission')} />;
    }

    return (
        <WebSpacePageWidgets pageId='webspace-users'>
            <div className='space-y-8 pb-12'>
                <PageHeader
                    title={t('webSpaces.users.title')}
                    description={t('webSpaces.users.description')}
                    actions={
                        <div className='flex w-full items-center gap-2 sm:w-auto sm:gap-3'>
                            {canCreate && <SubuserInviteManager uuidShort={uuidShort} kind='webspace' />}
                            {canCreate && subusers.length > 0 && (
                                <Button onClick={() => setIsAddOpen(true)}>
                                    <Plus className='mr-2 h-4 w-4' />
                                    {t('webSpaces.users.add')}
                                </Button>
                            )}
                            <Button variant='glass' onClick={() => void load()} aria-label={t('common.refresh')}>
                                <RefreshCw className='h-4 w-4 sm:mr-2' />
                                <span className='hidden sm:inline'>{t('common.refresh')}</span>
                            </Button>
                        </div>
                    }
                />
                <WebSpacePageTips page='users' />

                {loadError && subusers.length === 0 ? (
                    <ErrorState message={loadError} onRetry={() => void load()} />
                ) : subusers.length === 0 ? (
                    <EmptyState
                        title={t('webSpaces.users.empty')}
                        description={t('webSpaces.users.description')}
                        icon={Users}
                        action={
                            canCreate ? (
                                <Button size='default' onClick={() => setIsAddOpen(true)}>
                                    <Plus className='mr-2 h-4 w-4' />
                                    {t('webSpaces.users.add')}
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <>
                        <div className='fp-surface divide-border/60 divide-y overflow-hidden rounded-lg border'>
                            {pageSubusers.paged.map((su) => {
                                const name = su.username || su.email || '';
                                const perms = su.permissions || [];
                                return (
                                    <div
                                        key={su.id}
                                        className='flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 sm:flex-nowrap'
                                    >
                                        <span className='bg-muted text-foreground flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-sm font-semibold uppercase'>
                                            {name.charAt(0) || '?'}
                                        </span>
                                        <div className='min-w-0 flex-1'>
                                            <p className='truncate text-sm font-medium'>{name}</p>
                                            {su.username && su.email && (
                                                <p className='text-muted-foreground truncate text-xs'>
                                                    <Sensitive>{su.email}</Sensitive>
                                                </p>
                                            )}
                                        </div>
                                        <span className='text-muted-foreground hidden shrink-0 text-xs md:block'>
                                            {t('webSpaces.users.permissionCount', { count: String(perms.length) })}
                                        </span>
                                        <div className='ml-auto flex shrink-0 items-center gap-1'>
                                            {canUpdate && (
                                                <Button variant='outline' size='sm' onClick={() => openEdit(su)}>
                                                    <Shield className='mr-1.5 h-3.5 w-3.5' />
                                                    {t('webSpaces.users.editPermissions')}
                                                </Button>
                                            )}
                                            {canDelete && (
                                                <Button
                                                    aria-label={t('common.delete')}
                                                    title={t('common.delete')}
                                                    variant='ghost'
                                                    size='icon'
                                                    onClick={() => void removeUser(su.id)}
                                                    className='hover:bg-destructive/10 hover:text-destructive h-8 w-8'
                                                >
                                                    <Trash2 className='h-4 w-4' />
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                        <ListPagination
                            page={pageSubusers.page}
                            totalPages={pageSubusers.totalPages}
                            totalItems={pageSubusers.totalItems}
                            pageSize={pageSubusers.pageSize}
                            onPageChange={pageSubusers.setPage}
                        />
                    </>
                )}

                <Dialog
                    open={isAddOpen}
                    onOpenChange={(open) => {
                        if (!open) setIsAddOpen(false);
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{t('webSpaces.users.add')}</DialogTitle>
                    </DialogHeader>
                    <div className='space-y-4 py-4'>
                        <div className='relative'>
                            <Mail className='text-muted-foreground absolute top-1/2 left-3 z-10 h-4 w-4 -translate-y-1/2' />
                            <Input
                                variant='surface'
                                className='pl-9'
                                placeholder={t('webSpaces.users.emailPlaceholder')}
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                onKeyDown={(e) => e.key === 'Enter' && void addUser()}
                            />
                        </div>
                        {allPermissions.length > 0 && (
                            <SubuserPresetPicker
                                available={allPermissions}
                                onApply={setSelectedPermissions}
                                presets={WEBSPACE_SUBUSER_PRESETS}
                                i18nPrefix='webSpaces.users.presets'
                            />
                        )}
                        {allPermissions.length > 0 && (
                            <div className='flex max-h-60 flex-wrap gap-2 overflow-y-auto'>
                                {allPermissions.map((perm) => (
                                    <label
                                        key={perm}
                                        className='border-border flex items-center gap-1.5 rounded-lg border px-2 py-1 text-xs'
                                    >
                                        <input
                                            type='checkbox'
                                            checked={selectedPermissions.includes(perm)}
                                            onChange={() => togglePermission(perm)}
                                        />
                                        {perm}
                                    </label>
                                ))}
                            </div>
                        )}
                    </div>
                    <DialogFooter>
                        <Button variant='outline' onClick={() => setIsAddOpen(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button loading={busy} disabled={!email} onClick={() => void addUser()}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('webSpaces.users.add')}
                        </Button>
                    </DialogFooter>
                </Dialog>

                <Dialog open={!!editUser} onOpenChange={(open) => !open && setEditUser(null)}>
                    <DialogHeader>
                        <DialogTitle>{t('webSpaces.users.editPermissions')}</DialogTitle>
                    </DialogHeader>
                    {editUser && (
                        <div className='space-y-3 px-1'>
                            <p className='text-sm'>
                                {editUser.email ? <Sensitive>{editUser.email}</Sensitive> : editUser.username}
                            </p>
                            <SubuserPresetPicker
                                available={allPermissions}
                                onApply={setEditPermissions}
                                presets={WEBSPACE_SUBUSER_PRESETS}
                                i18nPrefix='webSpaces.users.presets'
                            />
                            <div className='flex max-h-60 flex-wrap gap-2 overflow-y-auto'>
                                {allPermissions.map((perm) => (
                                    <label
                                        key={perm}
                                        className='border-border flex items-center gap-1.5 rounded-lg border px-2 py-1 text-xs'
                                    >
                                        <input
                                            type='checkbox'
                                            checked={editPermissions.includes(perm)}
                                            onChange={() => toggleEditPermission(perm)}
                                        />
                                        {perm}
                                    </label>
                                ))}
                            </div>
                            <DialogFooter>
                                <Button variant='outline' onClick={() => setEditUser(null)}>
                                    {t('common.cancel')}
                                </Button>
                                <Button loading={busy} onClick={() => void saveEdit()}>
                                    {t('common.save')}
                                </Button>
                            </DialogFooter>
                        </div>
                    )}
                </Dialog>
            </div>
        </WebSpacePageWidgets>
    );
}
