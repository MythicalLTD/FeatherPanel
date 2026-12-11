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

import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ChevronRight, Download, File as FileIcon, Folder, FolderOpen, Loader2, RefreshCw } from 'lucide-react';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { filesApi } from '@/lib/files-api';
import { triggerSignedUrlDownload } from '@/lib/trigger-signed-download';
import { cn, formatFileSize } from '@/lib/utils';
import type { FileObject } from '@/types/server';

interface BackupBrowseSheetProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    uuidShort: string;
    backupUuid: string | null;
    backupName: string;
    canDownload: boolean;
}

/** Read-only view into a mounted backup (wings_rs exposes it under /.backups/<uuid>). */
export function backupBrowseRoot(backupUuid: string): string {
    return '/.backups/' + backupUuid;
}

export function BackupBrowseSheet({
    open,
    onOpenChange,
    uuidShort,
    backupUuid,
    backupName,
    canDownload,
}: BackupBrowseSheetProps) {
    const { t } = useTranslation();
    const [subPath, setSubPath] = useState('');
    const [entries, setEntries] = useState<FileObject[]>([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [downloading, setDownloading] = useState<string | null>(null);

    useEffect(() => {
        if (open) setSubPath('');
    }, [open, backupUuid]);

    const fullPath = useCallback(
        (rel: string) => (backupUuid ? backupBrowseRoot(backupUuid) + (rel ? '/' + rel : '') : ''),
        [backupUuid],
    );

    const load = useCallback(async () => {
        if (!backupUuid) return;
        setLoading(true);
        setError(null);
        try {
            const res = await filesApi.getFiles(uuidShort, fullPath(subPath));
            const sorted = [...res.contents].sort((a, b) =>
                a.isFile === b.isFile ? a.name.localeCompare(b.name) : a.isFile ? 1 : -1,
            );
            setEntries(sorted);
        } catch (err) {
            setEntries([]);
            setError(getApiErrorMessage(err, t, 'serverBackups.browse.load_error'));
        } finally {
            setLoading(false);
        }
    }, [backupUuid, uuidShort, subPath, fullPath, t]);

    useEffect(() => {
        if (open) void load();
    }, [open, load]);

    const crumbs = subPath ? subPath.split('/') : [];

    const download = async (entry: FileObject) => {
        const rel = subPath ? subPath + '/' + entry.name : entry.name;
        setDownloading(rel);
        try {
            const url = entry.isFile
                ? await filesApi.getDownloadUrl(uuidShort, fullPath(rel))
                : await filesApi.downloadDirectory(uuidShort, fullPath(rel));
            triggerSignedUrlDownload(url);
        } catch (err) {
            toast.error(getApiErrorMessage(err, t, 'serverBackups.browse.download_error'));
        } finally {
            setDownloading(null);
        }
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange} className='max-w-3xl'>
            <SheetContent side='right'>
                <SheetHeader>
                    <SheetTitle className='flex items-center gap-2'>
                        <FolderOpen className='text-primary h-5 w-5 shrink-0' />
                        {t('serverBackups.browse.title')}
                    </SheetTitle>
                    <SheetDescription className='break-all'>
                        {t('serverBackups.browse.description', { name: backupName })}
                    </SheetDescription>
                </SheetHeader>

                <div className='mt-6 flex items-center justify-between gap-2'>
                    <nav
                        className='flex min-w-0 flex-wrap items-center gap-1 text-sm'
                        aria-label={t('serverBackups.browse.path')}
                    >
                        <button
                            type='button'
                            className={cn(
                                'rounded px-1.5 py-0.5 font-medium',
                                crumbs.length === 0 ? 'text-foreground' : 'text-primary hover:underline',
                            )}
                            onClick={() => setSubPath('')}
                        >
                            {t('serverBackups.browse.root')}
                        </button>
                        {crumbs.map((crumb, index) => (
                            <span key={index} className='flex items-center gap-1'>
                                <ChevronRight className='text-muted-foreground h-3.5 w-3.5' />
                                <button
                                    type='button'
                                    className={cn(
                                        'max-w-[10rem] truncate rounded px-1.5 py-0.5',
                                        index === crumbs.length - 1
                                            ? 'text-foreground font-medium'
                                            : 'text-primary hover:underline',
                                    )}
                                    onClick={() => setSubPath(crumbs.slice(0, index + 1).join('/'))}
                                >
                                    {crumb}
                                </button>
                            </span>
                        ))}
                    </nav>
                    <Button variant='ghost' size='sm' onClick={() => void load()} disabled={loading}>
                        <RefreshCw className={cn('h-4 w-4', loading && 'animate-spin')} />
                        <span className='sr-only'>{t('serverBackups.browse.refresh')}</span>
                    </Button>
                </div>

                <div
                    className='fp-surface-inset mt-3 overflow-hidden rounded-xl border'
                    data-testid='backup-browse-list'
                >
                    {loading ? (
                        <div className='flex items-center justify-center py-12'>
                            <Loader2 className='text-primary h-6 w-6 animate-spin' />
                        </div>
                    ) : error ? (
                        <p className='text-destructive p-4 text-sm'>{error}</p>
                    ) : entries.length === 0 ? (
                        <p className='text-muted-foreground p-6 text-center text-sm'>
                            {t('serverBackups.browse.empty')}
                        </p>
                    ) : (
                        <ul className='divide-border/60 divide-y'>
                            {entries.map((entry) => {
                                const rel = subPath ? subPath + '/' + entry.name : entry.name;
                                return (
                                    <li key={entry.name} className='flex items-center gap-3 px-3 py-2 text-sm'>
                                        {entry.isFile ? (
                                            <FileIcon className='text-muted-foreground h-4 w-4 shrink-0' />
                                        ) : (
                                            <Folder className='text-primary h-4 w-4 shrink-0' />
                                        )}
                                        {entry.isFile ? (
                                            <span className='min-w-0 flex-1 truncate'>{entry.name}</span>
                                        ) : (
                                            <button
                                                type='button'
                                                className='min-w-0 flex-1 truncate text-left hover:underline'
                                                onClick={() => setSubPath(rel)}
                                            >
                                                {entry.name}
                                            </button>
                                        )}
                                        <span className='text-muted-foreground shrink-0 text-xs'>
                                            {entry.isFile ? formatFileSize(entry.size) : ''}
                                        </span>
                                        {canDownload && (
                                            <Button
                                                size='sm'
                                                variant='ghost'
                                                onClick={() => void download(entry)}
                                                disabled={downloading !== null}
                                                title={t('serverBackups.browse.download')}
                                            >
                                                {downloading === rel ? (
                                                    <Loader2 className='h-4 w-4 animate-spin' />
                                                ) : (
                                                    <Download className='h-4 w-4' />
                                                )}
                                                <span className='sr-only'>{t('serverBackups.browse.download')}</span>
                                            </Button>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
