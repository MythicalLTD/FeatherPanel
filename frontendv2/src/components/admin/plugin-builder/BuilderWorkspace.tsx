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

import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import axios from 'axios';
import {
    Download,
    Eye,
    LayoutGrid,
    LayoutTemplate,
    Package,
    RefreshCw,
    Save,
    Settings2,
    Sparkles,
    Zap,
    Workflow,
} from 'lucide-react';
import './builder-studio.css';
import { toast } from 'sonner';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDeveloperMode } from '@/hooks/useDeveloperMode';
import { getApiErrorMessage, getApiErrorMessageFromPayload } from '@/lib/api-errors';
import { cn } from '@/lib/utils';
import {
    emptySpec,
    firstSurface,
    hydrateSpec,
    type BuilderCatalog,
    type GeneratedFile,
    type PluginSpec,
    type SurfaceRef,
} from '@/lib/plugin-builder';
import { BuilderCanvas } from './BuilderCanvas';
import { LogicCanvas } from './LogicCanvas';
import { EventsBoard } from './EventsBoard';
import { ArchitecturePanel } from './ArchitecturePanel';
import { FileTreeViewer } from './FileTreeViewer';
import { LivePreview } from './LivePreview';
import { TemplateGallery } from './TemplateGallery';
import { StudioTemplateBrowser } from './StudioTemplateBrowser';

export type BuilderStage = 'ui' | 'events' | 'logic' | 'settings' | 'ship';

interface GenerateResponse {
    valid: boolean;
    errors: string[];
    spec: PluginSpec;
    files: GeneratedFile[];
    existing?: { exists: boolean; has_builder: boolean } | null;
}

export interface BuilderWorkspaceProps {
    variant?: 'legacy' | 'studio';
    /** Controlled stage for studio rail. */
    stage?: BuilderStage;
    onStageChange?: (stage: BuilderStage) => void;
    /** Seeded/controlled spec (studio project). */
    initialSpec?: PluginSpec | null;
    tipStep?: number;
    onTipStepChange?: (step: number) => void;
    onSpecChange?: (spec: PluginSpec) => void;
    /** Extra chrome for studio top bar / actions. */
    studioChrome?: ReactNode;
    /** Status bar contents (studio). */
    studioStatus?: ReactNode;
    /** Parent can grab a function to open the template browser. */
    onRegisterOpenTemplates?: (open: () => void) => void;
    /** Hide PageHeader + template gallery trigger (studio provides its own). */
    hideLegacyChrome?: boolean;
    /** When false, skip ?plugin / ?preset bootstrap (studio loads its own). */
    bootstrapFromQuery?: boolean;
}

