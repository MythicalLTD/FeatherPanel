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

import { useState, type ReactNode } from 'react';
import { Search, SlidersHorizontal, X } from 'lucide-react';
import { Input } from '@/components/featherui/Input';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

interface AdminListToolbarProps {
    searchValue: string;
    onSearchChange: (value: string) => void;
    searchPlaceholder: string;
    /** Filter buttons, selects and other controls shown next to the search. */
    children?: ReactNode;
    /** Right aligned controls such as a view toggle. */
    actions?: ReactNode;
    /** Number of selected rows; shows the bulk bar when above zero. */
    selectedCount?: number;
    onClearSelection?: () => void;
    bulkActions?: ReactNode;
    /** Put the filters on their own full width row under the search, for lists with many filters. */
    stacked?: boolean;
    className?: string;
}

/** One search, filter, view and bulk action bar for every admin list. */
export function AdminListToolbar({
    searchValue,
    onSearchChange,
    searchPlaceholder,
    children,
    actions,
    selectedCount = 0,
    onClearSelection,
    bulkActions,
    stacked = false,
    className,
}: AdminListToolbarProps) {
    const { t } = useTranslation();
    // Phones: filters fold behind one button so the list starts near the top of the screen.
    const [filtersOpen, setFiltersOpen] = useState(false);

    return (
        <div className={cn('fp-list-toolbar', className)}>
            <div className={cn('flex flex-col items-stretch gap-2', !stacked && 'sm:flex-row sm:items-center')}>
                <div className='flex w-full flex-1 items-center gap-2'>
                    <div className='group relative w-full flex-1'>
                        <Search
                            aria-hidden
                            className='text-muted-foreground group-focus-within:text-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transition-colors'
                        />
                        <Input
                            type='search'
                            placeholder={searchPlaceholder}
                            aria-label={searchPlaceholder}
                            value={searchValue}
                            onChange={(e) => onSearchChange(e.target.value)}
                            variant='surface'
                            className='h-9 w-full pr-9 pl-9 [&::-webkit-search-cancel-button]:hidden'
                        />
                        {searchValue && (
                            <button
                                type='button'
                                onClick={() => onSearchChange('')}
                                aria-label={t('admin.list_toolbar.clear_search')}
                                className='text-muted-foreground hover:text-foreground hover:bg-muted focus-visible:ring-primary/40 absolute top-1/2 right-1.5 flex h-6 w-6 -translate-y-1/2 items-center justify-center rounded-md transition-colors focus-visible:ring-2 focus-visible:outline-none'
                            >
                                <X className='h-4 w-4' aria-hidden />
                            </button>
                        )}
                    </div>
                    {children && (
                        <button
                            type='button'
                            onClick={() => setFiltersOpen((open) => !open)}
                            aria-expanded={filtersOpen}
                            aria-label={
                                filtersOpen ? t('admin.list_toolbar.hide_filters') : t('admin.list_toolbar.filters')
                            }
                            className={cn(
                                'border-border text-muted-foreground hover:text-foreground flex h-9 w-9 shrink-0 items-center justify-center rounded-md border transition-colors sm:hidden',
                                filtersOpen && 'bg-foreground/[0.08] text-foreground',
                            )}
                        >
                            <SlidersHorizontal className='h-4 w-4' aria-hidden />
                        </button>
                    )}
                </div>
                {children && (
                    <div className={cn(!filtersOpen && 'hidden', 'sm:contents')}>
                        {stacked ? (
                            children
                        ) : (
                            <div className='flex flex-wrap items-center gap-2 [&>*]:shrink-0'>{children}</div>
                        )}
                    </div>
                )}
                {actions && <div className='flex items-center gap-2 sm:ml-auto'>{actions}</div>}
            </div>
            {selectedCount > 0 && (
                <div
                    role='status'
                    className='fp-surface-solid mt-2 flex flex-wrap items-center gap-2 rounded-lg border px-3 py-2'
                >
                    <span className='text-foreground text-sm font-semibold tabular-nums'>{selectedCount}</span>
                    <span className='text-muted-foreground text-sm'>{t('admin.list_toolbar.selected')}</span>
                    <div className='ml-auto flex flex-wrap items-center gap-2'>
                        {bulkActions}
                        {onClearSelection && (
                            <Button variant='ghost' size='sm' onClick={onClearSelection}>
                                {t('admin.list_toolbar.clear_selection')}
                            </Button>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
