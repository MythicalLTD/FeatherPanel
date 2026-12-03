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

import { useEffect, useState } from 'react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Button } from '@/components/featherui/Button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/featherui/Textarea';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { SpellDiffView } from './SpellDiffView';
import { ServerVariableImpact } from './ServerVariableImpact';
import type { RemovedVariablesMode, SpellChangePreview } from './types';

interface Props {
    open: boolean;
    mode: 'update' | 'rollback';
    title: string;
    preview: SpellChangePreview | null;
    loading: boolean;
    applying: boolean;
    error: string | null;
    onClose: () => void;
    onConfirm: (options: {
        removed_variables: RemovedVariablesMode;
        notify_servers: boolean;
        changelog?: string;
    }) => void;
}

export function SpellChangeDialog({ open, mode, title, preview, loading, applying, error, onClose, onConfirm }: Props) {
    const { t } = useTranslation();
    const [removedMode, setRemovedMode] = useState<RemovedVariablesMode>('keep');
    const [notify, setNotify] = useState(false);
    const [changelog, setChangelog] = useState('');

    useEffect(() => {
        if (open) {
            setRemovedMode('keep');
            setNotify(false);
            setChangelog('');
        }
    }, [open]);

    return (
        <Dialog open={open} onOpenChange={(value) => !value && !applying && onClose()} className='max-w-5xl'>
            <DialogContent className='flex max-h-[85vh] flex-col overflow-hidden'>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>
                        {mode === 'update'
                            ? t('admin.spells.versions.dialog.update_description')
                            : t('admin.spells.versions.dialog.rollback_description')}
                    </DialogDescription>
                </DialogHeader>
                <div className='min-h-0 flex-1 space-y-5 overflow-y-auto pr-1'>
                    {loading && (
                        <p className='text-muted-foreground py-8 text-center text-sm'>
                            {t('admin.spells.versions.dialog.loading')}
                        </p>
                    )}
                    {error && (
                        <p className='rounded-md border border-red-500/30 bg-red-500/10 p-3 text-sm text-red-700 dark:text-red-300'>
                            {error}
                        </p>
                    )}
                    {preview && !loading && (
                        <>
                            {preview.version && (
                                <p className='text-sm'>
                                    {t('admin.spells.versions.dialog.upstream_version', { version: preview.version })}
                                </p>
                            )}
                            <SpellDiffView diff={preview.diff} />
                            <ServerVariableImpact
                                plan={preview.variable_plan}
                                removedMode={removedMode}
                                onRemovedModeChange={setRemovedMode}
                            />
                            <div className='border-border/70 space-y-3 rounded-md border p-3'>
                                <label className='flex items-start gap-2 text-sm'>
                                    <Checkbox checked={notify} onCheckedChange={(value) => setNotify(value === true)} />
                                    <span>
                                        {t('admin.spells.versions.dialog.notify_label')}
                                        <span className='text-muted-foreground block text-xs'>
                                            {t('admin.spells.versions.dialog.notify_help')}
                                        </span>
                                    </span>
                                </label>
                                {mode === 'update' && (
                                    <div className='space-y-1'>
                                        <Label htmlFor='spell-version-changelog'>
                                            {t('admin.spells.versions.dialog.changelog')}
                                        </Label>
                                        <Textarea
                                            id='spell-version-changelog'
                                            rows={2}
                                            maxLength={5000}
                                            value={changelog}
                                            onChange={(e) => setChangelog(e.target.value)}
                                            placeholder={t('admin.spells.versions.dialog.changelog_placeholder')}
                                        />
                                    </div>
                                )}
                            </div>
                        </>
                    )}
                </div>
                <DialogFooter className='mt-4 flex justify-end gap-2'>
                    <Button variant='outline' onClick={onClose} disabled={applying}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        loading={applying}
                        disabled={!preview || loading}
                        onClick={() =>
                            onConfirm({
                                removed_variables: removedMode,
                                notify_servers: notify,
                                changelog: changelog.trim() !== '' ? changelog.trim() : undefined,
                            })
                        }
                    >
                        {mode === 'update'
                            ? t('admin.spells.versions.dialog.apply_update')
                            : t('admin.spells.versions.dialog.apply_rollback')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
