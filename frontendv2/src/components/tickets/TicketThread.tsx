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

import { Fragment } from 'react';
import { Download, FileArchive, FileText, Image as ImageIcon, Lock, Trash2 } from 'lucide-react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { RoleBadge, type RoleBadgeRole } from '@/components/RoleBadge';
import { useTranslation } from '@/contexts/TranslationContext';
import { activityDayKey, activityDayLabel } from '@/lib/activity-days';
import { formatDateTimeInTz, parseApiDate } from '@/lib/dateUtils';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';
import { TicketMarkdown } from './TicketBits';

export interface TicketThreadAttachment {
    id: string | number;
    name: string;
    size?: number;
    url: string;
}

export interface TicketThreadEntry {
    id: string | number;
    body: string;
    createdAt: string;
    /** Messages in a row from the same author are drawn as one group. */
    authorKey: string;
    authorName: string;
    /** Name the avatar initials come from, when `authorName` is a label such as "You". */
    avatarName?: string;
    authorAvatar?: string | null;
    authorRole?: RoleBadgeRole | null;
    /** `end` is the reader's own side of the conversation. */
    side: 'start' | 'end';
    tone: 'neutral' | 'accent' | 'internal';
    /** Small tag next to the author, e.g. "Original request". */
    label?: string;
    attachments?: TicketThreadAttachment[];
    onDelete?: () => void;
}

const GROUP_WINDOW_MS = 10 * 60 * 1000;

function clockTime(value: string): string {
    const date = parseApiDate(value);
    if (!date) return '';
    return new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' }).format(date);
}

function attachmentIcon(name: string) {
    const ext = name.split('.').pop()?.toLowerCase() ?? '';
    if (['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp'].includes(ext)) return ImageIcon;
    if (['zip', 'gz', 'tar', 'rar', '7z', 'xz'].includes(ext)) return FileArchive;
    return FileText;
}

function startsGroup(entry: TicketThreadEntry, prev?: TicketThreadEntry): boolean {
    if (!prev || entry.label) return true;
    if (prev.authorKey !== entry.authorKey) return true;
    if ((prev.tone === 'internal') !== (entry.tone === 'internal')) return true;
    if (activityDayKey(prev.createdAt) !== activityDayKey(entry.createdAt)) return true;
    const a = parseApiDate(prev.createdAt)?.getTime() ?? 0;
    const b = parseApiDate(entry.createdAt)?.getTime() ?? 0;
    return b - a > GROUP_WINDOW_MS;
}

/**
 * Chat-style ticket conversation: day dividers, replies grouped by author, the reader's own
 * side on the right, internal notes drawn as dashed amber cards.
 */
