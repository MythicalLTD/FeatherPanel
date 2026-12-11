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

import * as React from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { Button } from '@/components/featherui/Button';
import { Label } from '@/components/ui/label';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { CheckboxField } from '@/components/ui/checkbox';
import { ConditionGroupEditor } from './ConditionGroupEditor';
import { RegexTester, VariableHints } from './StepHelpers';
import {
    ARCHIVE_EXTENSIONS,
    HTTP_METHODS,
    MAX_HTTP_TIMEOUT,
    MAX_WAIT_SECONDS,
    SERVER_STATES,
    emptyConditionGroup,
    regexCaptureNames,
    type ConditionGroup,
    type StepPayload,
} from './schedule-steps';

interface StepPayloadFieldsProps {
    action: string;
    value: StepPayload;
    onChange: (value: StepPayload) => void;
    /** Variables available to this step ({{name}}). */
    variables: string[];
    disabled?: boolean;
}

function FieldLabel({ children, required }: { children: React.ReactNode; required?: boolean }) {
    return (
        <Label className='text-muted-foreground ml-1 text-[9px] font-black tracking-[0.2em] uppercase'>
            {children}
            {required && <span className='text-primary'> *</span>}
        </Label>
    );
}

function Help({ children }: { children: React.ReactNode }) {
    return <p className='text-muted-foreground ml-1 text-xs'>{children}</p>;
}

function Field({
    label,
    help,
    required,
    children,
}: {
    label: string;
    help?: string;
    required?: boolean;
    children: React.ReactNode;
}) {
    return (
        <div className='space-y-2.5'>
            <FieldLabel required={required}>{label}</FieldLabel>
            {children}
            {help && <Help>{help}</Help>}
        </div>
    );
}

function ListEditor({
    values,
    onChange,
    placeholder,
    addLabel,
    removeLabel,
    disabled,
}: {
    values: string[];
    onChange: (values: string[]) => void;
    placeholder: string;
    addLabel: string;
    removeLabel: string;
    disabled?: boolean;
}) {
    const rows = values.length === 0 ? [''] : values;
    return (
        <div className='space-y-2'>
            {rows.map((v, i) => (
                <div key={i} className='flex items-center gap-2'>
                    <Input
                        value={v}
                        onChange={(e) => onChange(rows.map((x, j) => (j === i ? e.target.value : x)))}
                        placeholder={placeholder}
                        className='font-mono'
                        disabled={disabled}
                    />
                    <Button
                        type='button'
                        size='sm'
                        variant='ghost'
                        className='h-8 w-8 shrink-0 p-0'
                        disabled={disabled || rows.length <= 1}
                        onClick={() => onChange(rows.filter((_, j) => j !== i))}
                        aria-label={removeLabel}
                    >
                        <Trash2 className='h-3.5 w-3.5' />
                    </Button>
                </div>
            ))}
            <Button
                type='button'
                size='sm'
                variant='glass'
                disabled={disabled || rows.length >= 50}
                onClick={() => onChange([...rows, ''])}
            >
                <Plus className='mr-1.5 h-3.5 w-3.5' />
                {addLabel}
            </Button>
        </div>
    );
}

