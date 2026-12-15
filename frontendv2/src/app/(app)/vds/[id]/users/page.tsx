/*
This file is part of FeatherPanel.

Copyright (C) 2025 MythicalSystems Studio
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
import * as React from 'react';
import { useParams, useRouter } from 'next/navigation';
import axios, { isAxiosError } from 'axios';
import { useTranslation } from '@/contexts/TranslationContext';
import { useVmInstance } from '@/contexts/VmInstanceContext';
import { VdsPageHeader } from '@/components/vds/VdsPageHeader';
import { VdsPageLoading } from '@/components/vds/VdsPageLoading';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { Users, Plus, RefreshCw, Trash2, User, Loader2, AlertTriangle, Shield, CheckCircle2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Dialog, DialogHeader, DialogTitle, DialogDescription } from '@/components/ui/dialog';
import { toast } from 'sonner';
import { cn } from '@/lib/utils';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { WidgetRenderer } from '@/components/server/WidgetRenderer';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';

const VM_PERMISSIONS = [
    'power',
    'console',
    'backup',
    'snapshot',
    'reinstall',
    'settings',
    'iso.upload',
    'firewall',
    'schedules',
    'activity.read',
];

interface VmSubuser {
    id: number;
    user_id: number;
    vm_instance_id: number;
    permissions: string[];
    username?: string | null;
    email?: string | null;
}

export default function VdsSubusersPage() {
    const { id } = useParams() as { id: string };
    const router = useRouter();
    const { t } = useTranslation();
    const { instance, loading: instanceLoading } = useVmInstance();
    const { fetchWidgets, getWidgets } = usePluginWidgets('vds-users');

    const [subusers, setSubusers] = React.useState<VmSubuser[]>([]);
    const [loading, setLoading] = React.useState(true);

    const [isAddOpen, setIsAddOpen] = React.useState(false);
    const [addEmail, setAddEmail] = React.useState('');
    const [addPermissions, setAddPermissions] = React.useState<string[]>(['power', 'console']);
    const [addLoading, setAddLoading] = React.useState(false);

    const [isDeleteOpen, setIsDeleteOpen] = React.useState(false);
    const [selectedSubuser, setSelectedSubuser] = React.useState<VmSubuser | null>(null);
    const [deleting, setDeleting] = React.useState(false);

    const [isPermOpen, setIsPermOpen] = React.useState(false);
    const [permSubuser, setPermSubuser] = React.useState<VmSubuser | null>(null);
    const [editPerms, setEditPerms] = React.useState<string[]>([]);
    const [savingPerms, setSavingPerms] = React.useState(false);

    const [loadError, setLoadError] = React.useState<string | null>(null);

    const fetchSubusers = React.useCallback(async () => {
        if (!id) return;
        setLoading(true);
        try {
            const { data } = await axios.get<{ success: boolean; data: { subusers: VmSubuser[] } }>(
                `/api/user/vm-instances/${id}/subusers`,
            );
            setLoadError(null);
            if (data.success) {
                setSubusers(data.data.subusers || []);
            }
        } catch (error) {
            if (isAxiosError(error) && error.response?.status === 403) {
                toast.error(getApiErrorMessage(error, t, 'vds.subusers.owner_only'));
                router.push(`/vds/${id}`);
                return;
            }
            setLoadError(getApiErrorMessage(error, t, 'vds.subusers.fetch_failed'));
        } finally {
            setLoading(false);
        }
    }, [id, router, t]);

    React.useEffect(() => {
        if (!instanceLoading) {
            if (!instance?.is_owner) {
                toast.error(t('vds.subusers.owner_only'));
                router.push(`/vds/${id}`);
                return;
            }
            fetchSubusers();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [instanceLoading]);

    React.useEffect(() => {
        fetchWidgets();
    }, [fetchWidgets]);

    const toggleAddPerm = (perm: string) => {
        setAddPermissions((prev) => (prev.includes(perm) ? prev.filter((p) => p !== perm) : [...prev, perm]));
    };

    const handleAdd = async () => {
        if (!addEmail || !addEmail.includes('@')) {
            toast.error(t('validation.email'));
            return;
        }
        if (addPermissions.length === 0) {
            toast.error(t('vds.subusers.select_permission'));
            return;
        }
        setAddLoading(true);
        try {
            const { data } = await axios.post(`/api/user/vm-instances/${id}/subusers`, {
                email: addEmail,
                permissions: addPermissions,
            });
            if (data.success) {
                toast.success(t('vds.subusers.added'));
                setIsAddOpen(false);
                setAddEmail('');
                setAddPermissions(['power', 'console']);
                fetchSubusers();
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'vds.subusers.add_failed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'vds.subusers.add_failed'));
        } finally {
            setAddLoading(false);
        }
    };

    const handleDelete = async () => {
        if (!selectedSubuser) return;
        setDeleting(true);
        try {
            const { data } = await axios.delete(`/api/user/vm-instances/${id}/subusers/${selectedSubuser.id}`);
            if (data.success) {
                toast.success(t('vds.subusers.removed'));
                setIsDeleteOpen(false);
                fetchSubusers();
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'vds.subusers.remove_failed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'vds.subusers.remove_failed'));
        } finally {
            setDeleting(false);
        }
    };

    const openPermissions = (sub: VmSubuser) => {
        setPermSubuser(sub);
        setEditPerms(sub.permissions || []);
        setIsPermOpen(true);
    };

    const toggleEditPerm = (perm: string) => {
        setEditPerms((prev) => (prev.includes(perm) ? prev.filter((p) => p !== perm) : [...prev, perm]));
    };

    const savePermissions = async () => {
        if (!permSubuser) return;
        setSavingPerms(true);
        try {
            // The VDS backend doesn't have a PATCH for subuser permissions yet, so we delete & re-add
            await axios.delete(`/api/user/vm-instances/${id}/subusers/${permSubuser.id}`);
            const { data } = await axios.post(`/api/user/vm-instances/${id}/subusers`, {
                user_id: permSubuser.user_id,
                permissions: editPerms,
            });
            if (data.success) {
                toast.success(t('vds.subusers.permissions_updated'));
                setIsPermOpen(false);
                fetchSubusers();
            } else {
                toast.error(getApiErrorMessageFromPayload(data, t, 'vds.subusers.permissions_update_failed'));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'vds.subusers.permissions_update_failed'));
        } finally {
            setSavingPerms(false);
        }
    };

    if (instanceLoading || loading) {
        return <VdsPageLoading label={t('ui.vds.users.loadingSubusers')} />;
    }

    if (!instance) {
        return (
            <div className='flex flex-col items-center justify-center py-24 text-center'>
                <AlertTriangle className='text-destructive mb-4 h-12 w-12' />
                <h2 className='text-xl font-semibold'>{t('vds.console.not_found_title')}</h2>
            </div>
        );
    }

    if (!instance.is_owner) {
        return (
            <BlockedState
                title={t('common.accessDenied')}
                description={t('vds.subusers.owner_only')}
                actionLabel={t('common.goBack')}
                onAction={() => router.push(`/vds/${id}`)}
            />
        );
    }

    return (
        <div className='space-y-8 pb-12'>
            <WidgetRenderer widgets={getWidgets('vds-users', 'top-of-page')} />

            <VdsPageHeader
                title={t('navigation.items.users') || t('vds.subusers.title')}
                description={
                    <div className='flex flex-wrap items-center gap-x-3 gap-y-2'>
                        <span>{t('vds.subusers.description')}</span>
                        {subusers.length > 0 && (
                            <span className='bg-primary/5 text-muted-foreground border-primary/20 inline-flex h-6 items-center rounded-md border px-2 text-xs font-medium whitespace-nowrap'>
                                {t('vds.subusers.count', { count: String(subusers.length) })}
                            </span>
                        )}
                    </div>
                }
                actions={
                    <div className='flex w-full items-center gap-2 sm:w-auto sm:gap-3'>
                        {subusers.length > 0 && (
                            <Button
                                size='default'
                                onClick={() => setIsAddOpen(true)}
                                className='order-1 flex-1 sm:order-2 sm:flex-none'
                            >
                                <Plus className='mr-2 h-4 w-4' />
                                {t('vds.subusers.add')}
                            </Button>
                        )}
                        <Button
                            variant='glass'
                            size='default'
                            onClick={fetchSubusers}
                            disabled={loading}
                            className='order-2 sm:order-1'
                            aria-label={t('common.refresh')}
                        >
                            <RefreshCw className={cn('h-4 w-4 sm:mr-2', loading && 'animate-spin')} />
                            <span className='hidden sm:inline'>{t('common.refresh')}</span>
                        </Button>
                    </div>
                }
            />

            {loadError && subusers.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => fetchSubusers()} />
            ) : subusers.length === 0 ? (
                <EmptyState
                    title={t('vds.subusers.no_subusers')}
                    description={t('ui.vds.users.addASubuserToGrantThem')}
                    icon={Users}
                    action={
                        <Button size='default' onClick={() => setIsAddOpen(true)}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('ui.vds.users.addSubuser')}
                        </Button>
                    }
                />
            ) : (
                <div className='fp-surface divide-border/60 divide-y overflow-hidden rounded-lg border'>
                    {subusers.map((sub) => {
                        const name = sub.username || `User #${sub.user_id}`;
                        const perms = sub.permissions || [];
                        return (
                            <div
                                key={sub.id}
                                className='flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 sm:flex-nowrap'
                            >
                                <span className='bg-muted text-foreground flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-sm font-semibold uppercase'>
                                    {name.charAt(0)}
                                </span>
                                <div className='min-w-0 flex-1'>
                                    <p className='truncate text-sm font-medium'>{name}</p>
                                    {sub.email && <p className='text-muted-foreground truncate text-xs'>{sub.email}</p>}
                                </div>
                                <div className='hidden min-w-0 flex-1 flex-wrap items-center gap-1 md:flex'>
                                    {perms.slice(0, 3).map((p) => (
                                        <span
                                            key={p}
                                            className='bg-muted text-muted-foreground rounded-md px-1.5 py-0.5 font-mono text-[11px]'
                                        >
                                            {p}
                                        </span>
                                    ))}
                                    {perms.length > 3 && (
                                        <span className='text-muted-foreground text-xs'>+{perms.length - 3}</span>
                                    )}
                                </div>
                                <div className='ml-auto flex shrink-0 items-center gap-1'>
                                    <Button variant='outline' size='sm' onClick={() => openPermissions(sub)}>
                                        <Shield className='mr-1.5 h-3.5 w-3.5' />
                                        {t('ui.vds.users.permissions')}
                                    </Button>
                                    <Button
                                        aria-label={t('common.delete')}
                                        title={t('common.delete')}
                                        variant='ghost'
                                        size='icon'
                                        onClick={() => {
                                            setSelectedSubuser(sub);
                                            setIsDeleteOpen(true);
                                        }}
                                        className='hover:bg-destructive/10 hover:text-destructive h-8 w-8'
                                    >
                                        <Trash2 className='h-4 w-4' />
                                    </Button>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {/* Add subuser modal */}
            <Dialog
                open={isAddOpen}
                onClose={() => setIsAddOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsAddOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('vds.subusers.add')}</DialogTitle>
                    <DialogDescription>{t('ui.vds.users.enterTheEmailAddressOfThe')}</DialogDescription>
                </DialogHeader>
                <div className='space-y-6 py-4'>
                    <div className='space-y-2'>
                        <label className='text-muted-foreground text-sm font-semibold'>
                            {t('ui.vds.users.emailAddress')}
                        </label>
                        <div className='relative'>
                            <User className='text-muted-foreground absolute top-1/2 left-3 z-10 h-4 w-4 -translate-y-1/2' />
                            <Input
                                value={addEmail}
                                onChange={(e) => setAddEmail(e.target.value)}
                                onKeyDown={(e) => e.key === 'Enter' && handleAdd()}
                                type='email'
                                placeholder={t('vds.subusers.email_placeholder')}
                                className='pl-9'
                            />
                        </div>
                    </div>
                    <div className='space-y-3'>
                        <label className='text-muted-foreground text-sm font-semibold'>
                            {t('ui.vds.users.permissions')}
                        </label>
                        <div className='space-y-2'>
                            {VM_PERMISSIONS.map((permKey) => (
                                <label
                                    key={permKey}
                                    className={cn(
                                        'flex cursor-pointer items-start gap-4 rounded-lg border p-4 transition-all',
                                        addPermissions.includes(permKey)
                                            ? 'bg-primary/5 border-primary/20'
                                            : 'bg-card/30 border-border/10 hover:border-border/30',
                                    )}
                                >
                                    <div className='relative mt-1 shrink-0'>
                                        <input
                                            type='checkbox'
                                            checked={addPermissions.includes(permKey)}
                                            onChange={() => toggleAddPerm(permKey)}
                                            className='peer sr-only'
                                        />
                                        <div
                                            className={cn(
                                                'flex h-6 w-6 items-center justify-center rounded-lg border-2 transition-all',
                                                addPermissions.includes(permKey)
                                                    ? 'bg-primary border-primary'
                                                    : 'border-border/20 hover:border-primary/40',
                                            )}
                                        >
                                            {addPermissions.includes(permKey) && (
                                                <CheckCircle2 className='h-4 w-4 text-white' />
                                            )}
                                        </div>
                                    </div>
                                    <div>
                                        <div className='text-sm font-semibold'>
                                            {t(`vds.subusers.permissions.${permKey}.label`) || permKey}
                                        </div>
                                        <div className='text-muted-foreground mt-0.5 text-xs'>
                                            {t(`vds.subusers.permissions.${permKey}.description`)}
                                        </div>
                                    </div>
                                </label>
                            ))}
                        </div>
                    </div>
                </div>
                <div className='border-border/5 flex justify-end gap-3 border-t pt-4'>
                    <Button
                        variant='outline'
                        size='default'
                        onClick={() => setIsAddOpen(false)}
                        disabled={addLoading}
                        className='rounded-lg'
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button size='default' onClick={handleAdd} disabled={addLoading || !addEmail}>
                        {addLoading ? (
                            <Loader2 className='mr-2 h-5 w-5 animate-spin' />
                        ) : (
                            <Plus className='mr-2 h-4 w-4' />
                        )}
                        {t('ui.vds.users.add')}
                    </Button>
                </div>
            </Dialog>

            {/* Delete confirm modal */}
            <Dialog
                open={isDeleteOpen}
                onClose={() => setIsDeleteOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsDeleteOpen(false);
                    }
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('vds.subusers.remove')}</DialogTitle>
                    <DialogDescription>{`Are you sure you want to remove ${selectedSubuser?.username || `user #${selectedSubuser?.user_id}`} from this VDS instance?`}</DialogDescription>
                </DialogHeader>
                <div className='border-border/5 flex justify-end gap-3 border-t pt-6'>
                    <Button
                        variant='outline'
                        size='default'
                        onClick={() => setIsDeleteOpen(false)}
                        disabled={deleting}
                        className='rounded-lg'
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button variant='destructive' size='default' onClick={handleDelete} disabled={deleting}>
                        {deleting ? (
                            <Loader2 className='mr-2 h-5 w-5 animate-spin' />
                        ) : (
                            <Trash2 className='mr-2 h-4 w-4' />
                        )}
                        {t('common.delete')}
                    </Button>
                </div>
            </Dialog>

            {/* Edit permissions modal */}
            <Dialog
                open={isPermOpen}
                onClose={() => setIsPermOpen(false)}
                onOpenChange={(open) => {
                    if (!open) {
                        setIsPermOpen(false);
                    }
                }}
                className='max-w-lg'
            >
                <DialogHeader>
                    <DialogTitle>{t('vds.subusers.edit_permissions')}</DialogTitle>
                    <DialogDescription>{`Manage permissions for ${permSubuser?.username || `user #${permSubuser?.user_id}`}`}</DialogDescription>
                </DialogHeader>
                <div className='space-y-4 py-4'>
                    {VM_PERMISSIONS.map((permKey) => (
                        <label
                            key={permKey}
                            className={cn(
                                'flex cursor-pointer items-start gap-4 rounded-lg border p-4 transition-all',
                                editPerms.includes(permKey)
                                    ? 'bg-primary/5 border-primary/20'
                                    : 'bg-card/30 border-border/10 hover:border-border/30',
                            )}
                        >
                            <div className='relative mt-1 shrink-0'>
                                <input
                                    type='checkbox'
                                    checked={editPerms.includes(permKey)}
                                    onChange={() => toggleEditPerm(permKey)}
                                    className='peer sr-only'
                                />
                                <div
                                    className={cn(
                                        'flex h-6 w-6 items-center justify-center rounded-lg border-2 transition-all',
                                        editPerms.includes(permKey)
                                            ? 'bg-primary border-primary'
                                            : 'border-border/20 hover:border-primary/40',
                                    )}
                                >
                                    {editPerms.includes(permKey) && <CheckCircle2 className='h-4 w-4 text-white' />}
                                </div>
                            </div>
                            <div>
                                <div className='text-sm font-semibold'>
                                    {t(`vds.subusers.permissions.${permKey}.label`) || permKey}
                                </div>
                                <div className='text-muted-foreground mt-0.5 text-xs'>
                                    {t(`vds.subusers.permissions.${permKey}.description`)}
                                </div>
                            </div>
                        </label>
                    ))}
                    <div className='text-primary/80 bg-primary/5 border-primary/10 flex items-center gap-3 rounded-lg border px-5 py-4 text-xs font-medium'>
                        <Shield className='h-4 w-4' />
                        {editPerms.length} permission{editPerms.length !== 1 ? 's' : ''} selected
                    </div>
                </div>
                <div className='border-border/5 flex justify-end gap-3 border-t pt-6'>
                    <Button
                        variant='outline'
                        size='default'
                        onClick={() => setIsPermOpen(false)}
                        disabled={savingPerms}
                        className='rounded-lg'
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button size='default' onClick={savePermissions} disabled={savingPerms}>
                        {savingPerms ? (
                            <Loader2 className='mr-2 h-5 w-5 animate-spin' />
                        ) : (
                            <RefreshCw className='mr-2 h-4 w-4' />
                        )}
                        {t('common.saveChanges')}
                    </Button>
                </div>
            </Dialog>

            <WidgetRenderer widgets={getWidgets('vds-users', 'bottom-of-page')} />
        </div>
    );
}
