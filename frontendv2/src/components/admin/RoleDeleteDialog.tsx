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

import { useEffect, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { AlertTriangle, Loader2, ShieldCheck, Users } from 'lucide-react';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Select } from '@/components/ui/select-native';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import type { RoleDeleteCheck } from '@/lib/role-utils';

interface RoleDeleteDialogProps {
    roleId: number | null;
    roleName: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onDeleted: () => void;
}

/**
 * Delete a role (shipped roles included) behind the backend anti-lockout safeguards:
 * shows why a role is protected, and lets the admin pick the role its users move to.
 */
export function RoleDeleteDialog({ roleId, roleName, open, onOpenChange, onDeleted }: RoleDeleteDialogProps) {
    const { t } = useTranslation();
    const [check, setCheck] = useState<RoleDeleteCheck | null>(null);
    const [loadingCheck, setLoadingCheck] = useState(false);
    const [reassignTo, setReassignTo] = useState('');
    const [deleting, setDeleting] = useState(false);
    const [checkFailed, setCheckFailed] = useState(false);

    useEffect(() => {
        if (!open || roleId === null) {
            return;
        }
        const controller = new AbortController();
        setCheck(null);
        setCheckFailed(false);
        setReassignTo('');
        setLoadingCheck(true);
        axios
            .get(`/api/admin/roles/${roleId}/delete-check`, { signal: controller.signal })
            .then(({ data }) => {
                const result = data.data as RoleDeleteCheck;
                setCheck(result);
                if (result.reassign_targets.length === 1) {
                    setReassignTo(String(result.reassign_targets[0].id));
                }
            })
            .catch((error: unknown) => {
                if (!axios.isCancel(error)) {
                    setCheckFailed(true);
                    toast.error(getApiErrorMessage(error, t, 'admin.roles.delete.check_failed'));
                }
            })
            .finally(() => {
                if (!controller.signal.aborted) {
                    setLoadingCheck(false);
                }
            });

        return () => controller.abort();
    }, [open, roleId, t]);

    const needsTarget = Boolean(check?.requires_reassign);
    const blocked = !check || !check.can_delete;
    const confirmDisabled = loadingCheck || blocked || (needsTarget && reassignTo === '');

    const handleConfirm = async () => {
        if (roleId === null || confirmDisabled) {
            return;
        }
        setDeleting(true);
        try {
            await axios.delete(`/api/admin/roles/${roleId}`, {
                params: needsTarget ? { reassign_role_id: Number(reassignTo) } : undefined,
            });
            toast.success(t('admin.roles.messages.deleted'));
            onOpenChange(false);
            onDeleted();
        } catch (error: unknown) {
            console.error('Error deleting role:', error);
            toast.error(getApiErrorMessage(error, t, 'admin.roles.messages.delete_failed'));
        } finally {
            setDeleting(false);
        }
    };

    return (
        <ConfirmDialog
            open={open}
            onOpenChange={onOpenChange}
            title={t('admin.roles.delete.title', { role: roleName })}
            description={t('admin.roles.delete.description')}
            confirmLabel={t('admin.roles.delete.confirm')}
            cancelLabel={t('common.cancel')}
            onConfirm={handleConfirm}
            loading={deleting}
            disabled={confirmDisabled}
        >
            <div className='space-y-3 text-sm' data-testid='role-delete-dialog'>
                {checkFailed ? (
                    <div className='text-destructive flex items-center gap-2'>
                        <AlertTriangle className='h-4 w-4' />
                        {t('admin.roles.delete.check_failed')}
                    </div>
                ) : loadingCheck || !check ? (
                    <div className='text-muted-foreground flex items-center gap-2'>
                        <Loader2 className='h-4 w-4 animate-spin motion-reduce:animate-none' />
                        {t('admin.roles.delete.checking')}
                    </div>
                ) : (
                    <>
                        {check.blockers.length > 0 ? (
                            <div
                                className='border-destructive/30 bg-destructive/5 space-y-2 rounded-lg border p-3'
                                data-testid='role-delete-blockers'
                            >
                                <div className='text-destructive flex items-center gap-2 font-medium'>
                                    <AlertTriangle className='h-4 w-4' />
                                    {t('admin.roles.delete.protected')}
                                </div>
                                <ul className='text-muted-foreground list-disc space-y-1 pl-5'>
                                    {check.blockers.map((blocker) => {
                                        const key = `admin.roles.delete.blockers.${blocker.code}`;
                                        const label = t(key);
                                        return (
                                            <li key={blocker.code} data-code={blocker.code}>
                                                {label !== key ? label : blocker.message}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        ) : (
                            <div className='text-muted-foreground flex items-center gap-2'>
                                <ShieldCheck className='h-4 w-4' />
                                {t('admin.roles.delete.safe')}
                            </div>
                        )}

                        {check.user_count > 0 ? (
                            <div className='space-y-2'>
                                <div className='text-muted-foreground flex items-center gap-2'>
                                    <Users className='h-4 w-4' />
                                    {t('admin.roles.delete.users_assigned', { count: String(check.user_count) })}
                                </div>
                                {!blocked && check.reassign_targets.length > 0 ? (
                                    <Select
                                        label={t('admin.roles.delete.reassign_label')}
                                        value={reassignTo}
                                        onChange={(event) => setReassignTo(event.target.value)}
                                        disabled={blocked || deleting}
                                        data-testid='role-delete-reassign'
                                    >
                                        <option value=''>{t('admin.roles.delete.reassign_placeholder')}</option>
                                        {check.reassign_targets.map((target) => (
                                            <option key={target.id} value={String(target.id)}>
                                                {target.display_name}
                                            </option>
                                        ))}
                                    </Select>
                                ) : null}
                            </div>
                        ) : null}
                    </>
                )}
            </div>
        </ConfirmDialog>
    );
}
