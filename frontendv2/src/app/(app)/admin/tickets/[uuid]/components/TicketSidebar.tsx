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

import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/featherui/Button';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { ChevronRight, ExternalLink, Mail, RefreshCw, Server, ShieldCheck, ShieldOff, User } from 'lucide-react';
import Link from 'next/link';
import { RoleBadge } from '@/components/RoleBadge';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatDateInTz, formatDateTimeInTz, formatRelativeTime } from '@/lib/dateUtils';
import type { Meta, Ticket, UserData, UserMail } from '../page';
import React from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Sensitive } from '@/components/common/Sensitive';
import { cn } from '@/lib/utils';

type QuickPatch = Partial<{ category_id: string; priority_id: string; status_id: string }>;

interface TicketSidebarProps {
    ticket: Ticket;
    userDetails: UserData | null;

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    userServers: any[];
    userTickets: Ticket[];
    loadingSidebar: boolean;
    onOpenMailPreview: (mail: UserMail) => void;
    statuses: Meta[];
    priorities: Meta[];
    categories: Meta[];
    onQuickUpdate: (patch: QuickPatch) => void;

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    widgets?: any[];

    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    WidgetRenderer?: React.ComponentType<any>;
}

function Panel({ title, count, children }: { title: string; count?: number; children: React.ReactNode }) {
    return (
        <section className='fp-surface overflow-hidden rounded-lg border'>
            <h2 className='border-border/60 flex items-center justify-between border-b px-4 py-3 text-sm font-medium'>
                {title}
                {typeof count === 'number' && <span className='text-muted-foreground text-xs'>{count}</span>}
            </h2>
            {children}
        </section>
    );
}

function QuickSelect({
    label,
    value,
    options,
    onChange,
}: {
    label: string;
    value?: number | null;
    options: Meta[];
    onChange: (id: string) => void;
}) {
    return (
        <div className='grid grid-cols-[5.5rem_minmax(0,1fr)] items-center gap-3'>
            <span className='text-muted-foreground text-sm'>{label}</span>
            <HeadlessSelect
                value={value ? String(value) : ''}
                onChange={(next) => {
                    if (String(next) !== String(value ?? '')) onChange(String(next));
                }}
                options={options.map((o) => ({ id: String(o.id), name: o.name }))}
                placeholder='—'
            />
        </div>
    );
}

