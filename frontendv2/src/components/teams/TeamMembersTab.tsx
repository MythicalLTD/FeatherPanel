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

import { useMemo, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { Crown, Loader2, Pencil, UserMinus, UserPlus, Users } from 'lucide-react';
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
import { Select } from '@/components/ui/select-native';
import { CheckboxField } from '@/components/ui/checkbox';
import { TeamPermissionPicker } from '@/components/teams/TeamPermissionPicker';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatRelativeTime } from '@/lib/dateUtils';
import { TEAM_PERMISSIONS, teamCan, type TeamDetail, type TeamMember } from '@/lib/teams';

type EditorState = {
    mode: 'invite' | 'edit';
    member: TeamMember | null;
    identifier: string;
    roleId: string;
    useCustom: boolean;
    custom: string[];
};

export function TeamMembersTab({ detail, reload }: { detail: TeamDetail; reload: () => Promise<void> }) {
    const { t } = useTranslation();
    const canInvite = teamCan(detail, TEAM_PERMISSIONS.MEMBERS_INVITE);
    const canManage = teamCan(detail, TEAM_PERMISSIONS.MEMBERS_MANAGE);
    const [editor, setEditor] = useState<EditorState | null>(null);
    const [saving, setSaving] = useState(false);
    const [removeTarget, setRemoveTarget] = useState<TeamMember | null>(null);
    const [removing, setRemoving] = useState(false);
    const base = `/api/user/teams/${detail.team.uuid}`;
    const assignableRoles = useMemo(() => detail.roles.filter((role) => role.can_manage), [detail.roles]);
    const defaultRole = assignableRoles.find((role) => role.is_default) ?? null;

    const openInvite = () =>
        setEditor({
            mode: 'invite',
            member: null,
            identifier: '',
            roleId: defaultRole ? String(defaultRole.id) : '',
            useCustom: false,
            custom: [],
        });

    const openEdit = (member: TeamMember) =>
        setEditor({
            mode: 'edit',
            member,
            identifier: member.user.username,
            roleId: member.role ? String(member.role.id) : '',
            useCustom: (member.custom_permissions ?? []).length > 0,
            custom: member.custom_permissions ?? [],
        });

    const save = async () => {
        if (!editor) return;
        setSaving(true);
        const payload = {
            role_id: editor.roleId ? Number(editor.roleId) : null,
            custom_permissions: editor.useCustom && editor.custom.length > 0 ? editor.custom : null,
        };
        try {
            if (editor.mode === 'invite') {
                await axios.post(`${base}/members`, { identifier: editor.identifier.trim(), ...payload });
                toast.success(t('teams.members.invited', { user: editor.identifier.trim() }));
            } else if (editor.member) {
                await axios.patch(`${base}/members/${editor.member.id}`, payload);
                toast.success(t('teams.members.updated'));
            }
            setEditor(null);
            await reload();
        } catch (error) {
            toast.error(
                getApiErrorMessage(
                    error,
                    t,
                    editor.mode === 'invite' ? 'teams.members.inviteFailed' : 'teams.members.updateFailed',
                ),
            );
        } finally {
            setSaving(false);
        }
    };

    const remove = async () => {
        if (!removeTarget) return;
        setRemoving(true);
        try {
            await axios.delete(`${base}/members/${removeTarget.id}`);
            toast.success(
                removeTarget.status === 'invited' ? t('teams.members.inviteCancelled') : t('teams.members.removed'),
            );
            setRemoveTarget(null);
            await reload();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.members.removeFailed'));
        } finally {
            setRemoving(false);
        }
    };

    const canRemove = (member: TeamMember) =>
        member.can_manage && (canManage || (member.status === 'invited' && canInvite));

    return (
        <div className='space-y-4'>
            <div className='flex flex-wrap items-center justify-between gap-3'>
                <div>
                    <h3 className='text-base font-semibold'>{t('teams.members.title')}</h3>
                    <p className='text-muted-foreground text-sm'>{t('teams.members.description')}</p>
                </div>
                {canInvite && (
                    <Button size='sm' onClick={openInvite} data-testid='team-invite-open'>
                        <UserPlus className='mr-1 h-4 w-4' />
                        {t('teams.members.invite')}
                    </Button>
                )}
            </div>

            <ResourceTable>
                {detail.owner && (
                    <ResourceCard
                        icon={Crown}
                        title={detail.owner.username}
                        badges={[{ label: t('teams.owner'), className: 'bg-primary/10 text-primary' }]}
                        description={t('teams.members.ownerHint')}
                    />
                )}
                {detail.members.map((member) => {
                    const badges: ResourceBadge[] = [
                        {
                            label: member.role ? member.role.name : t('teams.noRole'),
                            className: 'bg-muted text-muted-foreground',
                        },
                    ];
                    if (member.status === 'invited') {
                        badges.push({
                            label: t('teams.members.pending'),
                            className: 'bg-amber-500/10 text-amber-700 dark:text-amber-400',
                        });
                    }
                    if ((member.custom_permissions ?? []).length > 0) {
                        badges.push({
                            label: t('teams.members.customCount', {
                                count: String(member.custom_permissions?.length ?? 0),
                            }),
                            className: 'bg-blue-500/10 text-blue-700 dark:text-blue-400',
                        });
                    }
                    if (member.is_self) {
                        badges.push({ label: t('teams.members.you'), className: 'bg-primary/10 text-primary' });
                    }
                    return (
                        <ResourceCard
                            key={member.id}
                            icon={Users}
                            title={member.user.username}
                            subtitle={member.user.email ?? undefined}
                            badges={badges}
                            description={
                                member.status === 'invited'
                                    ? t('teams.members.invitedBy', {
                                          user: member.invited_by ?? '-',
                                          time: formatRelativeTime(member.created_at),
                                      })
                                    : t('teams.members.joined', { time: formatRelativeTime(member.joined_at) })
                            }
                            actions={
                                <div className='flex items-center gap-1'>
                                    {canManage && member.can_manage && (
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => openEdit(member)}
                                            title={t('teams.members.edit')}
                                            aria-label={t('teams.members.edit')}
                                            data-testid={`team-member-edit-${member.user.username}`}
                                        >
                                            <Pencil className='h-4 w-4' />
                                        </Button>
                                    )}
                                    {canRemove(member) && (
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => setRemoveTarget(member)}
                                            title={t('teams.members.remove')}
                                            aria-label={t('teams.members.remove')}
                                        >
                                            <UserMinus className='h-4 w-4' />
                                        </Button>
                                    )}
                                </div>
                            }
                        />
                    );
                })}
            </ResourceTable>

            <Dialog open={editor !== null} onOpenChange={(open) => !open && !saving && setEditor(null)}>
                <DialogContent className='max-w-2xl'>
                    <DialogHeader>
                        <DialogTitle>
                            {editor?.mode === 'invite'
                                ? t('teams.members.inviteTitle')
                                : t('teams.members.editTitle', { user: editor?.member?.user.username ?? '' })}
                        </DialogTitle>
                        <DialogDescription>{t('teams.members.editorDescription')}</DialogDescription>
                    </DialogHeader>
                    {editor && (
                        <div className='space-y-4 py-2'>
                            {editor.mode === 'invite' && (
                                <Input
                                    label={t('teams.members.identifier')}
                                    value={editor.identifier}
                                    onChange={(e) => setEditor({ ...editor, identifier: e.target.value })}
                                    placeholder={t('teams.members.identifierPlaceholder')}
                                    data-testid='team-invite-identifier'
                                />
                            )}
                            <Select
                                label={t('teams.members.role')}
                                value={editor.roleId}
                                onChange={(e) => setEditor({ ...editor, roleId: e.target.value })}
                                data-testid='team-member-role'
                            >
                                <option value=''>{t('teams.noRole')}</option>
                                {assignableRoles.map((role) => (
                                    <option key={role.id} value={String(role.id)}>
                                        {t('teams.roles.optionLabel', { name: role.name, rank: String(role.priority) })}
                                    </option>
                                ))}
                            </Select>
                            <CheckboxField
                                checked={editor.useCustom}
                                onCheckedChange={(checked) => setEditor({ ...editor, useCustom: checked })}
                                label={t('teams.members.useCustom')}
                            />
                            {editor.useCustom && (
                                <TeamPermissionPicker
                                    groups={detail.permission_groups}
                                    selected={editor.custom}
                                    grantable={Array.from(
                                        new Set([
                                            ...detail.me.permissions,
                                            ...(editor.member?.custom_permissions ?? []),
                                        ]),
                                    )}
                                    onChange={(custom) => setEditor({ ...editor, custom })}
                                />
                            )}
                        </div>
                    )}
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setEditor(null)} disabled={saving}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            onClick={() => void save()}
                            disabled={saving || (editor?.mode === 'invite' && !editor.identifier.trim())}
                            data-testid='team-member-save'
                        >
                            {saving && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {editor?.mode === 'invite' ? t('teams.members.sendInvite') : t('common.save')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={removeTarget !== null}
                onOpenChange={(open) => !open && setRemoveTarget(null)}
                title={
                    removeTarget?.status === 'invited'
                        ? t('teams.members.cancelInviteTitle')
                        : t('teams.members.removeTitle')
                }
                description={t('teams.members.removeDescription', { user: removeTarget?.user.username ?? '' })}
                confirmLabel={t('teams.members.remove')}
                cancelLabel={t('common.cancel')}
                onConfirm={remove}
                loading={removing}
            />
        </div>
    );
}
