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

import { RowActionsMenu } from '@/components/featherui/DataTable';
import { FileThumbnail } from './FileThumbnail';
import { FileObject } from '@/types/server';
import { formatFileSize } from '@/lib/utils';
import { formatDateTimeInTz, formatRelativeTime, parseApiDate } from '@/lib/dateUtils';
import { useDateFormatOptions } from '@/contexts/PreferencesContext';
import {
    Folder,
    FileText,
    Code,
    FileEdit,
    Eye,
    Download,
    Copy,
    Archive,
    Puzzle,
    Trash2,
    Settings,
    File as FileIcon,
    Fingerprint,
    PackageSearch,
    Share2,
    type LucideIcon,
    CopyPlus,
    Info,
} from 'lucide-react';
import { isTrashShortcut } from '@/lib/feather-trash';
import Link from 'next/link';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';
import { pluginActionHooks } from '@/lib/plugin-sdk/action-hooks';
import { FP_ACTIONS } from '@/lib/plugin-sdk/ids';
import { isBinaryLikeFileName, isDecompressibleArchiveFileName } from '@/lib/binary-like-file-names';
import { useTranslation } from '@/contexts/TranslationContext';
import React, { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ARCHIVE_EXTRACT_DRAG_MIME } from '@/lib/files-api';

const isImageName = (name: string) => /\.(png|jpg|jpeg|gif|webp|svg)$/i.test(name);
const isEditableFile = (size: number, name: string) =>
    size < 1024 * 1024 * 5 && !isBinaryLikeFileName(name) && !isImageName(name);

function formatListEntrySize(file: FileObject): string {
    if (file.isFile) {
        return formatFileSize(file.size);
    }
    if (file.directory_size !== undefined && file.directory_size !== null) {
        return formatFileSize(file.directory_size);
    }
    return '-';
}

function formatListEntrySizeMobile(file: FileObject, folderLabel: string): string {
    if (file.isFile) {
        return formatFileSize(file.size);
    }
    if (file.directory_size !== undefined && file.directory_size !== null) {
        return formatFileSize(file.directory_size);
    }
    return folderLabel;
}

interface FileRowProps {
    file: FileObject;
    selected: boolean;
    isAnchor?: boolean;
    isDragging?: boolean;
    onSelect: (name: string) => void;
    onRowClick?: (file: FileObject, event: React.MouseEvent) => boolean;
    onNavigate: (name: string) => void;
    onAction: (action: string, file: FileObject) => void;
    onDragStart?: (file: FileObject, event: React.DragEvent) => void;
    onDragEnd?: (file: FileObject, event: React.DragEvent) => void;
    onDropFiles?: (destinationFolder: FileObject, event: React.DragEvent) => void;
    onContextMenuOpen?: (file: FileObject) => void;
    /** Render as a grid tile instead of a list row. */
    grid?: boolean;
    canArchive: boolean;
    canEdit: boolean;
    canDelete: boolean;
    canDownload: boolean;
    /** Accept drag-and-drop from archive browse (extract) onto this folder row */
    acceptArchiveExtract?: boolean;
    /** Show share action when daemon supports it */
    canShare?: boolean;
    /** Show archive browse action when daemon supports it */
    canBrowseArchiveFeature?: boolean;
    /** Show download-folder action when daemon supports directory_download */
    canDownloadDirectory?: boolean;
    serverUuid: string;
    /** When set, edit links use `${filesBasePath}/edit?...` instead of `/server/{uuid}/files/edit?...`. */
    filesBasePath?: string;
    currentDirectory: string;
}

const DRAG_MIME = 'application/x-featherpanel-files';

interface MenuAction {
    key: string;
    label: string;
    Icon: LucideIcon;
    danger?: boolean;
    separatorBefore?: boolean;
    onSelect?: () => void;
}

interface ContextMenuState {
    x: number;
    y: number;
}

