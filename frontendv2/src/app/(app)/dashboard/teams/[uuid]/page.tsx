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
import { useParams, useRouter } from 'next/navigation';
import {
    ArrowLeft,
    Crown,
    History,
    LayoutDashboard,
    Loader2,
    LogOut,
    Pencil,
    Server,
    ShieldCheck,
    Trash2,
    UserCog,
    Users,
} from 'lucide-react';
import { PageHeader } from '@/components/featherui/PageHeader';
import { PageLoading } from '@/components/featherui/PageLoading';
import { EmptyState } from '@/components/featherui/EmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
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
import { TeamServersTab } from '@/components/teams/TeamServersTab';
import { TeamResourcesSection } from '@/components/teams/TeamResourcesSection';
import { isModuleEnabled } from '@/lib/modules';
import { TeamMembersTab } from '@/components/teams/TeamMembersTab';
import { TeamRolesTab } from '@/components/teams/TeamRolesTab';
import { TeamActivityTab } from '@/components/teams/TeamActivityTab';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import { getApiErrorMessage } from '@/lib/api-errors';
import { TEAM_PERMISSIONS, teamCan, type TeamDetail } from '@/lib/teams';

function StatTile({ icon: Icon, label, value }: { icon: typeof Users; label: string; value: string }) {
    return (
        <div className='fp-surface flex items-center gap-3 rounded-lg border p-4'>
            <div className='fp-icon-tile flex h-9 w-9 shrink-0 items-center justify-center rounded-lg'>
                <Icon className='h-4 w-4' />
            </div>
            <div className='min-w-0'>
                <p className='text-muted-foreground text-xs'>{label}</p>
                <p className='truncate text-sm font-semibold'>{value}</p>
            </div>
        </div>
    );
}

