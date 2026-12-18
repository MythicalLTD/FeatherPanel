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
import { Puzzle, X } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import type { CatalogItem } from '@/lib/plugin-builder';
import './builder-studio.css';

interface StudioTemplateBrowserProps {
    open: boolean;
    presets: CatalogItem[];
    onClose: () => void;
    onSelect: (id: string) => void;
}

export function StudioTemplateBrowser({ open, presets, onClose, onSelect }: StudioTemplateBrowserProps) {
    const { t } = useTranslation();
    const [selected, setSelected] = useState<string | null>(null);
    const [filter, setFilter] = useState('');

    const groups = useMemo(() => {
        const q = filter.trim().toLowerCase();
        const match = (item: CatalogItem) =>
            !q ||
            item.name.toLowerCase().includes(q) ||
            (item.description ?? '').toLowerCase().includes(q) ||
            item.id.toLowerCase().includes(q);

        const examples = presets.filter((item) => (item.group ?? '').toLowerCase() === 'examples' && match(item));
        const featured = presets.filter(
            (item) => item.featured && (item.group ?? '').toLowerCase() !== 'examples' && match(item),
        );
        const starters = presets.filter(
            (item) => !item.featured && (item.group ?? '').toLowerCase() !== 'examples' && match(item),
        );

        return [
            { title: t('admin.dev.plugin_builder.templates.examples'), items: examples },
            { title: t('admin.dev.plugin_builder.templates.featured'), items: featured },
            { title: t('admin.dev.plugin_builder.templates.starters'), items: starters },
        ].filter((group) => group.items.length > 0);
    }, [filter, presets, t]);

    const flat = groups.flatMap((group) => group.items);
    const current = flat.find((item) => item.id === selected) ?? flat[0] ?? null;

    if (!open) return null;

    return (
        <div className='fp-builder-overlay' data-testid='plugin-builder-template-gallery' role='dialog' aria-modal>
            <div className='fp-builder-overlay__panel'>
                <div className='fp-builder-menubar'>
                    <div className='fp-builder-menubar__brand'>
                        Template <span>Browser</span>
                    </div>
                    <input
                        className='fp-builder-input'
                        style={{ maxWidth: 220 }}
                        placeholder={t('admin.dev.plugin_builder.templates.filter_placeholder')}
                        value={filter}
                        onChange={(event) => setFilter(event.target.value)}
                    />
                    <div className='ml-auto' />
                    <button
                        type='button'
                        className='fp-builder-toolbtn fp-builder-toolbtn--accent'
                        disabled={!current}
                        onClick={() => current && onSelect(current.id)}
                    >
                        {t('admin.dev.plugin_builder.actions.use_template')}
                    </button>
                    <button
                        aria-label={t('common.close')}
                        type='button'
                        className='fp-builder-toolbtn fp-builder-toolbtn--ghost'
                        onClick={onClose}
                    >
                        <X className='h-3.5 w-3.5' />
                    </button>
                </div>

                <div className='fp-builder-overlay__body'>
                    <div className='fp-builder-overlay__list'>
                        {presets.length === 0 ? (
                            <div className='fp-builder-empty'>
                                <p>{t('admin.dev.plugin_builder.templates.empty')}</p>
                            </div>
                        ) : (
                            <table className='fp-builder-table'>
                                <thead>
                                    <tr>
                                        <th style={{ width: '34%' }}>Name</th>
                                        <th style={{ width: '18%' }}>Group</th>
                                        <th>Description</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {groups.map((group) =>
                                        group.items.map((preset) => (
                                            <tr
                                                key={preset.id}
                                                className={
                                                    (selected ?? current?.id) === preset.id ? 'is-selected' : undefined
                                                }
                                                data-testid={`plugin-builder-template-${preset.id}`}
                                                onClick={() => setSelected(preset.id)}
                                                onDoubleClick={() => onSelect(preset.id)}
                                            >
                                                <td>
                                                    <span className='inline-flex items-center gap-2'>
                                                        <Puzzle className='h-3.5 w-3.5 opacity-60' />
                                                        {preset.name}
                                                    </span>
                                                </td>
                                                <td className='fp-builder-muted'>{group.title}</td>
                                                <td className='fp-builder-muted'>{preset.description}</td>
                                            </tr>
                                        )),
                                    )}
                                </tbody>
                            </table>
                        )}
                    </div>
                    <aside className='fp-builder-overlay__detail'>
                        {current ? (
                            <>
                                <p className='fp-builder-overlay__detail-title'>{current.name}</p>
                                <p className='fp-builder-muted'>{current.description}</p>
                                <p className='fp-builder-muted' style={{ marginTop: 12, fontSize: 11 }}>
                                    id: {current.id}
                                </p>
                                <button
                                    type='button'
                                    className='fp-builder-toolbtn fp-builder-toolbtn--accent'
                                    style={{ marginTop: 16 }}
                                    onClick={() => onSelect(current.id)}
                                >
                                    {t('admin.dev.plugin_builder.actions.use_template')}
                                </button>
                            </>
                        ) : (
                            <p className='fp-builder-muted'>{t('admin.dev.plugin_builder.templates.select_prompt')}</p>
                        )}
                    </aside>
                </div>

                <div className='fp-builder-statusbar'>
                    <span>
                        <strong>{flat.length}</strong> templates
                    </span>
                    <span>Double-click to use</span>
                </div>
            </div>
        </div>
    );
}
