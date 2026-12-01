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
import { useRouter } from 'next/navigation';
import axios from 'axios';
import { ArrowLeft, LayoutGrid, Loader2, Package, Save } from 'lucide-react';
import { toast } from 'sonner';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { hydrateSpec, type PluginSpec } from '@/lib/plugin-builder';
import { BuilderWorkspace, type BuilderStage } from './BuilderWorkspace';
import './builder-studio.css';

interface BuilderProject {
    id: string;
    name: string;
    description: string;
    demo: boolean;
    tip_step: number;
    spec: PluginSpec;
}

export function BuilderStudioEditor({ projectId }: { projectId: string }) {
    const { t } = useTranslation();
    const router = useRouter();
    const [project, setProject] = useState<BuilderProject | null>(null);
    const [name, setName] = useState('');
    const [stage, setStage] = useState<BuilderStage>('ui');
    const [tipStep, setTipStep] = useState(0);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [mounted, setMounted] = useState(false);
    const specRef = useRef<PluginSpec | null>(null);
    const openTemplatesRef = useRef<(() => void) | null>(null);
    const [dirty, setDirty] = useState(false);

    useEffect(() => {
        setMounted(true);
    }, []);

    useEffect(() => {
        let cancelled = false;
        const load = async () => {
            setLoading(true);
            try {
                const response = await axios.get(`/api/admin/plugin-builder/projects/${encodeURIComponent(projectId)}`);
                const data = response.data?.data?.project as BuilderProject | undefined;
                if (!response.data?.success || !data) {
                    throw new Error('missing');
                }
                if (cancelled) return;
                const hydrated = hydrateSpec(data.spec);
                setProject({ ...data, spec: hydrated });
                setName(data.name);
                setTipStep(data.tip_step ?? 0);
                specRef.current = hydrated;
                setDirty(false);
                if (data.demo && (data.tip_step ?? 0) > 0) {
                    setStage('events');
                }
            } catch (error) {
                if (!cancelled) {
                    toast.error(getApiErrorMessage(error, t, 'admin.builder.messages.load_failed'));
                    router.replace('/admin/builder');
                }
            } finally {
                if (!cancelled) setLoading(false);
            }
        };
        void load();
        return () => {
            cancelled = true;
        };
    }, [projectId, router, t]);

    const save = useCallback(
        async (opts?: { silent?: boolean; tip?: number; nextName?: string }) => {
            if (!project || !specRef.current) return;
            setSaving(true);
            try {
                const response = await axios.put(
                    `/api/admin/plugin-builder/projects/${encodeURIComponent(project.id)}`,
                    {
                        name: opts?.nextName ?? name,
                        tip_step: opts?.tip ?? tipStep,
                        demo: project.demo,
                        spec: specRef.current,
                    },
                );
                const saved = response.data?.data?.project as BuilderProject | undefined;
                if (!response.data?.success || !saved) {
                    throw new Error('empty');
                }
                setDirty(false);
                setProject({ ...saved, spec: hydrateSpec(saved.spec) });
                if (!opts?.silent) toast.success(t('admin.builder.messages.saved'));
            } catch (error) {
                toast.error(getApiErrorMessage(error, t, 'admin.builder.messages.save_failed'));
            } finally {
                setSaving(false);
            }
        },
        [name, project, tipStep, t],
    );

    const handleSpecChange = useCallback((next: PluginSpec) => {
        specRef.current = next;
        setDirty(true);
    }, []);

    const handleTipStepChange = useCallback(
        (step: number) => {
            setTipStep(step);
            void save({ silent: true, tip: step });
        },
        [save],
    );

    if (!mounted) {
        return <div className='text-muted-foreground p-8 text-sm'>{t('admin.builder.loading')}</div>;
    }

    const stageLabel =
        stage === 'ui'
            ? 'UI'
            : stage === 'events'
              ? 'Events'
              : stage === 'logic'
                ? 'Logic'
                : stage === 'settings'
                  ? 'Settings'
                  : 'Ship';

    const body = (
        <div
            className='fp-builder-shell dark fixed inset-0 z-[450] flex flex-col'
            data-fp-theme='dark'
            data-testid='builder-studio-editor'
        >
            {loading || !project ? (
                <div className='fp-builder-empty flex-1'>
                    <Loader2 className='h-5 w-5 animate-spin' />
                    <p>{t('admin.builder.loading')}</p>
                </div>
            ) : (
                <BuilderWorkspace
                    key={project.id}
                    variant='studio'
                    stage={stage}
                    onStageChange={setStage}
                    initialSpec={project.spec}
                    tipStep={tipStep}
                    onTipStepChange={handleTipStepChange}
                    onSpecChange={handleSpecChange}
                    bootstrapFromQuery={false}
                    onRegisterOpenTemplates={(open) => {
                        openTemplatesRef.current = open;
                    }}
                    studioChrome={
                        <header className='fp-builder-menubar'>
                            <button
                                type='button'
                                className='fp-builder-toolbtn fp-builder-toolbtn--ghost'
                                onClick={() => router.push('/admin/builder')}
                                data-testid='builder-studio-back'
                            >
                                <ArrowLeft className='h-3.5 w-3.5' />
                                Projects
                            </button>
                            <div className='fp-builder-sep' />
                            <div className='fp-builder-menubar__brand'>
                                Builder <span>Studio</span>
                            </div>
                            <input
                                value={name}
                                onChange={(event) => {
                                    setName(event.target.value);
                                    setDirty(true);
                                }}
                                className='fp-builder-input'
                                aria-label={t('admin.builder.project_name')}
                                data-testid='builder-studio-name'
                            />
                            <div className='ml-auto' />
                            <button
                                type='button'
                                className='fp-builder-toolbtn'
                                onClick={() => openTemplatesRef.current?.()}
                                data-testid='plugin-builder-preset'
                            >
                                <LayoutGrid className='h-3.5 w-3.5' />
                                Templates
                            </button>
                            <button
                                type='button'
                                className='fp-builder-toolbtn'
                                disabled={saving}
                                onClick={() => void save()}
                                data-testid='builder-studio-save'
                            >
                                {saving ? (
                                    <Loader2 className='h-3.5 w-3.5 animate-spin' />
                                ) : (
                                    <Save className='h-3.5 w-3.5' />
                                )}
                                {t('admin.builder.actions.save')}
                            </button>
                            <button
                                type='button'
                                className='fp-builder-toolbtn fp-builder-toolbtn--accent'
                                onClick={() => {
                                    setStage('ship');
                                    if (tipStep > 0) handleTipStepChange(3);
                                }}
                                data-testid='builder-studio-ship'
                            >
                                <Package className='h-3.5 w-3.5' />
                                {t('admin.builder.stages.ship')}
                            </button>
                        </header>
                    }
                    studioStatus={
                        <>
                            <span>
                                Mode <strong>{stageLabel}</strong>
                            </span>
                            <span className='truncate'>{project.spec.meta.identifier || 'untitled'}</span>
                            {dirty ? <span>Modified</span> : <span>Saved</span>}
                        </>
                    }
                />
            )}
        </div>
    );

    return createPortal(body, document.body);
}