export function BuilderWorkspace({
    variant = 'legacy',
    stage = 'ui',
    onStageChange,
    initialSpec = null,
    tipStep = 0,
    onTipStepChange,
    onSpecChange,
    studioChrome,
    studioStatus,
    onRegisterOpenTemplates,
    hideLegacyChrome = false,
    bootstrapFromQuery = true,
}: BuilderWorkspaceProps) {
    const { t } = useTranslation();
    const router = useRouter();
    const searchParams = useSearchParams();
    const { isDeveloperModeEnabled, loading: developerModeLoading } = useDeveloperMode();
    const [spec, setSpec] = useState<PluginSpec>(() => (initialSpec ? hydrateSpec(initialSpec) : emptySpec()));
    const [catalog, setCatalog] = useState<BuilderCatalog | null>(null);
    const [surface, setSurface] = useState<SurfaceRef | null>(() =>
        initialSpec ? firstSurface(hydrateSpec(initialSpec)) : null,
    );
    const [selectedBlockId, setSelectedBlockId] = useState<string | null>(null);
    const [tab, setTab] = useState('canvas');
    const [files, setFiles] = useState<GeneratedFile[]>([]);
    const [errors, setErrors] = useState<string[]>([]);
    const [previewHtml, setPreviewHtml] = useState('');
    const [previewLoading, setPreviewLoading] = useState(false);
    const [busy, setBusy] = useState(false);
    const [confirmOverwrite, setConfirmOverwrite] = useState(false);
    const [galleryOpen, setGalleryOpen] = useState(false);
    const [previewOpen, setPreviewOpen] = useState(false);

    useEffect(() => {
        onRegisterOpenTemplates?.(() => setGalleryOpen(true));
    }, [onRegisterOpenTemplates]);
    const pluginParam = (searchParams.get('plugin') ?? '').trim();
    const presetParam = (searchParams.get('preset') ?? '').trim();
    const hasPluginParam = Boolean(pluginParam) && pluginParam !== 'undefined' && pluginParam !== 'null';
    const hasPresetParam = Boolean(presetParam) && presetParam !== 'undefined' && presetParam !== 'null';

    const applySpec = useCallback(
        (next: PluginSpec) => {
            const hydrated = hydrateSpec(next);
            setSpec(hydrated);
            setSurface((current) => {
                if (
                    current &&
                    (current.kind === 'page' ? hydrated.pages : hydrated.widgets).some((item) => item.id === current.id)
                ) {
                    return current;
                }
                return firstSurface(hydrated);
            });
            setSelectedBlockId(null);
            setConfirmOverwrite(false);
            onSpecChange?.(hydrated);
        },
        [onSpecChange],
    );

    const updateSpec = useCallback(
        (next: PluginSpec) => {
            setSpec(next);
            onSpecChange?.(next);
        },
        [onSpecChange],
    );

    useEffect(() => {
        if (isDeveloperModeEnabled !== true) return;
        let cancelled = false;
        const load = async () => {
            try {
                const catalogRes = await axios.get('/api/admin/plugin-builder/catalog');
                if (cancelled) return;
                if (catalogRes.data?.success) setCatalog(catalogRes.data.data as BuilderCatalog);
                if (!bootstrapFromQuery) return;
                if (hasPluginParam) {
                    const loaded = await axios.get(
                        `/api/admin/plugin-builder/plugins/${encodeURIComponent(pluginParam)}`,
                    );
                    if (cancelled) return;
                    if (loaded.data?.success && loaded.data.data?.spec) {
                        applySpec(loaded.data.data.spec as PluginSpec);
                        toast.success(t('admin.dev.plugin_builder.messages.loaded'));
                    }
                    return;
                }
                if (hasPresetParam) {
                    const preset = await axios.get(
                        `/api/admin/plugin-builder/presets/${encodeURIComponent(presetParam)}`,
                    );
                    if (cancelled) return;
                    if (preset.data?.success && preset.data.data?.spec) {
                        applySpec(preset.data.data.spec as PluginSpec);
                    }
                }
            } catch (error) {
                if (!cancelled)
                    toast.error(getApiErrorMessage(error, t, 'admin.dev.plugin_builder.messages.load_failed'));
            }
        };
        void load();
        return () => {
            cancelled = true;
        };
    }, [
        isDeveloperModeEnabled,
        pluginParam,
        presetParam,
        hasPluginParam,
        hasPresetParam,
        applySpec,
        bootstrapFromQuery,
        t,
    ]);

    const generate = async (showToast = true): Promise<GenerateResponse | null> => {
        setBusy(true);
        try {
            const response = await axios.post('/api/admin/plugin-builder/generate', { spec });
            const data = response.data?.data as GenerateResponse | undefined;
            if (!data) throw new Error('empty');
            setErrors(data.errors ?? []);
            setFiles(data.files ?? []);
            if (data.spec) applySpec(data.spec);
            if (!data.valid) {
                toast.error(data.errors?.[0] ?? t('admin.dev.plugin_builder.messages.invalid'));
                return data;
            }
            if (showToast) toast.success(t('admin.dev.plugin_builder.messages.generated'));
            return data;
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.dev.plugin_builder.messages.generate_failed'));
            return null;
        } finally {
            setBusy(false);
        }
    };

    const loadPreset = async (id: string) => {
        const presetId = id.trim();
        if (!presetId || presetId === 'undefined' || presetId === 'null') return;
        try {
            const response = await axios.get(`/api/admin/plugin-builder/presets/${encodeURIComponent(presetId)}`);
            if (response.data?.success && response.data.data?.spec) {
                applySpec(response.data.data.spec as PluginSpec);
                setFiles([]);
                setErrors([]);
                toast.success(t('admin.dev.plugin_builder.messages.template_loaded'));
                if (bootstrapFromQuery && (hasPluginParam || hasPresetParam)) {
                    router.replace('/admin/builder');
                }
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.dev.plugin_builder.messages.load_failed'));
        }
    };

    const install = async (force = false) => {
        const generated = await generate(false);
        if (!generated?.valid) return;
        if (generated.existing?.exists && !generated.existing.has_builder && !force) {
            setConfirmOverwrite(true);
            toast.error(t('admin.dev.plugin_builder.messages.exists'));
            return;
        }
        setBusy(true);
        try {
            const response = await axios.post('/api/admin/plugin-builder/install', { spec, force });
            if (response.data?.success) {
                setConfirmOverwrite(false);
                toast.success(t('admin.dev.plugin_builder.messages.installed'));
                if (variant === 'studio' && tipStep > 0) onTipStepChange?.(0);
            } else {
                toast.error(
                    getApiErrorMessageFromPayload(response.data, t, 'admin.dev.plugin_builder.messages.install_failed'),
                );
            }
        } catch (error) {
            const status = axios.isAxiosError(error) ? error.response?.status : 0;
            if (status === 409) {
                setConfirmOverwrite(true);
                toast.error(t('admin.dev.plugin_builder.messages.exists'));
            } else {
                toast.error(getApiErrorMessage(error, t, 'admin.dev.plugin_builder.messages.install_failed'));
            }
        } finally {
            setBusy(false);
        }
    };

    const exportPlugin = async () => {
        const generated = await generate(false);
        if (!generated?.valid) return;
        setBusy(true);
        try {
            const response = await axios.post('/api/admin/plugin-builder/export', { spec }, { responseType: 'blob' });
            const disposition = String(response.headers['content-disposition'] ?? '');
            const match = disposition.match(/filename="([^"]+)"/);
            const filename = match?.[1] ?? `${spec.meta.identifier || 'plugin'}.fpa`;
            const url = URL.createObjectURL(response.data as Blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
            toast.success(t('admin.dev.plugin_builder.messages.exported'));
            if (variant === 'studio' && tipStep > 0) onTipStepChange?.(0);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.dev.plugin_builder.messages.export_failed'));
        } finally {
            setBusy(false);
        }
    };

    const loadPreview = useCallback(async () => {
        if (!surface) {
            setPreviewHtml('');
            return;
        }
        setPreviewLoading(true);
        try {
            const response = await axios.post('/api/admin/plugin-builder/preview', {
                spec,
                kind: surface.kind,
                id: surface.id,
            });
            if (response.data?.success) {
                setPreviewHtml(String(response.data.data?.html ?? ''));
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.dev.plugin_builder.messages.preview_failed'));
        } finally {
            setPreviewLoading(false);
        }
    }, [spec, surface, t]);

    useEffect(() => {
        if (variant === 'legacy' && tab === 'files' && files.length === 0) void generate(false);
        if (variant === 'studio' && stage === 'ship' && files.length === 0) void generate(false);
    }, [tab, stage, variant]); // eslint-disable-line react-hooks/exhaustive-deps -- refresh when opened

    if (developerModeLoading) {
        return <div className='text-muted-foreground p-8 text-sm'>{t('admin.dev.plugins.loading')}</div>;
    }

    if (isDeveloperModeEnabled === false) {
        return (
            <div className='flex min-h-[60svh] items-center justify-center p-6'>
                <div className='max-w-sm text-center'>
                    <LayoutTemplate className='text-muted-foreground mx-auto mb-3 h-5 w-5' aria-hidden />
                    <h1 className='text-foreground text-base font-semibold'>{t('admin.dev.developerModeRequired')}</h1>
                    <p className='text-muted-foreground mt-1 text-sm'>{t('admin.dev.developerModeDescription')}</p>
                    <Button variant='outline' size='sm' className='mt-4' onClick={() => router.push('/admin/settings')}>
                        {t('admin.dev.goToSettings')}
                    </Button>
                </div>
            </div>
        );
    }

    const tipCopy =
        tipStep === 1
            ? t('admin.builder.tips.step1')
            : tipStep === 2
              ? t('admin.builder.tips.step2')
              : tipStep === 3
                ? t('admin.builder.tips.step3')
                : null;

    const shipActions = (
        <div className='flex flex-wrap gap-2'>
            <Button
                variant='outline'
                onClick={() => void generate(true)}
                disabled={busy}
                data-testid='plugin-builder-generate'
            >
                <RefreshCw className={`mr-2 h-4 w-4 ${busy ? 'animate-spin' : ''}`} />
                {t('admin.dev.plugin_builder.actions.generate')}
            </Button>
            <Button
                variant='outline'
                onClick={() => void exportPlugin()}
                disabled={busy}
                data-testid='plugin-builder-export'
            >
                <Download className='mr-2 h-4 w-4' />
                {t('admin.dev.plugin_builder.actions.export')}
            </Button>
            <Button onClick={() => void install(confirmOverwrite)} disabled={busy} data-testid='plugin-builder-install'>
                {confirmOverwrite ? <Sparkles className='mr-2 h-4 w-4' /> : <Save className='mr-2 h-4 w-4' />}
                {confirmOverwrite
                    ? t('admin.dev.plugin_builder.actions.install_anyway')
                    : t('admin.dev.plugin_builder.actions.install')}
            </Button>
        </div>
    );

    const stagePanels: Record<BuilderStage, ReactNode> = {
        ui: (
            <BuilderCanvas
                spec={spec}
                catalog={catalog}
                surface={surface}
                selectedBlockId={selectedBlockId}
                onSpecChange={updateSpec}
                onSurfaceChange={setSurface}
                onSelectBlock={setSelectedBlockId}
            />
        ),
        events: <EventsBoard spec={spec} catalog={catalog} onChange={updateSpec} />,
        logic: <LogicCanvas spec={spec} catalog={catalog} onChange={updateSpec} />,
        settings: <ArchitecturePanel spec={spec} catalog={catalog} onChange={updateSpec} />,
        ship:
            variant === 'studio' ? (
                <div className='fp-builder-ship'>
                    <div className='fp-builder-ship__bar'>
                        <p>{t('admin.builder.ship.description')}</p>
                        <button
                            type='button'
                            className='fp-builder-toolbtn'
                            disabled={busy}
                            onClick={() => void generate(true)}
                            data-testid='plugin-builder-generate'
                        >
                            <RefreshCw className={`h-3.5 w-3.5 ${busy ? 'animate-spin' : ''}`} />
                            Compile
                        </button>
                        <button
                            type='button'
                            className='fp-builder-toolbtn'
                            disabled={busy}
                            onClick={() => void exportPlugin()}
                            data-testid='plugin-builder-export'
                        >
                            <Download className='h-3.5 w-3.5' />
                            Export
                        </button>
                        <button
                            type='button'
                            className='fp-builder-toolbtn fp-builder-toolbtn--accent'
                            disabled={busy}
                            onClick={() => void install(confirmOverwrite)}
                            data-testid='plugin-builder-install'
                        >
                            <Package className='h-3.5 w-3.5' />
                            {confirmOverwrite ? 'Install anyway' : 'Install'}
                        </button>
                    </div>
                    <div className='min-h-0 flex-1 overflow-auto p-2'>
                        <FileTreeViewer files={files} />
                    </div>
                </div>
            ) : (
                <div className='space-y-4'>
                    <div className='fp-surface-inset flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4'>
                        <div>
                            <p className='text-sm font-semibold'>{t('admin.builder.ship.title')}</p>
                            <p className='text-muted-foreground text-sm'>{t('admin.builder.ship.description')}</p>
                        </div>
                        {shipActions}
                    </div>
                    <FileTreeViewer files={files} />
                </div>
            ),
    };

    if (variant === 'studio') {
        const stages: { id: BuilderStage; label: string; icon: ReactNode }[] = [
            { id: 'ui', label: t('admin.builder.stages.ui'), icon: <LayoutTemplate className='h-4 w-4' /> },
            { id: 'events', label: t('admin.builder.stages.events'), icon: <Zap className='h-4 w-4' /> },
            { id: 'logic', label: t('admin.builder.stages.logic'), icon: <Workflow className='h-4 w-4' /> },
            { id: 'settings', label: t('admin.builder.stages.settings'), icon: <Settings2 className='h-4 w-4' /> },
            { id: 'ship', label: t('admin.builder.stages.ship'), icon: <Package className='h-4 w-4' /> },
        ];

        return (
            <div className='flex h-full min-h-0 flex-1 flex-col' data-testid='builder-studio-workspace'>
                {studioChrome}
                {tipCopy && (
                    <div className='fp-builder-tip' data-testid='builder-studio-tip'>
                        <strong>{tipStep}/3</strong>
                        <span>{tipCopy}</span>
                        <button
                            type='button'
                            className='fp-builder-toolbtn'
                            onClick={() => {
                                if (tipStep >= 3) {
                                    onTipStepChange?.(0);
                                    return;
                                }
                                const next = tipStep + 1;
                                onTipStepChange?.(next);
                                if (next <= 2) onStageChange?.('events');
                                if (next === 3) onStageChange?.('ship');
                            }}
                        >
                            {tipStep >= 3 ? t('admin.builder.tips.done') : t('admin.builder.tips.next')}
                        </button>
                    </div>
                )}
                {errors.length > 0 && (
                    <div className='fp-builder-errors'>
                        <ul>
                            {errors.map((error) => (
                                <li key={error}>{error}</li>
                            ))}
                        </ul>
                    </div>
                )}
                <div className='flex min-h-0 flex-1'>
                    <aside className='fp-builder-modes'>
                        {stages.map((item) => (
                            <button
                                key={item.id}
                                type='button'
                                className={cn('fp-builder-mode', stage === item.id && 'is-active')}
                                onClick={() => onStageChange?.(item.id)}
                                data-testid={`builder-studio-stage-${item.id}`}
                                title={item.label}
                            >
                                {item.icon}
                                <span>{item.label}</span>
                            </button>
                        ))}
                        <div className='mt-auto space-y-1'>
                            <button
                                type='button'
                                className='fp-builder-mode'
                                onClick={() => setGalleryOpen(true)}
                                data-testid='builder-studio-templates'
                                title={t('admin.dev.plugin_builder.actions.templates')}
                            >
                                <LayoutGrid className='h-4 w-4' />
                                <span>Tmpl</span>
                            </button>
                            <button
                                type='button'
                                className={cn('fp-builder-mode', previewOpen && 'is-active')}
                                onClick={() => {
                                    setPreviewOpen((v) => !v);
                                }}
                                data-testid='builder-studio-preview-toggle'
                                title={t('admin.builder.preview')}
                            >
                                <Eye className='h-4 w-4' />
                                <span>{t('admin.builder.preview')}</span>
                            </button>
                        </div>
                    </aside>
                    <div className='fp-builder-viewport relative'>
                        <div className='fp-builder-split'>
                            <div className='fp-builder-split__main'>{stagePanels[stage]}</div>
                            {previewOpen && (
                                <div className='fp-builder-preview-pane'>
                                    <LivePreview
                                        html={previewHtml}
                                        loading={previewLoading}
                                        spec={spec}
                                        surface={surface}
                                        onNeedHtml={loadPreview}
                                        onSurfaceChange={(next) => setSurface(next)}
                                    />
                                </div>
                            )}
                        </div>
                        <StudioTemplateBrowser
                            open={galleryOpen}
                            presets={catalog?.presets ?? []}
                            onClose={() => setGalleryOpen(false)}
                            onSelect={(id) => {
                                setGalleryOpen(false);
                                void loadPreset(id);
                            }}
                        />
                    </div>
                </div>
                <div className='fp-builder-statusbar'>{studioStatus}</div>
            </div>
        );
    }

    return (
        <div className='space-y-6' data-testid='plugin-builder-page'>
            {!hideLegacyChrome && (
                <PageHeader
                    title={t('admin.dev.plugin_builder.title')}
                    description={t('admin.dev.plugin_builder.description')}
                    icon={LayoutTemplate}
                    actions={
                        <div className='flex flex-wrap gap-2'>
                            <Button
                                variant='outline'
                                onClick={() => setGalleryOpen(true)}
                                data-testid='plugin-builder-preset'
                            >
                                <LayoutGrid className='mr-2 h-4 w-4' />
                                {t('admin.dev.plugin_builder.actions.templates')}
                            </Button>
                            {shipActions}
                        </div>
                    }
                />
            )}

            {errors.length > 0 && (
                <div
                    className='border-destructive/30 bg-destructive/5 rounded-lg border px-4 py-3 text-sm'
                    data-testid='plugin-builder-errors'
                >
                    <ul className='list-disc space-y-1 pl-4'>
                        {errors.map((error) => (
                            <li key={error}>{error}</li>
                        ))}
                    </ul>
                </div>
            )}

            <Tabs value={tab} onValueChange={setTab}>
                <TabsList>
                    <TabsTrigger value='canvas' data-testid='plugin-builder-tab-canvas'>
                        {t('admin.dev.plugin_builder.tabs.canvas')}
                    </TabsTrigger>
                    <TabsTrigger value='logic' data-testid='plugin-builder-tab-logic'>
                        {t('admin.dev.plugin_builder.tabs.logic')}
                    </TabsTrigger>
                    <TabsTrigger value='architecture' data-testid='plugin-builder-tab-architecture'>
                        {t('admin.dev.plugin_builder.tabs.architecture')}
                    </TabsTrigger>
                    <TabsTrigger value='files' data-testid='plugin-builder-tab-files'>
                        {t('admin.dev.plugin_builder.tabs.files')}
                    </TabsTrigger>
                    <TabsTrigger value='preview' data-testid='plugin-builder-tab-preview'>
                        {t('admin.dev.plugin_builder.tabs.preview')}
                    </TabsTrigger>
                </TabsList>
                <TabsContent value='canvas' className='mt-4'>
                    {stagePanels.ui}
                </TabsContent>
                <TabsContent value='logic' className='mt-4'>
                    {stagePanels.logic}
                </TabsContent>
                <TabsContent value='architecture' className='mt-4'>
                    {stagePanels.settings}
                </TabsContent>
                <TabsContent value='files' className='mt-4'>
                    <FileTreeViewer files={files} />
                </TabsContent>
                <TabsContent value='preview' className='mt-4'>
                    <LivePreview
                        html={previewHtml}
                        loading={previewLoading}
                        spec={spec}
                        surface={surface}
                        onNeedHtml={loadPreview}
                        onSurfaceChange={(next) => {
                            setSurface(next);
                            setTab('preview');
                        }}
                    />
                </TabsContent>
            </Tabs>
            <TemplateGallery
                open={galleryOpen}
                presets={catalog?.presets ?? []}
                onClose={() => setGalleryOpen(false)}
                onSelect={(id) => {
                    setGalleryOpen(false);
                    void loadPreset(id);
                }}
            />
        </div>
    );
}
