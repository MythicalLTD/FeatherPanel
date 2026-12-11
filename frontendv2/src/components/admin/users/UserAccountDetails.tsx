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

import type { ReactNode } from 'react';
import { Ban, Copy, UserRound } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { PageCard } from '@/components/featherui/PageCard';
import { Sensitive } from '@/components/common/Sensitive';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import { copyToClipboard } from '@/lib/utils';
import type { ApiUser } from './types';

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className='grid min-w-0 grid-cols-[6.5rem_minmax(0,1fr)] items-start gap-x-3'>
            <dt className='text-muted-foreground text-xs leading-6'>{label}</dt>
            <dd className='min-w-0 text-sm leading-6 break-words'>{children}</dd>
        </div>
    );
}

interface UserAccountDetailsProps {
    user: ApiUser;
    onBanIp: (ip: string) => void;
}

/** Stored account fields: ids, dates, addresses and the sign-in state that is not editable here. */
export function UserAccountDetails({ user, onBanIp }: UserAccountDetailsProps) {
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const created = user.created_at || user.first_seen;

    const ipRow = (label: string, ip: string) => (
        <Row label={label}>
            <span className='flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1'>
                <span className='font-mono text-xs'>
                    <Sensitive>{ip}</Sensitive>
                </span>
                <Button
                    type='button'
                    variant='outline'
                    size='sm'
                    className='h-6 px-1.5 text-[11px]'
                    onClick={() => onBanIp(ip)}
                >
                    <Ban className='mr-1 h-3 w-3' />
                    {t('admin.blocked_ips.quick_ban')}
                </Button>
            </span>
        </Row>
    );

    return (
        <PageCard compact title={t('admin.users.edit.account_info.title')} icon={UserRound}>
            <dl className='space-y-1.5'>
                <Row label={t('admin.users.edit.account_info.user_id')}>
                    <span className='font-mono text-xs'>{user.id ?? '-'}</span>
                </Row>
                <Row label={t('admin.users.edit.account_info.uuid')}>
                    <button
                        type='button'
                        onClick={() => copyToClipboard(user.uuid)}
                        title={t('common.copy')}
                        className='hover:text-primary group focus-visible:ring-primary/40 flex max-w-full items-start gap-1.5 rounded text-left transition-colors focus-visible:ring-2 focus-visible:outline-none'
                    >
                        <span className='font-mono text-[11px] leading-6 break-all'>{user.uuid}</span>
                        <Copy className='text-muted-foreground mt-1.5 h-3 w-3 shrink-0' />
                    </button>
                </Row>
                {user.locale && (
                    <Row label={t('admin.users.edit.account_info.locale')}>
                        <span className='font-mono text-xs uppercase'>{user.locale}</span>
                    </Row>
                )}
                <Row label={t('admin.users.edit.account_info.created')}>
                    <span title={created ? formatDateTimeInTz(created, dateOpts) : undefined}>
                        {created ? formatDateTimeInTz(created, dateOpts) : '-'}
                    </span>
                </Row>
                <Row label={t('admin.users.edit.account_info.last_seen')}>
                    <span title={user.last_seen ? formatDateTimeInTz(user.last_seen, dateOpts) : undefined}>
                        {user.last_seen ? formatRelativeTime(user.last_seen, dateOpts) : '-'}
                    </span>
                </Row>
                {user.last_ip && ipRow(t('admin.users.edit.account_info.last_ip'), user.last_ip)}
                {user.first_ip && user.first_ip !== user.last_ip
                    ? ipRow(t('admin.users.edit.account_info.first_ip'), user.first_ip)
                    : null}
                <Row label={t('admin.users.edit.account_info.password')}>
                    {user.password_set === 'false'
                        ? t('admin.users.edit.account_info.password_not_set')
                        : t('admin.users.edit.account_info.password_set')}
                </Row>
                {user.deletion_requested_at && (
                    <Row label={t('admin.users.edit.account_info.deletion_requested')}>
                        {formatDateTimeInTz(user.deletion_requested_at, dateOpts)}
                    </Row>
                )}
                {user.deletion_scheduled_at && (
                    <Row label={t('admin.users.edit.account_info.deletion_scheduled')}>
                        {formatDateTimeInTz(user.deletion_scheduled_at, dateOpts)}
                        {user.deletion_mode ? (
                            <span className='text-muted-foreground ml-1.5 text-xs'>({user.deletion_mode})</span>
                        ) : null}
                    </Row>
                )}
            </dl>
        </PageCard>
    );
}
