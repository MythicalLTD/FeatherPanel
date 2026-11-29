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

import { useMemo } from 'react';
import {
    MailComponentRow,
    MailPlaceholder,
    PLACEHOLDER_CATEGORY_ORDER,
    componentToken,
    placeholderToken,
} from '@/lib/mail-templates';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';

const CATEGORY_LABELS: Record<string, string> = {
    global: 'Global',
    user: 'User',
    auth: 'Sign-in',
    account: 'Account',
    server: 'Server',
    vds: 'VDS',
    ticket: 'Ticket',
    security: 'Access',
};

interface PlaceholderPickerProps {
    placeholders: MailPlaceholder[];
    unknown?: string[];
    components?: MailComponentRow[];
    onInsert: (token: string) => void;
}

export function PlaceholderPicker({ placeholders, unknown = [], components = [], onInsert }: PlaceholderPickerProps) {
    const { t } = useTranslation();
    const groups = useMemo(() => {
        const map = new Map<string, MailPlaceholder[]>();
        for (const placeholder of placeholders) {
            const list = map.get(placeholder.category) ?? [];
            list.push(placeholder);
            map.set(placeholder.category, list);
        }
        const order = [
            ...PLACEHOLDER_CATEGORY_ORDER,
            ...[...map.keys()].filter((key) => !PLACEHOLDER_CATEGORY_ORDER.includes(key)),
        ];
        return order
            .filter((key) => (map.get(key) ?? []).length > 0)
            .map((key) => ({ key, items: map.get(key) ?? [] }));
    }, [placeholders]);

    return (
        <div className='space-y-3'>
            <div>
                <p className='text-sm font-medium'>{t('admin.mail_templates.placeholders.title')}</p>
                <p className='text-muted-foreground text-xs'>{t('admin.mail_templates.placeholders.help')}</p>
            </div>
            {unknown.length > 0 && (
                <div className='rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-200'>
                    {t('admin.mail_templates.placeholders.unknown', {
                        list: unknown.map((key) => `{${key}}`).join(', '),
                    })}
                </div>
            )}
            <div className='max-h-72 space-y-3 overflow-y-auto pr-1'>
                {components.length > 0 && (
                    <div className='space-y-1.5'>
                        <p className='text-muted-foreground text-[11px] font-semibold tracking-wider uppercase'>
                            {t('admin.mail_templates.placeholders.components')}
                        </p>
                        <div className='flex flex-wrap gap-1.5'>
                            {components.map((item) => (
                                <button
                                    key={item.slug}
                                    type='button'
                                    title={item.description || item.name}
                                    onClick={() => onInsert(componentToken(item.slug))}
                                    className={cn(
                                        'border-border/70 bg-muted/40 text-foreground rounded-md border px-2 py-1 font-mono text-[11px]',
                                        'hover:bg-muted focus-visible:ring-ring focus-visible:ring-2 focus-visible:outline-none',
                                    )}
                                >
                                    {componentToken(item.slug)}
                                </button>
                            ))}
                        </div>
                    </div>
                )}
                {groups.map((group) => (
                    <div key={group.key} className='space-y-1.5'>
                        <p className='text-muted-foreground text-[11px] font-semibold tracking-wider uppercase'>
                            {t(`admin.mail_templates.placeholders.${group.key}`, {
                                defaultValue: CATEGORY_LABELS[group.key] ?? group.key,
                            })}
                        </p>
                        <div className='flex flex-wrap gap-1.5'>
                            {group.items.map((placeholder) => (
                                <button
                                    key={placeholder.key}
                                    type='button'
                                    title={placeholder.description || placeholder.label}
                                    onClick={() => onInsert(placeholderToken(placeholder.key))}
                                    className={cn(
                                        'border-border/70 bg-muted/40 text-foreground rounded-md border px-2 py-1 font-mono text-[11px]',
                                        'hover:bg-muted focus-visible:ring-ring focus-visible:ring-2 focus-visible:outline-none',
                                    )}
                                >
                                    {placeholderToken(placeholder.key)}
                                </button>
                            ))}
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}