function RowContextMenu({
    state,
    actions,
    onAction,
    onClose,
}: {
    state: ContextMenuState;
    actions: MenuAction[];
    onAction: (key: string) => void;
    onClose: () => void;
}) {
    const menuRef = useRef<HTMLDivElement>(null);
    const { t } = useTranslation();

    useEffect(() => {
        const handleOutside = (e: MouseEvent) => {
            if (menuRef.current && !menuRef.current.contains(e.target as Node)) onClose();
        };
        const handleKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.stopPropagation();
                onClose();
            }
        };
        const handleScroll = (event: Event) => {
            if (!(event.target instanceof Node) || !menuRef.current?.contains(event.target)) onClose();
        };
        window.addEventListener('mousedown', handleOutside, true);
        window.addEventListener('contextmenu', handleOutside, true);
        window.addEventListener('keydown', handleKey, true);
        window.addEventListener('scroll', handleScroll, true);
        window.addEventListener('resize', handleScroll);
        return () => {
            window.removeEventListener('mousedown', handleOutside, true);
            window.removeEventListener('contextmenu', handleOutside, true);
            window.removeEventListener('keydown', handleKey, true);
            window.removeEventListener('scroll', handleScroll, true);
            window.removeEventListener('resize', handleScroll);
        };
    }, [onClose]);

    useLayoutEffect(() => {
        const el = menuRef.current;
        if (!el) return;
        const rect = el.getBoundingClientRect();
        const margin = 8;
        let left = state.x;
        let top = state.y;
        if (left + rect.width + margin > window.innerWidth) {
            left = Math.max(margin, window.innerWidth - rect.width - margin);
        }
        if (top + rect.height + margin > window.innerHeight) {
            top = Math.max(margin, window.innerHeight - rect.height - margin);
        }
        el.style.left = `${left}px`;
        el.style.top = `${top}px`;
    }, [state.x, state.y, actions]);

    return createPortal(
        <div
            ref={menuRef}
            role='menu'
            className='fp-menu-surface animate-in fade-in zoom-in-95 fixed z-1000 max-h-[calc(100dvh-1rem)] min-w-48 overflow-y-auto overscroll-contain rounded-lg border p-1 shadow-sm duration-100 focus:outline-none'
            style={{ left: state.x, top: state.y }}
            onContextMenu={(e) => e.preventDefault()}
        >
            {actions.map((a, idx) => (
                <React.Fragment key={a.key}>
                    {a.separatorBefore && idx > 0 && <div className='-mx-1 my-1 h-px bg-[var(--fp-surface-border)]' />}
                    <button
                        type='button'
                        role='menuitem'
                        data-testid={a.key.startsWith('plugin-') ? 'plugin-file-context-plugin-item' : undefined}
                        onClick={(e) => {
                            e.stopPropagation();
                            if (a.onSelect) {
                                a.onSelect();
                                onClose();
                            } else {
                                onAction(a.key);
                            }
                        }}
                        className={cn(
                            'group hover:bg-primary/10 hover:text-primary focus:bg-primary/10 focus:text-primary flex w-full items-center rounded-lg px-3 py-2 text-sm font-medium transition-colors focus:outline-none',
                            a.danger && 'text-red-500 hover:bg-red-500/10 hover:text-red-500 focus:bg-red-500/10',
                        )}
                    >
                        <a.Icon className='mr-2 h-4 w-4 opacity-80 group-hover:opacity-100' />
                        <span className='flex-1 text-left'>{a.label}</span>
                        {MENU_KBD[a.key] && (
                            <kbd className='text-muted-foreground border-border/70 bg-muted/40 ml-4 rounded border px-1.5 py-px font-mono text-xs font-medium'>
                                {t(MENU_KBD[a.key])}
                            </kbd>
                        )}
                    </button>
                </React.Fragment>
            ))}
        </div>,
        document.body,
    );
}

/** Keyboard hints shown next to context menu entries that have a list shortcut. */
const MENU_KBD: Record<string, string> = {
    edit: 'files.row.kbd.enter',
    rename: 'files.row.kbd.f2',
    delete: 'files.row.kbd.delete',
};

