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

import type { LucideIcon } from 'lucide-react';
import {
    Power,
    Terminal,
    SquareTerminal,
    Variable,
    GitBranch,
    GitMerge,
    CornerDownRight,
    CircleSlash,
    Timer,
    ScrollText,
    FilePen,
    Copy,
    Trash2,
    FileArchive,
    Download,
    Replace,
    SlidersHorizontal,
    Globe,
    Archive,
} from 'lucide-react';
import type { Task } from '@/types/server';

/** Step types that store a JSON payload (Schedules 2.0). Classic actions keep their plain payloads. */
export const PROGRAMMABLE_ACTIONS = [
    'set_variable',
    'if',
    'else_if',
    'else',
    'end_if',
    'wait_for_state',
    'wait_for_console_line',
    'http_request',
    'file_write',
    'file_copy',
    'file_delete',
    'file_compress',
    'file_pull',
    'file_patch',
    'update_startup_variable',
] as const;

export type ProgrammableAction = (typeof PROGRAMMABLE_ACTIONS)[number];

export const CONTROL_FLOW_ACTIONS: readonly string[] = ['if', 'else_if', 'else', 'end_if'];

export const SERVER_STATES = ['running', 'offline', 'starting', 'stopping'] as const;

export const BUILTIN_VARIABLES = ['server_name', 'server_uuid', 'schedule_name', 'now', 'timestamp', 'date', 'time'];

export const ARCHIVE_EXTENSIONS = ['tar.gz', 'zip', 'tar.bz2', 'tar.xz', 'tgz'];

export const HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

export const MAX_WAIT_SECONDS = 600;
export const MAX_HTTP_TIMEOUT = 30;

export function isProgrammableAction(action: string): action is ProgrammableAction {
    return (PROGRAMMABLE_ACTIONS as readonly string[]).includes(action);
}

export function isControlFlowAction(action: string): boolean {
    return CONTROL_FLOW_ACTIONS.includes(action);
}

export type StepCategory = 'power' | 'flow' | 'wait' | 'files' | 'startup' | 'maintenance';

export const STEP_CATEGORIES: StepCategory[] = ['power', 'flow', 'wait', 'files', 'startup', 'maintenance'];

export interface StepDefinition {
    action: string;
    category: StepCategory;
    icon: LucideIcon;
    /** Variables the step sets for later steps. */
    outputs: string[];
}

/** Every step type the picker offers; container_shell is filtered out by the page when unavailable. */
export const STEP_DEFINITIONS: StepDefinition[] = [
    { action: 'power', category: 'power', icon: Power, outputs: [] },
    { action: 'command', category: 'power', icon: Terminal, outputs: [] },
    { action: 'container_shell', category: 'power', icon: SquareTerminal, outputs: [] },
    { action: 'set_variable', category: 'flow', icon: Variable, outputs: [] },
    { action: 'if', category: 'flow', icon: GitBranch, outputs: [] },
    { action: 'else_if', category: 'flow', icon: CornerDownRight, outputs: [] },
    { action: 'else', category: 'flow', icon: CircleSlash, outputs: [] },
    { action: 'end_if', category: 'flow', icon: GitMerge, outputs: [] },
    { action: 'wait_for_state', category: 'wait', icon: Timer, outputs: ['last_state', 'wait_timed_out'] },
    {
        action: 'wait_for_console_line',
        category: 'wait',
        icon: ScrollText,
        outputs: ['console_line', 'match', 'match_1', 'wait_timed_out'],
    },
    { action: 'file_write', category: 'files', icon: FilePen, outputs: [] },
    { action: 'file_copy', category: 'files', icon: Copy, outputs: [] },
    { action: 'file_delete', category: 'files', icon: Trash2, outputs: [] },
    { action: 'file_compress', category: 'files', icon: FileArchive, outputs: ['archive_name'] },
    { action: 'file_pull', category: 'files', icon: Download, outputs: [] },
    { action: 'file_patch', category: 'files', icon: Replace, outputs: ['patch_replacements'] },
    { action: 'update_startup_variable', category: 'startup', icon: SlidersHorizontal, outputs: [] },
    {
        action: 'http_request',
        category: 'startup',
        icon: Globe,
        outputs: ['http_status', 'http_ok', 'http_body', 'last_status'],
    },
    { action: 'backup', category: 'maintenance', icon: Archive, outputs: [] },
];