/** Fields of a programmable step; the payload is kept as an object and saved as JSON. */
export function StepPayloadFields({ action, value: p, onChange, variables, disabled }: StepPayloadFieldsProps) {
    const { t } = useTranslation();
    const s = (key: string): string => (p[key] === undefined || p[key] === null ? '' : String(p[key]));
    const b = (key: string): boolean => p[key] === true || p[key] === 1 || p[key] === '1';
    const n = (key: string, fallback: number): number => {
        const v = Number(p[key]);
        return Number.isFinite(v) ? v : fallback;
    };
    const set = (patch: StepPayload) => onChange({ ...p, ...patch });
    const k = (key: string) => t(`serverTasks.steps.fields.${key}`);

    const hints = <VariableHints variables={variables} />;

    const timeoutFields = (max: number) => (
        <div className='grid gap-6 sm:grid-cols-2'>
            <Field label={k('timeout')} help={t('serverTasks.steps.fields.timeoutHelp', { max: String(max) })}>
                <Input
                    type='number'
                    min={1}
                    max={max}
                    value={n('timeout', 60)}
                    onChange={(e) => set({ timeout: Number(e.target.value) })}
                    disabled={disabled}
                />
            </Field>
            <Field label={k('onTimeout')} help={k('onTimeoutHelp')}>
                <HeadlessSelect
                    value={s('on_timeout') || 'fail'}
                    onChange={(v) => set({ on_timeout: String(v) })}
                    options={[
                        { id: 'fail', name: k('onTimeoutFail') },
                        { id: 'continue', name: k('onTimeoutContinue') },
                    ]}
                    disabled={disabled}
                />
            </Field>
        </div>
    );

    switch (action) {
        case 'set_variable': {
            const mode = s('mode') || 'set';
            return (
                <div className='space-y-6'>
                    <div className='grid gap-6 sm:grid-cols-2'>
                        <Field label={k('variableName')} help={k('variableNameHelp')} required>
                            <Input
                                value={s('name')}
                                onChange={(e) => set({ name: e.target.value.trim() })}
                                placeholder={t('serverTasks.steps.fields.variableNamePlaceholder')}
                                className='font-mono'
                                disabled={disabled}
                                data-field='name'
                            />
                        </Field>
                        <Field label={k('mode')}>
                            <HeadlessSelect
                                value={mode}
                                onChange={(v) => set({ mode: String(v) })}
                                options={['set', 'append', 'increment', 'decrement', 'regex_extract'].map((m) => ({
                                    id: m,
                                    name: t(`serverTasks.steps.setModes.${m}`),
                                }))}
                                disabled={disabled}
                            />
                        </Field>
                    </div>
                    <Field
                        label={mode === 'regex_extract' ? k('source') : k('value')}
                        help={
                            mode === 'regex_extract'
                                ? k('sourceHelp')
                                : mode === 'increment' || mode === 'decrement'
                                  ? k('stepHelp')
                                  : k('valueHelp')
                        }
                    >
                        <Input
                            value={s('value')}
                            onChange={(e) => set({ value: e.target.value })}
                            placeholder={
                                mode === 'increment' || mode === 'decrement'
                                    ? '1'
                                    : t('serverTasks.steps.fields.valuePlaceholder')
                            }
                            className='font-mono'
                            disabled={disabled}
                            data-field='value'
                        />
                    </Field>
                    {mode === 'regex_extract' && (
                        <div className='grid gap-6 sm:grid-cols-[1fr_10rem]'>
                            <Field label={k('pattern')} help={k('patternHelp')} required>
                                <Input
                                    value={s('pattern')}
                                    onChange={(e) => set({ pattern: e.target.value })}
                                    placeholder='players: (\d+)'
                                    className='font-mono'
                                    disabled={disabled}
                                />
                            </Field>
                            <Field label={k('group')}>
                                <Input
                                    type='number'
                                    min={0}
                                    max={20}
                                    value={n('group', 1)}
                                    onChange={(e) => set({ group: Number(e.target.value) })}
                                    disabled={disabled}
                                />
                            </Field>
                        </div>
                    )}
                    {mode === 'regex_extract' && <RegexTester pattern={s('pattern')} />}
                    {hints}
                </div>
            );
        }

        case 'if':
        case 'else_if':
            return (
                <div className='space-y-6'>
                    <Help>{action === 'if' ? k('ifHelp') : k('elseIfHelp')}</Help>
                    <ConditionGroupEditor
                        value={(p.conditions as ConditionGroup) ?? emptyConditionGroup()}
                        onChange={(conditions) => set({ conditions })}
                        allowVariables
                        variables={variables}
                        disabled={disabled}
                    />
                    {hints}
                </div>
            );

        case 'else':
            return <Help>{k('elseHelp')}</Help>;

        case 'end_if':
            return <Help>{k('endIfHelp')}</Help>;

        case 'wait_for_state':
            return (
                <div className='space-y-6'>
                    <Field label={k('state')} help={k('stateHelp')} required>
                        <HeadlessSelect
                            value={s('state') || 'running'}
                            onChange={(v) => set({ state: String(v) })}
                            options={SERVER_STATES.map((st) => ({ id: st, name: t(`serverTasks.steps.states.${st}`) }))}
                            disabled={disabled}
                        />
                    </Field>
                    {timeoutFields(MAX_WAIT_SECONDS)}
                    <Help>{k('waitOutputsHelp')}</Help>
                </div>
            );

        case 'wait_for_console_line': {
            const regex = s('mode') === 'regex';
            return (
                <div className='space-y-6'>
                    <div className='grid gap-6 sm:grid-cols-[12rem_1fr]'>
                        <Field label={k('matchMode')}>
                            <HeadlessSelect
                                value={s('mode') || 'contains'}
                                onChange={(v) => set({ mode: String(v) })}
                                options={[
                                    { id: 'contains', name: k('matchContains') },
                                    { id: 'regex', name: k('matchRegex') },
                                ]}
                                disabled={disabled}
                            />
                        </Field>
                        <Field
                            label={regex ? k('pattern') : k('text')}
                            help={regex ? k('consoleRegexHelp') : k('consoleTextHelp')}
                            required
                        >
                            <Input
                                value={s('pattern')}
                                onChange={(e) => set({ pattern: e.target.value })}
                                placeholder={regex ? 'Done \\((?<seconds>[\\d.]+)s\\)!' : 'Done ('}
                                className='font-mono'
                                disabled={disabled}
                                data-field='pattern'
                            />
                        </Field>
                    </div>
                    <div className='grid gap-4 sm:grid-cols-2'>
                        <CheckboxField
                            checked={b('case_insensitive')}
                            onCheckedChange={(c) => set({ case_insensitive: c })}
                            label={k('ignoreCase')}
                            disabled={disabled}
                        />
                        <CheckboxField
                            checked={b('include_recent')}
                            onCheckedChange={(c) => set({ include_recent: c })}
                            label={k('includeRecent')}
                            description={k('includeRecentHelp')}
                            disabled={disabled}
                        />
                    </div>
                    {timeoutFields(MAX_WAIT_SECONDS)}
                    {regex && <RegexTester pattern={s('pattern')} caseInsensitive={b('case_insensitive')} />}
                    {regex && s('pattern') !== '' && (
                        <Help>
                            {t('serverTasks.steps.fields.capturesHelp', {
                                names: regexCaptureNames(s('pattern'))
                                    .map((x) => '{{' + x + '}}')
                                    .join(', '),
                            })}
                        </Help>
                    )}
                </div>
            );
        }

        case 'http_request': {
            const headers = Array.isArray(p.headers) ? (p.headers as { name: string; value: string }[]) : [];
            const bodyType = s('body_type') || 'none';
            const setHeaders = (h: { name: string; value: string }[]) => set({ headers: h });
            return (
                <div className='space-y-6'>
                    <div className='grid gap-6 sm:grid-cols-[9rem_1fr]'>
                        <Field label={k('method')}>
                            <HeadlessSelect
                                value={s('method') || 'GET'}
                                onChange={(v) => set({ method: String(v) })}
                                options={HTTP_METHODS.map((m) => ({ id: m, name: m }))}
                                disabled={disabled}
                            />
                        </Field>
                        <Field label={k('url')} help={k('urlHelp')} required>
                            <Input
                                value={s('url')}
                                onChange={(e) => set({ url: e.target.value })}
                                placeholder='https://example.com/hook?server={{server_uuid}}'
                                className='font-mono'
                                disabled={disabled}
                                data-field='url'
                            />
                        </Field>
                    </div>
                    <div className='space-y-2.5'>
                        <FieldLabel>{k('headers')}</FieldLabel>
                        {headers.map((h, i) => (
                            <div key={i} className='flex items-center gap-2'>
                                <Input
                                    value={h.name}
                                    onChange={(e) =>
                                        setHeaders(
                                            headers.map((x, j) => (j === i ? { ...x, name: e.target.value } : x)),
                                        )
                                    }
                                    placeholder={k('headerName')}
                                    className='w-1/3 font-mono'
                                    disabled={disabled}
                                />
                                <Input
                                    value={h.value}
                                    onChange={(e) =>
                                        setHeaders(
                                            headers.map((x, j) => (j === i ? { ...x, value: e.target.value } : x)),
                                        )
                                    }
                                    placeholder={k('headerValue')}
                                    className='flex-1 font-mono'
                                    disabled={disabled}
                                />
                                <Button
                                    type='button'
                                    size='sm'
                                    variant='ghost'
                                    className='h-8 w-8 shrink-0 p-0'
                                    disabled={disabled}
                                    onClick={() => setHeaders(headers.filter((_, j) => j !== i))}
                                    aria-label={k('removeHeader')}
                                >
                                    <Trash2 className='h-3.5 w-3.5' />
                                </Button>
                            </div>
                        ))}
                        <Button
                            type='button'
                            size='sm'
                            variant='glass'
                            disabled={disabled || headers.length >= 20}
                            onClick={() => setHeaders([...headers, { name: '', value: '' }])}
                        >
                            <Plus className='mr-1.5 h-3.5 w-3.5' />
                            {k('addHeader')}
                        </Button>
                    </div>
                    <Field label={k('bodyType')}>
                        <HeadlessSelect
                            value={bodyType}
                            onChange={(v) => set({ body_type: String(v) })}
                            options={[
                                { id: 'none', name: k('bodyNone') },
                                { id: 'json', name: k('bodyJson') },
                                { id: 'text', name: k('bodyText') },
                            ]}
                            disabled={disabled}
                        />
                    </Field>
                    {bodyType !== 'none' && (
                        <Field label={k('body')} help={k('bodyHelp')}>
                            <Textarea
                                value={s('body')}
                                onChange={(e) => set({ body: e.target.value })}
                                placeholder={
                                    bodyType === 'json' ? '{"content": "{{server_name}} restarted at {{time}}"}' : ''
                                }
                                className='min-h-[140px] font-mono'
                                disabled={disabled}
                                data-field='body'
                            />
                        </Field>
                    )}
                    <div className='grid gap-6 sm:grid-cols-2'>
                        <Field
                            label={k('timeout')}
                            help={t('serverTasks.steps.fields.timeoutHelp', { max: String(MAX_HTTP_TIMEOUT) })}
                        >
                            <Input
                                type='number'
                                min={1}
                                max={MAX_HTTP_TIMEOUT}
                                value={n('timeout', 10)}
                                onChange={(e) => set({ timeout: Number(e.target.value) })}
                                disabled={disabled}
                            />
                        </Field>
                        <div className='pt-6'>
                            <CheckboxField
                                checked={p.fail_on_error === undefined ? true : b('fail_on_error')}
                                onCheckedChange={(c) => set({ fail_on_error: c })}
                                label={k('failOnError')}
                                description={k('failOnErrorHelp')}
                                disabled={disabled}
                            />
                        </div>
                    </div>
                    <Help>{k('httpOutputsHelp')}</Help>
                    {hints}
                </div>
            );
        }

        case 'file_write':
            return (
                <div className='space-y-6'>
                    <div className='grid gap-6 sm:grid-cols-[1fr_12rem]'>
                        <Field label={k('path')} help={k('pathHelp')} required>
                            <Input
                                value={s('path')}
                                onChange={(e) => set({ path: e.target.value })}
                                placeholder='/motd.txt'
                                className='font-mono'
                                disabled={disabled}
                                data-field='path'
                            />
                        </Field>
                        <Field label={k('writeMode')}>
                            <HeadlessSelect
                                value={s('mode') || 'overwrite'}
                                onChange={(v) => set({ mode: String(v) })}
                                options={[
                                    { id: 'overwrite', name: k('overwrite') },
                                    { id: 'append', name: k('append') },
                                ]}
                                disabled={disabled}
                            />
                        </Field>
                    </div>
                    <Field label={k('content')} help={k('contentHelp')}>
                        <Textarea
                            value={s('content')}
                            onChange={(e) => set({ content: e.target.value })}
                            className='min-h-[160px] font-mono'
                            disabled={disabled}
                            data-field='content'
                        />
                    </Field>
                    {hints}
                </div>
            );

        case 'file_copy':
            return (
                <div className='space-y-6'>
                    <Field label={k('source')} help={k('copySourceHelp')} required>
                        <Input
                            value={s('source')}
                            onChange={(e) => set({ source: e.target.value })}
                            placeholder='/server.properties'
                            className='font-mono'
                            disabled={disabled}
                        />
                    </Field>
                    <div className='grid gap-6 sm:grid-cols-2'>
                        <Field label={k('destination')} help={k('destinationHelp')}>
                            <Input
                                value={s('destination')}
                                onChange={(e) => set({ destination: e.target.value })}
                                placeholder='/backups'
                                className='font-mono'
                                disabled={disabled}
                            />
                        </Field>
                        <Field label={k('newName')} help={k('newNameHelp')}>
                            <Input
                                value={s('name')}
                                onChange={(e) => set({ name: e.target.value })}
                                placeholder='server-{{date}}.properties'
                                className='font-mono'
                                disabled={disabled}
                            />
                        </Field>
                    </div>
                    <CheckboxField
                        checked={b('overwrite')}
                        onCheckedChange={(c) => set({ overwrite: c })}
                        label={k('overwriteExisting')}
                        disabled={disabled}
                    />
                    {hints}
                </div>
            );

        case 'file_delete':
            return (
                <div className='space-y-6'>
                    <Field label={k('paths')} help={k('deletePathsHelp')} required>
                        <ListEditor
                            values={Array.isArray(p.paths) ? (p.paths as string[]) : []}
                            onChange={(paths) => set({ paths })}
                            placeholder='/logs/latest.log'
                            addLabel={k('addPath')}
                            removeLabel={k('removePath')}
                            disabled={disabled}
                        />
                    </Field>
                    <CheckboxField
                        checked={p.use_trash === undefined ? true : b('use_trash')}
                        onCheckedChange={(c) => set({ use_trash: c })}
                        label={k('useTrash')}
                        description={k('useTrashHelp')}
                        disabled={disabled}
                    />
                    {hints}
                </div>
            );

        case 'file_compress':
            return (
                <div className='space-y-6'>
                    <Field label={k('root')} help={k('rootHelp')}>
                        <Input
                            value={s('root')}
                            onChange={(e) => set({ root: e.target.value })}
                            placeholder='/'
                            className='font-mono'
                            disabled={disabled}
                        />
                    </Field>
                    <Field label={k('files')} help={k('compressFilesHelp')} required>
                        <ListEditor
                            values={Array.isArray(p.files) ? (p.files as string[]) : []}
                            onChange={(files) => set({ files })}
                            placeholder='world'
                            addLabel={k('addPath')}
                            removeLabel={k('removePath')}
                            disabled={disabled}
                        />
                    </Field>
                    <div className='grid gap-6 sm:grid-cols-[1fr_10rem]'>
                        <Field label={k('archiveName')} help={k('archiveNameHelp')}>
                            <Input
                                value={s('name')}
                                onChange={(e) => set({ name: e.target.value })}
                                placeholder='world-{{date}}'
                                className='font-mono'
                                disabled={disabled}
                            />
                        </Field>
                        <Field label={k('extension')}>
                            <HeadlessSelect
                                value={s('extension') || 'tar.gz'}
                                onChange={(v) => set({ extension: String(v) })}
                                options={ARCHIVE_EXTENSIONS.map((x) => ({ id: x, name: '.' + x }))}
                                disabled={disabled}
                            />
                        </Field>
                    </div>
                    {hints}
                </div>
            );

        case 'file_pull':
            return (
                <div className='space-y-6'>
                    <Field label={k('url')} help={k('pullUrlHelp')} required>
                        <Input
                            value={s('url')}
                            onChange={(e) => set({ url: e.target.value })}
                            placeholder='https://example.com/plugin.jar'
                            className='font-mono'
                            disabled={disabled}
                        />
                    </Field>
                    <div className='grid gap-6 sm:grid-cols-2'>
                        <Field label={k('directory')} help={k('directoryHelp')}>
                            <Input
                                value={s('directory')}
                                onChange={(e) => set({ directory: e.target.value })}
                                placeholder='/plugins'
                                className='font-mono'
                                disabled={disabled}
                            />
                        </Field>
                        <Field label={k('fileName')} help={k('fileNameHelp')}>
                            <Input
                                value={s('file_name')}
                                onChange={(e) => set({ file_name: e.target.value })}
                                placeholder='plugin.jar'
                                className='font-mono'
                                disabled={disabled}
                            />
                        </Field>
                    </div>
                    {hints}
                </div>
            );

        case 'file_patch': {
            const regex = s('mode') === 'regex';
            return (
                <div className='space-y-6'>
                    <div className='grid gap-6 sm:grid-cols-[1fr_12rem]'>
                        <Field label={k('path')} help={k('patchPathHelp')} required>
                            <Input
                                value={s('path')}
                                onChange={(e) => set({ path: e.target.value })}
                                placeholder='/server.properties'
                                className='font-mono'
                                disabled={disabled}
                            />
                        </Field>
                        <Field label={k('matchMode')}>
                            <HeadlessSelect
                                value={s('mode') || 'replace'}
                                onChange={(v) => set({ mode: String(v) })}
                                options={[
                                    { id: 'replace', name: k('matchExact') },
                                    { id: 'regex', name: k('matchRegex') },
                                ]}
                                disabled={disabled}
                            />
                        </Field>
                    </div>
                    <Field label={k('search')} help={regex ? k('patchRegexHelp') : k('patchSearchHelp')} required>
                        <Input
                            value={s('search')}
                            onChange={(e) => set({ search: e.target.value })}
                            placeholder={regex ? '^motd=.*$' : 'max-players=20'}
                            className='font-mono'
                            disabled={disabled}
                        />
                    </Field>
                    <Field label={k('replace')} help={regex ? k('patchReplaceRegexHelp') : k('patchReplaceHelp')}>
                        <Input
                            value={s('replace')}
                            onChange={(e) => set({ replace: e.target.value })}
                            placeholder={regex ? 'motd={{server_name}}' : 'max-players=50'}
                            className='font-mono'
                            disabled={disabled}
                        />
                    </Field>
                    <CheckboxField
                        checked={b('fail_if_unchanged')}
                        onCheckedChange={(c) => set({ fail_if_unchanged: c })}
                        label={k('failIfUnchanged')}
                        disabled={disabled}
                    />
                    {regex && <RegexTester pattern={s('search')} />}
                    {hints}
                </div>
            );
        }

        case 'update_startup_variable':
            return (
                <div className='space-y-6'>
                    <div className='grid gap-6 sm:grid-cols-2'>
                        <Field label={k('envVariable')} help={k('envVariableHelp')} required>
                            <Input
                                value={s('variable')}
                                onChange={(e) => set({ variable: e.target.value.trim() })}
                                placeholder='SERVER_JARFILE'
                                className='font-mono'
                                disabled={disabled}
                            />
                        </Field>
                        <Field label={k('value')} help={k('envValueHelp')}>
                            <Input
                                value={s('value')}
                                onChange={(e) => set({ value: e.target.value })}
                                placeholder='server.jar'
                                className='font-mono'
                                disabled={disabled}
                            />
                        </Field>
                    </div>
                    {hints}
                </div>
            );

        default:
            return null;
    }
}
