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

import { useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { Loader2, Pencil, Plus, ShieldCheck, Trash2 } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CheckboxField } from '@/components/ui/checkbox';
import { TeamPermissionPicker } from '@/components/teams/TeamPermissionPicker';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { TEAM_PERMISSIONS, teamCan, type TeamDetail, type TeamRole } from '@/lib/teams';

type RoleEditor = {
    role: TeamRole | null;
    name: string;
    priority: string;
    isDefault: boolean;
    permissions: string[];
};

export function TeamRolesTab({ detail, reload }: { detail: TeamDetail; reload: () => Promise<void> }) {
    const { t } = useTranslation();
    const canManage = teamCan(detail, TEAM_PERMISSIONS.ROLES_MANAGE);
    const [editor, setEditor] = useState<RoleEditor | null>(null);
    const [saving, setSaving] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState<TeamRole | null>(null);
    const [deleting, setDeleting] = useState(false);
    const base = `/api/user/teams/${detail.team.uuid}/roles`;
    const myRank = detail.me.is_owner ? null : (detail.me.rank ?? 0);
    const priorityNumber = editor ? Number(editor.priority) : NaN;
    const priorityValid =
        editor !== null &&
        /^\d+$/.test(editor.priority) &&
        priorityNumber <= 1000000 &&
        (myRank === null || priorityNumber < myRank);

    const openCreate = () =>
        setEditor({
            role: null,
            name: '',
            priority: myRank === null ? '10' : String(Math.max(0, myRank - 1)),
            isDefault: false,
            permissions: [],
        });

    const openEdit = (role: TeamRole) =>
        setEditor({
            role,
            name: role.name,
            priority: String(role.priority),
            isDefault: role.is_default,
            permissions: role.permissions,
        });

    const save = async () => {
        if (!editor || !priorityValid) return;
        setSaving(true);
        const payload = {
            name: editor.name.trim(),
            priority: priorityNumber,
            permissions: editor.permissions,
            is_default: editor.isDefault,
        };
        try {
            if (editor.role) {
                await axios.patch(`${base}/${editor.role.id}`, payload);
                toast.success(t('teams.roles.updated'));
            } else {
                await axios.post(base, payload);
                toast.success(t('teams.roles.created'));
            }
            setEditor(null);
            await reload();
        } catch (error) {
            toast.error(
                getApiErrorMessage(error, t, editor.role ? 'teams.roles.updateFailed' : 'teams.roles.createFailed'),
            );
        } finally {
            setSaving(false);
        }
    };

    const remove = async () => {
        if (!deleteTarget) return;
        setDeleting(true);
        try {
            await axios.delete(`${base}/${deleteTarget.id}`);
            toast.success(t('teams.roles.deleted'));
            setDeleteTarget(null);
            await reload();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.roles.deleteFailed'));
        } finally {
            setDeleting(false);
        }
    };

    return (
        <div className='space-y-4'>
            <div className='flex flex-wrap items-center justify-between gap-3'>
                <div>
                    <h3 className='text-base font-semibold'>{t('teams.roles.title')}</h3>
                    <p className='text-muted-foreground text-sm'>{t('teams.roles.description')}</p>
                </div>
                {canManage && (
                    <Button size='sm' onClick={openCreate} data-testid='team-role-create-open'>
                        <Plus className='mr-1 h-4 w-4' />
                        {t('teams.roles.create')}
                    </Button>
                )}
            </div>

            <ResourceTable>
                {detail.roles.map((role) => {
                    const badges: ResourceBadge[] = [
                        {
                            label: t('teams.roles.rank', { rank: String(role.priority) }),
                            className: 'bg-muted text-muted-foreground',
                        },
                    ];
                    if (role.is_default) {
                        badges.push({ label: t('teams.roles.default'), className: 'bg-primary/10 text-primary' });
                    }
                    return (
                        <ResourceCard
                            key={role.id}
                            icon={ShieldCheck}
                            title={role.name}
                            subtitle={t('teams.roles.summary', {
                                permissions: String(role.permissions.length),
                                members: String(role.member_count),
                            })}
                            badges={badges}
                            actions={
                                canManage && role.can_manage ? (
                                    <div className='flex items-center gap-1'>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => openEdit(role)}
                                            title={t('common.edit')}
                                            aria-label={t('common.edit')}
                                        >
                                            <Pencil className='h-4 w-4' />
                                        </Button>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => setDeleteTarget(role)}
                                            title={t('common.delete')}
                                            aria-label={t('common.delete')}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                        </Button>
                                    </div>
                                ) : (
                                    <span className='text-muted-foreground text-xs'>{t('teams.roles.locked')}</span>
                                )
                            }
                        />
                    );
                })}
            </ResourceTable>

            <Dialog open={editor !== null} onOpenChange={(open) => !open && !saving && setEditor(null)}>
                <DialogContent className='max-w-2xl'>
                    <DialogHeader>
                        <DialogTitle>
                            {editor?.role ? t('teams.roles.editTitle') : t('teams.roles.createTitle')}
                        </DialogTitle>
                        <DialogDescription>
                            {myRank === null
                                ? t('teams.roles.rankHintOwner')
                                : t('teams.roles.rankHint', { rank: String(myRank) })}
                        </DialogDescription>
                    </DialogHeader>
                    {editor && (
                        <div className='space-y-4 py-2'>
                            <div className='grid gap-4 sm:grid-cols-[1fr_160px]'>
                                <Input
                                    label={t('teams.roles.name')}
                                    value={editor.name}
                                    maxLength={64}
                                    onChange={(e) => setEditor({ ...editor, name: e.target.value })}
                                    placeholder={t('teams.roles.namePlaceholder')}
                                    data-testid='team-role-name'
                                />
                                <Input
                                    label={t('teams.roles.rankLabel')}
                                    type='number'
                                    min={0}
                                    value={editor.priority}
                                    onChange={(e) => setEditor({ ...editor, priority: e.target.value })}
                                    error={
                                        editor.priority !== '' && !priorityValid
                                            ? t('teams.roles.rankInvalid')
                                            : undefined
                                    }
                                    data-testid='team-role-rank'
                                />
                            </div>
                            <CheckboxField
                                checked={editor.isDefault}
                                onCheckedChange={(checked) => setEditor({ ...editor, isDefault: checked })}
                                label={t('teams.roles.makeDefault')}
                            />
                            <TeamPermissionPicker
                                groups={detail.permission_groups}
                                selected={editor.permissions}
                                grantable={Array.from(
                                    new Set([...detail.me.permissions, ...(editor.role?.permissions ?? [])]),
                                )}
                                onChange={(permissions) => setEditor({ ...editor, permissions })}
                            />
                        </div>
                    )}
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setEditor(null)} disabled={saving}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            onClick={() => void save()}
                            disabled={saving || !editor?.name.trim() || !priorityValid}
                            data-testid='team-role-save'
                        >
                            {saving && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('common.save')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={deleteTarget !== null}
                onOpenChange={(open) => !open && setDeleteTarget(null)}
                title={t('teams.roles.deleteTitle')}
                description={t('teams.roles.deleteDescription', { name: deleteTarget?.name ?? '' })}
                confirmLabel={t('common.delete')}
                cancelLabel={t('common.cancel')}
                onConfirm={remove}
                loading={deleting}
            />
        </div>
    );
}
