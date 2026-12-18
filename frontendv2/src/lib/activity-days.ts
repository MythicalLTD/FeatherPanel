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

import { parseApiDate } from '@/lib/dateUtils';

type Translate = (key: string, params?: Record<string, string>) => string;

/** Calendar day of an API timestamp in local time, for grouping a feed by day. Empty when unparsable. */
export function activityDayKey(value?: string | null): string {
    const date = parseApiDate(value ?? undefined);
    if (!date) return '';
    return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;
}

/** "Today", "Yesterday" or a long date for a day header in an activity feed. */
export function activityDayLabel(value: string | null | undefined, t: Translate): string {
    const date = parseApiDate(value ?? undefined);
    if (!date) return '-';
    const now = new Date();
    const yesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
    const key = activityDayKey(value);
    if (key === activityDayKey(now.toISOString())) return t('serverActivities.day.today');
    if (key === activityDayKey(yesterday.toISOString())) return t('serverActivities.day.yesterday');
    return new Intl.DateTimeFormat(undefined, {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: date.getFullYear() === now.getFullYear() ? undefined : 'numeric',
    }).format(date);
}

/** Hour and minute of an API timestamp, for rows under a day header. */
export function activityClockTime(value?: string | null): string {
    const date = parseApiDate(value ?? undefined);
    if (!date) return '-';
    return new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit' }).format(date);
}
