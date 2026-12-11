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

import type { ComponentType, ReactNode } from 'react';
import { KeyRound, Link2, Mail, ShieldCheck, Trash2, UserCheck } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { PageCard } from '@/components/featherui/PageCard';
import { Sensitive } from '@/components/common/Sensitive';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz } from '@/lib/dateUtils';
import { isFlagOn, type ApiUser } from './types';

function Block({
    icon: Icon,
    title,
    action,
    children,
}: {
    icon: ComponentType<{ className?: string }>;
    title: string;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <div className='fp-surface-inset min-w-0 space-y-1.5 rounded-lg border p-3'>
            <div className='flex min-w-0 items-center justify-between gap-2'>
                <h3 className='text-muted-foreground flex min-w-0 items-center gap-1.5 text-xs font-semibold tracking-wide uppercase'>
                    <Icon className='h-3.5 w-3.5 shrink-0' />
                    <span className='truncate'>{title}</span>
                </h3>
                {action}
            </div>
            <div className='space-y-0.5 text-sm break-words'>{children}</div>
        </div>
    );
}

interface UserLinkedAccountsProps {
    user: ApiUser;
    onDisable2fa: () => void;
    onUnlinkDiscord: () => void;
    onVerifyEmail: () => void;
    verifyingEmail: boolean;
}

/** How the account signs in: password, 2FA, email check, external identity providers and Discord. */
export function UserLinkedAccounts({
    user,
    onDisable2fa,
    onUnlinkDiscord,
    onVerifyEmail,
    verifyingEmail,
}: UserLinkedAccountsProps) {
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const overview = user.overview;
    const isLdap = Boolean(user.ldap_provider_uuid && user.ldap_dn);
    const isOidc = !isLdap && Boolean(user.oidc_provider && user.oidc_subject);
    const twoFa = user.two_fa_enabled === 'true';
    const passkeys = overview?.counts?.passkeys ?? 0;
    const discordLinked = user.discord_oauth2_linked === 'true';
    const identities = overview?.identities ?? [];

    return (
        <PageCard compact title={t('admin.users.edit.linked.title')} icon={Link2}>
            <div className='grid grid-cols-1 gap-3 md:grid-cols-2'>
                <Block icon={UserCheck} title={t('admin.users.edit.linked.source')}>
                    {isLdap ? (
                        <>
                            <p className='font-medium'>
                                {t('admin.users.badges.ldap')}
                                {overview?.providers.ldap?.name ? ` · ${overview.providers.ldap.name}` : ''}
                            </p>
                            {user.ldap_dn && (
                                <p className='text-muted-foreground font-mono text-xs break-all'>
                                    <Sensitive>{user.ldap_dn}</Sensitive>
                                </p>
                            )}
                        </>
                    ) : isOidc ? (
                        <>
                            <p className='font-medium'>
                                {t('admin.users.badges.oidc')}
                                {overview?.providers.oidc?.name ? ` · ${overview.providers.oidc.name}` : ''}
                            </p>
                            {user.oidc_email && (
                                <p className='text-muted-foreground text-xs break-all'>
                                    <Sensitive>{user.oidc_email}</Sensitive>
                                </p>
                            )}
                        </>
                    ) : (
                        <p className='font-medium'>{t('admin.users.badges.local')}</p>
                    )}
                </Block>

                <Block
                    icon={ShieldCheck}
                    title={t('admin.users.edit.linked.two_factor')}
                    action={
                        twoFa ? (
                            <Button
                                type='button'
                                variant='outline'
                                size='sm'
                                className='h-6 px-2 text-[11px]'
                                onClick={onDisable2fa}
                            >
                                {t('admin.users.edit.disable_2fa')}
                            </Button>
                        ) : undefined
                    }
                >
                    <p className='font-medium'>
                        {twoFa
                            ? t('admin.users.edit.linked.two_factor_on')
                            : t('admin.users.edit.linked.two_factor_off')}
                    </p>
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.users.edit.linked.passkeys', { count: String(passkeys) })}
                        {isFlagOn(user.two_fa_blocked) ? ` · ${t('admin.users.edit.linked.two_factor_blocked')}` : ''}
                    </p>
                </Block>

                <Block
                    icon={Mail}
                    title={t('admin.users.edit.linked.email')}
                    action={
                        user.email_verified === false ? (
                            <Button
                                type='button'
                                variant='outline'
                                size='sm'
                                className='h-6 px-2 text-[11px]'
                                loading={verifyingEmail}
                                onClick={onVerifyEmail}
                            >
                                {t('admin.users.edit.linked.verify_email')}
                            </Button>
                        ) : undefined
                    }
                >
                    <p className='font-medium'>
                        {user.email_verified === false
                            ? t('admin.users.badges.email_unverified')
                            : t('admin.users.edit.badges.email_verified')}
                    </p>
                </Block>

                <Block
                    icon={KeyRound}
                    title={t('admin.users.edit.linked.discord')}
                    action={
                        discordLinked ? (
                            <Button
                                type='button'
                                variant='outline'
                                size='sm'
                                className='h-6 px-2 text-[11px]'
                                onClick={onUnlinkDiscord}
                            >
                                <Trash2 className='mr-1 h-3 w-3' />
                                {t('admin.users.edit.unlink_discord')}
                            </Button>
                        ) : undefined
                    }
                >
                    {discordLinked ? (
                        <>
                            <p className='font-medium'>
                                {user.discord_oauth2_username || user.discord_oauth2_name || t('common.unknown')}
                            </p>
                            {user.discord_oauth2_id && (
                                <p className='text-muted-foreground font-mono text-xs break-all'>
                                    {user.discord_oauth2_id}
                                </p>
                            )}
                        </>
                    ) : (
                        <p className='text-muted-foreground'>{t('admin.users.edit.linked.discord_not_linked')}</p>
                    )}
                </Block>
            </div>

            {identities.length > 0 && (
                <div className='mt-3 space-y-1.5'>
                    <h3 className='text-muted-foreground text-xs font-semibold tracking-wide uppercase'>
                        {t('admin.users.edit.linked.sso_identities')}
                    </h3>
                    <ul className='divide-y divide-[var(--fp-surface-border)] rounded-lg border border-[var(--fp-surface-border)] text-sm'>
                        {identities.map((identity) => (
                            <li
                                key={`${identity.provider}-${identity.email ?? ''}-${identity.created_at ?? ''}`}
                                className='flex flex-wrap items-center justify-between gap-x-4 gap-y-0.5 px-3 py-1.5'
                            >
                                <span className='font-medium'>{identity.provider}</span>
                                <span className='text-muted-foreground min-w-0 text-xs break-all'>
                                    {identity.email ? <Sensitive>{identity.email}</Sensitive> : null}
                                    {identity.last_login_at
                                        ? ` · ${t('admin.users.edit.linked.sso_last_login', {
                                              date: formatDateTimeInTz(identity.last_login_at, dateOpts),
                                          })}`
                                        : ''}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </PageCard>
    );
}
