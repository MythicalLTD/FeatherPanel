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

import { useMemo, useState } from 'react';
import { Search, X } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';

export interface ScopeOption {
    id: number;
    name: string;
    hint?: string;
}

interface SpellScopePickerProps {
    id: string;
    label: string;
    description: string;
    options: ScopeOption[];
    value: number[];
    onChange: (value: number[]) => void;
}

/** Checkbox list with search for one scope (realms, spells, locations or nodes). Empty = all. */
export function SpellScopePicker({ id, label, description, options, value, onChange }: SpellScopePickerProps) {
    const { t } = useTranslation();
    const [query, setQuery] = useState('');
    const selected = useMemo(() => new Set(value), [value]);
    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (q === '') return options;
        return options.filter((o) => o.name.toLowerCase().includes(q) || String(o.id) === q);
    }, [options, query]);

    const toggle = (optionId: number, checked: boolean) => {
        const next = new Set(selected);
        if (checked) next.add(optionId);
        else next.delete(optionId);
        onChange(Array.from(next).sort((a, b) => a - b));
    };

    return (
        <div className='space-y-2' data-testid={`scope-${id}`}>
            <div className='flex items-center justify-between gap-2'>
                <Label>{label}</Label>
                <span className='text-muted-foreground text-xs'>
                    {value.length === 0
                        ? t('admin.spellConfigurations.scope.any')
                        : t('admin.spellConfigurations.scope.selectedCount', { count: String(value.length) })}
                </span>
            </div>
            <p className='text-muted-foreground text-xs'>{description}</p>
            <div className='border-border/60 bg-background/40 rounded-xl border'>
                <div className='border-border/60 flex items-center gap-2 border-b px-3 py-2'>
                    <Search className='text-muted-foreground h-4 w-4' />
                    <input
                        className='placeholder:text-muted-foreground w-full bg-transparent text-sm outline-none'
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('admin.spellConfigurations.scope.search')}
                        aria-label={t('admin.spellConfigurations.scope.search')}
                    />
                    {value.length > 0 && (
                        <button
                            type='button'
                            className='text-muted-foreground hover:text-foreground flex items-center gap-1 text-xs'
                            onClick={() => onChange([])}
                        >
                            <X className='h-3 w-3' />
                            {t('admin.spellConfigurations.scope.clear')}
                        </button>
                    )}
                </div>
                <div className='max-h-40 overflow-y-auto p-1'>
                    {filtered.length === 0 ? (
                        <p className='text-muted-foreground px-3 py-2 text-xs'>
                            {t('admin.spellConfigurations.scope.empty')}
                        </p>
                    ) : (
                        filtered.map((option) => {
                            const inputId = `${id}-${option.id}`;
                            return (
                                <label
                                    key={option.id}
                                    htmlFor={inputId}
                                    className={cn(
                                        'hover:bg-muted/60 flex cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 text-sm',
                                        selected.has(option.id) && 'bg-muted/40',
                                    )}
                                >
                                    <Checkbox
                                        id={inputId}
                                        checked={selected.has(option.id)}
                                        onCheckedChange={(checked) => toggle(option.id, checked)}
                                    />
                                    <span className='truncate'>{option.name}</span>
                                    {option.hint && (
                                        <span className='text-muted-foreground ml-auto truncate text-xs'>
                                            {option.hint}
                                        </span>
                                    )}
                                </label>
                            );
                        })
                    )}
                </div>
            </div>
        </div>
    );
}