/** Variables every step can read: built-ins plus the result of the previous step. */
export const ALWAYS_AVAILABLE_VARIABLES = [...BUILTIN_VARIABLES, 'last_result', 'last_error'];

export function stepDefinition(action: string): StepDefinition | undefined {
    return STEP_DEFINITIONS.find((d) => d.action === action || (action === 'database_backup' && d.action === 'backup'));
}

// ---------------------------------------------------------------------------------------------
// Conditions
// ---------------------------------------------------------------------------------------------

export type ConditionSubject = 'variable' | 'state' | 'cpu_percent' | 'memory_percent' | 'disk_percent';
export type ConditionOperator =
    | 'eq'
    | 'neq'
    | 'gt'
    | 'gte'
    | 'lt'
    | 'lte'
    | 'contains'
    | 'not_contains'
    | 'matches'
    | 'not_matches'
    | 'empty'
    | 'not_empty';

export interface ConditionRule {
    subject: ConditionSubject;
    operator: ConditionOperator;
    value: string;
    variable?: string;
    case_insensitive?: boolean;
}

export interface ConditionGroup {
    match: 'all' | 'any';
    rules: ConditionRule[];
}

export const MAX_CONDITION_RULES = 20;

export const CONDITION_SUBJECTS: ConditionSubject[] = [
    'variable',
    'state',
    'cpu_percent',
    'memory_percent',
    'disk_percent',
];

export function operatorsFor(subject: ConditionSubject): ConditionOperator[] {
    if (subject === 'state') return ['eq', 'neq'];
    if (subject === 'variable') {
        return [
            'eq',
            'neq',
            'gt',
            'gte',
            'lt',
            'lte',
            'contains',
            'not_contains',
            'matches',
            'not_matches',
            'empty',
            'not_empty',
        ];
    }
    return ['gt', 'gte', 'lt', 'lte', 'eq', 'neq'];
}

export function operatorNeedsValue(operator: ConditionOperator): boolean {
    return operator !== 'empty' && operator !== 'not_empty';
}

export function defaultRule(subject: ConditionSubject): ConditionRule {
    if (subject === 'state') return { subject, operator: 'eq', value: 'running' };
    if (subject === 'variable') return { subject, operator: 'eq', value: '', variable: '' };
    return { subject, operator: 'gt', value: '80' };
}

export function emptyConditionGroup(subject: ConditionSubject = 'variable'): ConditionGroup {
    return { match: 'all', rules: [defaultRule(subject)] };
}

export function parseConditionGroup(raw: unknown): ConditionGroup | null {
    let value = raw;
    if (typeof value === 'string') {
        if (value.trim() === '') return null;
        try {
            value = JSON.parse(value);
        } catch {
            return null;
        }
    }
    if (!value || typeof value !== 'object') return null;
    const group = value as Partial<ConditionGroup>;
    if (!Array.isArray(group.rules) || group.rules.length === 0) return null;
    return {
        match: group.match === 'any' ? 'any' : 'all',
        rules: group.rules.map((r) => ({
            subject: (r.subject ?? 'variable') as ConditionSubject,
            operator: (r.operator ?? 'eq') as ConditionOperator,
            value: r.value === undefined || r.value === null ? '' : String(r.value),
            ...(r.subject === 'variable' ? { variable: r.variable ?? '' } : {}),
            ...(r.case_insensitive ? { case_insensitive: true } : {}),
        })),
    };
}

/** Client-side check mirroring the backend rules; returns an i18n key or null. */
export function validateConditionGroup(group: ConditionGroup, allowVariables: boolean): string | null {
    if (group.rules.length === 0) return 'serverTasks.steps.errors.noRules';
    for (const rule of group.rules) {
        if (rule.subject === 'variable') {
            if (!allowVariables) return 'serverTasks.steps.errors.invalidSubject';
            if (!isValidVariableName(rule.variable ?? '')) return 'serverTasks.steps.errors.variableName';
        }
        if (['cpu_percent', 'memory_percent', 'disk_percent'].includes(rule.subject)) {
            const n = Number(rule.value);
            if (rule.value.trim() === '' || Number.isNaN(n) || n < 0 || n > 10000) {
                return 'serverTasks.steps.errors.percentage';
            }
        }
        if ((rule.operator === 'matches' || rule.operator === 'not_matches') && rule.value.trim() === '') {
            return 'serverTasks.steps.errors.patternRequired';
        }
    }
    return null;
}

