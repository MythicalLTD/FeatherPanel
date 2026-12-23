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

import { Ban, Copy, Key, Mail, RefreshCw, Unlock, ShieldCheck, ShieldAlert } from 'lucide-react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { RoleBadge } from '@/components/RoleBadge';
import { Sensitive } from '@/components/common/Sensitive';
import { ModerationStatusCard } from '@/components/admin/ModerationStatusCard';
import { useTranslation } from '@/contexts/TranslationContext';
import { copyToClipboard } from '@/lib/utils';
import { isFlagOn, type ApiUser } from './types';

interface UserIdentityCardProps {
    user: ApiUser;
    banSubmitting: boolean;
    onToggleBan: () => void;
    onCompose: () => void;
    ssoGenerating: boolean;
    ssoLink: string | null;
    onGenerateSso: () => void;
}

/** Top strip of the admin user page: who the user is, their state at a glance and the main actions. */
export function UserIdentityCard({
    user,
    banSubmitting,
    onToggleBan,
    onCompose,
    ssoGenerating,
    ssoLink,
    onGenerateSso,
}: UserIdentityCardProps) {
    const { t } = useTranslation();
    const banned = user.banned === 'true';
    const fullName = [user.first_name, user.last_name].filter(Boolean).join(' ');
    const providers = user.overview?.providers;
    const isLdap = Boolean(user.ldap_provider_uuid && user.ldap_dn);
    const isOidc = !isLdap && Boolean(user.oidc_provider && user.oidc_subject);
    const sourceName = isLdap ? providers?.ldap?.name : isOidc ? providers?.oidc?.name : null;
    const pendingDeletion = Boolean(user.deletion_scheduled_at || user.deletion_requested_at);

    return (
        <div className='fp-surface space-y-3 rounded-lg border p-3 sm:p-4'>
            <div className='flex flex-wrap items-start gap-x-4 gap-y-3'>
                <Avatar className='h-14 w-14 shrink-0'>
                    <AvatarFallback name={user.username} className='text-base' />
                    <AvatarImage src={user.avatar} alt={user.username} />
                </Avatar>

                <div className='min-w-0 flex-1 basis-64 space-y-1.5'>
                    <div className='flex min-w-0 flex-wrap items-baseline gap-x-2'>
                        <h2 className='text-lg leading-tight font-semibold break-words'>{user.username}</h2>
                        {fullName && <span className='text-muted-foreground text-sm break-words'>{fullName}</span>}
                    </div>
                    <p className='text-muted-foreground flex min-w-0 items-center gap-1.5 text-sm break-all'>
                        <Sensitive>{user.email}</Sensitive>
                        {user.email_verified === false ? (
                            <ShieldAlert
                                className='h-3.5 w-3.5 shrink-0 text-amber-500'
                                aria-label={t('admin.users.badges.email_unverified')}
                            />
                        ) : user.email_verified ? (
                            <ShieldCheck
                                className='h-3.5 w-3.5 shrink-0 text-emerald-500'
                                aria-label={t('admin.users.edit.badges.email_verified')}
                            />
                        ) : null}
                    </p>
                    <div className='flex flex-wrap items-center gap-1.5 pt-0.5'>
                        {user.role ? <RoleBadge role={user.role} variant='solid' size='sm' /> : null}
                        <Badge
                            variant={banned ? 'destructive' : 'outline'}
                            className={banned ? undefined : 'text-emerald-600'}
                        >
                            {banned ? t('admin.users.badges.banned') : t('admin.users.badges.active')}
                        </Badge>
                        {isFlagOn(user.locked) && (
                            <Badge variant='destructive'>{t('admin.users.edit.badges.locked')}</Badge>
                        )}
                        {isFlagOn(user.deleted) ? (
                            <Badge variant='destructive'>{t('admin.users.edit.badges.deleted')}</Badge>
                        ) : pendingDeletion ? (
                            <Badge variant='outline' className='border-amber-500/40 text-amber-600 dark:text-amber-400'>
                                {t('admin.users.edit.badges.deletion_pending')}
                            </Badge>
                        ) : null}
                        {user.email_verified === false && (
                            <Badge variant='outline'>{t('admin.users.badges.email_unverified')}</Badge>
                        )}
                        <Badge
                            variant='outline'
                            className={user.two_fa_enabled === 'true' ? 'text-emerald-600' : 'text-amber-600'}
                        >
                            {user.two_fa_enabled === 'true'
                                ? t('admin.users.badges.2fa')
                                : t('admin.users.badges.no_2fa')}
                        </Badge>
                        {isLdap ? (
                            <Badge variant='outline'>
                                {t('admin.users.badges.ldap')}
                                {sourceName ? ` · ${sourceName}` : ''}
                            </Badge>
                        ) : isOidc ? (
                            <Badge variant='outline'>
                                {t('admin.users.badges.oidc')}
                                {sourceName ? ` · ${sourceName}` : ''}
                            </Badge>
                        ) : (
                            <Badge variant='outline'>{t('admin.users.badges.local')}</Badge>
                        )}
                        {user.discord_oauth2_linked === 'true' && (
                            <Badge variant='outline'>{t('admin.users.badges.discord_linked')}</Badge>
                        )}
                    </div>
                </div>

                <div className='flex flex-wrap items-center gap-2'>
                    <Button
                        size='sm'
                        variant={banned ? 'default' : 'destructive'}
                        onClick={onToggleBan}
                        loading={banSubmitting}
                    >
                        {banned ? <Unlock className='mr-2 h-4 w-4' /> : <Ban className='mr-2 h-4 w-4' />}
                        {banned ? t('admin.users.edit.unban_user') : t('admin.users.edit.ban_user')}
                    </Button>
                    <Button size='sm' variant='secondary' onClick={onCompose}>
                        <Mail className='mr-2 h-4 w-4' />
                        {t('admin.users.edit.actions.email.compose')}
                    </Button>
                    {!ssoLink && (
                        <Button size='sm' variant='secondary' onClick={onGenerateSso} disabled={ssoGenerating}>
                            {ssoGenerating ? (
                                <RefreshCw className='mr-2 h-4 w-4 animate-spin' />
                            ) : (
                                <Key className='mr-2 h-4 w-4' />
                            )}
                            {t('admin.users.edit.actions.sso.generate')}
                        </Button>
                    )}
                </div>
            </div>

            {ssoLink && (
                <div className='flex items-center gap-2'>
                    <Input value={ssoLink} readOnly className='h-9 font-mono text-sm' />
                    <Button
                        size='icon'
                        variant='outline'
                        aria-label={t('common.copy')}
                        onClick={() => copyToClipboard(ssoLink)}
                    >
                        <Copy className='h-4 w-4' />
                    </Button>
                </div>
            )}

            {banned && (
                <ModerationStatusCard
                    active
                    reason={user.ban_reason}
                    actedAt={user.banned_at}
                    expiresAt={user.ban_expires_at}
                    actedBy={user.banned_by}
                    title={t('admin.moderation.user_banned_title')}
                    inactiveLabel={t('admin.moderation.user_not_banned')}
                />
            )}
        </div>
    );
}
