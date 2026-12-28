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

import { FileObject } from '@/types/server';
import { filterSelectableFiles } from '@/lib/feather-trash';
import { FileRow } from './FileRow';
import { Checkbox } from '@/components/ui/checkbox';
import { ArrowDown, ArrowUp, FolderOpen, SearchX, UploadCloud } from 'lucide-react';
import type { FilesSortKey } from '@/lib/files-view-prefs';
import { cn } from '@/lib/utils';
import { useTranslation } from '@/contexts/TranslationContext';
import { formatBytes } from '@/lib/format';

interface FileListProps {
    files: FileObject[];
    loading: boolean;
    selectedFiles: string[];
    onSelect: (name: string) => void;
    onSelectAll: () => void;
    onModifierClick?: (file: FileObject, event: React.MouseEvent) => void;
    onNavigate: (name: string) => void;
    onAction: (action: string, file: FileObject) => void;
    onRowDragStart?: (file: FileObject, event: React.DragEvent) => void;
    onRowDragEnd?: (file: FileObject, event: React.DragEvent) => void;
    onDropFiles?: (destinationFolder: FileObject, event: React.DragEvent) => void;
    draggingFileNames?: string[];
    canArchive: boolean;
    canEdit: boolean;
    canDelete: boolean;
    canDownload: boolean;
    acceptArchiveExtract?: boolean;
    canShare?: boolean;
    canBrowseArchiveFeature?: boolean;
    canDownloadDirectory?: boolean;
    serverUuid: string;
    /** When set, file edit links use this base instead of `/server/{uuid}/files`. */
    filesBasePath?: string;
    currentDirectory: string;
    anchorName?: string | null;
    isSearching?: boolean;
    view?: 'list' | 'grid';
    /** Buttons shown in the empty folder state (upload, new file, new folder). */
    emptyActions?: React.ReactNode;
    /** Active sort; with onSort the column headers become sort buttons. */
    sortKey?: FilesSortKey;
    sortDir?: 'asc' | 'desc';
    onSort?: (key: FilesSortKey) => void;
    /** Rendered at the end of the header row, above the row menus (view options). */
    headerEnd?: React.ReactNode;
}

