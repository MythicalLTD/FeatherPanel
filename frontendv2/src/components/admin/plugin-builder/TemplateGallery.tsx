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

import {
    Activity,
    Bell,
    Code2,
    LayoutDashboard,
    Mail,
    Play,
    Puzzle,
    Terminal,
    Users,
    Zap,
    type LucideIcon,
} from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/TranslationContext';
import type { CatalogItem } from '@/lib/plugin-builder';

const ICONS: Record<string, LucideIcon> = {
    activity: Activity,
    mail: Mail,
    bell: Bell,
    users: Users,
    puzzle: Puzzle,
    terminal: Terminal,
    'layout-dashboard': LayoutDashboard,
    play: Play,
    code: Code2,
    zap: Zap,
};

interface TemplateGalleryProps {
    open: boolean;
    presets: CatalogItem[];
    onClose: () => void;
    onSelect: (id: string) => void;
}

export function TemplateGallery({ open, presets, onClose, onSelect }: TemplateGalleryProps) {
    const { t } = useTranslation();
    const examples = presets.filter((item) => (item.group ?? '').toLowerCase() === 'examples');
    const featured = presets.filter((item) => item.featured && (item.group ?? '').toLowerCase() !== 'examples');
    const starters = presets.filter((item) => !item.featured && (item.group ?? '').toLowerCase() !== 'examples');

    return (
        <Dialog open={open} onClose={onClose} className='max-w-4xl'>
            <DialogHeader>
                <DialogTitle>{t('admin.dev.plugin_builder.templates.title')}</DialogTitle>
                <DialogDescription>{t('admin.dev.plugin_builder.templates.description')}</DialogDescription>
            </DialogHeader>
            <div className='max-h-[70vh] space-y-8 overflow-y-auto pr-1' data-testid='plugin-builder-template-gallery'>
                {presets.length === 0 ? (
                    <p className='text-muted-foreground py-10 text-center text-sm'>
                        {t('admin.dev.plugin_builder.templates.empty')}
                    </p>
                ) : (
                    <>
                        {examples.length > 0 && (
                            <GallerySection
                                title={t('admin.dev.plugin_builder.templates.examples')}
                                presets={examples}
                                onSelect={onSelect}
                            />
                        )}
                        {featured.length > 0 && (
                            <GallerySection
                                title={t('admin.dev.plugin_builder.templates.featured')}
                                presets={featured}
                                onSelect={onSelect}
                            />
                        )}
                        {starters.length > 0 && (
                            <GallerySection
                                title={t('admin.dev.plugin_builder.templates.starters')}
                                presets={starters}
                                onSelect={onSelect}
                            />
                        )}
                    </>
                )}
            </div>
            <DialogFooter>
                <Button type='button' variant='outline' onClick={onClose}>
                    {t('common.close')}
                </Button>
            </DialogFooter>
        </Dialog>
    );
}

function GallerySection({
    title,
    presets,
    onSelect,
}: {
    title: string;
    presets: CatalogItem[];
    onSelect: (id: string) => void;
}) {
    const { t } = useTranslation();

    return (
        <section className='space-y-3'>
            <h3 className='text-muted-foreground text-xs font-medium tracking-wide uppercase'>{title}</h3>
            <div className='grid gap-3 sm:grid-cols-2'>
                {presets.map((preset) => {
                    const Icon = ICONS[preset.icon ?? ''] ?? Puzzle;
                    return (
                        <button
                            key={preset.id}
                            type='button'
                            data-testid={`plugin-builder-template-${preset.id}`}
                            onClick={() => onSelect(preset.id)}
                            className='fp-surface hover:border-foreground/20 flex flex-col items-start gap-3 rounded-2xl border p-4 text-left transition-colors'
                        >
                            <div className='bg-muted flex h-10 w-10 items-center justify-center rounded-xl'>
                                <Icon className='h-5 w-5' />
                            </div>
                            <div className='space-y-1'>
                                <p className='text-sm font-medium'>{preset.name}</p>
                                <p className='text-muted-foreground text-sm'>{preset.description}</p>
                            </div>
                            <span className='text-muted-foreground text-xs font-medium'>
                                {t('admin.dev.plugin_builder.actions.use_template')}
                            </span>
                        </button>
                    );
                })}
            </div>
        </section>
    );
}
