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

import { useEffect, useRef, useState } from 'react';
import { Monitor, Moon, Smartphone, Sun, Tablet } from 'lucide-react';
import { Button } from '@/components/featherui/Button';
import { Select } from '@/components/ui/select-native';
import { useTheme } from '@/contexts/ThemeContext';
import { useTranslation } from '@/contexts/TranslationContext';
import { cn } from '@/lib/utils';
import type { PluginSpec, SurfaceRef } from '@/lib/plugin-builder';
import { PluginSurfaceRenderer } from '@/components/plugins/PluginSurfaceRenderer';
import { builderThemeProps, type BuilderTheme } from '@/components/admin/plugin-builder/builder-theme';

interface LivePreviewProps {
    html: string;
    loading: boolean;
    spec: PluginSpec;
    surface: SurfaceRef | null;
    onSurfaceChange: (surface: SurfaceRef) => void;
    onNeedHtml: () => void;
}

export function LivePreview({ html, loading, spec, surface, onSurfaceChange, onNeedHtml }: LivePreviewProps) {
    const { t } = useTranslation();
    const { theme: panelTheme } = useTheme();
    const [device, setDevice] = useState<'desktop' | 'tablet' | 'mobile'>('desktop');
    const [engine, setEngine] = useState<'native' | 'html'>('native');
    const [themeOverride, setThemeOverride] = useState<BuilderTheme | null>(null);
    const theme: BuilderTheme = themeOverride ?? (panelTheme === 'light' ? 'light' : 'dark');
    const frameRef = useRef<HTMLIFrameElement>(null);

    useEffect(() => {
        if (engine === 'html') onNeedHtml();
    }, [engine, onNeedHtml]);

    useEffect(() => {
        const frame = frameRef.current;
        if (!frame) return;
        const apply = () => {
            const doc = frame.contentDocument;
            const win = frame.contentWindow as (Window & { __FPB_THEME__?: string }) | null;
            if (!doc) return;
            doc.documentElement.classList.toggle('dark', theme === 'dark');
            doc.documentElement.classList.toggle('light', theme === 'light');
            doc.documentElement.setAttribute('data-fp-theme', theme);
            doc.documentElement.setAttribute('data-fos-theme', theme);
            if (win) win.__FPB_THEME__ = theme;
        };
        frame.addEventListener('load', apply);
        apply();
        return () => frame.removeEventListener('load', apply);
    }, [theme, html]);

    const surfaces = [
        ...spec.pages.map((page) => ({ kind: 'page' as const, id: page.id, label: page.title || page.id })),
        ...spec.widgets.map((widget) => ({ kind: 'widget' as const, id: widget.id, label: widget.title || widget.id })),
    ];
    const themeProps = builderThemeProps(theme);

    return (
        <div className='space-y-4' data-testid='plugin-builder-preview'>
            <div className='flex flex-wrap items-center gap-2'>
                <Select
                    className='h-10 w-56'
                    value={surface ? `${surface.kind}:${surface.id}` : ''}
                    onChange={(e) => {
                        const [kind, id] = e.target.value.split(':');
                        if ((kind === 'page' || kind === 'widget') && id) onSurfaceChange({ kind, id });
                    }}
                >
                    {surfaces.length === 0 && (
                        <option value=''>{t('admin.dev.plugin_builder.preview.no_surface')}</option>
                    )}
                    {surfaces.map((item) => (
                        <option key={`${item.kind}:${item.id}`} value={`${item.kind}:${item.id}`}>
                            {item.label}
                        </option>
                    ))}
                </Select>
                <Button
                    type='button'
                    variant={device === 'desktop' ? 'default' : 'outline'}
                    size='sm'
                    onClick={() => setDevice('desktop')}
                >
                    <Monitor className='mr-2 h-4 w-4' />
                    {t('admin.dev.plugin_builder.preview.desktop')}
                </Button>
                <Button
                    type='button'
                    variant={device === 'tablet' ? 'default' : 'outline'}
                    size='sm'
                    onClick={() => setDevice('tablet')}
                    data-testid='plugin-builder-preview-tablet'
                >
                    <Tablet className='mr-2 h-4 w-4' />
                    {t('admin.dev.plugin_builder.preview.tablet')}
                </Button>
                <Button
                    type='button'
                    variant={device === 'mobile' ? 'default' : 'outline'}
                    size='sm'
                    onClick={() => setDevice('mobile')}
                >
                    <Smartphone className='mr-2 h-4 w-4' />
                    {t('admin.dev.plugin_builder.preview.mobile')}
                </Button>
                <Button
                    type='button'
                    variant={theme === 'light' ? 'default' : 'outline'}
                    size='sm'
                    data-testid='plugin-builder-preview-light'
                    onClick={() => setThemeOverride('light')}
                >
                    <Sun className='mr-2 h-4 w-4' />
                    {t('admin.dev.plugin_builder.preview.light')}
                </Button>
                <Button
                    type='button'
                    variant={theme === 'dark' ? 'default' : 'outline'}
                    size='sm'
                    data-testid='plugin-builder-preview-dark'
                    onClick={() => setThemeOverride('dark')}
                >
                    <Moon className='mr-2 h-4 w-4' />
                    {t('admin.dev.plugin_builder.preview.dark')}
                </Button>
                <Button
                    type='button'
                    variant={engine === 'native' ? 'default' : 'outline'}
                    size='sm'
                    data-testid='plugin-builder-preview-native'
                    onClick={() => setEngine('native')}
                >
                    {t('admin.dev.plugin_builder.preview.native')}
                </Button>
                <Button
                    type='button'
                    variant={engine === 'html' ? 'default' : 'outline'}
                    size='sm'
                    data-testid='plugin-builder-preview-html'
                    onClick={() => setEngine('html')}
                >
                    {t('admin.dev.plugin_builder.preview.html')}
                </Button>
            </div>
            <div
                {...themeProps}
                className={cn('fp-surface flex justify-center rounded-2xl border p-4', themeProps.className)}
                data-testid='plugin-builder-preview-theme'
            >
                {loading && engine === 'html' ? (
                    <div className='text-muted-foreground py-16 text-sm'>
                        {t('admin.dev.plugin_builder.preview.loading')}
                    </div>
                ) : engine === 'native' ? (
                    <div
                        data-testid='plugin-builder-rendered-page'
                        className={cn(
                            'bg-background text-foreground h-[720px] w-full overflow-auto rounded-xl border p-4',
                            device === 'tablet' && 'max-w-[768px]',
                            device === 'mobile' && 'max-w-[390px]',
                        )}
                    >
                        <PluginSurfaceRenderer
                            plugin={spec.meta.identifier}
                            blocks={
                                (surface?.kind === 'page'
                                    ? spec.pages.find((item) => item.id === surface.id)?.blocks
                                    : spec.widgets.find((item) => item.id === surface?.id)?.blocks) ?? []
                            }
                            routes={Object.fromEntries(
                                spec.routes.map((route) => [
                                    route.id,
                                    { area: route.area, method: route.method, path: route.path, handler: route.handler },
                                ]),
                            )}
                            graphs={spec.graphs ?? []}
                            spec={spec}
                            mode='preview'
                            context={{ serverUuid: 'preview' }}
                        />
                    </div>
                ) : (
                    <iframe
                        ref={frameRef}
                        title={t('admin.dev.plugin_builder.preview.title')}
                        sandbox='allow-scripts allow-same-origin'
                        srcDoc={html || `<p>${t('admin.dev.plugin_builder.preview.empty')}</p>`}
                        className={cn(
                            'bg-background h-[720px] w-full rounded-xl border',
                            device === 'tablet' && 'max-w-[768px]',
                            device === 'mobile' && 'max-w-[390px]',
                        )}
                    />
                )}
            </div>
        </div>
    );
}
