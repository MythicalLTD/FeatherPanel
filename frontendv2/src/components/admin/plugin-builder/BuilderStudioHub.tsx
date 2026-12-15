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

import { useCallback, useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { useRouter, useSearchParams } from 'next/navigation';
import axios from 'axios';
import { Download, FolderOpen, LayoutGrid, LayoutTemplate, Loader2, Plus, Trash2, Upload, X } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/featherui/Button';
import { useTranslation } from '@/contexts/TranslationContext';
import { useDeveloperMode } from '@/hooks/useDeveloperMode';
import { getApiErrorMessage } from '@/lib/api-errors';
import type { CatalogItem } from '@/lib/plugin-builder';
import { StudioTemplateBrowser } from './StudioTemplateBrowser';
import './builder-studio.css';
import { formatApiDate } from '@/lib/dateUtils';

interface ProjectSummary {
    id: string;
    name: string;
    description: string;
    updated_at: string;
    created_at: string;
    identifier: string;
    demo?: boolean;
}

export function BuilderStudioHub() {
    const { t } = useTranslation();
    const router = useRouter();
    const searchParams = useSearchParams();
    const fileRef = useRef<HTMLInputElement>(null);
    const bootstrapped = useRef(false);
    const { isDeveloperModeEnabled, loading: developerModeLoading } = useDeveloperMode();
    const [projects, setProjects] = useState<ProjectSummary[]>([]);
    const [presets, setPresets] = useState<CatalogItem[]>([]);
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [templatesOpen, setTemplatesOpen] = useState(false);
    const [mounted, setMounted] = useState(false);

    useEffect(() => {
        setMounted(true);
    }, []);

    const loadProjects = useCallback(async () => {
        setLoading(true);
        try {
            const response = await axios.get('/api/admin/plugin-builder/projects');
            if (response.data?.success) {
                setProjects((response.data.data?.projects as ProjectSummary[]) ?? []);
            }
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.builder.messages.load_failed'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        if (isDeveloperModeEnabled !== true) return;
        void loadProjects();
        void (async () => {
            try {
                const response = await axios.get('/api/admin/plugin-builder/catalog');
                if (response.data?.success) {
                    setPresets((response.data.data?.presets as CatalogItem[]) ?? []);
                }
            } catch {
                // Hub still works without templates.
            }
        })();
    }, [isDeveloperModeEnabled, loadProjects]);

    const openCreated = useCallback(
        (projectId: string) => {
            router.replace('/admin/builder');
            router.push(`/admin/builder/${projectId}`);
        },
        [router],
    );

    useEffect(() => {
        if (isDeveloperModeEnabled !== true || bootstrapped.current) return;
        const plugin = (searchParams.get('plugin') ?? '').trim();
        const preset = (searchParams.get('preset') ?? '').trim();
        const hasPlugin = Boolean(plugin) && plugin !== 'undefined' && plugin !== 'null';
        const hasPreset = Boolean(preset) && preset !== 'undefined' && preset !== 'null';
        if (!hasPlugin && !hasPreset) return;
        bootstrapped.current = true;

        const run = async () => {
            setBusy(true);
            try {
                let spec: unknown = null;
                if (hasPlugin) {
                    const loaded = await axios.get(`/api/admin/plugin-builder/plugins/${encodeURIComponent(plugin)}`);
                    spec = loaded.data?.data?.spec ?? null;
                } else if (hasPreset) {
                    const loaded = await axios.get(`/api/admin/plugin-builder/presets/${encodeURIComponent(preset)}`);
                    spec = loaded.data?.data?.spec ?? null;
                }
                if (!spec) throw new Error('empty');
                const response = await axios.post('/api/admin/plugin-builder/projects', {
                    spec,
                    name: hasPlugin ? plugin : preset,
                });
                const project = response.data?.data?.project;
                if (!response.data?.success || !project?.id) throw new Error('empty');
                openCreated(project.id);
            } catch (error) {
                toast.error(getApiErrorMessage(error, t, 'admin.builder.messages.create_failed'));
                router.replace('/admin/builder');
            } finally {
                setBusy(false);
            }
        };
        void run();
    }, [isDeveloperModeEnabled, openCreated, router, searchParams, t]);

    const createProject = async (opts: { preset?: string; demo?: boolean; name?: string }) => {
        setBusy(true);
        try {
            const response = await axios.post('/api/admin/plugin-builder/projects', {
                preset: opts.preset ?? 'blank',
                demo: Boolean(opts.demo),
                tip_step: opts.demo ? 1 : 0,
                name: opts.name,
            });
            const project = response.data?.data?.project;
            if (!response.data?.success || !project?.id) {
                throw new Error('empty');
            }
            router.push(`/admin/builder/${project.id}`);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.builder.messages.create_failed'));
        } finally {
            setBusy(false);
        }
    };

    const importFile = async (file: File) => {
        setBusy(true);
        try {
            const form = new FormData();
            form.append('file', file);
            const response = await axios.post('/api/admin/plugin-builder/projects/import', form, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            const project = response.data?.data?.project;
            if (!response.data?.success || !project?.id) {
                throw new Error('empty');
            }
            router.push(`/admin/builder/${project.id}`);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.builder.messages.import_failed'));
        } finally {
            setBusy(false);
        }
    };

    const deleteProject = async (id: string) => {
        setBusy(true);
        try {
            await axios.delete(`/api/admin/plugin-builder/projects/${encodeURIComponent(id)}`);
            if (selectedId === id) setSelectedId(null);
            await loadProjects();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.builder.messages.delete_failed'));
        } finally {
            setBusy(false);
        }
    };

    const exportProject = async (id: string) => {
        setBusy(true);
        try {
            const loaded = await axios.get(`/api/admin/plugin-builder/projects/${encodeURIComponent(id)}`);
            const project = loaded.data?.data?.project;
            if (!loaded.data?.success || !project?.spec) {
                throw new Error('empty');
            }
            const response = await axios.post(
                '/api/admin/plugin-builder/export',
                { spec: project.spec },
                { responseType: 'blob' },
            );
            const disposition = String(response.headers['content-disposition'] ?? '');
            const match = disposition.match(/filename="([^"]+)"/);
            const filename = match?.[1] ?? `${project.identifier || project.name || 'plugin'}.fpa`;
            const url = URL.createObjectURL(response.data as Blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.dev.plugin_builder.messages.export_failed'));
        } finally {
            setBusy(false);
        }
    };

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

    if (!mounted) {
        return <div className='text-muted-foreground p-8 text-sm'>{t('admin.builder.loading')}</div>;
    }

    const selected = projects.find((p) => p.id === selectedId) ?? null;

    const shell = (
        <div
            className='fp-builder-shell dark fixed inset-0 z-[450] flex flex-col'
            data-fp-theme='dark'
            data-testid='builder-studio-hub'
        >
            <div className='fp-builder-menubar'>
                <div className='fp-builder-menubar__brand'>
                    Builder <span>Studio</span>
                </div>
                <button
                    type='button'
                    className='fp-builder-toolbtn fp-builder-toolbtn--accent'
                    disabled={busy}
                    onClick={() => void createProject({ preset: 'blank' })}
                    data-testid='builder-studio-new'
                >
                    <Plus className='h-3.5 w-3.5' />
                    {t('admin.builder.actions.new')}
                </button>
                <button
                    type='button'
                    className='fp-builder-toolbtn'
                    disabled={busy}
                    onClick={() => setTemplatesOpen(true)}
                    data-testid='plugin-builder-preset'
                >
                    <LayoutGrid className='h-3.5 w-3.5' />
                    Templates
                </button>
                <button
                    type='button'
                    className='fp-builder-toolbtn'
                    disabled={busy}
                    onClick={() =>
                        void createProject({
                            preset: 'json_api_hello',
                            demo: true,
                            name: t('admin.builder.demo_name'),
                        })
                    }
                    data-testid='builder-studio-demo'
                >
                    {t('admin.builder.actions.demo')}
                </button>
                <button
                    type='button'
                    className='fp-builder-toolbtn'
                    disabled={busy}
                    onClick={() => fileRef.current?.click()}
                    data-testid='builder-studio-import'
                >
                    <Upload className='h-3.5 w-3.5' />
                    {t('admin.builder.actions.import')}
                </button>
                <div className='fp-builder-sep' />
                <button
                    type='button'
                    className='fp-builder-toolbtn'
                    disabled={busy || !selected}
                    onClick={() => selected && router.push(`/admin/builder/${selected.id}`)}
                >
                    <FolderOpen className='h-3.5 w-3.5' />
                    {t('admin.builder.actions.open')}
                </button>
                <button
                    type='button'
                    className='fp-builder-toolbtn'
                    disabled={busy || !selected}
                    onClick={() => selected && void exportProject(selected.id)}
                >
                    <Download className='h-3.5 w-3.5' />
                    {t('admin.builder.actions.export')}
                </button>
                <button
                    type='button'
                    className='fp-builder-toolbtn fp-builder-toolbtn--danger'
                    disabled={busy || !selected}
                    onClick={() => selected && void deleteProject(selected.id)}
                >
                    <Trash2 className='h-3.5 w-3.5' />
                </button>
                <div className='ml-auto' />
                <button
                    type='button'
                    className='fp-builder-toolbtn fp-builder-toolbtn--ghost'
                    onClick={() => router.push('/admin')}
                    aria-label={t('common.close')}
                >
                    <X className='h-3.5 w-3.5' />
                </button>
                <input
                    ref={fileRef}
                    type='file'
                    accept='.fpa,.json,application/json'
                    className='hidden'
                    onChange={(event) => {
                        const file = event.target.files?.[0];
                        event.target.value = '';
                        if (file) void importFile(file);
                    }}
                />
            </div>

            <div className='fp-builder-browser relative flex-1'>
                <div className='fp-builder-browser__toolbar'>
                    <span className='fp-builder-browser__title'>{t('admin.builder.projects_title')}</span>
                    <button
                        type='button'
                        className='fp-builder-toolbtn'
                        disabled={busy || loading}
                        onClick={() => void loadProjects()}
                    >
                        {loading ? (
                            <Loader2 className='h-3.5 w-3.5 animate-spin' />
                        ) : (
                            t('admin.builder.actions.refresh')
                        )}
                    </button>
                </div>

                {loading ? (
                    <div className='fp-builder-empty'>
                        <Loader2 className='h-5 w-5 animate-spin' />
                        <p>{t('admin.builder.loading')}</p>
                    </div>
                ) : projects.length === 0 ? (
                    <div className='fp-builder-empty'>
                        <p>{t('admin.builder.empty_description')}</p>
                        <button
                            type='button'
                            className='fp-builder-toolbtn fp-builder-toolbtn--accent'
                            disabled={busy}
                            onClick={() => void createProject({ preset: 'blank' })}
                        >
                            <Plus className='h-3.5 w-3.5' />
                            {t('admin.builder.actions.new')}
                        </button>
                    </div>
                ) : (
                    <div className='min-h-0 flex-1 overflow-auto'>
                        <table className='fp-builder-table'>
                            <thead>
                                <tr>
                                    <th style={{ width: '36%' }}>Name</th>
                                    <th style={{ width: '28%' }}>Identifier</th>
                                    <th style={{ width: '36%' }}>Modified</th>
                                </tr>
                            </thead>
                            <tbody>
                                {projects.map((project) => (
                                    <tr
                                        key={project.id}
                                        className={selectedId === project.id ? 'is-selected' : undefined}
                                        data-testid={`builder-studio-project-${project.id}`}
                                        onClick={() => setSelectedId(project.id)}
                                        onDoubleClick={() => router.push(`/admin/builder/${project.id}`)}
                                    >
                                        <td>{project.name}</td>
                                        <td className='fp-builder-muted'>{project.identifier || '—'}</td>
                                        <td className='fp-builder-muted'>
                                            {formatApiDate(project.updated_at, 'datetime')}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            <div className='fp-builder-statusbar'>
                <span>
                    <strong>{projects.length}</strong> projects
                </span>
                <span>Double-click a row to open</span>
                {busy && (
                    <span className='ml-auto inline-flex items-center gap-1'>
                        <Loader2 className='h-3 w-3 animate-spin' /> Working…
                    </span>
                )}
            </div>

            <StudioTemplateBrowser
                open={templatesOpen}
                presets={presets}
                onClose={() => setTemplatesOpen(false)}
                onSelect={(id) => {
                    setTemplatesOpen(false);
                    void createProject({ preset: id });
                }}
            />
        </div>
    );

    return createPortal(shell, document.body);
}
