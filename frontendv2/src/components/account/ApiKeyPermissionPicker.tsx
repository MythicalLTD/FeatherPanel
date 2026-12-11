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
import { CheckCheck, ChevronDown, Search, XCircle } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Checkbox } from '@/components/ui/checkbox';
import { cn } from '@/lib/utils';
import { API_KEY_AREA_CATEGORY, API_KEY_AREA_LABELS, type GrantableCategory } from '@/lib/api-keys';

interface ApiKeyPermissionPickerProps {
    categories: GrantableCategory[];
    selected: string[];
    onChange: (next: string[]) => void;
    readOnlyPreset: string[];
}

export function ApiKeyPermissionPicker({
    categories,
    selected,
    onChange,
    readOnlyPreset,
}: ApiKeyPermissionPickerProps) {
    const { t } = useTranslation();
    const [search, setSearch] = useState('');
    const [expanded, setExpanded] = useState<Set<string>>(() => new Set([API_KEY_AREA_CATEGORY]));
    const selectedSet = useMemo(() => new Set(selected), [selected]);

    const labelFor = (value: string, description: string) => {
        const key = API_KEY_AREA_LABELS[value];
        return key ? t(key) : description;
    };
    const categoryLabel = (category: string) =>
        category === API_KEY_AREA_CATEGORY ? t('account.apiKeys.v2.areaCategory') : category;

    const filtered = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (!q) return categories;
        return categories
            .map((group) => ({
                ...group,
                permissions: group.permissions.filter(
                    (p) =>
                        p.value.toLowerCase().includes(q) ||
                        labelFor(p.value, p.description).toLowerCase().includes(q) ||
                        group.category.toLowerCase().includes(q),
                ),
            }))
            .filter((group) => group.permissions.length > 0);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [categories, search]);

    const allValues = useMemo(() => categories.flatMap((g) => g.permissions.map((p) => p.value)), [categories]);

    const setCategory = (values: string[], enable: boolean) => {
        const next = new Set(selectedSet);
        for (const v of values) {
            if (enable) next.add(v);
            else next.delete(v);
        }
        onChange(allValues.filter((v) => next.has(v)));
    };

    const toggle = (value: string, enable: boolean) => setCategory([value], enable);

    const toggleExpanded = (category: string) => {
        setExpanded((prev) => {
            const next = new Set(prev);
            if (next.has(category)) next.delete(category);
            else next.add(category);
            return next;
        });
    };

    const searching = search.trim() !== '';

    return (
        <div className='space-y-3'>
            <div className='flex flex-col gap-2 sm:flex-row sm:items-center'>
                <div className='relative min-w-0 flex-1'>
                    <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                    <Input
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('account.apiKeys.v2.searchPermissions')}
                        className='pl-9'
                        data-testid='api-key-permission-search'
                    />
                </div>
                <div className='flex flex-wrap gap-2'>
                    <Button
                        type='button'
                        variant='outline'
                        size='sm'
                        onClick={() => onChange(allValues.filter((v) => readOnlyPreset.includes(v)))}
                        data-testid='api-key-preset-readonly'
                    >
                        {t('account.apiKeys.v2.presetReadOnly')}
                    </Button>
                    <Button type='button' variant='outline' size='sm' onClick={() => onChange(allValues)}>
                        {t('account.apiKeys.v2.selectAll')}
                    </Button>
                    <Button type='button' variant='outline' size='sm' onClick={() => onChange([])}>
                        {t('account.apiKeys.v2.clearAll')}
                    </Button>
                </div>
            </div>
            <p className='text-muted-foreground text-xs'>
                {t('account.apiKeys.v2.selectedCount', { count: String(selected.length) })}
            </p>

            <div className='custom-scrollbar max-h-80 space-y-2 overflow-y-auto pr-1'>
                {filtered.length === 0 ? (
                    <div className='text-muted-foreground rounded-xl border border-dashed p-6 text-center text-sm'>
                        {t('account.apiKeys.v2.noPermissionsFound')}
                    </div>
                ) : (
                    filtered.map((group) => {
                        const values = group.permissions.map((p) => p.value);
                        const count = values.filter((v) => selectedSet.has(v)).length;
                        const isOpen = searching || expanded.has(group.category);
                        return (
                            <div key={group.category} className='fp-surface overflow-hidden rounded-xl border'>
                                <div className='flex items-center gap-2 px-3 py-2'>
                                    <button
                                        type='button'
                                        onClick={() => toggleExpanded(group.category)}
                                        className='flex min-w-0 flex-1 items-center gap-2 text-left'
                                    >
                                        <ChevronDown
                                            className={cn(
                                                'text-muted-foreground h-4 w-4 shrink-0 transition-transform',
                                                isOpen && 'rotate-180',
                                            )}
                                        />
                                        <span className='truncate text-sm font-semibold'>
                                            {categoryLabel(group.category)}
                                        </span>
                                        <span className='text-muted-foreground shrink-0 text-xs'>
                                            {count}/{values.length}
                                        </span>
                                    </button>
                                    <Button
                                        type='button'
                                        variant='ghost'
                                        size='sm'
                                        className='h-7 gap-1 px-2 text-xs'
                                        onClick={() => setCategory(values, true)}
                                    >
                                        <CheckCheck className='h-3.5 w-3.5' />
                                        {t('account.apiKeys.v2.selectCategory')}
                                    </Button>
                                    <Button
                                        type='button'
                                        variant='ghost'
                                        size='sm'
                                        className='h-7 gap-1 px-2 text-xs'
                                        onClick={() => setCategory(values, false)}
                                    >
                                        <XCircle className='h-3.5 w-3.5' />
                                        {t('account.apiKeys.v2.clearCategory')}
                                    </Button>
                                </div>
                                {isOpen && (
                                    <div className='border-border/50 space-y-0.5 border-t p-1.5'>
                                        {group.permissions.map((perm) => {
                                            const checked = selectedSet.has(perm.value);
                                            const id = 'api-key-perm-' + perm.value.replace(/[^a-z0-9]/gi, '-');
                                            return (
                                                <div
                                                    key={perm.value}
                                                    role='presentation'
                                                    onClick={() => toggle(perm.value, !checked)}
                                                    className={cn(
                                                        'flex cursor-pointer items-start gap-3 rounded-lg px-2.5 py-2 transition-colors',
                                                        checked ? 'bg-primary/5' : 'hover:bg-muted/40',
                                                    )}
                                                >
                                                    <span onClick={(e) => e.stopPropagation()} className='mt-0.5'>
                                                        <Checkbox
                                                            id={id}
                                                            checked={checked}
                                                            onCheckedChange={(v) => toggle(perm.value, v === true)}
                                                            aria-label={perm.value}
                                                        />
                                                    </span>
                                                    <span className='min-w-0 flex-1'>
                                                        <code className='text-xs font-semibold break-all'>
                                                            {perm.value}
                                                        </code>
                                                        <span className='text-muted-foreground mt-0.5 block text-xs'>
                                                            {labelFor(perm.value, perm.description)}
                                                        </span>
                                                    </span>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        );
                    })
                )}
            </div>
        </div>
    );
}
