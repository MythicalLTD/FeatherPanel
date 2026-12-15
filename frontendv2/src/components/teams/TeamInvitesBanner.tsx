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
import { Check, Mail, X } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { formatRelativeTime } from '@/lib/dateUtils';
import type { TeamInvite } from '@/lib/teams';

export function TeamInvitesBanner({ invites, onChanged }: { invites: TeamInvite[]; onChanged: () => void }) {
    const { t } = useTranslation();
    const [busy, setBusy] = useState<string | null>(null);

    if (invites.length === 0) return null;

    const respond = async (invite: TeamInvite, accept: boolean) => {
        setBusy(invite.team_uuid);
        try {
            await axios.post(`/api/user/teams/${invite.team_uuid}/${accept ? 'accept' : 'decline'}`);
            toast.success(
                accept
                    ? t('teams.invites.accepted', { team: invite.team_name })
                    : t('teams.invites.declined', { team: invite.team_name }),
            );
            onChanged();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'teams.invites.respondFailed'));
        } finally {
            setBusy(null);
        }
    };

    return (
        <div className='fp-surface space-y-3 rounded-lg border p-4' data-testid='team-invites'>
            <div className='flex items-center gap-2'>
                <Mail className='text-primary h-4 w-4' />
                <h2 className='text-sm font-semibold'>{t('teams.invites.title', { count: String(invites.length) })}</h2>
            </div>
            <div className='space-y-2'>
                {invites.map((invite) => (
                    <div
                        key={invite.team_uuid}
                        className='fp-surface-inset flex flex-wrap items-center justify-between gap-3 rounded-lg border px-4 py-3'
                    >
                        <div className='min-w-0'>
                            <p className='truncate text-sm font-semibold'>{invite.team_name}</p>
                            <p className='text-muted-foreground text-xs'>
                                {invite.role
                                    ? t('teams.invites.fromWithRole', {
                                          user: invite.invited_by ?? invite.owner,
                                          role: invite.role,
                                      })
                                    : t('teams.invites.from', { user: invite.invited_by ?? invite.owner })}
                                {invite.expires_at
                                    ? ` · ${t('teams.members.expiresIn', { time: formatRelativeTime(invite.expires_at) })}`
                                    : ''}
                            </p>
                        </div>
                        <div className='flex items-center gap-2'>
                            <Button
                                size='sm'
                                variant='outline'
                                disabled={busy === invite.team_uuid}
                                onClick={() => void respond(invite, false)}
                            >
                                <X className='mr-1 h-4 w-4' />
                                {t('teams.invites.decline')}
                            </Button>
                            <Button
                                size='sm'
                                disabled={busy === invite.team_uuid}
                                onClick={() => void respond(invite, true)}
                            >
                                <Check className='mr-1 h-4 w-4' />
                                {t('teams.invites.accept')}
                            </Button>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}
