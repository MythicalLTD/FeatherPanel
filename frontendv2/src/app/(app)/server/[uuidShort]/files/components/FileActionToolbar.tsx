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

import type { ReactNode } from 'react';
import { Button } from '@/components/featherui/Button';
import {
    RefreshCw,
    Upload,
    Trash2,
    FolderPlus,
    FilePlus,
    FileUp,
    FolderUp,
    Download,
    Archive,
    Move,
    Copy,
    ShieldCheck,
    MoreHorizontal,
    X,
    Boxes,
    ChevronDown,
    Code2,
    Send,
    Plus,
    Link2,
} from 'lucide-react';
import { cn } from '@/lib/utils';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/TranslationContext';

const iconBtn =
    'text-muted-foreground hover:text-foreground hover:bg-muted/60 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg transition-colors focus-visible:ring-2 focus-visible:ring-ring/60 focus-visible:outline-none disabled:opacity-50';

interface FileToolbarActionsProps {
    loading: boolean;
    onRefresh: () => void;
    onCreateFile: () => void;
    onCreateFolder: () => void;
    onUploadFiles?: () => void;
    onUploadFolders?: () => void;
    onPullFile?: () => void;
    onWipeAll?: () => void;
    onIgnoredContent?: () => void;
    onOpenInIDE?: () => void;
    onOpenInCalagopus?: () => void;
    canCreate: boolean;
    canDelete: boolean;
    currentDirectory: string;
}

/**
 * Folder actions that sit at the end of the breadcrumb bar: refresh, a "New" menu,
 * the primary upload menu and an overflow menu for everything used less often.
 */