// ---------------------------------------------------------------------------------------------
// Payloads
// ---------------------------------------------------------------------------------------------

export type StepPayload = Record<string, unknown>;

export function isValidVariableName(name: string): boolean {
    return /^[A-Za-z_][A-Za-z0-9_]{0,63}$/.test(name);
}

export function defaultStepPayload(action: string): StepPayload {
    switch (action) {
        case 'set_variable':
            return { name: '', mode: 'set', value: '' };
        case 'if':
        case 'else_if':
            return { conditions: emptyConditionGroup() };
        case 'else':
        case 'end_if':
            return {};
        case 'wait_for_state':
            return { state: 'running', timeout: 60, on_timeout: 'fail' };
        case 'wait_for_console_line':
            return {
                pattern: '',
                mode: 'contains',
                case_insensitive: false,
                timeout: 60,
                on_timeout: 'fail',
                include_recent: false,
            };
        case 'http_request':
            return {
                method: 'POST',
                url: '',
                headers: [],
                body_type: 'json',
                body: '',
                timeout: 10,
                fail_on_error: true,
            };
        case 'file_write':
            return { path: '', content: '', mode: 'overwrite' };
        case 'file_copy':
            return { source: '', destination: '', name: '', overwrite: false };
        case 'file_delete':
            return { paths: [''], use_trash: true };
        case 'file_compress':
            return { root: '/', files: [''], name: '', extension: 'tar.gz' };
        case 'file_pull':
            return { url: '', directory: '/', file_name: '' };
        case 'file_patch':
            return { path: '', mode: 'replace', search: '', replace: '', fail_if_unchanged: false };
        case 'update_startup_variable':
            return { variable: '', value: '' };
        default:
            return {};
    }
}

/** Reads a stored payload; unknown keys are kept, missing ones get their defaults. */
export function parseStepPayload(action: string, raw: string | null | undefined): StepPayload {
    const defaults = defaultStepPayload(action);
    if (!raw) return defaults;
    try {
        const parsed = JSON.parse(raw);
        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return defaults;
        const merged: StepPayload = { ...defaults, ...parsed };
        if (action === 'if' || action === 'else_if') {
            merged.conditions = parseConditionGroup(parsed.conditions ?? parsed) ?? emptyConditionGroup();
        }
        return merged;
    } catch {
        return defaults;
    }
}

function str(p: StepPayload, key: string): string {
    const v = p[key];
    return v === undefined || v === null ? '' : String(v);
}

function list(p: StepPayload, key: string): string[] {
    const v = p[key];
    return Array.isArray(v) ? v.map((x) => String(x)) : [];
}

/** Drops empty list rows before saving. */
export function serializeStepPayload(action: string, p: StepPayload): string {
    const out: StepPayload = { ...p };
    if (action === 'file_delete')
        out.paths = list(p, 'paths')
            .map((s) => s.trim())
            .filter(Boolean);
    if (action === 'file_compress')
        out.files = list(p, 'files')
            .map((s) => s.trim())
            .filter(Boolean);
    if (action === 'http_request' && Array.isArray(p.headers)) {
        out.headers = (p.headers as { name?: string; value?: string }[])
            .filter((h) => (h.name ?? '').trim() !== '')
            .map((h) => ({ name: (h.name ?? '').trim(), value: h.value ?? '' }));
    }
    return JSON.stringify(out);
}

function hasTraversal(path: string): boolean {
    return path.split(/[\\/]+/).some((part) => part === '..');
}

