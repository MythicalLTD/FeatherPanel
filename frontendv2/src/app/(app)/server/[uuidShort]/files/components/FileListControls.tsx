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

import { useState } from 'react';
import { Popover, PopoverButton, PopoverPanel } from '@headlessui/react';
import { ArrowDownWideNarrow, ArrowUpNarrowWide, ChevronDown, LayoutGrid, List, SlidersHorizontal } from 'lucide-react';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';
import type { FilesSortKey, FilesViewPrefs } from '@/lib/files-view-prefs';

const SHORTCUTS: { keys: string; label: string }[] = [
    { keys: 'Ctrl+F', label: 'files.shortcuts.search' },
    { keys: 'Ctrl+A', label: 'files.shortcuts.select_all' },
    { keys: 'Enter', label: 'files.shortcuts.open' },
    { keys: 'Backspace', label: 'files.shortcuts.up' },
    { keys: 'F2', label: 'files.shortcuts.rename' },
    { keys: 'Del', label: 'files.shortcuts.delete' },
    { keys: 'F5', label: 'files.shortcuts.refresh' },
    { keys: 'Space', label: 'files.shortcuts.toggle' },
    { keys: 'Esc', label: 'files.shortcuts.clear' },
];

export const FILE_SORT_KEYS: FilesSortKey[] = ['name', 'size', 'modified'];

const segBtn = (active: boolean) =>
    cn(
        'inline-flex h-7 flex-1 items-center justify-center gap-1.5 rounded-md px-2 text-xs font-medium transition-colors focus-visible:ring-2 focus-visible:ring-ring/60 focus-visible:outline-none',
        active ? 'bg-background text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
    );

/** Next sort state when a column (or sort option) is picked: same key flips the direction. */
export function nextSort(prefs: FilesViewPrefs, key: FilesSortKey): Partial<FilesViewPrefs> {
    return prefs.sortKey === key
        ? { sortDir: prefs.sortDir === 'asc' ? 'desc' : 'asc' }
        : { sortKey: key, sortDir: key === 'name' ? 'asc' : 'desc' };
}

/**
 * Compact "view options" button for the file list header: sort, layout, hidden files,
 * the quick access panel and the keyboard shortcut reference, all in one popover.
 */
export function FileViewOptions({
    prefs,
    onChange,
    showQuickPanelToggle = false,
}: {
    prefs: FilesViewPrefs;
    onChange: (patch: Partial<FilesViewPrefs>) => void;
    /** Show the switch for the desktop quick access panel. */
    showQuickPanelToggle?: boolean;
}) {
    const { t } = useTranslation();
    const [shortcutsOpen, setShortcutsOpen] = useState(false);

    return (
        <Popover>
            <PopoverButton
                className='text-muted-foreground hover:text-foreground hover:bg-muted/60 data-open:bg-muted/60 data-open:text-foreground focus-visible:ring-ring/60 inline-flex h-8 w-8 items-center justify-center rounded-lg transition-colors focus-visible:ring-2 focus-visible:outline-none'
                title={t('files.view.title')}
                aria-label={t('files.view.title')}
            >
                <SlidersHorizontal className='h-4 w-4' />
            </PopoverButton>
            <PopoverPanel
                transition
                anchor={{ to: 'bottom end', gap: 6, padding: 8 }}
                className='fp-menu-surface fp-menu-anim z-50 w-72 rounded-lg border p-3 text-sm font-normal focus:outline-none'
            >
                <p className='text-muted-foreground mb-1.5 text-xs font-medium'>{t('files.view.sort_by')}</p>
                <div className='flex items-center gap-1.5'>
                    <div className='bg-muted/60 flex flex-1 items-center gap-0.5 rounded-lg p-0.5'>
                        {FILE_SORT_KEYS.map((key) => (
                            <button
                                key={key}
                                type='button'
                                className={segBtn(prefs.sortKey === key)}
                                aria-pressed={prefs.sortKey === key}
                                onClick={() =>
                                    prefs.sortKey !== key &&
                                    onChange({ sortKey: key, sortDir: nextSort(prefs, key).sortDir })
                                }
                            >
                                {t(`files.view.sort_${key}`)}
                            </button>
                        ))}
                    </div>
                    <button
                        type='button'
                        onClick={() => onChange({ sortDir: prefs.sortDir === 'asc' ? 'desc' : 'asc' })}
                        className='bg-muted/60 text-muted-foreground hover:text-foreground inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg transition-colors'
                        title={prefs.sortDir === 'asc' ? t('files.view.ascending') : t('files.view.descending')}
                        aria-label={t('files.view.sort_dir')}
                    >
                        {prefs.sortDir === 'asc' ? (
                            <ArrowUpNarrowWide className='h-4 w-4' />
                        ) : (
                            <ArrowDownWideNarrow className='h-4 w-4' />
                        )}
                    </button>
                </div>

                <p className='text-muted-foreground mt-3 mb-1.5 text-xs font-medium'>{t('files.view.layout')}</p>
                <div className='bg-muted/60 flex items-center gap-0.5 rounded-lg p-0.5'>
                    <button
                        type='button'
                        className={segBtn(prefs.view === 'list')}
                        aria-pressed={prefs.view === 'list'}
                        onClick={() => onChange({ view: 'list' })}
                    >
                        <List className='h-3.5 w-3.5' />
                        {t('files.view.list')}
                    </button>
                    <button
                        type='button'
                        className={segBtn(prefs.view === 'grid')}
                        aria-pressed={prefs.view === 'grid'}
                        onClick={() => onChange({ view: 'grid' })}
                    >
                        <LayoutGrid className='h-3.5 w-3.5' />
                        {t('files.view.grid')}
                    </button>
                </div>

                <div className='mt-3 space-y-1 border-t border-[var(--fp-surface-border)] pt-2'>
                    <label className='flex min-h-9 cursor-pointer items-center justify-between gap-3'>
                        <span>{t('files.view.show_hidden')}</span>
                        <Switch
                            checked={prefs.showHidden}
                            onCheckedChange={(checked) => onChange({ showHidden: checked })}
                        />
                    </label>
                    {showQuickPanelToggle && (
                        <label className='hidden min-h-9 cursor-pointer items-center justify-between gap-3 lg:flex'>
                            <span>{t('files.view.quick_panel')}</span>
                            <Switch
                                checked={prefs.sidePanel}
                                onCheckedChange={(checked) => onChange({ sidePanel: checked })}
                            />
                        </label>
                    )}
                </div>

                <div className='mt-1 hidden border-t border-[var(--fp-surface-border)] pt-1 sm:block'>
                    <button
                        type='button'
                        onClick={() => setShortcutsOpen((v) => !v)}
                        aria-expanded={shortcutsOpen}
                        className='text-muted-foreground hover:text-foreground flex min-h-9 w-full items-center justify-between text-left transition-colors'
                    >
                        {t('files.shortcuts.title')}
                        <ChevronDown className={cn('h-4 w-4 transition-transform', shortcutsOpen && 'rotate-180')} />
                    </button>
                    {shortcutsOpen && (
                        <ul className='space-y-1.5 pb-1'>
                            {SHORTCUTS.map((s) => (
                                <li key={s.keys} className='flex items-center justify-between gap-3 text-xs'>
                                    <span className='text-muted-foreground'>{t(s.label)}</span>
                                    <kbd className='bg-muted rounded-md border px-1.5 py-0.5 font-mono text-[11px]'>
                                        {s.keys}
                                    </kbd>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </PopoverPanel>
        </Popover>
    );
}
