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

import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import dynamic from 'next/dynamic';
import type { Monaco } from '@monaco-editor/react';
import { toast } from 'sonner';
import { History, Loader2, RotateCcw, Camera, RefreshCw, User as UserIcon } from 'lucide-react';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription } from '@/components/ui/sheet';
import { Button } from '@/components/featherui/Button';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { cn, formatFileSize } from '@/lib/utils';
import { fileHistoryApi, type FileRevision } from '@/lib/server-files-extras-api';

const DiffEditor = dynamic(() => import('@monaco-editor/react').then((mod) => mod.DiffEditor), {
    ssr: false,
    loading: () => (
        <div className='flex h-full items-center justify-center'>
            <Loader2 className='text-primary h-6 w-6 animate-spin' />
        </div>
    ),
});

interface FileHistorySheetProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    uuidShort: string;
    path: string;
    /** What is in the editor right now, shown on the right side of the diff. */
    currentContent: string;
    canRestore: boolean;
    theme: string;
    onRestored: (content: string) => void;
}

function formatRevisionDate(value: string): string {
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

export function FileHistorySheet({
    open,
    onOpenChange,
    uuidShort,
    path,
    currentContent,
    canRestore,
    theme,
    onRestored,
}: FileHistorySheetProps) {
    const { t } = useTranslation();
    const [revisions, setRevisions] = useState<FileRevision[]>([]);
    const [loading, setLoading] = useState(false);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [revisionContent, setRevisionContent] = useState<string | null>(null);
    const [contentLoading, setContentLoading] = useState(false);
    const [restoring, setRestoring] = useState(false);
    const monacoRef = useRef<Monaco | null>(null);
    // Holds the right-hand side still while the panel closes after a restore, so Monaco does not start a new diff.
    const [frozenModified, setFrozenModified] = useState<string | null>(null);
    useEffect(() => {
        if (open) setFrozenModified(null);
    }, [open]);

    // The diff editor keeps its models when it unmounts (disposing them mid-diff throws inside Monaco).
    // Drop the previous ones each time the panel opens, when no diff editor is mounted.
    useEffect(() => {
        const monaco = monacoRef.current;
        if (!open || !monaco) return;
        const models: { uri: { path: string }; dispose: () => void }[] = monaco.editor.getModels();
        models.filter((model) => model.uri.path.includes('fp-history/')).forEach((model) => model.dispose());
    }, [open]);

    const load = useCallback(async () => {
        setLoading(true);
        setLoadError(null);
        try {
            const list = await fileHistoryApi.list(uuidShort, path);
            setRevisions(list);
            setSelectedId((prev) => (prev !== null && list.some((r) => r.id === prev) ? prev : (list[0]?.id ?? null)));
        } catch (error) {
            setLoadError(getApiErrorMessage(error, t, 'files.history.load_error'));
        } finally {
            setLoading(false);
        }
    }, [uuidShort, path, t]);

    useEffect(() => {
        if (open) void load();
    }, [open, load]);

    useEffect(() => {
        if (!open || selectedId === null) {
            setRevisionContent(null);
            return;
        }
        let cancelled = false;
        setContentLoading(true);
        fileHistoryApi
            .get(uuidShort, path, selectedId)
            .then((rev) => {
                if (!cancelled) setRevisionContent(rev.content ?? '');
            })
            .catch((error) => {
                if (!cancelled) {
                    setRevisionContent(null);
                    toast.error(getApiErrorMessage(error, t, 'files.history.revision_error'));
                }
            })
            .finally(() => {
                if (!cancelled) setContentLoading(false);
            });
        return () => {
            cancelled = true;
        };
    }, [open, selectedId, uuidShort, path, t]);

    const selected = useMemo(() => revisions.find((r) => r.id === selectedId) ?? null, [revisions, selectedId]);

    const handleRestore = async () => {
        if (!selected || revisionContent === null) return;
        if (!window.confirm(t('files.history.restore_confirm', { id: String(selected.id) }))) return;
        setRestoring(true);
        try {
            await fileHistoryApi.restore(uuidShort, path, selected.id);
            toast.success(t('files.history.restore_success'));
            setFrozenModified(currentContent);
            onOpenChange(false);
            onRestored(revisionContent);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'files.history.restore_error'));
        } finally {
            setRestoring(false);
        }
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange} className='max-w-6xl'>
            <SheetContent side='right'>
                <SheetHeader>
                    <SheetTitle className='flex items-center gap-2'>
                        <History className='text-primary h-5 w-5 shrink-0' />
                        {t('files.history.title')}
                    </SheetTitle>
                    <SheetDescription className='break-all'>
                        {t('files.history.description', { path })}
                    </SheetDescription>
                </SheetHeader>

                <div className='mt-6 flex min-h-[70vh] flex-col gap-4 lg:flex-row'>
                    <div className='flex w-full shrink-0 flex-col gap-2 lg:w-72'>
                        <div className='flex items-center justify-between'>
                            <span className='text-muted-foreground text-xs font-medium'>
                                {t('files.history.count', { count: String(revisions.length) })}
                            </span>
                            <Button variant='ghost' size='sm' onClick={() => void load()} disabled={loading}>
                                <RefreshCw className={cn('h-4 w-4', loading && 'animate-spin')} />
                                <span className='sr-only'>{t('files.history.refresh')}</span>
                            </Button>
                        </div>
                        {loading && revisions.length === 0 ? (
                            <div className='flex items-center justify-center py-10'>
                                <Loader2 className='text-primary h-6 w-6 animate-spin' />
                            </div>
                        ) : loadError ? (
                            <p className='text-destructive text-sm'>{loadError}</p>
                        ) : revisions.length === 0 ? (
                            <div className='fp-surface-inset text-muted-foreground rounded-xl border p-4 text-sm'>
                                {t('files.history.empty')}
                            </div>
                        ) : (
                            <ul
                                className='flex max-h-[60vh] flex-col gap-1.5 overflow-y-auto pr-1'
                                data-testid='file-history-list'
                            >
                                {revisions.map((rev) => (
                                    <li key={rev.id}>
                                        <button
                                            type='button'
                                            onClick={() => setSelectedId(rev.id)}
                                            className={cn(
                                                'w-full rounded-xl border px-3 py-2 text-left text-sm transition-colors',
                                                rev.id === selectedId
                                                    ? 'border-primary/50 bg-primary/10'
                                                    : 'border-border/60 bg-muted/20 hover:bg-muted/50',
                                            )}
                                        >
                                            <div className='flex items-center justify-between gap-2'>
                                                <span className='font-mono text-xs font-semibold'>#{rev.id}</span>
                                                {rev.is_snapshot && (
                                                    <Badge variant='secondary' className='gap-1 text-[10px]'>
                                                        <Camera className='h-3 w-3' />
                                                        {t('files.history.snapshot')}
                                                    </Badge>
                                                )}
                                            </div>
                                            <div className='text-muted-foreground mt-1 text-xs'>
                                                {formatRevisionDate(rev.created)}
                                            </div>
                                            <div className='text-muted-foreground mt-1 flex items-center justify-between gap-2 text-xs'>
                                                <span className='flex min-w-0 items-center gap-1 truncate'>
                                                    <UserIcon className='h-3 w-3 shrink-0' />
                                                    <span className='truncate'>
                                                        {rev.user?.username || t('files.history.unknown_user')}
                                                    </span>
                                                </span>
                                                <span className='shrink-0'>{formatFileSize(rev.size)}</span>
                                            </div>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>

                    <div className='flex min-h-[50vh] min-w-0 flex-1 flex-col gap-2'>
                        <div className='flex flex-wrap items-center justify-between gap-2'>
                            <div className='text-muted-foreground flex gap-4 text-xs'>
                                <span>
                                    {selected
                                        ? t('files.history.diff_left', { id: String(selected.id) })
                                        : t('files.history.select_hint')}
                                </span>
                                <span>{t('files.history.diff_right')}</span>
                            </div>
                            {canRestore && (
                                <Button
                                    size='sm'
                                    variant='outline'
                                    className='gap-2'
                                    disabled={!selected || revisionContent === null || restoring || contentLoading}
                                    onClick={() => void handleRestore()}
                                >
                                    {restoring ? (
                                        <Loader2 className='h-4 w-4 animate-spin' />
                                    ) : (
                                        <RotateCcw className='h-4 w-4' />
                                    )}
                                    {t('files.history.restore')}
                                </Button>
                            )}
                        </div>
                        <div className='fp-surface-inset relative min-h-[50vh] flex-1 overflow-hidden rounded-xl border'>
                            {contentLoading ? (
                                <div className='flex h-full items-center justify-center'>
                                    <Loader2 className='text-primary h-6 w-6 animate-spin' />
                                </div>
                            ) : revisionContent !== null ? (
                                <DiffEditor
                                    height='100%'
                                    original={revisionContent}
                                    modified={frozenModified ?? currentContent}
                                    theme={theme === 'dark' ? 'vs-dark' : 'light'}
                                    keepCurrentOriginalModel
                                    beforeMount={(instance) => {
                                        monacoRef.current = instance;
                                    }}
                                    keepCurrentModifiedModel
                                    originalModelPath={`fp-history/${selectedId ?? 0}/${path}`}
                                    modifiedModelPath={`fp-history/current/${path}`}
                                    options={{
                                        readOnly: true,
                                        originalEditable: false,
                                        renderSideBySide: true,
                                        minimap: { enabled: false },
                                        automaticLayout: true,
                                        scrollBeyondLastLine: false,
                                        fontSize: 13,
                                    }}
                                />
                            ) : (
                                <div className='text-muted-foreground flex h-full items-center justify-center p-6 text-sm'>
                                    {t('files.history.select_hint')}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </SheetContent>
        </Sheet>
    );
}