export function TicketSidebar({
    ticket,
    userDetails,
    userServers,
    userTickets,
    loadingSidebar,
    onOpenMailPreview,
    statuses,
    priorities,
    categories,
    onQuickUpdate,
    widgets,
    WidgetRenderer,
}: TicketSidebarProps) {
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();
    const otherTickets = userTickets.filter((other) => other.uuid !== ticket.uuid);
    const mails = userDetails?.mails ?? [];

    return (
        <div className='custom-scrollbar h-full space-y-4 overflow-y-auto pr-1 pb-6'>
            <Panel title={t('admin.tickets.sidebar.ticket_info')}>
                <div className='space-y-2.5 px-4 py-3.5'>
                    <QuickSelect
                        label={t('admin.tickets.sidebar.meta.status')}
                        value={ticket.status_id ?? ticket.status?.id}
                        options={statuses}
                        onChange={(id) => onQuickUpdate({ status_id: id })}
                    />
                    <QuickSelect
                        label={t('admin.tickets.sidebar.meta.priority')}
                        value={ticket.priority_id ?? ticket.priority?.id}
                        options={priorities}
                        onChange={(id) => onQuickUpdate({ priority_id: id })}
                    />
                    <QuickSelect
                        label={t('admin.tickets.sidebar.meta.category')}
                        value={ticket.category_id ?? ticket.category?.id}
                        options={categories}
                        onChange={(id) => onQuickUpdate({ category_id: id })}
                    />
                </div>
                {ticket.server && (
                    <Link
                        href={`/admin/servers/${ticket.server.id}/edit`}
                        className='border-border/60 hover:bg-muted/40 flex items-center gap-2.5 border-t px-4 py-3 text-sm transition-colors'
                    >
                        <Server className='text-muted-foreground h-4 w-4 shrink-0' />
                        <span className='min-w-0 flex-1 truncate font-medium'>{ticket.server.name}</span>
                        <ChevronRight className='text-muted-foreground h-4 w-4 shrink-0' />
                    </Link>
                )}
                <dl className='border-border/60 grid grid-cols-2 border-t text-sm'>
                    <div className='border-border/60 border-r px-4 py-3'>
                        <dt className='text-muted-foreground text-xs'>{t('admin.tickets.sidebar.meta.created')}</dt>
                        <dd
                            className='mt-0.5 truncate font-medium'
                            title={formatDateTimeInTz(ticket.created_at, dateOpts)}
                        >
                            {formatDateInTz(ticket.created_at, dateOpts)}
                        </dd>
                    </div>
                    <div className='px-4 py-3'>
                        <dt className='text-muted-foreground text-xs'>{t('admin.tickets.sidebar.meta.updated')}</dt>
                        <dd
                            className='mt-0.5 truncate font-medium'
                            title={formatDateTimeInTz(ticket.updated_at || ticket.created_at, dateOpts)}
                        >
                            {formatRelativeTime(ticket.updated_at || ticket.created_at, dateOpts)}
                        </dd>
                    </div>
                </dl>
            </Panel>

            {loadingSidebar ? (
                <div className='fp-surface flex justify-center rounded-lg border p-8'>
                    <RefreshCw className='text-muted-foreground h-5 w-5 animate-spin' />
                </div>
            ) : userDetails ? (
                <>
                    <Panel title={t('admin.tickets.sidebar.customer')}>
                        <div className='flex items-center gap-3 px-4 py-3.5'>
                            <Avatar className='h-10 w-10 shrink-0'>
                                <AvatarFallback name={userDetails.username} />
                                {userDetails.avatar ? <AvatarImage src={userDetails.avatar} /> : null}
                            </Avatar>
                            <div className='min-w-0 flex-1'>
                                <div className='flex min-w-0 items-center gap-1.5'>
                                    <span className='truncate text-sm font-semibold'>{userDetails.username}</span>
                                    {userDetails.role && <RoleBadge role={userDetails.role} size='xs' />}
                                </div>
                                <p className='text-muted-foreground truncate text-xs'>
                                    <Sensitive>{userDetails.email}</Sensitive>
                                </p>
                            </div>
                        </div>
                        {userDetails.banned === 'true' && (
                            <p className='mx-4 mb-3 rounded-md border border-red-500/25 bg-red-500/10 px-2.5 py-1.5 text-xs font-medium text-red-600 dark:text-red-400'>
                                {t('admin.tickets.sidebar.banned')}
                            </p>
                        )}
                        <dl className='border-border/60 divide-border/60 grid grid-cols-3 divide-x border-t text-center'>
                            <div className='px-2 py-3'>
                                <dd className='text-base font-semibold'>{userServers.length}</dd>
                                <dt className='text-muted-foreground text-xs'>
                                    {t('admin.tickets.sidebar.stat_servers')}
                                </dt>
                            </div>
                            <div className='px-2 py-3'>
                                <dd className='text-base font-semibold'>{userTickets.length}</dd>
                                <dt className='text-muted-foreground text-xs'>
                                    {t('admin.tickets.sidebar.stat_tickets')}
                                </dt>
                            </div>
                            <div className='px-2 py-3'>
                                <dd className='text-base font-semibold'>
                                    {userDetails.two_fa_enabled === 'true' ? (
                                        <ShieldCheck className='mx-auto h-5 w-5 text-emerald-500' />
                                    ) : (
                                        <ShieldOff className='text-muted-foreground mx-auto h-5 w-5' />
                                    )}
                                </dd>
                                <dt className='text-muted-foreground text-xs'>{t('admin.tickets.sidebar.stat_2fa')}</dt>
                            </div>
                        </dl>
                        <dl className='border-border/60 space-y-2 border-t px-4 py-3 text-sm'>
                            <div className='flex items-center justify-between gap-3'>
                                <dt className='text-muted-foreground'>
                                    {t('admin.tickets.sidebar.labels.registered')}
                                </dt>
                                <dd className='font-medium'>{formatDateInTz(userDetails.first_seen, dateOpts)}</dd>
                            </div>
                            <div className='flex items-center justify-between gap-3'>
                                <dt className='text-muted-foreground'>{t('admin.tickets.sidebar.last_seen')}</dt>
                                <dd className='font-medium' title={formatDateTimeInTz(userDetails.last_seen, dateOpts)}>
                                    {formatRelativeTime(userDetails.last_seen, dateOpts)}
                                </dd>
                            </div>
                            {userDetails.last_ip && (
                                <div className='flex items-center justify-between gap-3'>
                                    <dt className='text-muted-foreground'>{t('admin.tickets.sidebar.labels.ip')}</dt>
                                    <dd className='min-w-0 truncate font-mono text-xs'>
                                        <Sensitive>{userDetails.last_ip}</Sensitive>
                                    </dd>
                                </div>
                            )}
                        </dl>
                        <div className='border-border/60 grid grid-cols-2 gap-2 border-t p-3'>
                            <Button asChild variant='outline' size='sm'>
                                <Link href={`/admin/users/${userDetails.uuid}/edit`}>
                                    <User className='mr-1.5 h-3.5 w-3.5' />
                                    {t('admin.tickets.sidebar.labels.profile')}
                                </Link>
                            </Button>
                            <Button asChild variant='outline' size='sm'>
                                <Link href={`/admin/tickets?user_uuid=${userDetails.uuid}`}>
                                    <ExternalLink className='mr-1.5 h-3.5 w-3.5' />
                                    {t('admin.tickets.sidebar.all_tickets')}
                                </Link>
                            </Button>
                        </div>
                    </Panel>

                    <Panel title={t('admin.tickets.sidebar.other_tickets')} count={otherTickets.length}>
                        {otherTickets.length === 0 ? (
                            <p className='text-muted-foreground px-4 py-3 text-xs'>
                                {t('admin.tickets.sidebar.empty.tickets')}
                            </p>
                        ) : (
                            <ul className='divide-border/60 divide-y'>
                                {otherTickets.slice(0, 6).map((other) => (
                                    <li key={other.uuid}>
                                        <Link
                                            href={`/admin/tickets/${other.uuid}`}
                                            className='hover:bg-muted/40 flex items-center gap-2.5 px-4 py-2.5 transition-colors'
                                        >
                                            <span
                                                aria-hidden
                                                className='h-1.5 w-1.5 shrink-0 rounded-full'
                                                style={{ backgroundColor: other.status?.color || 'currentColor' }}
                                            />
                                            <span className='min-w-0 flex-1 truncate text-sm'>{other.title}</span>
                                            <span className='text-muted-foreground shrink-0 text-xs'>
                                                {formatRelativeTime(other.updated_at || other.created_at, dateOpts)}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>

                    <Panel title={t('admin.tickets.sidebar.servers')} count={userServers.length}>
                        {userServers.length === 0 ? (
                            <p className='text-muted-foreground px-4 py-3 text-xs'>
                                {t('admin.tickets.sidebar.empty.servers')}
                            </p>
                        ) : (
                            <ul className='divide-border/60 divide-y'>
                                {/* eslint-disable-next-line @typescript-eslint/no-explicit-any */}
                                {userServers.slice(0, 6).map((srv: any) => (
                                    <li key={srv.uuid ?? srv.id}>
                                        <Link
                                            href={`/server/${srv.uuid_short || srv.uuidShort || srv.identifier || srv.uuid}`}
                                            className='hover:bg-muted/40 flex items-center gap-2.5 px-4 py-2.5 transition-colors'
                                        >
                                            <Server className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                                            <span className='min-w-0 flex-1 truncate text-sm'>{srv.name}</span>
                                            {srv.status && (
                                                <span className='text-muted-foreground shrink-0 text-xs'>
                                                    {srv.status}
                                                </span>
                                            )}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>

                    <Panel title={t('admin.tickets.sidebar.emails')} count={mails.length}>
                        {mails.length === 0 ? (
                            <p className='text-muted-foreground px-4 py-3 text-xs'>
                                {t('admin.tickets.sidebar.empty.emails')}
                            </p>
                        ) : (
                            <ul className='divide-border/60 divide-y'>
                                {mails.slice(0, 6).map((mail) => (
                                    <li key={mail.id}>
                                        <button
                                            type='button'
                                            onClick={() => onOpenMailPreview(mail)}
                                            className='hover:bg-muted/40 flex w-full items-center gap-2.5 px-4 py-2.5 text-left transition-colors'
                                        >
                                            <Mail className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                                            <span className='min-w-0 flex-1 truncate text-sm'>{mail.subject}</span>
                                            <span
                                                className={cn(
                                                    'shrink-0 text-xs',
                                                    mail.status === 'sent'
                                                        ? 'text-muted-foreground'
                                                        : 'text-red-600 dark:text-red-400',
                                                )}
                                            >
                                                {mail.status}
                                            </span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>
                </>
            ) : (
                <div className='fp-surface text-muted-foreground rounded-lg border p-6 text-center'>
                    <User className='mx-auto mb-2 h-5 w-5' />
                    <p className='text-sm'>{t('admin.tickets.sidebar.user_info_unavailable')}</p>
                </div>
            )}

            {WidgetRenderer && widgets && <WidgetRenderer widgets={widgets} />}
        </div>
    );
}