export function TicketThread({ entries }: { entries: TicketThreadEntry[] }) {
    const { t } = useTranslation();
    const dateOpts = useDateFormatOptions();

    return (
        <ol className='flex flex-col' aria-label={t('tickets.conversation')}>
            {entries.map((entry, index) => {
                const prev = entries[index - 1];
                const newDay = !prev || activityDayKey(prev.createdAt) !== activityDayKey(entry.createdAt);
                const groupStart = startsGroup(entry, prev);
                const isEnd = entry.side === 'end';
                const internal = entry.tone === 'internal';
                const fullTime = formatDateTimeInTz(entry.createdAt, dateOpts);

                return (
                    <Fragment key={entry.id}>
                        {newDay && (
                            <li
                                role='separator'
                                className={cn('flex items-center gap-3 py-2', index > 0 ? 'mt-6' : 'mt-0')}
                            >
                                <span className='bg-border/60 h-px flex-1' />
                                <span className='text-muted-foreground text-xs font-medium'>
                                    {activityDayLabel(entry.createdAt, t)}
                                </span>
                                <span className='bg-border/60 h-px flex-1' />
                            </li>
                        )}
                        <li
                            className={cn(
                                'group/msg flex gap-3',
                                isEnd && 'flex-row-reverse',
                                groupStart ? (newDay ? 'mt-3' : 'mt-6') : 'mt-1',
                            )}
                        >
                            <div className='w-8 shrink-0'>
                                {groupStart && (
                                    <Avatar className='h-8 w-8'>
                                        <AvatarFallback name={entry.avatarName ?? entry.authorName} />
                                        {entry.authorAvatar ? <AvatarImage src={entry.authorAvatar} /> : null}
                                    </Avatar>
                                )}
                            </div>
                            <div
                                className={cn(
                                    'flex max-w-[min(44rem,calc(100%-2.75rem))] min-w-0 flex-col',
                                    isEnd ? 'items-end' : 'items-start',
                                )}
                            >
                                {groupStart && (
                                    <div
                                        className={cn(
                                            'mb-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 px-0.5',
                                            isEnd && 'flex-row-reverse',
                                        )}
                                    >
                                        <span className='text-sm font-semibold'>{entry.authorName}</span>
                                        {entry.authorRole && <RoleBadge role={entry.authorRole} size='xs' />}
                                        {entry.label && (
                                            <span className='text-muted-foreground text-xs'>{entry.label}</span>
                                        )}
                                        <time
                                            dateTime={entry.createdAt}
                                            title={fullTime}
                                            className='text-muted-foreground text-xs'
                                        >
                                            {clockTime(entry.createdAt)}
                                        </time>
                                    </div>
                                )}
                                <div className={cn('flex max-w-full items-center gap-2', isEnd && 'flex-row-reverse')}>
                                    <div
                                        className={cn(
                                            'min-w-0 rounded-2xl px-3.5 py-2.5',
                                            internal
                                                ? 'border border-dashed border-amber-500/45 bg-amber-500/[0.06]'
                                                : entry.tone === 'accent'
                                                  ? 'bg-primary/[0.09] border-primary/20 border'
                                                  : 'bg-muted/50 border-border/60 border',
                                            groupStart && (isEnd ? 'rounded-tr-md' : 'rounded-tl-md'),
                                        )}
                                    >
                                        {internal && groupStart && (
                                            <div className='mb-1.5 flex items-center gap-1.5 text-xs font-medium text-amber-700 dark:text-amber-400'>
                                                <Lock className='h-3 w-3' />
                                                {t('tickets.thread.internal')}
                                            </div>
                                        )}
                                        {entry.body.trim() !== '' && <TicketMarkdown>{entry.body}</TicketMarkdown>}
                                        {entry.attachments && entry.attachments.length > 0 && (
                                            <div
                                                className={cn(
                                                    'flex flex-wrap gap-1.5',
                                                    entry.body.trim() !== '' && 'mt-2.5',
                                                )}
                                            >
                                                {entry.attachments.map((att) => {
                                                    const Icon = attachmentIcon(att.name);
                                                    return (
                                                        <a
                                                            key={att.id}
                                                            href={att.url}
                                                            target='_blank'
                                                            rel='noopener noreferrer'
                                                            title={att.name}
                                                            aria-label={t('tickets.thread.download', {
                                                                name: att.name,
                                                            })}
                                                            className='group/att bg-background/60 border-border/70 hover:border-foreground/25 flex max-w-full items-center gap-2 rounded-lg border py-1.5 pr-2 pl-2 text-xs transition-colors'
                                                        >
                                                            <Icon className='text-muted-foreground h-3.5 w-3.5 shrink-0' />
                                                            <span className='max-w-[12rem] truncate font-medium'>
                                                                {att.name}
                                                            </span>
                                                            {typeof att.size === 'number' && (
                                                                <span className='text-muted-foreground shrink-0'>
                                                                    {formatBytes(att.size, 1)}
                                                                </span>
                                                            )}
                                                            <Download className='text-muted-foreground group-hover/att:text-foreground h-3.5 w-3.5 shrink-0' />
                                                        </a>
                                                    );
                                                })}
                                            </div>
                                        )}
                                    </div>
                                    <div
                                        className={cn(
                                            'flex shrink-0 items-center gap-1 opacity-0 transition-opacity group-hover/msg:opacity-100 focus-within:opacity-100 pointer-coarse:opacity-100',
                                            isEnd && 'flex-row-reverse',
                                        )}
                                    >
                                        {!groupStart && (
                                            <time
                                                dateTime={entry.createdAt}
                                                title={fullTime}
                                                className='text-muted-foreground text-[11px]'
                                            >
                                                {clockTime(entry.createdAt)}
                                            </time>
                                        )}
                                        {entry.onDelete && (
                                            <button
                                                type='button'
                                                onClick={entry.onDelete}
                                                className='text-muted-foreground hover:text-destructive hover:bg-destructive/10 focus-visible:ring-ring rounded-md p-1.5 transition-colors focus-visible:ring-2 focus-visible:outline-none'
                                                title={t('tickets.deleteMessage')}
                                                aria-label={t('tickets.deleteMessage')}
                                            >
                                                <Trash2 className='h-3.5 w-3.5' />
                                            </button>
                                        )}
                                    </div>
                                </div>
                            </div>
                        </li>
                    </Fragment>
                );
            })}
        </ol>
    );
}
