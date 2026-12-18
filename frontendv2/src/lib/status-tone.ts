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

/**
 * One status vocabulary for every resource the panel shows (servers, VDS, WebSpaces,
 * daemons, jobs). Colour lives in a small dot; the pill stays neutral so a list of
 * statuses reads calmly. Only problem states tint the label.
 */
export type StatusTone = 'success' | 'progress' | 'warning' | 'danger' | 'neutral' | 'info';

const TONE_BY_STATUS: Record<string, StatusTone> = {
    running: 'success',
    online: 'success',
    active: 'success',
    healthy: 'success',
    ok: 'success',
    success: 'success',
    succeeded: 'success',
    completed: 'success',
    installed: 'success',
    published: 'success',
    sent: 'success',
    delivered: 'success',
    resolved: 'success',
    enabled: 'success',

    starting: 'progress',
    installing: 'progress',
    reinstalling: 'progress',
    transferring: 'progress',
    restoring: 'progress',
    pending: 'progress',
    queued: 'progress',
    processing: 'progress',
    in_progress: 'progress',
    checking: 'progress',
    creating: 'progress',
    waiting: 'progress',
    deleting: 'warning',
    partial: 'warning',

    stopping: 'warning',
    degraded: 'warning',
    warning: 'warning',
    expiring: 'warning',
    draft: 'warning',

    error: 'danger',
    failed: 'danger',
    suspended: 'danger',
    unhealthy: 'danger',
    down: 'danger',
    expired: 'danger',
    banned: 'danger',

    unsupported: 'info',

    stopped: 'neutral',
    // Wings reports a stopped server as "offline": that is a resting state, not a fault.
    offline: 'neutral',
    unknown: 'neutral',
    unreachable: 'neutral',
    inactive: 'neutral',
    disabled: 'neutral',
    archived: 'neutral',
    closed: 'neutral',
    skipped: 'neutral',
    cancelled: 'neutral',
    paused: 'neutral',
};

export function statusTone(status: string | null | undefined): StatusTone {
    if (!status) return 'neutral';
    const key = status.toLowerCase();
    if (TONE_BY_STATUS[key]) return TONE_BY_STATUS[key];
    if (key.endsWith('_failed') || key.endsWith('_error')) return 'danger';
    return 'neutral';
}

export const STATUS_TONE_DOT: Record<StatusTone, string> = {
    success: 'bg-emerald-500',
    progress: 'bg-sky-500',
    warning: 'bg-amber-500',
    danger: 'bg-red-500',
    info: 'bg-sky-500',
    neutral: 'bg-muted-foreground/50',
};

/** Label colour: only problems stand out, everything else stays in the foreground. */
export const STATUS_TONE_TEXT: Record<StatusTone, string> = {
    success: 'text-foreground',
    progress: 'text-foreground',
    warning: 'text-amber-700 dark:text-amber-400',
    danger: 'text-red-600 dark:text-red-400',
    info: 'text-foreground',
    neutral: 'text-muted-foreground',
};

/** Transitional states pulse softly; everything else is still. */
export function statusIsTransient(status: string | null | undefined): boolean {
    return statusTone(status) === 'progress' || status === 'stopping';
}

/** Classes for a status pill whose markup already exists (border, padding): neutral outline, toned label. */
export function statusPillClass(status: string | null | undefined): string {
    return `border-border bg-transparent ${STATUS_TONE_TEXT[statusTone(status)]}`;
}

/** The three states a colour can stand for in a list. Anything else is shown without colour. */
export type ColourTone = 'good' | 'warning' | 'critical';

export const COLOUR_TONE_DOT: Record<ColourTone, string> = {
    good: 'bg-emerald-500',
    warning: 'bg-amber-500',
    critical: 'bg-red-500',
};

export const COLOUR_TONE_TEXT: Record<ColourTone, string> = {
    good: 'text-emerald-600 dark:text-emerald-400',
    warning: 'text-amber-600 dark:text-amber-400',
    critical: 'text-red-600 dark:text-red-400',
};

/**
 * Pages often describe a badge or icon tile with Tailwind colour classes ("bg-red-500/10 text-red-700").
 * This reads the colour family back, so shared components can show every page's status the same
 * quiet way (a dot or a tinted icon) instead of a different tinted pill per page. Blues, purples and
 * the primary colour mark categories, not states, and return null.
 */
export function toneFromClasses(className?: string | null): ColourTone | null {
    if (!className) return null;
    if (/\b(?:bg|text|border)-(?:emerald|green|lime|teal)-/.test(className)) return 'good';
    if (/\b(?:bg|text|border)-(?:amber|yellow|orange)-/.test(className)) return 'warning';
    if (/\b(?:bg|text|border)-(?:red|rose)-|\b(?:bg|text|border)-destructive\b/.test(className)) return 'critical';
    return null;
}

/** Colour utilities a page may pass for a status, in any variant ("dark:text-red-400", "bg-sky-500/10"). */
const COLOUR_CLASS =
    /^(?:[a-z-]+:)*(?:bg|text|border)-(?:emerald|green|lime|teal|amber|yellow|orange|red|rose|sky|blue|cyan|indigo|violet|purple|fuchsia|pink|primary|destructive)(?:-\d{2,3})?(?:\/[\d.[\]]+)?$/;

/** Drops colour utilities from a class list and keeps the rest (size, radius, layout). */
export function stripColourClasses(className?: string | null): string | undefined {
    return className
        ?.split(/\s+/)
        .filter((token) => token && !COLOUR_CLASS.test(token))
        .join(' ');
}