export default function TeamDetailPage() {
    const { t } = useTranslation();
    const router = useRouter();
    const { settings } = useSettings();
    const teamsEnabled = isEnabledUnlessExplicitlyFalse(settings?.teams_enabled);

    // Teams can be switched off by an admin: go back to the dashboard.
    useEffect(() => {
        if (settings && !teamsEnabled) router.replace('/dashboard');
    }, [settings, teamsEnabled, router]);
    const params = useParams<{ uuid: string }>();
    const uuid = String(params?.uuid ?? '');
    const [detail, setDetail] = useState<TeamDetail | null>(null);
    const [loading, setLoading] = useState(true);
    const [notFound, setNotFound] = useState(false);
    const [tab, setTab] = useState('overview');
    const [editOpen, setEditOpen] = useState(false);
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [saving, setSaving] = useState(false);
    const [transferOpen, setTransferOpen] = useState(false);
    const [transferTo, setTransferTo] = useState('');
    const [confirm, setConfirm] = useState<'delete' | 'leave' | null>(null);
    const [busy, setBusy] = useState(false);
    const [loadError, setLoadError] = useState<string | null>(null);

    const reload = useCallback(async () => {
        try {
            const { data } = await axios.get(`/api/user/teams/${uuid}`);
            setDetail(data?.data ?? null);
            setNotFound(false);
            setLoadError(null);
        } catch (error) {
            if (axios.isAxiosError(error) && error.response?.status === 404) {
                setNotFound(true);
            } else {
                setLoadError(getApiErrorMessage(error, t, 'teams.loadFailed'));
            }
        } finally {
            setLoading(false);
        }
    }, [uuid, t]);

    useEffect(() => {
        void reload();
    }, [reload]);

    if (loading) {
        return <PageLoading />;
    }

    if (!detail && !notFound && loadError) {
        return (
            <ErrorState
                message={loadError}
                onRetry={() => {
                    setLoading(true);
                    void reload();
                }}
            />
        );
    }

    if (notFound || !detail) {
        return (
            <EmptyState
                icon={Users}
                title={t('teams.notFoundTitle')}
                description={t('teams.notFoundDescription')}
                action={
                    <Button variant='outline' onClick={() => router.push('/dashboard/teams')}>
                        <ArrowLeft className='mr-2 h-4 w-4' />
                        {t('teams.backToTeams')}
                    </Button>
                }
            />
        );
    }

    const canEdit = teamCan(detail, TEAM_PERMISSIONS.SETTINGS_UPDATE);
    const canActivity = teamCan(detail, TEAM_PERMISSIONS.ACTIVITY_READ);
    const activeMembers = detail.members.filter((member) => member.status === 'active');

    const openEdit = () => {
        setName(detail.team.name);
        setDescription(detail.team.description ?? '');
        setEditOpen(true);
    };

    const saveEdit = async () => {
        setSaving(true);
        try {
            await axios.patch(`/api/user/teams/${uuid}`, {
                name: name.trim(),
                description: description.trim() || null,
            });
            toast.success(t('teams.updated'));
            setEditOpen(false);
            await reload();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.updateFailed'));
        } finally {
            setSaving(false);
        }
    };

    const transfer = async () => {
        if (!transferTo) return;
        setBusy(true);
        try {
            await axios.post(`/api/user/teams/${uuid}/transfer`, { user_uuid: transferTo });
            toast.success(t('teams.transferSuccess'));
            setTransferOpen(false);
            await reload();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.transferFailed'));
        } finally {
            setBusy(false);
        }
    };

    const runConfirm = async () => {
        if (!confirm) return;
        setBusy(true);
        try {
            if (confirm === 'delete') {
                await axios.delete(`/api/user/teams/${uuid}`);
                toast.success(t('teams.deleteSuccess'));
            } else {
                await axios.post(`/api/user/teams/${uuid}/leave`);
                toast.success(t('teams.leaveSuccess'));
            }
            router.push('/dashboard/teams');
        } catch (error) {
            toast.error(
                getApiErrorMessage(error, t, confirm === 'delete' ? 'teams.deleteFailed' : 'teams.leaveFailed'),
            );
        } finally {
            setBusy(false);
            setConfirm(null);
        }
    };

    return (
        <div className='space-y-6'>
            <PageHeader
                title={detail.team.name}
                description={detail.team.description ?? t('teams.noDescription')}
                icon={detail.me.is_owner ? Crown : Users}
                actions={
                    <>
                        <Button variant='outline' size='sm' onClick={() => router.push('/dashboard/teams')}>
                            <ArrowLeft className='mr-1 h-4 w-4' />
                            {t('teams.backToTeams')}
                        </Button>
                        {canEdit && (
                            <Button variant='outline' size='sm' onClick={openEdit} data-testid='team-edit-open'>
                                <Pencil className='mr-1 h-4 w-4' />
                                {t('common.edit')}
                            </Button>
                        )}
                        {detail.me.is_owner ? (
                            <>
                                <Button
                                    variant='outline'
                                    size='sm'
                                    onClick={() => {
                                        setTransferTo('');
                                        setTransferOpen(true);
                                    }}
                                    disabled={activeMembers.length === 0}
                                >
                                    <UserCog className='mr-1 h-4 w-4' />
                                    {t('teams.transfer')}
                                </Button>
                                <Button variant='destructive' size='sm' onClick={() => setConfirm('delete')}>
                                    <Trash2 className='mr-1 h-4 w-4' />
                                    {t('common.delete')}
                                </Button>
                            </>
                        ) : (
                            <Button variant='destructive' size='sm' onClick={() => setConfirm('leave')}>
                                <LogOut className='mr-1 h-4 w-4' />
                                {t('teams.leave')}
                            </Button>
                        )}
                    </>
                }
            />

            <Tabs value={tab} onValueChange={setTab} className='space-y-4'>
                <TabsList className='h-auto flex-wrap [&>button]:h-8'>
                    <TabsTrigger value='overview' data-testid='team-tab-overview'>
                        <LayoutDashboard className='mr-1.5 h-4 w-4' />
                        {t('teams.tabs.overview')}
                    </TabsTrigger>
                    <TabsTrigger value='members' data-testid='team-tab-members'>
                        <Users className='mr-1.5 h-4 w-4' />
                        {t('teams.tabs.members')}
                    </TabsTrigger>
                    <TabsTrigger value='roles' data-testid='team-tab-roles'>
                        <ShieldCheck className='mr-1.5 h-4 w-4' />
                        {t('teams.tabs.roles')}
                    </TabsTrigger>
                    {canActivity && (
                        <TabsTrigger value='activity' data-testid='team-tab-activity'>
                            <History className='mr-1.5 h-4 w-4' />
                            {t('teams.tabs.activity')}
                        </TabsTrigger>
                    )}
                </TabsList>

                <TabsContent value='overview' className='space-y-6'>
                    <div className='grid gap-3 sm:grid-cols-2 lg:grid-cols-4'>
                        <StatTile
                            icon={Crown}
                            label={t('teams.overview.owner')}
                            value={detail.owner?.username ?? '-'}
                        />
                        <StatTile
                            icon={ShieldCheck}
                            label={t('teams.overview.yourRole')}
                            value={detail.me.is_owner ? t('teams.owner') : (detail.me.role?.name ?? t('teams.noRole'))}
                        />
                        <StatTile
                            icon={Users}
                            label={t('teams.overview.members')}
                            value={String(activeMembers.length + 1)}
                        />
                        <StatTile
                            icon={Server}
                            label={t('teams.overview.shared')}
                            value={[
                                t('teams.serverCount', { count: String(detail.servers.length) }),
                                ...((detail.vds?.length ?? 0) > 0
                                    ? [t('teams.vdsCount', { count: String(detail.vds?.length ?? 0) })]
                                    : []),
                                ...((detail.webspaces?.length ?? 0) > 0
                                    ? [t('teams.webspaceCount', { count: String(detail.webspaces?.length ?? 0) })]
                                    : []),
                            ].join(' · ')}
                        />
                    </div>
                    <TeamServersTab detail={detail} reload={reload} />
                    {isModuleEnabled(settings, 'vds') && (
                        <TeamResourcesSection kind='vds' detail={detail} reload={reload} />
                    )}
                    {isModuleEnabled(settings, 'web') && (
                        <TeamResourcesSection kind='webspaces' detail={detail} reload={reload} />
                    )}
                </TabsContent>
                <TabsContent value='members'>
                    <TeamMembersTab detail={detail} reload={reload} />
                </TabsContent>
                <TabsContent value='roles'>
                    <TeamRolesTab detail={detail} reload={reload} />
                </TabsContent>
                {canActivity && (
                    <TabsContent value='activity'>
                        <TeamActivityTab
                            teamUuid={detail.team.uuid}
                            people={[
                                ...(detail.owner ? [detail.owner] : []),
                                ...activeMembers.map((member) => member.user),
                            ]}
                        />
                    </TabsContent>
                )}
            </Tabs>

            <Dialog open={editOpen} onOpenChange={(open) => !saving && setEditOpen(open)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('teams.editTitle')}</DialogTitle>
                        <DialogDescription>{t('teams.editDescription')}</DialogDescription>
                    </DialogHeader>
                    <div className='space-y-4 py-2'>
                        <Input
                            label={t('teams.fields.name')}
                            value={name}
                            maxLength={64}
                            onChange={(e) => setName(e.target.value)}
                        />
                        <Textarea
                            label={t('teams.fields.description')}
                            value={description}
                            maxLength={500}
                            onChange={(e) => setDescription(e.target.value)}
                        />
                    </div>
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setEditOpen(false)} disabled={saving}>
                            {t('common.cancel')}
                        </Button>
                        <Button onClick={() => void saveEdit()} disabled={!name.trim() || saving}>
                            {saving && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('common.save')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={transferOpen} onOpenChange={(open) => !busy && setTransferOpen(open)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('teams.transferTitle')}</DialogTitle>
                        <DialogDescription>{t('teams.transferDescription')}</DialogDescription>
                    </DialogHeader>
                    <div className='py-2'>
                        <Select
                            label={t('teams.transferTo')}
                            value={transferTo}
                            onChange={(e) => setTransferTo(e.target.value)}
                        >
                            <option value=''>{t('teams.transferChoose')}</option>
                            {activeMembers.map((member) => (
                                <option key={member.id} value={member.user.uuid}>
                                    {member.user.username}
                                </option>
                            ))}
                        </Select>
                    </div>
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setTransferOpen(false)} disabled={busy}>
                            {t('common.cancel')}
                        </Button>
                        <Button variant='destructive' onClick={() => void transfer()} disabled={!transferTo || busy}>
                            {busy && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('teams.transfer')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={confirm !== null}
                onOpenChange={(open) => !open && setConfirm(null)}
                title={confirm === 'delete' ? t('teams.deleteTitle') : t('teams.leaveTitle')}
                description={
                    confirm === 'delete'
                        ? t('teams.deleteDescription', { name: detail.team.name })
                        : t('teams.leaveDescription', { name: detail.team.name })
                }
                confirmLabel={confirm === 'delete' ? t('common.delete') : t('teams.leave')}
                cancelLabel={t('common.cancel')}
                onConfirm={runConfirm}
                loading={busy}
            />
        </div>
    );
}