/** Colour tile per file type so the list scans faster. Purely visual. */
const FILE_TONES: [RegExp, string][] = [
    [/\.(jar|war)$/i, 'bg-red-500/10 text-red-600 dark:text-red-400'],
    [/\.(zip|tar|gz|tgz|rar|7z|xz|bz2)$/i, 'bg-amber-500/10 text-amber-700 dark:text-amber-400'],
    [/\.(png|jpe?g|gif|webp|svg|ico|bmp)$/i, 'bg-pink-500/10 text-pink-600 dark:text-pink-400'],
    [/\.(ya?ml|json|toml|ini|cfg|conf|properties|env|xml)$/i, 'bg-violet-500/10 text-violet-600 dark:text-violet-400'],
    [/\.(js|mjs|ts|tsx|jsx|py|java|kt|lua|php|go|rs|cs|cpp|c|h|rb)$/i, 'bg-sky-500/10 text-sky-700 dark:text-sky-400'],
    [/\.(sh|bash|bat|cmd|ps1)$/i, 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400'],
    [/\.(log|txt|md)$/i, 'bg-zinc-500/10 text-zinc-600 dark:text-zinc-300'],
];
function fileTypeTone(name: string): string {
    for (const [re, tone] of FILE_TONES) if (re.test(name)) return tone;
    return 'bg-muted text-muted-foreground';
}

export function FileRow({
    file,
    selected,
    isAnchor = false,
    isDragging = false,
    onSelect,
    onRowClick,
    onNavigate,
    onAction,
    onDragStart,
    onDragEnd,
    onDropFiles,
    onContextMenuOpen,
    grid = false,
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
}: FileRowProps) {
    const { t } = useTranslation();
    const virtualTrash = isTrashShortcut(file);
    const dateOpts = useDateFormatOptions();
    const { modifiedRelative, modifiedTitle } = useMemo(() => {
        if (!parseApiDate(file.modified_at)) {
            return { modifiedRelative: t('common.not_available'), modifiedTitle: undefined as string | undefined };
        }
        return {
            modifiedRelative: formatRelativeTime(file.modified_at, dateOpts),
            modifiedTitle: formatDateTimeInTz(file.modified_at, dateOpts),
        };
    }, [file.modified_at, dateOpts, t]);
    const rowRef = useRef<HTMLDivElement>(null);
    const [isDropTarget, setIsDropTarget] = useState(false);
    const dragCounterRef = useRef(0);
    const [contextMenu, setContextMenu] = useState<ContextMenuState | null>(null);
    const [pluginMenuActions, setPluginMenuActions] = useState<MenuAction[]>([]);
    const pluginMenuRequestId = useRef(0);

    useEffect(() => {
        const row = rowRef.current;
        if (!isAnchor || !row) return;
        // Scroll only the page's own scroll container. Element.scrollIntoView() also scrolls
        // overflow-hidden ancestors, which could shift the whole shell and hide the top bar.
        const container = row.closest<HTMLElement>('.fp-shell-main');
        if (!container) return;
        const rowRect = row.getBoundingClientRect();
        const boxRect = container.getBoundingClientRect();
        if (rowRect.top < boxRect.top) {
            container.scrollBy({ top: rowRect.top - boxRect.top - 8, behavior: 'smooth' });
        } else if (rowRect.bottom > boxRect.bottom) {
            container.scrollBy({ top: rowRect.bottom - boxRect.bottom + 8, behavior: 'smooth' });
        }
    }, [isAnchor]);

    const canBrowseArchive =
        canBrowseArchiveFeature &&
        file.isFile &&
        isDecompressibleArchiveFileName(file.name) &&
        (canEdit || canDownload);

    const menuActions = useMemo<MenuAction[]>(() => {
        if (virtualTrash) {
            const items: MenuAction[] = [{ key: 'trash-open', label: t('files.row.trash_open'), Icon: Trash2 }];
            if (canDelete && (file.trashItemCount ?? 0) > 0) {
                items.push({
                    key: 'trash-empty',
                    label: t('files.row.trash_empty'),
                    Icon: Trash2,
                    danger: true,
                    separatorBefore: true,
                });
            }
            return items;
        }
        const items: MenuAction[] = [];
        if (file.isFile && isDecompressibleArchiveFileName(file.name) && canArchive) {
            items.push({ key: 'decompress', label: t('files.row.extract'), Icon: Archive });
        }
        if (file.isFile && isImageName(file.name)) {
            items.push({ key: 'preview', label: t('files.row.preview'), Icon: Eye });
        }
        if (file.isFile && isEditableFile(file.size, file.name) && canEdit) {
            items.push({ key: 'edit', label: t('files.row.edit'), Icon: Code });
        }
        if (canEdit) {
            items.push({ key: 'rename', label: t('files.row.rename'), Icon: FileEdit });
        }
        if (file.isFile && canDownload) {
            items.push({ key: 'download', label: t('files.row.download'), Icon: Download });
            if (canShare) {
                items.push({ key: 'share', label: t('files.row.share'), Icon: Share2 });
            }
        }
        if (!file.isFile && canDownload && canDownloadDirectory) {
            items.push({ key: 'download-directory', label: t('files.row.download_folder'), Icon: Download });
        }
        if (canEdit) {
            items.push({ key: 'duplicate', label: t('files.row.duplicate'), Icon: CopyPlus });
            items.push({ key: 'copy', label: t('files.row.copy'), Icon: Copy });
            items.push({ key: 'move', label: t('files.row.move'), Icon: FileIcon });
        }
        if (file.isFile && canDownload) {
            items.push({ key: 'hash', label: t('files.row.hash'), Icon: Fingerprint });
        }
        if (canBrowseArchive) {
            items.push({ key: 'browse-archive', label: t('files.row.browse_archive'), Icon: PackageSearch });
        }
        if (canEdit) {
            items.push({ key: 'compress', label: t('files.row.compress'), Icon: Archive });
            items.push({ key: 'permissions', label: t('files.row.permissions'), Icon: Settings });
        }
        items.push({ key: 'info', label: t('files.row.info'), Icon: Info, separatorBefore: true });
        if (canDelete) {
            items.push({
                key: 'delete',
                label: t('files.row.delete'),
                Icon: Trash2,
                danger: true,
                separatorBefore: true,
            });
        }
        return items;
    }, [
        file,
        canArchive,
        canEdit,
        canDelete,
        canDownload,
        canShare,
        t,
        canBrowseArchive,
        canDownloadDirectory,
        virtualTrash,
    ]);

    const handleRowClick = (e: React.MouseEvent) => {
        if (onRowClick?.(file, e)) {
            return;
        }
        if (virtualTrash) {
            onNavigate(file.name);
            return;
        }
        if (!file.isFile) {
            onNavigate(file.name);
        } else if (canBrowseArchive) {
            onAction('browse-archive', file);
        } else if (isEditableFile(file.size, file.name) && canEdit) {
            onAction('edit', file);
        } else if (isImageName(file.name)) {
            onAction('preview', file);
        }
    };

    const handleContextMenu = (e: React.MouseEvent) => {
        e.preventDefault();
        e.stopPropagation();
        onContextMenuOpen?.(file);
        setContextMenu({ x: e.clientX, y: e.clientY });
        setPluginMenuActions([]);
        const requestId = ++pluginMenuRequestId.current;
        const directory = currentDirectory || '/';
        const fullPath = `${directory === '/' ? '' : directory.replace(/\/$/, '')}/${file.name}`;
        void pluginActionHooks
            .run(FP_ACTIONS.FILES_CONTEXTMENU, {
                file,
                path: fullPath,
                directory: Boolean(file.directory) || !file.isFile,
                serverUuid,
                items: [],
            })
            .then((ctx) => {
                if (requestId !== pluginMenuRequestId.current) {
                    return;
                }
                const items = Array.isArray(ctx.items) ? ctx.items : [];
                const next: MenuAction[] = [];
                items.forEach((item, index) => {
                    if (!item || typeof item !== 'object') return;
                    const record = item as Record<string, unknown>;
                    const label = typeof record.label === 'string' ? record.label : '';
                    const key = typeof record.key === 'string' && record.key !== '' ? record.key : `plugin-${index}`;
                    if (label === '') return;
                    const onSelect =
                        typeof record.onSelect === 'function' ? (record.onSelect as () => void) : undefined;
                    next.push({
                        key,
                        label,
                        Icon: Puzzle,
                        danger: Boolean(record.danger),
                        separatorBefore: index === 0 || Boolean(record.separatorBefore),
                        onSelect,
                    });
                });
                setPluginMenuActions(next);
            })
            .catch(() => {
                if (requestId === pluginMenuRequestId.current) {
                    setPluginMenuActions([]);
                }
            });
    };

    const isFolderDropTarget = !virtualTrash && !file.isFile && !!onDropFiles && (canEdit || acceptArchiveExtract);

    const handleDragStart = (e: React.DragEvent) => {
        if (!onDragStart) {
            e.preventDefault();
            return;
        }
        onDragStart(file, e);
    };

    const handleDragEnd = (e: React.DragEvent) => {
        dragCounterRef.current = 0;
        setIsDropTarget(false);
        onDragEnd?.(file, e);
    };

    const acceptsFolderDrop = (e: React.DragEvent) => {
        if (canEdit && e.dataTransfer.types.includes(DRAG_MIME)) return true;
        if (acceptArchiveExtract && e.dataTransfer.types.includes(ARCHIVE_EXTRACT_DRAG_MIME)) return true;
        return false;
    };

    const handleDragEnter = (e: React.DragEvent) => {
        if (!isFolderDropTarget || !acceptsFolderDrop(e)) return;
        e.preventDefault();
        e.stopPropagation();
        dragCounterRef.current += 1;
        if (!isDragging) setIsDropTarget(true);
    };

    const handleDragOver = (e: React.DragEvent) => {
        if (!isFolderDropTarget || !acceptsFolderDrop(e)) return;
        e.preventDefault();
        e.stopPropagation();
        const archiveDrag = acceptArchiveExtract && e.dataTransfer.types.includes(ARCHIVE_EXTRACT_DRAG_MIME);
        if (archiveDrag) {
            e.dataTransfer.dropEffect = 'copy';
        } else {
            e.dataTransfer.dropEffect = isDragging ? 'none' : 'move';
        }
    };

    const handleDragLeave = (e: React.DragEvent) => {
        if (!isFolderDropTarget || !acceptsFolderDrop(e)) return;
        e.preventDefault();
        e.stopPropagation();
        dragCounterRef.current = Math.max(0, dragCounterRef.current - 1);
        if (dragCounterRef.current === 0) {
            setIsDropTarget(false);
        }
    };

    const handleDrop = (e: React.DragEvent) => {
        if (!isFolderDropTarget || !acceptsFolderDrop(e)) return;
        e.preventDefault();
        e.stopPropagation();
        dragCounterRef.current = 0;
        setIsDropTarget(false);
        const archiveDrag = acceptArchiveExtract && e.dataTransfer.types.includes(ARCHIVE_EXTRACT_DRAG_MIME);
        if (!archiveDrag && isDragging) return;
        onDropFiles?.(file, e);
    };

    return (
        <div
            ref={rowRef}
            draggable={!virtualTrash && !!onDragStart}
            onDragStart={handleDragStart}
            onDragEnd={handleDragEnd}
            onDragEnter={handleDragEnter}
            onDragOver={handleDragOver}
            onDragLeave={handleDragLeave}
            onDrop={handleDrop}
            onContextMenu={handleContextMenu}
            className={cn(
                grid
                    ? 'group fp-surface hover:border-primary/40 relative flex cursor-pointer flex-col items-center gap-2 rounded-lg border px-3 pt-8 pb-3 text-center transition-all select-none'
                    : 'group hover:bg-foreground/[0.03] flex min-h-11 cursor-pointer items-center gap-3 bg-transparent px-4 py-1.5 transition-colors select-none',
                selected && 'bg-primary/5 dark:bg-primary/10',
                selected && !grid && 'shadow-[inset_3px_0_0_hsl(var(--primary))]',
                selected && grid && 'border-primary/50 ring-primary/30 ring-1',
                isAnchor && 'ring-primary/40 ring-1 ring-inset',
                isDragging && 'opacity-40',
                isDropTarget && !isDragging && 'bg-primary/15 dark:bg-primary/20 ring-primary/60 ring-2 ring-inset',
            )}
            onClick={handleRowClick}
        >
            <div
                className={cn('pointer-events-auto shrink-0', grid && 'absolute top-2.5 left-2.5')}
                onClick={(e) => e.stopPropagation()}
            >
                <Checkbox
                    checked={selected}
                    disabled={virtualTrash}
                    onCheckedChange={() => onSelect(file.name)}
                    className='disabled:cursor-not-allowed disabled:opacity-40'
                />
            </div>

            {grid && file.isFile && isImageName(file.name) ? (
                <FileThumbnail
                    serverUuid={serverUuid}
                    path={
                        currentDirectory.endsWith('/')
                            ? `${currentDirectory}${file.name}`
                            : `${currentDirectory}/${file.name}`
                    }
                    size={file.size}
                    fallback={
                        <div
                            className={cn(
                                'flex shrink-0 items-center justify-center rounded-lg transition-all',
                                grid ? 'h-12 w-12 border border-[var(--fp-surface-border)]' : 'h-5 w-5 !bg-transparent',
                                virtualTrash
                                    ? 'border-primary/20 bg-primary/10 text-primary'
                                    : file.isFile
                                      ? fileTypeTone(file.name)
                                      : 'bg-amber-500/10 text-amber-700 dark:text-amber-400',
                            )}
                        >
                            {virtualTrash ? (
                                <Trash2 className='h-4.5 w-4.5' />
                            ) : file.isFile ? (
                                isImageName(file.name) ? (
                                    <Eye className='h-4.5 w-4.5' />
                                ) : canBrowseArchive ? (
                                    <Archive className='h-4.5 w-4.5' />
                                ) : (
                                    <FileText className='h-4.5 w-4.5' />
                                )
                            ) : (
                                <Folder className='h-4.5 w-4.5 fill-amber-500/10' />
                            )}
                        </div>
                    }
                />
            ) : (
                <div
                    className={cn(
                        'flex shrink-0 items-center justify-center rounded-lg transition-all',
                        grid ? 'h-12 w-12 border border-[var(--fp-surface-border)]' : 'h-5 w-5 !bg-transparent',
                        virtualTrash
                            ? 'border-primary/20 bg-primary/10 text-primary'
                            : file.isFile
                              ? fileTypeTone(file.name)
                              : 'bg-amber-500/10 text-amber-700 dark:text-amber-400',
                    )}
                >
                    {virtualTrash ? (
                        <Trash2 className='h-4.5 w-4.5' />
                    ) : file.isFile ? (
                        isImageName(file.name) ? (
                            <Eye className='h-4.5 w-4.5' />
                        ) : canBrowseArchive ? (
                            <Archive className='h-4.5 w-4.5' />
                        ) : (
                            <FileText className='h-4.5 w-4.5' />
                        )
                    ) : (
                        <Folder className='h-4.5 w-4.5 fill-amber-500/10' />
                    )}
                </div>
            )}

            <div className={cn('pointer-events-auto min-w-0 overflow-hidden', grid ? 'w-full' : 'flex-1')}>
                {(() => {
                    const fullPath = currentDirectory.endsWith('/')
                        ? `${currentDirectory}${file.name}`
                        : `${currentDirectory}/${file.name}`;

                    if (virtualTrash) {
                        return (
                            <Link
                                href={`/server/${serverUuid}/files/trash`}
                                className='text-foreground block truncate text-sm font-medium'
                                onClick={(e) => {
                                    if (onRowClick?.(file, e)) {
                                        e.preventDefault();
                                        return;
                                    }
                                    e.preventDefault();
                                    onNavigate(file.name);
                                }}
                            >
                                {file.name}
                            </Link>
                        );
                    }

                    if (!file.isFile) {
                        return (
                            <Link
                                href={`?path=${encodeURIComponent(fullPath)}`}
                                className='text-foreground block truncate text-sm font-medium'
                                onClick={(e) => {
                                    if (onRowClick?.(file, e)) {
                                        e.preventDefault();
                                        return;
                                    }
                                    e.preventDefault();
                                    onNavigate(file.name);
                                }}
                            >
                                {file.name}
                            </Link>
                        );
                    } else if (isEditableFile(file.size, file.name) && canEdit) {
                        const editBase = filesBasePath || `/server/${serverUuid}/files`;
                        return (
                            <Link
                                href={`${editBase}/edit?file=${encodeURIComponent(file.name)}&directory=${encodeURIComponent(currentDirectory || '/')}`}
                                className='text-foreground block truncate text-sm font-medium'
                                onClick={(e) => {
                                    if (onRowClick?.(file, e)) {
                                        e.preventDefault();
                                    }
                                }}
                            >
                                {file.name}
                            </Link>
                        );
                    } else if (isImageName(file.name)) {
                        return (
                            <button
                                onClick={(e) => {
                                    if (onRowClick?.(file, e)) {
                                        e.preventDefault();
                                        e.stopPropagation();
                                        return;
                                    }
                                    e.preventDefault();
                                    e.stopPropagation();
                                    onAction('preview', file);
                                }}
                                className='text-foreground block w-full truncate text-left text-sm font-medium'
                            >
                                {file.name}
                            </button>
                        );
                    } else if (canBrowseArchive) {
                        return (
                            <button
                                type='button'
                                onClick={(e) => {
                                    if (onRowClick?.(file, e)) {
                                        e.preventDefault();
                                        e.stopPropagation();
                                        return;
                                    }
                                    e.preventDefault();
                                    e.stopPropagation();
                                    onAction('browse-archive', file);
                                }}
                                className='text-foreground block w-full truncate text-left text-sm font-medium'
                            >
                                {file.name}
                            </button>
                        );
                    } else {
                        return (
                            <span
                                className='text-foreground block cursor-default truncate text-sm font-medium'
                                onClick={(e) => e.stopPropagation()}
                                title={t('files.row.cant_preview')}
                            >
                                {file.name}
                            </span>
                        );
                    }
                })()}
                <div
                    className={cn(
                        'text-muted-foreground flex items-center gap-2 text-xs',
                        grid ? 'justify-center' : 'sm:hidden',
                    )}
                >
                    <span>{formatListEntrySizeMobile(file, t('files.row.folder_label'))}</span>
                    <span className='opacity-30'>•</span>
                    <span title={modifiedTitle}>{modifiedRelative}</span>
                </div>
            </div>

            <div
                className={cn(
                    'text-muted-foreground hidden w-[5.5rem] shrink-0 text-right text-xs tabular-nums',
                    !grid && 'sm:block',
                )}
            >
                {formatListEntrySize(file)}
            </div>

            <div
                className={cn(
                    'text-muted-foreground hidden w-[9rem] shrink-0 truncate text-right text-xs',
                    !grid && 'sm:block',
                )}
                title={modifiedTitle}
            >
                {modifiedRelative}
            </div>

            <div
                className={cn('flex w-9 shrink-0 justify-end', grid && 'absolute top-2 right-2')}
                onClick={(e) => e.stopPropagation()}
            >
                <RowActionsMenu
                    items={menuActions.map((a) => ({
                        label: a.label,
                        icon: a.Icon,
                        destructive: a.danger,
                        separated: a.separatorBefore,
                        onClick: () => onAction(a.key, file),
                    }))}
                />
            </div>

            {contextMenu && (
                <RowContextMenu
                    state={contextMenu}
                    actions={[...menuActions, ...pluginMenuActions]}
                    onAction={(key) => {
                        setContextMenu(null);
                        onAction(key, file);
                    }}
                    onClose={() => setContextMenu(null)}
                />
            )}
        </div>
    );
}
