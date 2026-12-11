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

import { useCallback, useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { Loader2, Pencil, Play, Plus, Search, Settings2, Trash2, Zap } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { CheckboxField } from '@/components/ui/checkbox';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import {
    COMMAND_SNIPPET_NAME_MAX,
    commandSnippetsApi,
    filterCommandSnippets,
    snippetCommandLines,
    type CommandSnippet,
} from '@/lib/command-snippets-api';

interface CommandSnippetsBarProps {
    /** Spell uuid of this server, used to show only snippets meant for it. */
    spellUuid?: string | null;
    canRun: boolean;
    onRun: (command: string) => void;
}

interface Draft {
    uuid: string | null;
    name: string;
    command: string;
    onlyThisSpell: boolean;
}

const EMPTY_DRAFT: Draft = { uuid: null, name: '', command: '', onlyThisSpell: false };
const QUICK_LIMIT = 8;

export function CommandSnippetsBar({ spellUuid, canRun, onRun }: CommandSnippetsBarProps) {
    const { t } = useTranslation();
    const [snippets, setSnippets] = useState<CommandSnippet[]>([]);
    const [loading, setLoading] = useState(true);
    const [query, setQuery] = useState('');
    const [manageOpen, setManageOpen] = useState(false);
    const [manageQuery, setManageQuery] = useState('');
    const [draft, setDraft] = useState<Draft | null>(null);
    const [saving, setSaving] = useState(false);
    const [pendingDelete, setPendingDelete] = useState<CommandSnippet | null>(null);
    const [deleting, setDeleting] = useState(false);

    const load = useCallback(async () => {
        try {
            setSnippets(await commandSnippetsApi.list());
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'servers.console.snippets.load_error'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        void load();
    }, [load]);

    const visible = useMemo(() => filterCommandSnippets(snippets, query, spellUuid), [snippets, query, spellUuid]);
    const managed = useMemo(
        () =>
            filterCommandSnippets(
                snippets.map((s) => ({ ...s, eggs: [] })),
                manageQuery,
            ).map((s) => snippets.find((orig) => orig.uuid === s.uuid) ?? s),
        [snippets, manageQuery],
    );

    const run = (snippet: CommandSnippet) => {
        if (!canRun) {
            toast.error(t('servers.console.snippets.not_connected'));
            return;
        }
        const lines = snippetCommandLines(snippet.command);
        lines.forEach((line) => onRun(line));
        toast.success(t('servers.console.snippets.ran', { name: snippet.name }));
    };

    const openCreate = () => setDraft({ ...EMPTY_DRAFT, onlyThisSpell: false });
    const openEdit = (snippet: CommandSnippet) =>
        setDraft({
            uuid: snippet.uuid,
            name: snippet.name,
            command: snippet.command,
            onlyThisSpell: Boolean(spellUuid) && snippet.eggs.length > 0,
        });

    const saveDraft = async () => {
        if (!draft) return;
        const name = draft.name.trim();
        if (!name || !draft.command.trim()) {
            toast.error(t('servers.console.snippets.required'));
            return;
        }
        const existing = draft.uuid ? snippets.find((s) => s.uuid === draft.uuid) : undefined;
        const eggs = draft.onlyThisSpell && spellUuid ? [spellUuid] : draft.onlyThisSpell ? (existing?.eggs ?? []) : [];
        setSaving(true);
        try {
            if (draft.uuid) {
                await commandSnippetsApi.update(draft.uuid, { name, command: draft.command, eggs });
                toast.success(t('servers.console.snippets.updated'));
            } else {
                await commandSnippetsApi.create({ name, command: draft.command, eggs });
                toast.success(t('servers.console.snippets.created'));
            }
            setDraft(null);
            await load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'servers.console.snippets.save_error'));
        } finally {
            setSaving(false);
        }
    };

    const confirmDelete = async () => {
        if (!pendingDelete) return;
        setDeleting(true);
        try {
            await commandSnippetsApi.remove(pendingDelete.uuid);
            toast.success(t('servers.console.snippets.deleted'));
            setPendingDelete(null);
            await load();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'servers.console.snippets.delete_error'));
        } finally {
            setDeleting(false);
        }
    };

    return (
        <div
            className='fp-surface-inset flex flex-wrap items-center gap-2 rounded-xl border px-3 py-2'
            data-testid='command-snippets-bar'
        >
            <span className='text-muted-foreground flex shrink-0 items-center gap-1.5 text-xs font-semibold'>
                <Zap className='text-primary h-3.5 w-3.5' />
                {t('servers.console.snippets.title')}
            </span>
            {snippets.length > QUICK_LIMIT && (
                <div className='relative w-40'>
                    <Search className='text-muted-foreground pointer-events-none absolute top-1/2 left-2 h-3.5 w-3.5 -translate-y-1/2' />
                    <Input
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('servers.console.snippets.search')}
                        className='h-7 pl-7 text-xs'
                        aria-label={t('servers.console.snippets.search')}
                    />
                </div>
            )}
            <div className='flex min-w-0 flex-1 flex-wrap items-center gap-1.5'>
                {loading ? (
                    <Loader2 className='text-muted-foreground h-4 w-4 animate-spin' />
                ) : visible.length === 0 ? (
                    <span className='text-muted-foreground text-xs'>
                        {snippets.length === 0
                            ? t('servers.console.snippets.empty')
                            : t('servers.console.snippets.no_match')}
                    </span>
                ) : (
                    visible.slice(0, QUICK_LIMIT * 2).map((snippet) => (
                        <Button
                            key={snippet.uuid}
                            size='sm'
                            variant='outline'
                            className='h-7 max-w-[14rem] gap-1.5 px-2.5 text-xs'
                            onClick={() => run(snippet)}
                            disabled={!canRun}
                            title={snippet.command}
                            data-testid='command-snippet-run'
                        >
                            <Play className='h-3 w-3 shrink-0' />
                            <span className='truncate'>{snippet.name}</span>
                        </Button>
                    ))
                )}
            </div>
            <div className='flex shrink-0 items-center gap-1'>
                <Button
                    size='sm'
                    variant='ghost'
                    className='h-7 gap-1 px-2 text-xs'
                    onClick={openCreate}
                    data-testid='command-snippet-add'
                >
                    <Plus className='h-3.5 w-3.5' />
                    <span className='hidden sm:inline'>{t('servers.console.snippets.add')}</span>
                </Button>
                <Button
                    size='sm'
                    variant='ghost'
                    className='h-7 gap-1 px-2 text-xs'
                    onClick={() => setManageOpen(true)}
                    data-testid='command-snippet-manage'
                >
                    <Settings2 className='h-3.5 w-3.5' />
                    <span className='hidden sm:inline'>{t('servers.console.snippets.manage')}</span>
                </Button>
            </div>

            <Dialog open={manageOpen} onOpenChange={setManageOpen} className='max-w-2xl'>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{t('servers.console.snippets.manage_title')}</DialogTitle>
                        <DialogDescription>{t('servers.console.snippets.manage_description')}</DialogDescription>
                    </DialogHeader>
                    <div className='mt-4 flex items-center gap-2'>
                        <div className='relative flex-1'>
                            <Search className='text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                            <Input
                                value={manageQuery}
                                onChange={(e) => setManageQuery(e.target.value)}
                                placeholder={t('servers.console.snippets.search')}
                                className='pl-9'
                                aria-label={t('servers.console.snippets.search')}
                            />
                        </div>
                        <Button size='sm' className='gap-1.5' onClick={openCreate}>
                            <Plus className='h-4 w-4' />
                            {t('servers.console.snippets.add')}
                        </Button>
                    </div>
                    <ul className='mt-4 flex max-h-[50vh] flex-col gap-2 overflow-y-auto pr-1'>
                        {managed.length === 0 ? (
                            <li className='text-muted-foreground py-6 text-center text-sm'>
                                {t('servers.console.snippets.empty')}
                            </li>
                        ) : (
                            managed.map((snippet) => (
                                <li
                                    key={snippet.uuid}
                                    className='border-border/60 bg-muted/20 flex items-start gap-3 rounded-xl border p-3'
                                    data-testid='command-snippet-row'
                                >
                                    <div className='min-w-0 flex-1'>
                                        <div className='flex items-center gap-2'>
                                            <span className='truncate text-sm font-semibold'>{snippet.name}</span>
                                            {snippet.eggs.length > 0 && (
                                                <span className='text-muted-foreground bg-muted rounded px-1.5 py-0.5 text-[10px]'>
                                                    {t('servers.console.snippets.spell_limited')}
                                                </span>
                                            )}
                                        </div>
                                        <pre className='text-muted-foreground mt-1 max-h-20 overflow-hidden font-mono text-xs break-all whitespace-pre-wrap'>
                                            {snippet.command}
                                        </pre>
                                    </div>
                                    <div className='flex shrink-0 items-center gap-1'>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => run(snippet)}
                                            disabled={!canRun}
                                            title={t('servers.console.snippets.run')}
                                        >
                                            <Play className='h-4 w-4' />
                                            <span className='sr-only'>{t('servers.console.snippets.run')}</span>
                                        </Button>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            onClick={() => openEdit(snippet)}
                                            title={t('servers.console.snippets.edit')}
                                        >
                                            <Pencil className='h-4 w-4' />
                                            <span className='sr-only'>{t('servers.console.snippets.edit')}</span>
                                        </Button>
                                        <Button
                                            size='sm'
                                            variant='ghost'
                                            className='text-destructive'
                                            onClick={() => setPendingDelete(snippet)}
                                            title={t('servers.console.snippets.delete')}
                                        >
                                            <Trash2 className='h-4 w-4' />
                                            <span className='sr-only'>{t('servers.console.snippets.delete')}</span>
                                        </Button>
                                    </div>
                                </li>
                            ))
                        )}
                    </ul>
                </DialogContent>
            </Dialog>

            <Dialog open={draft !== null} onOpenChange={(open) => !open && setDraft(null)} className='max-w-lg'>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {draft?.uuid
                                ? t('servers.console.snippets.edit_title')
                                : t('servers.console.snippets.create_title')}
                        </DialogTitle>
                        <DialogDescription>{t('servers.console.snippets.form_description')}</DialogDescription>
                    </DialogHeader>
                    {draft && (
                        <form
                            className='mt-4 space-y-4'
                            onSubmit={(e) => {
                                e.preventDefault();
                                void saveDraft();
                            }}
                        >
                            <div className='space-y-1.5'>
                                <label htmlFor='snippet-name' className='text-sm font-medium'>
                                    {t('servers.console.snippets.name')}
                                </label>
                                <Input
                                    id='snippet-name'
                                    value={draft.name}
                                    maxLength={COMMAND_SNIPPET_NAME_MAX}
                                    onChange={(e) => setDraft({ ...draft, name: e.target.value })}
                                    placeholder={t('servers.console.snippets.name_placeholder')}
                                    autoFocus
                                />
                            </div>
                            <div className='space-y-1.5'>
                                <label htmlFor='snippet-command' className='text-sm font-medium'>
                                    {t('servers.console.snippets.command')}
                                </label>
                                <Textarea
                                    id='snippet-command'
                                    value={draft.command}
                                    onChange={(e) => setDraft({ ...draft, command: e.target.value })}
                                    placeholder={t('servers.console.snippets.command_placeholder')}
                                    className='min-h-28 font-mono text-sm'
                                />
                                <p className='text-muted-foreground text-xs'>
                                    {t('servers.console.snippets.command_help')}
                                </p>
                            </div>
                            {spellUuid && (
                                <CheckboxField
                                    checked={draft.onlyThisSpell}
                                    onCheckedChange={(checked) => setDraft({ ...draft, onlyThisSpell: checked })}
                                    label={t('servers.console.snippets.only_this_spell')}
                                    description={t('servers.console.snippets.only_this_spell_help')}
                                />
                            )}
                            <DialogFooter className='gap-2'>
                                <Button type='button' variant='outline' onClick={() => setDraft(null)}>
                                    {t('common.cancel')}
                                </Button>
                                <Button type='submit' loading={saving} data-testid='command-snippet-save'>
                                    {t('common.save')}
                                </Button>
                            </DialogFooter>
                        </form>
                    )}
                </DialogContent>
            </Dialog>

            <ConfirmDialog
                open={pendingDelete !== null}
                onOpenChange={(open) => !open && setPendingDelete(null)}
                title={t('servers.console.snippets.delete_title')}
                description={t('servers.console.snippets.delete_confirm', { name: pendingDelete?.name ?? '' })}
                confirmLabel={t('servers.console.snippets.delete')}
                cancelLabel={t('common.cancel')}
                onConfirm={confirmDelete}
                loading={deleting}
            />
        </div>
    );
}
