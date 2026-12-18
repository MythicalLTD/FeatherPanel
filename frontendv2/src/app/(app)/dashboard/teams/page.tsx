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
import { useRouter } from 'next/navigation';
import { Crown, Globe, Loader2, MonitorCog, Plus, RefreshCw, Server, Users } from 'lucide-react';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { ErrorState } from '@/components/featherui/ErrorState';
import { EmptyState } from '@/components/featherui/EmptyState';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { TeamInvitesBanner } from '@/components/teams/TeamInvitesBanner';
import { getApiErrorMessage } from '@/lib/api-errors';
import { useTranslation } from '@/contexts/TranslationContext';
import { useSettings } from '@/contexts/SettingsContext';
import { isEnabledUnlessExplicitlyFalse } from '@/lib/utils';
import type { TeamInvite, TeamSummary } from '@/lib/teams';

export default function TeamsPage() {
    const { t } = useTranslation();
    const router = useRouter();
    const { settings } = useSettings();
    const teamsEnabled = isEnabledUnlessExplicitlyFalse(settings?.teams_enabled);

    // Teams can be switched off by an admin: go back to the dashboard.
    useEffect(() => {
        if (settings && !teamsEnabled) router.replace('/dashboard');
    }, [settings, teamsEnabled, router]);
    const [teams, setTeams] = useState<TeamSummary[]>([]);
    const [invites, setInvites] = useState<TeamInvite[]>([]);
    const [loading, setLoading] = useState(true);
    const [createOpen, setCreateOpen] = useState(false);
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [creating, setCreating] = useState(false);

    const [loadError, setLoadError] = useState<string | null>(null);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get('/api/user/teams');
            setTeams(data?.data?.teams ?? []);
            setInvites(data?.data?.invites ?? []);
            setLoadError(null);
        } catch (error) {
            setLoadError(getApiErrorMessage(error, t, 'teams.loadFailed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        void load();
    }, [load]);

    const create = async () => {
        if (!name.trim()) return;
        setCreating(true);
        try {
            const { data } = await axios.post('/api/user/teams', {
                name: name.trim(),
                description: description.trim() || null,
            });
            toast.success(t('teams.createSuccess'));
            setCreateOpen(false);
            setName('');
            setDescription('');
            const uuid = data?.data?.team?.uuid;
            if (uuid) {
                router.push(`/dashboard/teams/${uuid}`);
            } else {
                void load();
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.createFailed'));
        } finally {
            setCreating(false);
        }
    };

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('teams.title')}
                description={t('teams.description')}
                icon={Users}
                actions={
                    <>
                        <Button variant='outline' size='icon' onClick={() => void load()} title={t('common.refresh')}>
                            <RefreshCw className='h-4 w-4' />
                        </Button>
                        <Button onClick={() => setCreateOpen(true)} data-testid='team-create-open'>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('teams.create')}
                        </Button>
                    </>
                }
            />

            <TeamInvitesBanner invites={invites} onChanged={() => void load()} />

            {loading ? (
                <TableSkeleton count={3} />
            ) : loadError && teams.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => void load()} />
            ) : teams.length === 0 ? (
                <EmptyState
                    icon={Users}
                    title={t('teams.emptyTitle')}
                    description={t('teams.emptyDescription')}
                    action={
                        <Button onClick={() => setCreateOpen(true)}>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('teams.create')}
                        </Button>
                    }
                />
            ) : (
                <ResourceTable>
                    {teams.map((team) => {
                        const badges: ResourceBadge[] = [
                            team.is_owner
                                ? { label: t('teams.owner'), className: 'bg-primary/10 text-primary' }
                                : {
                                      label: team.role?.name ?? t('teams.noRole'),
                                      className: 'bg-muted text-muted-foreground',
                                  },
                        ];
                        return (
                            <ResourceCard
                                key={team.uuid}
                                icon={team.is_owner ? Crown : Users}
                                title={team.name}
                                subtitle={team.description ?? undefined}
                                href={`/dashboard/teams/${team.uuid}`}
                                badges={badges}
                                description={
                                    <span className='text-muted-foreground flex flex-wrap items-center gap-3 text-xs'>
                                        <span className='inline-flex items-center gap-1'>
                                            <Users className='h-3.5 w-3.5' />
                                            {t('teams.memberCount', { count: String(team.member_count) })}
                                        </span>
                                        <span className='inline-flex items-center gap-1'>
                                            <Server className='h-3.5 w-3.5' />
                                            {t('teams.serverCount', { count: String(team.server_count) })}
                                        </span>
                                        {(team.vds_count ?? 0) > 0 && (
                                            <span className='inline-flex items-center gap-1'>
                                                <MonitorCog className='h-3.5 w-3.5' />
                                                {t('teams.vdsCount', { count: String(team.vds_count) })}
                                            </span>
                                        )}
                                        {(team.webspace_count ?? 0) > 0 && (
                                            <span className='inline-flex items-center gap-1'>
                                                <Globe className='h-3.5 w-3.5' />
                                                {t('teams.webspaceCount', { count: String(team.webspace_count) })}
                                            </span>
                                        )}
                                    </span>
                                }
                                actions={
                                    <Button
                                        size='sm'
                                        variant='outline'
                                        onClick={() => router.push(`/dashboard/teams/${team.uuid}`)}
                                    >
                                        {t('teams.open')}
                                    </Button>
                                }
                            />
                        );
                    })}
                </ResourceTable>
            )}

            <Dialog open={createOpen} onOpenChange={(open) => !creating && setCreateOpen(open)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('teams.createTitle')}</DialogTitle>
                        <DialogDescription>{t('teams.createDescription')}</DialogDescription>
                    </DialogHeader>
                    <div className='space-y-4 py-2'>
                        <Input
                            label={t('teams.fields.name')}
                            value={name}
                            maxLength={64}
                            onChange={(e) => setName(e.target.value)}
                            placeholder={t('teams.fields.namePlaceholder')}
                            data-testid='team-name'
                        />
                        <Textarea
                            label={t('teams.fields.description')}
                            value={description}
                            maxLength={500}
                            onChange={(e) => setDescription(e.target.value)}
                            placeholder={t('teams.fields.descriptionPlaceholder')}
                        />
                    </div>
                    <DialogFooter className='gap-2'>
                        <Button variant='ghost' onClick={() => setCreateOpen(false)} disabled={creating}>
                            {t('common.cancel')}
                        </Button>
                        <Button
                            onClick={() => void create()}
                            disabled={!name.trim() || creating}
                            data-testid='team-create'
                        >
                            {creating && <Loader2 className='mr-2 h-4 w-4 animate-spin' />}
                            {t('teams.create')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