/** Light client-side validation; the backend validates everything again. Returns an i18n key or null. */
export function validateStepPayload(action: string, p: StepPayload): string | null {
    switch (action) {
        case 'set_variable': {
            const name = str(p, 'name');
            if (!isValidVariableName(name)) return 'serverTasks.steps.errors.variableName';
            if (BUILTIN_VARIABLES.includes(name)) return 'serverTasks.steps.errors.reservedVariable';
            const mode = str(p, 'mode');
            if ((mode === 'increment' || mode === 'decrement') && str(p, 'value') !== '') {
                const v = str(p, 'value');
                if (!v.includes('{{') && Number.isNaN(Number(v))) return 'serverTasks.steps.errors.number';
            }
            if (mode === 'regex_extract' && str(p, 'pattern') === '') return 'serverTasks.steps.errors.patternRequired';
            return null;
        }
        case 'if':
        case 'else_if':
            return validateConditionGroup((p.conditions as ConditionGroup) ?? emptyConditionGroup(), true);
        case 'wait_for_console_line':
            if (str(p, 'pattern').trim() === '') return 'serverTasks.steps.errors.patternRequired';
            return null;
        case 'http_request': {
            const url = str(p, 'url').trim();
            if (url === '') return 'serverTasks.steps.errors.urlRequired';
            if (!url.includes('{{') && !/^https?:\/\/[^\s/]+/i.test(url)) return 'serverTasks.steps.errors.url';
            if (str(p, 'body_type') === 'json' && str(p, 'body').trim() !== '' && !str(p, 'body').includes('{{')) {
                try {
                    JSON.parse(str(p, 'body'));
                } catch {
                    return 'serverTasks.steps.errors.json';
                }
            }
            return null;
        }
        case 'file_write':
        case 'file_patch':
            if (str(p, 'path').trim() === '') return 'serverTasks.steps.errors.pathRequired';
            if (hasTraversal(str(p, 'path'))) return 'serverTasks.steps.errors.traversal';
            if (action === 'file_patch') {
                if (str(p, 'search') === '') return 'serverTasks.steps.errors.searchRequired';
            }
            return null;
        case 'file_copy':
            if (str(p, 'source').trim() === '') return 'serverTasks.steps.errors.pathRequired';
            if (hasTraversal(str(p, 'source')) || hasTraversal(str(p, 'destination')))
                return 'serverTasks.steps.errors.traversal';
            return null;
        case 'file_delete':
        case 'file_compress': {
            const paths = list(p, action === 'file_delete' ? 'paths' : 'files').filter((s) => s.trim() !== '');
            if (paths.length === 0) return 'serverTasks.steps.errors.pathRequired';
            if (paths.some(hasTraversal)) return 'serverTasks.steps.errors.traversal';
            return null;
        }
        case 'file_pull': {
            const url = str(p, 'url').trim();
            if (url === '') return 'serverTasks.steps.errors.urlRequired';
            if (!url.includes('{{') && !/^https?:\/\/[^\s/]+/i.test(url)) return 'serverTasks.steps.errors.url';
            if (hasTraversal(str(p, 'directory'))) return 'serverTasks.steps.errors.traversal';
            return null;
        }
        case 'update_startup_variable':
            if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(str(p, 'variable'))) return 'serverTasks.steps.errors.envName';
            return null;
        default:
            return null;
    }
}

