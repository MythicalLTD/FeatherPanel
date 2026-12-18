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

export interface CronParts {
    cron_minute: string;
    cron_hour: string;
    cron_day_of_month: string;
    cron_month: string;
    cron_day_of_week: string;
}

type Translate = (key: string, params?: Record<string, string>) => string;

const isNum = (v: string) => /^\d{1,2}$/.test(v);
const step = (v: string) => /^\*\/(\d{1,2})$/.exec(v)?.[1] ?? null;
const pad = (v: string) => v.padStart(2, '0');

function weekday(day: string, locale?: string): string {
    // 1 January 2023 was a Sunday, so day 0..6 lands on Sunday..Saturday.
    const n = Number(day) % 7;
    return new Intl.DateTimeFormat(locale, { weekday: 'long' }).format(new Date(2023, 0, 1 + n));
}

/**
 * Plain-language summary of the common cron shapes ("Every day at 04:00"). Returns null for
 * anything more involved, so callers can fall back to the raw expression.
 */
export function describeCronParts(parts: CronParts, t: Translate, locale?: string): string | null {
    const { cron_minute: m, cron_hour: h, cron_day_of_month: dom, cron_month: mon, cron_day_of_week: dow } = parts;
    if (mon !== '*') return null;
    const time = isNum(m) && isNum(h) ? `${pad(h)}:${pad(m)}` : null;

    if (m === '*' && h === '*' && dom === '*' && dow === '*') return t('serverSchedules.cronText.every_minute');
    const minuteStep = step(m);
    if (minuteStep && h === '*' && dom === '*' && dow === '*')
        return t('serverSchedules.cronText.every_minutes', { n: minuteStep });
    const hourStep = step(h);
    if (hourStep && isNum(m) && dom === '*' && dow === '*')
        return t('serverSchedules.cronText.every_hours', { n: hourStep, minute: pad(m) });
    if (isNum(m) && h === '*' && dom === '*' && dow === '*')
        return t('serverSchedules.cronText.hourly', { minute: pad(m) });
    if (!time) return null;
    if (dom === '*' && dow === '*') return t('serverSchedules.cronText.daily', { time });
    if (dom === '*' && /^\d$/.test(dow))
        return t('serverSchedules.cronText.weekly', { day: weekday(dow, locale), time });
    if (dom === '*' && dow === '1-5') return t('serverSchedules.cronText.weekdays', { time });
    if (isNum(dom) && dow === '*') return t('serverSchedules.cronText.monthly', { day: dom, time });
    return null;
}
