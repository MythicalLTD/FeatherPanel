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

import { X, Megaphone, CheckCircle, AlertTriangle, AlertOctagon } from 'lucide-react';
import { useNotifications } from '@/contexts/NotificationContext';
import { useTranslation } from '@/contexts/TranslationContext';
import type { Notification } from '@/types/notification';
import { cn } from '@/lib/utils';
import { Suspense, lazy } from 'react';
import { ChunkErrorBoundary } from '@/components/common/ChunkErrorBoundary';

// Markdown renderer is only needed when an announcement is actually shown; keep it out of the
// dashboard and server layout bundles. Until it loads (or if the chunk fails) the raw text is
// shown, so an announcement never appears without its message.
const ReactMarkdown = lazy(() => import('react-markdown'));

function AnnouncementMessage({ markdown }: { markdown: string }) {
    const plain = <p className='whitespace-pre-line'>{markdown}</p>;
    return (
        <ChunkErrorBoundary fallback={() => plain}>
            <Suspense fallback={plain}>
                <ReactMarkdown>{markdown}</ReactMarkdown>
            </Suspense>
        </ChunkErrorBoundary>
    );
}

export function AnnouncementBanner({
    serverId,
    compact = false,
    initialNotifications,
}: {
    serverId?: number | null;
    /** Dashboard side column: tighter cards, no outer margin. */
    compact?: boolean;
    /**
     * Announcements fetched on the server for the first paint. Used until the client fetch
     * finishes, so the banner is in the HTML instead of pushing the page down after load.
     */
    initialNotifications?: Notification[] | null;
} = {}) {
    const { notifications: liveNotifications, loading, dismissNotification } = useNotifications();
    const { t } = useTranslation();
    const notifications = loading && initialNotifications ? initialNotifications : liveNotifications;

    const visibleNotifications =
        serverId != null ? notifications.filter((n) => n.server_id == null || n.server_id === serverId) : notifications;

    if (visibleNotifications.length === 0) return null;

    const getTypeStyles = (type: Notification['type']) => {
        switch (type) {
            case 'success':
                return 'border-emerald-500/25 [&_.fp-ann-icon]:text-emerald-500';
            case 'warning':
                return 'border-amber-500/30 [&_.fp-ann-icon]:text-amber-500';
            case 'error':
            case 'danger':
                return 'border-red-500/30 [&_.fp-ann-icon]:text-red-500';
            case 'info':
            default:
                return 'border-border [&_.fp-ann-icon]:text-sky-500';
        }
    };

    const getTypeIcon = (type: Notification['type']) => {
        switch (type) {
            case 'success':
                return CheckCircle;
            case 'warning':
                return AlertTriangle;
            case 'error':
            case 'danger':
                return AlertOctagon;
            case 'info':
            default:
                return Megaphone;
        }
    };

    return (
        <div className={compact ? 'space-y-3' : 'mb-6 space-y-4'}>
            {visibleNotifications.map((notification) => {
                const Icon = getTypeIcon(notification.type);
                const styles = getTypeStyles(notification.type);

                return (
                    <div
                        key={notification.id}
                        className={cn(
                            'fp-surface relative overflow-hidden rounded-lg border',
                            compact ? 'p-3' : 'p-4',
                            styles,
                        )}
                    >
                        <div className='flex items-start justify-between gap-4'>
                            <div className='flex-1'>
                                <div className='mb-1 flex items-center gap-2'>
                                    <Icon className='fp-ann-icon h-4 w-4' />
                                    <h3 className={cn('text-sm font-semibold')}>{notification.title}</h3>
                                </div>
                                <div className='prose prose-sm dark:prose-invert prose-p:my-0 prose-headings:my-1 prose-a:text-inherit prose-a:underline text-muted-foreground max-w-none pl-6 text-sm'>
                                    <AnnouncementMessage markdown={notification.message_markdown} />
                                </div>
                            </div>

                            {notification.is_dismissible && !notification.is_sticky && (
                                <button
                                    onClick={() => dismissNotification(notification.id)}
                                    className='dark:hover:bg-foreground/[0.04] shrink-0 rounded-lg p-1 transition-colors hover:bg-black/5'
                                    aria-label={t('common.dismiss')}
                                >
                                    <X className='h-4 w-4 opacity-70' />
                                </button>
                            )}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