export function FileToolbarActions({
    loading,
    onRefresh,
    onCreateFile,
    onCreateFolder,
    onUploadFiles,
    onUploadFolders,
    onPullFile,
    onWipeAll,
    onIgnoredContent,
    onOpenInIDE,
    onOpenInCalagopus,
    canCreate,
    canDelete,
    currentDirectory,
}: FileToolbarActionsProps) {
    const { t } = useTranslation();
    const canWipe = Boolean(onWipeAll) && canDelete && currentDirectory === '/';
    const pullInMore = Boolean(onPullFile) && !canCreate;
    const hasMore = Boolean(onOpenInIDE || onOpenInCalagopus || onIgnoredContent || canWipe || pullInMore);
    const hasUpload = canCreate && Boolean(onUploadFiles || onUploadFolders);

    return (
        <div className='flex shrink-0 items-center gap-1'>
            <button
                type='button'
                onClick={onRefresh}
                disabled={loading}
                className={iconBtn}
                aria-label={t('files.toolbar.refresh')}
                title={`${t('files.toolbar.refresh')} (F5)`}
            >
                <RefreshCw className={cn('h-4 w-4', loading && 'animate-spin motion-reduce:animate-none')} />
            </button>

            {canCreate && (
                <DropdownMenu>
                    <DropdownMenuTrigger
                        as={Button}
                        variant='outline'
                        size='sm'
                        className='h-8 gap-1.5 px-2 sm:px-2.5'
                        aria-label={t('files.toolbar.new')}
                    >
                        <Plus className='h-4 w-4' />
                        <span className='hidden sm:inline'>{t('files.toolbar.new')}</span>
                        <ChevronDown className='text-muted-foreground hidden h-3.5 w-3.5 sm:block' />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align='end' className='min-w-44'>
                        <DropdownMenuItem onClick={onCreateFile}>
                            <FilePlus className='mr-2 h-4 w-4' />
                            {t('files.toolbar.new_file')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onClick={onCreateFolder}>
                            <FolderPlus className='mr-2 h-4 w-4' />
                            {t('files.toolbar.new_folder')}
                        </DropdownMenuItem>
                        {onPullFile && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onClick={onPullFile}>
                                    <Link2 className='mr-2 h-4 w-4' />
                                    {t('files.toolbar.pull_from_url')}
                                </DropdownMenuItem>
                            </>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>
            )}

            {hasUpload && (
                <DropdownMenu>
                    <DropdownMenuTrigger
                        as={Button}
                        size='sm'
                        className='h-8 gap-1.5 px-2 sm:px-3'
                        aria-label={t('files.toolbar.upload')}
                    >
                        <Upload className='h-4 w-4' />
                        <span className='hidden sm:inline'>{t('files.toolbar.upload')}</span>
                        <ChevronDown className='hidden h-3.5 w-3.5 opacity-70 sm:block' />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align='end' className='min-w-44'>
                        {onUploadFiles && (
                            <DropdownMenuItem onClick={onUploadFiles}>
                                <FileUp className='mr-2 h-4 w-4' />
                                {t('files.toolbar.upload_files')}
                            </DropdownMenuItem>
                        )}
                        {onUploadFolders && (
                            <DropdownMenuItem onClick={onUploadFolders}>
                                <FolderUp className='mr-2 h-4 w-4' />
                                {t('files.toolbar.upload_folders')}
                            </DropdownMenuItem>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>
            )}

            {hasMore && (
                <DropdownMenu>
                    <DropdownMenuTrigger
                        className={iconBtn}
                        aria-label={t('files.toolbar.more_actions')}
                        title={t('files.toolbar.more_actions')}
                    >
                        <MoreHorizontal className='h-4 w-4' />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align='end' className='min-w-48'>
                        {onOpenInIDE && (
                            <DropdownMenuItem onClick={onOpenInIDE}>
                                <Boxes className='mr-2 h-4 w-4' />
                                {t('files.toolbar.open_in_ide')}
                            </DropdownMenuItem>
                        )}
                        {onOpenInCalagopus && (
                            <DropdownMenuItem onClick={onOpenInCalagopus}>
                                <Code2 className='mr-2 h-4 w-4' />
                                {t('files.toolbar.open_in_vscode')}
                            </DropdownMenuItem>
                        )}
                        {pullInMore && onPullFile && (
                            <DropdownMenuItem onClick={onPullFile}>
                                <Link2 className='mr-2 h-4 w-4' />
                                {t('files.toolbar.pull_from_url')}
                            </DropdownMenuItem>
                        )}
                        {onIgnoredContent && (
                            <DropdownMenuItem onClick={onIgnoredContent}>
                                <ShieldCheck className='mr-2 h-4 w-4' />
                                {t('files.toolbar.ignored_content')}
                            </DropdownMenuItem>
                        )}
                        {canWipe && onWipeAll && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    onClick={onWipeAll}
                                    className='text-red-600 focus:bg-red-500/10 focus:text-red-600 dark:text-red-400 dark:focus:text-red-400'
                                >
                                    <Trash2 className='mr-2 h-4 w-4' />
                                    {t('files.toolbar.wipe_all')}
                                </DropdownMenuItem>
                            </>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>
            )}
        </div>
    );
}

interface FileSelectionBarProps {
    selectedCount: number;
    onClearSelection: () => void;
    onArchiveSelected: () => void;
    onDeleteSelected: () => void;
    onCopySelected: () => void;
    onMoveSelected: () => void;
    onPermissionsSelected: () => void;
    /** Download every selected entry (files directly, folders when the daemon supports it). */
    onDownloadSelected?: () => void;
    /** Copy or move the selection to another server. */
    onTransferSelected?: () => void;
    canDelete: boolean;
}

function BarButton({
    icon,
    label,
    onClick,
    className,
}: {
    icon: ReactNode;
    label: string;
    onClick: () => void;
    className?: string;
}) {
    return (
        <button
            type='button'
            onClick={onClick}
            title={label}
            aria-label={label}
            className={cn(
                'text-foreground/80 hover:text-foreground hover:bg-muted/70 focus-visible:ring-ring/60 inline-flex h-9 min-w-9 shrink-0 items-center justify-center gap-2 rounded-lg px-2 text-sm font-medium transition-colors focus-visible:ring-2 focus-visible:outline-none xl:px-2.5',
                className,
            )}
        >
            {icon}
            <span className='hidden xl:inline'>{label}</span>
        </button>
    );
}

/**
 * Floating bar shown while files are selected. It sticks to the bottom of the
 * viewport, so the breadcrumbs stay in place as drop targets.
 */
export function FileSelectionBar({
    selectedCount,
    onClearSelection,
    onArchiveSelected,
    onDeleteSelected,
    onCopySelected,
    onMoveSelected,
    onPermissionsSelected,
    onDownloadSelected,
    onTransferSelected,
    canDelete,
}: FileSelectionBarProps) {
    const { t } = useTranslation();
    if (selectedCount === 0) return null;
    const ic = 'h-4 w-4 shrink-0';

    return (
        <div className='pointer-events-none sticky bottom-4 z-30 flex justify-center px-2'>
            <div
                role='toolbar'
                aria-label={t('files.footer.selected', { count: String(selectedCount) })}
                className='fp-menu-surface animate-in fade-in slide-in-from-bottom-2 pointer-events-auto flex max-w-full items-center gap-1 rounded-xl border p-1.5 shadow-lg duration-200 motion-reduce:animate-none'
            >
                <button
                    type='button'
                    onClick={onClearSelection}
                    className='text-muted-foreground hover:text-foreground hover:bg-muted/70 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg transition-colors'
                    title={`${t('files.toolbar.clear_selection')} (Esc)`}
                    aria-label={t('files.toolbar.clear_selection')}
                >
                    <X className='h-4 w-4' />
                </button>
                <span className='pr-2 pl-0.5 text-sm font-medium whitespace-nowrap tabular-nums'>
                    <span className='sm:hidden'>{selectedCount}</span>
                    <span className='hidden sm:inline'>
                        {t('files.footer.selected', { count: String(selectedCount) })}
                    </span>
                </span>
                <div className='bg-border mx-0.5 h-5 w-px shrink-0' aria-hidden />
                <div className='no-scrollbar flex min-w-0 items-center gap-0.5 overflow-x-auto'>
                    {onDownloadSelected && (
                        <BarButton
                            icon={<Download className={ic} />}
                            label={t('files.toolbar.download')}
                            onClick={onDownloadSelected}
                        />
                    )}
                    <BarButton
                        icon={<Move className={ic} />}
                        label={t('files.toolbar.move')}
                        onClick={onMoveSelected}
                    />
                    <BarButton
                        icon={<Copy className={ic} />}
                        label={t('files.toolbar.copy')}
                        onClick={onCopySelected}
                    />
                    <BarButton
                        icon={<Archive className={ic} />}
                        label={t('files.toolbar.compress')}
                        onClick={onArchiveSelected}
                    />
                    {onTransferSelected && (
                        <BarButton
                            icon={<Send className={ic} />}
                            label={t('files.toolbar.send_to_server')}
                            onClick={onTransferSelected}
                        />
                    )}
                    <BarButton
                        icon={<ShieldCheck className={ic} />}
                        label={t('files.toolbar.permissions')}
                        onClick={onPermissionsSelected}
                    />
                </div>
                {canDelete && (
                    <>
                        <div className='bg-border mx-0.5 h-5 w-px shrink-0' aria-hidden />
                        <BarButton
                            icon={<Trash2 className={ic} />}
                            label={t('common.delete')}
                            onClick={onDeleteSelected}
                            className='text-red-600 hover:bg-red-500/10 hover:text-red-600 dark:text-red-400 dark:hover:text-red-400'
                        />
                    </>
                )}
            </div>
        </div>
    );
}