export function FileList({
    files,
    loading,
    selectedFiles,
    onSelect,
    onSelectAll,
    onModifierClick,
    onNavigate,
    onAction,
    onRowDragStart,
    onRowDragEnd,
    onDropFiles,
    draggingFileNames,
    canArchive,
    canEdit,
    canDelete,
    canDownload,
    acceptArchiveExtract = false,
    canShare = true,
    canBrowseArchiveFeature = true,
    canDownloadDirectory = false,
    serverUuid,
    filesBasePath,
    currentDirectory,
    anchorName = null,
    isSearching = false,
    view = 'list',
    emptyActions,
    sortKey,
    sortDir = 'asc',
    onSort,
    headerEnd,
}: FileListProps) {
    const { t } = useTranslation();

    const handleRowClick = (file: FileObject, event: React.MouseEvent): boolean => {
        const isCtrlLike = event.ctrlKey || event.metaKey;
        const isShift = event.shiftKey;

        if (!isCtrlLike && !isShift) {
            return false;
        }

        event.preventDefault();
        event.stopPropagation();
        onModifierClick?.(file, event);
        return true;
    };

    const selectableFiles = filterSelectableFiles(files);
    const selectableNames = selectableFiles.map((f) => f.name);
    const allSelected = selectableNames.length > 0 && selectableNames.every((n) => selectedFiles.includes(n));

    const fileCount = files.filter((f) => f.isFile).length;
    const folderCount = files.filter((f) => !f.isFile && !f.isTrashShortcut).length;
    const totalBytes = files.reduce((sum, f) => sum + (f.isFile ? f.size : 0), 0);
    const initialLoading = loading && files.length === 0;

    const sortHeader = (key: FilesSortKey, label: string, align: 'left' | 'right', fit = false) => {
        const active = sortKey === key;
        const Arrow = sortDir === 'asc' ? ArrowUp : ArrowDown;
        if (!onSort) return <span className='truncate'>{label}</span>;
        return (
            <button
                type='button'
                onClick={() => onSort(key)}
                className={cn(
                    'hover:text-foreground focus-visible:ring-ring/60 -mx-1 inline-flex items-center gap-1 rounded px-1 py-0.5 transition-colors focus-visible:ring-2 focus-visible:outline-none',
                    !fit && 'max-w-full',
                    align === 'right' && 'flex-row-reverse',
                    active && 'text-foreground',
                )}
                aria-pressed={active}
            >
                <span className={fit ? 'whitespace-nowrap' : 'truncate'}>{label}</span>
                {active && <Arrow className='h-3 w-3 shrink-0' />}
            </button>
        );
    };

    const header = (
        <div className='text-muted-foreground flex min-h-11 items-center gap-3 border-b border-[var(--fp-surface-border)] px-4 py-1.5 text-xs font-medium'>
            <div className='flex shrink-0 items-center'>
                <Checkbox
                    checked={allSelected}
                    onCheckedChange={onSelectAll}
                    disabled={selectableNames.length === 0}
                    aria-label={t('files.shortcuts.select_all')}
                />
            </div>
            {view === 'grid' ? (
                <div className='flex min-w-0 flex-1 items-center gap-3'>
                    <span className='truncate'>{t('files.footer.select_all')}</span>
                    <span className='ml-auto flex shrink-0'>
                        {onSort && sortKey ? sortHeader(sortKey, t(`files.view.sort_${sortKey}`), 'right', true) : null}
                    </span>
                </div>
            ) : (
                <>
                    <div className='w-5 shrink-0' aria-hidden />
                    <div className='min-w-0 flex-1'>{sortHeader('name', t('files.list.header_name'), 'left')}</div>
                    <div className='hidden w-[5.5rem] shrink-0 justify-end sm:flex'>
                        {sortHeader('size', t('files.list.header_size'), 'right')}
                    </div>
                    <div className='hidden w-[9rem] shrink-0 justify-end sm:flex'>
                        {sortHeader('modified', t('files.list.header_modified'), 'right')}
                    </div>
                </>
            )}
            <div className='flex w-9 shrink-0 justify-end'>{headerEnd}</div>
        </div>
    );

    if (initialLoading) {
        return (
            <div className='fp-surface overflow-hidden rounded-lg border' aria-busy='true'>
                {header}
                <span className='sr-only'>{t('files.list.loading')}</span>
                <div className='divide-y divide-[var(--fp-surface-border)]'>
                    {Array.from({ length: 6 }).map((_, i) => (
                        <div key={i} className='flex min-h-14 items-center gap-3 px-4'>
                            <div className='bg-muted h-4 w-4 animate-pulse rounded' />
                            <div className='bg-muted h-5 w-5 animate-pulse rounded' />
                            <div
                                className='bg-muted h-3.5 animate-pulse rounded'
                                style={{ width: `${30 + ((i * 17) % 40)}%` }}
                            />
                        </div>
                    ))}
                </div>
            </div>
        );
    }

    if (files.length === 0) {
        return (
            <div className='fp-surface overflow-hidden rounded-lg border'>
                {header}
                <div className='flex flex-col items-center justify-center gap-3 px-6 py-16 text-center'>
                    {isSearching ? (
                        <SearchX className='text-muted-foreground/70 h-6 w-6' strokeWidth={1.5} aria-hidden />
                    ) : (
                        <FolderOpen className='text-muted-foreground/70 h-6 w-6' strokeWidth={1.5} aria-hidden />
                    )}
                    <div className='max-w-sm space-y-1'>
                        <h3 className='text-sm font-semibold'>
                            {isSearching ? t('files.list.empty_search_title') : t('files.list.empty_title')}
                        </h3>
                        <p className='text-muted-foreground text-[13px] leading-relaxed'>
                            {isSearching ? t('files.list.empty_search_description') : t('files.list.empty_description')}
                        </p>
                    </div>
                    {!isSearching && emptyActions && (
                        <div className='mt-1 flex flex-wrap justify-center gap-2'>{emptyActions}</div>
                    )}
                    {!isSearching && (
                        <p className='text-muted-foreground flex items-center gap-1.5 text-xs'>
                            <UploadCloud className='h-3.5 w-3.5' />
                            {t('files.list.empty_drop_hint')}
                        </p>
                    )}
                </div>
            </div>
        );
    }

    const footer = (
        <div className='text-muted-foreground border-t border-[var(--fp-surface-border)] px-4 py-2.5 text-xs'>
            <span>
                {t('files.footer.summary', {
                    folders: String(folderCount),
                    files: String(fileCount),
                    size: formatBytes(totalBytes),
                })}
            </span>
        </div>
    );

    return (
        <div className='fp-surface overflow-hidden rounded-lg border'>
            {header}

            <div
                className={
                    view === 'grid'
                        ? 'grid grid-cols-2 gap-3 p-3 sm:grid-cols-3 lg:grid-cols-5 xl:grid-cols-6'
                        : 'divide-y divide-[var(--fp-surface-border)]'
                }
            >
                {files.map((file) => (
                    <FileRow
                        grid={view === 'grid'}
                        key={file.name}
                        file={file}
                        selected={selectedFiles.includes(file.name)}
                        isAnchor={anchorName === file.name}
                        isDragging={draggingFileNames?.includes(file.name)}
                        onSelect={onSelect}
                        onRowClick={handleRowClick}
                        onNavigate={onNavigate}
                        onAction={onAction}
                        onDragStart={onRowDragStart}
                        onDragEnd={onRowDragEnd}
                        onDropFiles={onDropFiles}
                        canArchive={canArchive}
                        canEdit={canEdit}
                        canDelete={canDelete}
                        canDownload={canDownload}
                        acceptArchiveExtract={acceptArchiveExtract}
                        canShare={canShare}
                        canBrowseArchiveFeature={canBrowseArchiveFeature}
                        canDownloadDirectory={canDownloadDirectory}
                        serverUuid={serverUuid}
                        filesBasePath={filesBasePath}
                        currentDirectory={currentDirectory}
                    />
                ))}
            </div>
            {footer}
        </div>
    );
}