/** Returns the error text of a JavaScript regex (close to the PCRE syntax the server uses), or null. */
/** PCRE writes named groups as (?P<name>...); JavaScript only knows (?<name>...). */
function toJsPattern(pattern: string): string {
    return pattern.replace(/\(\?P<([A-Za-z_][A-Za-z0-9_]*)>/g, '(?<$1>');
}

export function regexError(pattern: string): string | null {
    if (pattern === '') return '';
    try {
        new RegExp(toJsPattern(pattern));
        return null;
    } catch (e) {
        return e instanceof Error ? e.message : String(e);
    }
}

export interface RegexTestResult {
    error: string | null;
    matched: boolean;
    groups: { name: string; value: string }[];
}

export function testRegex(pattern: string, sample: string, caseInsensitive: boolean): RegexTestResult {
    if (pattern === '') return { error: null, matched: false, groups: [] };
    let re: RegExp;
    try {
        re = new RegExp(toJsPattern(pattern), caseInsensitive ? 'i' : '');
    } catch (e) {
        return { error: e instanceof Error ? e.message : String(e), matched: false, groups: [] };
    }
    const m = re.exec(sample);
    if (!m) return { error: null, matched: false, groups: [] };
    const groups: { name: string; value: string }[] = [{ name: 'match', value: m[0] }];
    for (let i = 1; i < m.length; i++) groups.push({ name: 'match_' + i, value: m[i] ?? '' });
    for (const [k, v] of Object.entries(m.groups ?? {})) groups.push({ name: k, value: v ?? '' });
    return { error: null, matched: true, groups };
}

/** Named groups and numbered captures the pattern makes available as variables. */
export function regexCaptureNames(pattern: string): string[] {
    const names: string[] = ['match'];
    try {
        const count = (new RegExp('(?:' + toJsPattern(pattern) + ')|').exec('') ?? ['']).length - 1;
        for (let i = 1; i <= Math.min(count, 9); i++) names.push('match_' + i);
    } catch {
        return names;
    }
    for (const m of pattern.matchAll(/\(\?P?<([A-Za-z_][A-Za-z0-9_]*)>/g)) names.push(m[1]);
    return names;
}

// ---------------------------------------------------------------------------------------------
// Task list helpers
// ---------------------------------------------------------------------------------------------

/** Indentation depth of each task (by id) from the if / else_if / else / end_if blocks. */
export function computeStepDepths(tasks: Task[]): Map<number, number> {
    const depths = new Map<number, number>();
    let depth = 0;
    for (const task of tasks) {
        if (task.action === 'if') {
            depths.set(task.id, depth);
            depth++;
        } else if (task.action === 'else_if' || task.action === 'else') {
            depths.set(task.id, Math.max(0, depth - 1));
        } else if (task.action === 'end_if') {
            depth = Math.max(0, depth - 1);
            depths.set(task.id, depth);
        } else {
            depths.set(task.id, depth);
        }
    }
    return depths;
}

/** Variables set by set_variable / regex captures in the steps before the given sequence. */
export function variablesBefore(tasks: Task[], sequenceId: number | null): string[] {
    const names = new Set<string>();
    for (const task of tasks) {
        if (sequenceId !== null && task.sequence_id >= sequenceId) continue;
        const def = stepDefinition(task.action);
        def?.outputs.forEach((o) => names.add(o));
        if (task.action === 'set_variable') {
            const p = parseStepPayload(task.action, task.payload);
            const name = str(p, 'name');
            if (name) names.add(name);
            if (str(p, 'mode') === 'regex_extract') names.add(name);
        }
        if (task.action === 'wait_for_console_line') {
            const p = parseStepPayload(task.action, task.payload);
            if (str(p, 'mode') === 'regex') regexCaptureNames(str(p, 'pattern')).forEach((n) => names.add(n));
        }
    }
    return [...names];
}

export function conditionRuleCount(task: Task): number {
    if (task.action !== 'if' && task.action !== 'else_if') return 0;
    const p = parseStepPayload(task.action, task.payload);
    return (p.conditions as ConditionGroup | undefined)?.rules.length ?? 0;
}

type Translate = (key: string, params?: Record<string, string>) => string;

function formatRule(rule: ConditionRule, t: Translate): string {
    const subject =
        rule.subject === 'variable'
            ? '{{' + (rule.variable ?? '') + '}}'
            : t(`serverTasks.steps.subjects.${rule.subject}`);
    const op = t(`serverTasks.steps.operatorSymbols.${rule.operator}`);
    return operatorNeedsValue(rule.operator) ? subject + ' ' + op + ' ' + rule.value : subject + ' ' + op;
}

export function formatConditionGroup(group: ConditionGroup | null | undefined, t: Translate): string {
    if (!group || group.rules.length === 0) return '';
    const joiner = ' ' + t(group.match === 'any' ? 'serverTasks.steps.or' : 'serverTasks.steps.and') + ' ';
    return group.rules.map((r) => formatRule(r, t)).join(joiner);
}

/** One-line summary of a programmable step for the task list. */
export function formatStepSummary(action: string, raw: string, t: Translate): string {
    const p = parseStepPayload(action, raw);
    switch (action) {
        case 'set_variable': {
            const mode = str(p, 'mode');
            const name = str(p, 'name');
            if (mode === 'increment') return name + ' += ' + (str(p, 'value') || '1');
            if (mode === 'decrement') return name + ' -= ' + (str(p, 'value') || '1');
            if (mode === 'append') return name + ' .= ' + str(p, 'value');
            if (mode === 'regex_extract') return name + ' = /' + str(p, 'pattern') + '/ (' + str(p, 'value') + ')';
            return name + ' = ' + str(p, 'value');
        }
        case 'if':
        case 'else_if':
            return formatConditionGroup(p.conditions as ConditionGroup, t);
        case 'else':
        case 'end_if':
            return '';
        case 'wait_for_state':
            return t('serverTasks.steps.summary.waitState', {
                state: t(`serverTasks.steps.states.${str(p, 'state')}`),
                timeout: str(p, 'timeout'),
            });
        case 'wait_for_console_line':
            return (
                (str(p, 'mode') === 'regex' ? '/' + str(p, 'pattern') + '/' : '"' + str(p, 'pattern') + '"') +
                ' · ' +
                str(p, 'timeout') +
                's'
            );
        case 'http_request':
            return str(p, 'method') + ' ' + str(p, 'url');
        case 'file_write':
            return (str(p, 'mode') === 'append' ? '>> ' : '> ') + str(p, 'path');
        case 'file_copy':
            return (
                str(p, 'source') + ' → ' + (str(p, 'destination') || '.') + (str(p, 'name') ? '/' + str(p, 'name') : '')
            );
        case 'file_delete':
            return list(p, 'paths').join(', ');
        case 'file_compress':
            return list(p, 'files').join(', ') + ' → ' + (str(p, 'name') || '*') + '.' + str(p, 'extension');
        case 'file_pull':
            return str(p, 'url') + ' → ' + str(p, 'directory');
        case 'file_patch':
            return (
                str(p, 'path') +
                ': ' +
                (str(p, 'mode') === 'regex' ? '/' + str(p, 'search') + '/' : '"' + str(p, 'search') + '"')
            );
        case 'update_startup_variable':
            return str(p, 'variable') + ' = ' + str(p, 'value');
        default:
            return raw;
    }
}

// ---------------------------------------------------------------------------------------------
// Schedule runs
// ---------------------------------------------------------------------------------------------

export interface ScheduleRunStep {
    task_id: number;
    sequence_id: number;
    action: string;
    status: 'success' | 'failed' | 'skipped';
    message: string;
    branch?: string | null;
    started_at?: string;
    duration_ms?: number;
    details?: Record<string, unknown>;
}

export interface ScheduleRun {
    id: number;
    schedule_id: number;
    server_id: number;
    status: 'running' | 'waiting' | 'completed' | 'partial' | 'failed' | 'skipped' | 'cancelled';
    reason: string | null;
    steps_total: number;
    steps_ok: number;
    steps_failed: number;
    steps_skipped: number;
    trace: ScheduleRunStep[];
    variables: Record<string, string>;
    started_at: string | null;
    finished_at: string | null;
    duration_ms: number | null;
    created_at: string;
}

// ---------------------------------------------------------------------------------------------
// Cron presets
// ---------------------------------------------------------------------------------------------

export interface CronPreset {
    id: string;
    minute: string;
    hour: string;
    dayOfMonth: string;
    month: string;
    dayOfWeek: string;
}

export const CRON_PRESETS: CronPreset[] = [
    { id: 'every5', minute: '*/5', hour: '*', dayOfMonth: '*', month: '*', dayOfWeek: '*' },
    { id: 'hourly', minute: '0', hour: '*', dayOfMonth: '*', month: '*', dayOfWeek: '*' },
    { id: 'daily', minute: '0', hour: '4', dayOfMonth: '*', month: '*', dayOfWeek: '*' },
    { id: 'weekdays', minute: '0', hour: '6', dayOfMonth: '*', month: '*', dayOfWeek: '1-5' },
    { id: 'weeklyMonday', minute: '0', hour: '4', dayOfMonth: '*', month: '*', dayOfWeek: '1' },
    { id: 'weeklySunday', minute: '0', hour: '3', dayOfMonth: '*', month: '*', dayOfWeek: '0' },
    { id: 'weekend', minute: '0', hour: '10', dayOfMonth: '*', month: '*', dayOfWeek: '6,0' },
    { id: 'monthly', minute: '0', hour: '4', dayOfMonth: '1', month: '*', dayOfWeek: '*' },
];
