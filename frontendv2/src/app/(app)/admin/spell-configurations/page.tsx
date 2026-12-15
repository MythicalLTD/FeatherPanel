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

import { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { toast } from 'sonner';
import { Eye, Layers, Pencil, Plus, SlidersHorizontal, Trash2, ArrowUpDown, Filter } from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { getApiErrorMessage } from '@/lib/api-errors';
import { PageHeader } from '@/components/featherui/PageHeader';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Textarea } from '@/components/featherui/Textarea';
import { ResourceCard, ResourceTable, type ResourceBadge } from '@/components/featherui/ResourceCard';
import { TableSkeleton } from '@/components/featherui/TableSkeleton';
import { ListEmptyState } from '@/components/featherui/ListEmptyState';
import { ErrorState } from '@/components/featherui/ErrorState';
import { TipCard, TipGrid } from '@/components/featherui/TipCard';
import { Sheet, SheetHeader, SheetTitle, SheetDescription, SheetFooter } from '@/components/ui/sheet';
import { Dialog, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { HeadlessSelect } from '@/components/ui/headless-select';
import { Switch } from '@/components/ui/switch';
import { Label } from '@/components/ui/label';
import { SpellScopePicker, type ScopeOption } from '@/components/admin/SpellScopePicker';
import { useFormBaseline } from '@/hooks/useFormBaseline';
import { useDiscardConfirm } from '@/hooks/useUnsavedChangesGuard';

type JsonValue = unknown;

interface SpellConfiguration {
    id: number;
    uuid: string;
    name: string;
    description: string | null;
    priority: number;
    enabled: boolean;
    realm_ids: number[];
    spell_ids: number[];
    location_ids: number[];
    node_ids: number[];
    config_files: JsonValue | null;
    config_startup: JsonValue | null;
    config_logs: JsonValue | null;
    config_stop: string | null;
    startup_override: string | null;
    docker_image_override: string | null;
    environment_overrides: Record<string, unknown> | null;
    features_override: string[] | null;
}

interface ScopeOptions {
    realms: { id: number; name: string }[];
    spells: { id: number; name: string; realm_id: number }[];
    locations: { id: number; name: string }[];
    nodes: { id: number; name: string; location_id: number }[];
}

interface FormState {
    id: number | null;
    name: string;
    description: string;
    priority: string;
    enabled: boolean;
    realm_ids: number[];
    spell_ids: number[];
    location_ids: number[];
    node_ids: number[];
    config_files: string;
    config_startup: string;
    config_logs: string;
    environment_overrides: string;
    features_override: string;
    config_stop: string;
    startup_override: string;
    docker_image_override: string;
}

interface PreviewView {
    startup: string | null;
    docker_image: string | null;
    config_files: JsonValue;
    config_startup: JsonValue;
    config_logs: JsonValue;
    config_stop: string | null;
    features: JsonValue;
    environment: Record<string, string>;
}

interface PreviewResult {
    spell: { id: number; name: string };
    server: { id: number; name: string; uuid: string } | null;
    applied: { id: number; uuid: string; name: string; priority: number }[];
    base: PreviewView;
    effective: PreviewView;
}

const EMPTY_FORM: FormState = {
    id: null,
    name: '',
    description: '',
    priority: '0',
    enabled: true,
    realm_ids: [],
    spell_ids: [],
    location_ids: [],
    node_ids: [],
    config_files: '',
    config_startup: '',
    config_logs: '',
    environment_overrides: '',
    features_override: '',
    config_stop: '',
    startup_override: '',
    docker_image_override: '',
};

const JSON_OBJECT_FIELDS = ['config_files', 'config_startup', 'config_logs', 'environment_overrides'] as const;
type JsonObjectField = (typeof JSON_OBJECT_FIELDS)[number];

function pretty(value: unknown): string {
    if (value === null || value === undefined) return '';
    return JSON.stringify(value, null, 2);
}

function toForm(config: SpellConfiguration): FormState {
    return {
        id: config.id,
        name: config.name,
        description: config.description ?? '',
        priority: String(config.priority),
        enabled: config.enabled,
        realm_ids: config.realm_ids,
        spell_ids: config.spell_ids,
        location_ids: config.location_ids,
        node_ids: config.node_ids,
        config_files: pretty(config.config_files),
        config_startup: pretty(config.config_startup),
        config_logs: pretty(config.config_logs),
        environment_overrides: pretty(config.environment_overrides),
        features_override: (config.features_override ?? []).join(', '),
        config_stop: config.config_stop ?? '',
        startup_override: config.startup_override ?? '',
        docker_image_override: config.docker_image_override ?? '',
    };
}

function jsonError(value: string): boolean {
    if (value.trim() === '') return false;
    try {
        const parsed: unknown = JSON.parse(value);
        return parsed === null || typeof parsed !== 'object' || Array.isArray(parsed);
    } catch {
        return true;
    }
}

function toPayload(form: FormState) {
    const features = form.features_override
        .split(',')
        .map((f) => f.trim())
        .filter((f) => f !== '');
    return {
        name: form.name,
        description: form.description,
        priority: Number.parseInt(form.priority || '0', 10) || 0,
        enabled: form.enabled,
        realm_ids: form.realm_ids,
        spell_ids: form.spell_ids,
        location_ids: form.location_ids,
        node_ids: form.node_ids,
        config_files: form.config_files,
        config_startup: form.config_startup,
        config_logs: form.config_logs,
        environment_overrides: form.environment_overrides,
        features_override: features.length > 0 ? features : null,
        config_stop: form.config_stop,
        startup_override: form.startup_override,
        docker_image_override: form.docker_image_override,
    };
}

function namesFor(ids: number[], options: { id: number; name: string }[]): string {
    const byId = new Map(options.map((o) => [o.id, o.name]));
    const names = ids.map((id) => byId.get(id) ?? '#' + id);
    return names.length > 2 ? names.slice(0, 2).join(', ') + ' +' + (names.length - 2) : names.join(', ');
}

export default function SpellConfigurationsPage() {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [configs, setConfigs] = useState<SpellConfiguration[]>([]);
    const [options, setOptions] = useState<ScopeOptions>({ realms: [], spells: [], locations: [], nodes: [] });
    const [refreshKey, setRefreshKey] = useState(0);

    const [sheetOpen, setSheetOpen] = useState(false);
    const [form, setForm] = useState<FormState>(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const { dirty, commit } = useFormBaseline(sheetOpen ? form : null);
    const guardClose = useDiscardConfirm(sheetOpen && dirty, t('common.unsavedChanges.leaveConfirm'));

    const [deleting, setDeleting] = useState<SpellConfiguration | null>(null);
    const [deleteBusy, setDeleteBusy] = useState(false);

    const [previewOpen, setPreviewOpen] = useState(false);
    const [previewDraft, setPreviewDraft] = useState<FormState | null>(null);
    const [previewTarget, setPreviewTarget] = useState({ spell_id: 0, node_id: 0, location_id: 0, server_id: '' });
    const [previewBusy, setPreviewBusy] = useState(false);
    const [previewResult, setPreviewResult] = useState<PreviewResult | null>(null);

    useEffect(() => {
        let cancelled = false;
        const load = async () => {
            setLoading(true);
            try {
                setLoadError(null);
                const [list, opts] = await Promise.all([
                    axios.get('/api/admin/spell-configurations'),
                    axios.get('/api/admin/spell-configurations/scope-options'),
                ]);
                if (cancelled) return;
                setConfigs(list.data.data.configurations || []);
                setOptions(opts.data.data);
            } catch (error) {
                if (!cancelled)
                    setLoadError(getApiErrorMessage(error, t, 'admin.spellConfigurations.messages.fetchFailed'));
            } finally {
                if (!cancelled) setLoading(false);
            }
        };
        void load();
        return () => {
            cancelled = true;
        };
    }, [refreshKey, t]);

    const realmOptions: ScopeOption[] = useMemo(
        () => options.realms.map((r) => ({ id: r.id, name: r.name })),
        [options],
    );
    const spellOptions: ScopeOption[] = useMemo(() => {
        const realmNames = new Map(options.realms.map((r) => [r.id, r.name]));
        return options.spells.map((s) => ({ id: s.id, name: s.name, hint: realmNames.get(s.realm_id) }));
    }, [options]);
    const locationOptions: ScopeOption[] = useMemo(
        () => options.locations.map((l) => ({ id: l.id, name: l.name })),
        [options],
    );
    const nodeOptions: ScopeOption[] = useMemo(() => {
        const locationNames = new Map(options.locations.map((l) => [l.id, l.name]));
        return options.nodes.map((n) => ({ id: n.id, name: n.name, hint: locationNames.get(n.location_id) }));
    }, [options]);

    const openCreate = () => {
        setForm(EMPTY_FORM);
        commit(EMPTY_FORM);
        setSheetOpen(true);
    };
    const openEdit = (config: SpellConfiguration) => {
        const next = toForm(config);
        setForm(next);
        commit(next);
        setSheetOpen(true);
    };

    const invalidJson = JSON_OBJECT_FIELDS.filter((field) => jsonError(form[field]));

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        if (invalidJson.length > 0) {
            toast.error(t('admin.spellConfigurations.messages.invalidJson'));
            return;
        }
        setSaving(true);
        try {
            if (form.id === null) {
                await axios.put('/api/admin/spell-configurations', toPayload(form));
                toast.success(t('admin.spellConfigurations.messages.created'));
            } else {
                await axios.patch(`/api/admin/spell-configurations/${form.id}`, toPayload(form));
                toast.success(t('admin.spellConfigurations.messages.updated'));
            }
            commit(form);
            setSheetOpen(false);
            setRefreshKey((k) => k + 1);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellConfigurations.messages.saveFailed'));
        } finally {
            setSaving(false);
        }
    };

    const handleToggle = async (config: SpellConfiguration, enabled: boolean) => {
        try {
            await axios.patch(`/api/admin/spell-configurations/${config.id}`, { enabled });
            setConfigs((list) => list.map((c) => (c.id === config.id ? { ...c, enabled } : c)));
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellConfigurations.messages.saveFailed'));
        }
    };

    const handleDelete = async () => {
        if (!deleting) return;
        setDeleteBusy(true);
        try {
            await axios.delete(`/api/admin/spell-configurations/${deleting.id}`);
            toast.success(t('admin.spellConfigurations.messages.deleted'));
            setDeleting(null);
            setRefreshKey((k) => k + 1);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellConfigurations.messages.deleteFailed'));
        } finally {
            setDeleteBusy(false);
        }
    };

    const openPreview = useCallback(
        (draft: FormState | null, preferredSpell?: number) => {
            setPreviewDraft(draft);
            setPreviewResult(null);
            setPreviewTarget((current) => ({
                ...current,
                spell_id: preferredSpell ?? (current.spell_id || options.spells[0]?.id || 0),
            }));
            setPreviewOpen(true);
        },
        [options.spells],
    );

    const runPreview = async () => {
        setPreviewBusy(true);
        try {
            const body: Record<string, unknown> = {};
            const serverId = Number.parseInt(previewTarget.server_id, 10);
            if (serverId > 0) {
                body.server_id = serverId;
            } else {
                body.spell_id = previewTarget.spell_id;
                if (previewTarget.node_id > 0) body.node_id = previewTarget.node_id;
                else if (previewTarget.location_id > 0) body.location_id = previewTarget.location_id;
            }
            if (previewDraft) {
                body.draft = { id: previewDraft.id ?? 0, ...toPayload(previewDraft) };
            }
            const { data } = await axios.post('/api/admin/spell-configurations/preview', body);
            setPreviewResult(data.data);
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.spellConfigurations.messages.previewFailed'));
        } finally {
            setPreviewBusy(false);
        }
    };

    const badgesFor = (config: SpellConfiguration): ResourceBadge[] => {
        const badges: ResourceBadge[] = [
            {
                label: t('admin.spellConfigurations.badges.priority', { priority: String(config.priority) }),
                className: 'border border-border/60 bg-muted/60 text-foreground',
            },
        ];
        if (!config.enabled) {
            badges.push({
                label: t('admin.spellConfigurations.badges.disabled'),
                className: 'border bg-amber-500/10 border-amber-500/25 text-amber-700 dark:text-amber-400',
            });
        }
        const scopes: [number[], { id: number; name: string }[], string][] = [
            [config.realm_ids, options.realms, 'admin.spellConfigurations.badges.realms'],
            [config.spell_ids, options.spells, 'admin.spellConfigurations.badges.spells'],
            [config.location_ids, options.locations, 'admin.spellConfigurations.badges.locations'],
            [config.node_ids, options.nodes, 'admin.spellConfigurations.badges.nodes'],
        ];
        let scoped = false;
        for (const [ids, opts, key] of scopes) {
            if (ids.length === 0) continue;
            scoped = true;
            badges.push({
                label: t(key, { names: namesFor(ids, opts) }),
                className: 'border border-primary/25 bg-primary/10 text-primary',
            });
        }
        if (!scoped) {
            badges.push({
                label: t('admin.spellConfigurations.badges.global'),
                className: 'border bg-sky-500/10 border-sky-500/25 text-sky-700 dark:text-sky-400',
            });
        }
        return badges;
    };

    const overrideSummary = (config: SpellConfiguration): string => {
        const parts: string[] = [];
        if (config.config_files) parts.push(t('admin.spellConfigurations.summary.configFiles'));
        if (config.config_startup) parts.push(t('admin.spellConfigurations.summary.startupDetection'));
        if (config.config_logs) parts.push(t('admin.spellConfigurations.summary.logs'));
        if (config.config_stop) parts.push(t('admin.spellConfigurations.summary.stop'));
        if (config.startup_override) parts.push(t('admin.spellConfigurations.summary.startup'));
        if (config.docker_image_override) parts.push(t('admin.spellConfigurations.summary.image'));
        if (config.environment_overrides) parts.push(t('admin.spellConfigurations.summary.environment'));
        if (config.features_override) parts.push(t('admin.spellConfigurations.summary.features'));
        return parts.length > 0 ? parts.join(' · ') : t('admin.spellConfigurations.summary.none');
    };

    const setField = <K extends keyof FormState>(key: K, value: FormState[K]) =>
        setForm((current) => ({ ...current, [key]: value }));

    const jsonFieldMeta: { key: JsonObjectField; label: string; hint: string; rows: number }[] = [
        {
            key: 'config_files',
            label: t('admin.spellConfigurations.form.configFiles'),
            hint: t('admin.spellConfigurations.form.configFilesHint'),
            rows: 6,
        },
        {
            key: 'config_startup',
            label: t('admin.spellConfigurations.form.configStartup'),
            hint: t('admin.spellConfigurations.form.configStartupHint'),
            rows: 3,
        },
        {
            key: 'config_logs',
            label: t('admin.spellConfigurations.form.configLogs'),
            hint: t('admin.spellConfigurations.form.configLogsHint'),
            rows: 3,
        },
        {
            key: 'environment_overrides',
            label: t('admin.spellConfigurations.form.environment'),
            hint: t('admin.spellConfigurations.form.environmentHint'),
            rows: 4,
        },
    ];

    const previewRows: { key: keyof PreviewView; label: string }[] = [
        { key: 'startup', label: t('admin.spellConfigurations.preview.fields.startup') },
        { key: 'docker_image', label: t('admin.spellConfigurations.preview.fields.image') },
        { key: 'config_stop', label: t('admin.spellConfigurations.preview.fields.stop') },
        { key: 'features', label: t('admin.spellConfigurations.preview.fields.features') },
        { key: 'environment', label: t('admin.spellConfigurations.preview.fields.environment') },
        { key: 'config_files', label: t('admin.spellConfigurations.preview.fields.configFiles') },
        { key: 'config_startup', label: t('admin.spellConfigurations.preview.fields.configStartup') },
        { key: 'config_logs', label: t('admin.spellConfigurations.preview.fields.configLogs') },
    ];

    const show = (value: unknown): string => {
        if (value === null || value === undefined || value === '') return t('admin.spellConfigurations.preview.notSet');
        return typeof value === 'string' ? value : JSON.stringify(value, null, 2);
    };

    return (
        <div className='space-y-6'>
            <PageHeader
                title={t('admin.spellConfigurations.title')}
                description={t('admin.spellConfigurations.subtitle')}
                icon={SlidersHorizontal}
                actions={
                    <div className='flex flex-wrap items-center gap-2'>
                        <Button variant='outline' onClick={() => openPreview(null)} data-testid='open-preview'>
                            <Eye className='mr-2 h-4 w-4' />
                            {t('admin.spellConfigurations.preview.open')}
                        </Button>
                        <Button onClick={openCreate} data-testid='create-configuration'>
                            <Plus className='mr-2 h-4 w-4' />
                            {t('admin.spellConfigurations.create')}
                        </Button>
                    </div>
                }
            />

            {loading ? (
                <TableSkeleton count={4} />
            ) : loadError && configs.length === 0 ? (
                <ErrorState message={loadError} onRetry={() => setRefreshKey((k) => k + 1)} />
            ) : configs.length === 0 ? (
                <ListEmptyState
                    icon={SlidersHorizontal}
                    title={t('admin.spellConfigurations.empty.title')}
                    description={t('admin.spellConfigurations.empty.description')}
                    action={<Button onClick={openCreate}>{t('admin.spellConfigurations.create')}</Button>}
                />
            ) : (
                <ResourceTable>
                    {configs.map((config) => (
                        <ResourceCard
                            key={config.id}
                            icon={Layers}
                            title={config.name}
                            subtitle={overrideSummary(config)}
                            badges={badgesFor(config)}
                            description={
                                config.description ? (
                                    <div className='text-muted-foreground mt-1 text-sm'>{config.description}</div>
                                ) : undefined
                            }
                            actions={
                                <div className='flex items-center gap-2'>
                                    <Switch
                                        checked={config.enabled}
                                        onCheckedChange={(checked) => void handleToggle(config, checked)}
                                        aria-label={t('admin.spellConfigurations.form.enabled')}
                                    />
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => openPreview(null, config.spell_ids[0])}
                                        aria-label={t('admin.spellConfigurations.preview.open')}
                                    >
                                        <Eye className='h-4 w-4' />
                                    </Button>
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        onClick={() => openEdit(config)}
                                        aria-label={t('admin.spellConfigurations.edit')}
                                    >
                                        <Pencil className='h-4 w-4' />
                                    </Button>
                                    <Button
                                        size='sm'
                                        variant='ghost'
                                        className='hover:text-destructive hover:bg-destructive/10'
                                        onClick={() => setDeleting(config)}
                                        aria-label={t('admin.spellConfigurations.delete')}
                                    >
                                        <Trash2 className='h-4 w-4' />
                                    </Button>
                                </div>
                            }
                        />
                    ))}
                </ResourceTable>
            )}

            <TipGrid>
                <TipCard title={t('admin.spellConfigurations.help.scopes.title')} icon={Filter}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.spellConfigurations.help.scopes.description')}
                    </p>
                </TipCard>
                <TipCard title={t('admin.spellConfigurations.help.priority.title')} icon={ArrowUpDown}>
                    <p className='text-muted-foreground text-sm leading-relaxed'>
                        {t('admin.spellConfigurations.help.priority.description')}
                    </p>
                </TipCard>
            </TipGrid>

            <Sheet open={sheetOpen} onOpenChange={guardClose(setSheetOpen)} className='sm:max-w-2xl'>
                <div className='space-y-6'>
                    <SheetHeader>
                        <SheetTitle>
                            {form.id === null
                                ? t('admin.spellConfigurations.form.createTitle')
                                : t('admin.spellConfigurations.form.editTitle')}
                        </SheetTitle>
                        <SheetDescription>{t('admin.spellConfigurations.form.description')}</SheetDescription>
                    </SheetHeader>
                    <form onSubmit={handleSave} className='space-y-5' data-fp-save-shortcut>
                        <div className='space-y-2'>
                            <Label htmlFor='cfg-name'>{t('admin.spellConfigurations.form.name')}</Label>
                            <Input
                                id='cfg-name'
                                value={form.name}
                                onChange={(e) => setField('name', e.target.value)}
                                required
                                maxLength={191}
                            />
                        </div>
                        <div className='space-y-2'>
                            <Label htmlFor='cfg-description'>
                                {t('admin.spellConfigurations.form.descriptionField')}
                            </Label>
                            <Textarea
                                id='cfg-description'
                                value={form.description}
                                onChange={(e) => setField('description', e.target.value)}
                                rows={2}
                            />
                        </div>
                        <div className='grid gap-4 sm:grid-cols-2'>
                            <div className='space-y-2'>
                                <Label htmlFor='cfg-priority'>{t('admin.spellConfigurations.form.priority')}</Label>
                                <Input
                                    id='cfg-priority'
                                    type='number'
                                    value={form.priority}
                                    onChange={(e) => setField('priority', e.target.value)}
                                />
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.spellConfigurations.form.priorityHint')}
                                </p>
                            </div>
                            <div className='border-border/60 flex items-center justify-between gap-3 rounded-lg border px-4 py-3'>
                                <div>
                                    <Label htmlFor='cfg-enabled'>{t('admin.spellConfigurations.form.enabled')}</Label>
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.spellConfigurations.form.enabledHint')}
                                    </p>
                                </div>
                                <Switch
                                    id='cfg-enabled'
                                    checked={form.enabled}
                                    onCheckedChange={(checked) => setField('enabled', checked)}
                                />
                            </div>
                        </div>

                        <div className='border-border/60 space-y-4 rounded-lg border p-4'>
                            <div>
                                <h3 className='text-sm font-semibold'>
                                    {t('admin.spellConfigurations.form.scopeTitle')}
                                </h3>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.spellConfigurations.form.scopeDescription')}
                                </p>
                            </div>
                            <div className='grid gap-4 md:grid-cols-2'>
                                <SpellScopePicker
                                    id='realms'
                                    label={t('admin.spellConfigurations.scope.realms')}
                                    description={t('admin.spellConfigurations.scope.realmsHint')}
                                    options={realmOptions}
                                    value={form.realm_ids}
                                    onChange={(v) => setField('realm_ids', v)}
                                />
                                <SpellScopePicker
                                    id='spells'
                                    label={t('admin.spellConfigurations.scope.spells')}
                                    description={t('admin.spellConfigurations.scope.spellsHint')}
                                    options={spellOptions}
                                    value={form.spell_ids}
                                    onChange={(v) => setField('spell_ids', v)}
                                />
                                <SpellScopePicker
                                    id='locations'
                                    label={t('admin.spellConfigurations.scope.locations')}
                                    description={t('admin.spellConfigurations.scope.locationsHint')}
                                    options={locationOptions}
                                    value={form.location_ids}
                                    onChange={(v) => setField('location_ids', v)}
                                />
                                <SpellScopePicker
                                    id='nodes'
                                    label={t('admin.spellConfigurations.scope.nodes')}
                                    description={t('admin.spellConfigurations.scope.nodesHint')}
                                    options={nodeOptions}
                                    value={form.node_ids}
                                    onChange={(v) => setField('node_ids', v)}
                                />
                            </div>
                        </div>

                        <div className='border-border/60 space-y-4 rounded-lg border p-4'>
                            <div>
                                <h3 className='text-sm font-semibold'>
                                    {t('admin.spellConfigurations.form.overridesTitle')}
                                </h3>
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.spellConfigurations.form.overridesDescription')}
                                </p>
                            </div>
                            <div className='space-y-2'>
                                <Label htmlFor='cfg-startup'>
                                    {t('admin.spellConfigurations.form.startupOverride')}
                                </Label>
                                <Input
                                    id='cfg-startup'
                                    className='font-mono text-sm'
                                    value={form.startup_override}
                                    onChange={(e) => setField('startup_override', e.target.value)}
                                />
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.spellConfigurations.form.startupOverrideHint')}
                                </p>
                            </div>
                            <div className='grid gap-4 sm:grid-cols-2'>
                                <div className='space-y-2'>
                                    <Label htmlFor='cfg-image'>{t('admin.spellConfigurations.form.dockerImage')}</Label>
                                    <Input
                                        id='cfg-image'
                                        className='font-mono text-sm'
                                        value={form.docker_image_override}
                                        onChange={(e) => setField('docker_image_override', e.target.value)}
                                        maxLength={191}
                                    />
                                </div>
                                <div className='space-y-2'>
                                    <Label htmlFor='cfg-stop'>{t('admin.spellConfigurations.form.configStop')}</Label>
                                    <Input
                                        id='cfg-stop'
                                        className='font-mono text-sm'
                                        value={form.config_stop}
                                        onChange={(e) => setField('config_stop', e.target.value)}
                                        maxLength={191}
                                    />
                                </div>
                            </div>
                            <div className='space-y-2'>
                                <Label htmlFor='cfg-features'>{t('admin.spellConfigurations.form.features')}</Label>
                                <Input
                                    id='cfg-features'
                                    className='font-mono text-sm'
                                    value={form.features_override}
                                    onChange={(e) => setField('features_override', e.target.value)}
                                />
                                <p className='text-muted-foreground text-xs'>
                                    {t('admin.spellConfigurations.form.featuresHint')}
                                </p>
                            </div>
                            {jsonFieldMeta.map((field) => (
                                <div key={field.key} className='space-y-2'>
                                    <Label htmlFor={`cfg-${field.key}`}>{field.label}</Label>
                                    <Textarea
                                        id={`cfg-${field.key}`}
                                        className='font-mono text-xs'
                                        rows={field.rows}
                                        value={form[field.key]}
                                        onChange={(e) => setField(field.key, e.target.value)}
                                        spellCheck={false}
                                    />
                                    {invalidJson.includes(field.key) ? (
                                        <p className='text-destructive text-xs'>
                                            {t('admin.spellConfigurations.form.jsonObjectError')}
                                        </p>
                                    ) : (
                                        <p className='text-muted-foreground text-xs'>{field.hint}</p>
                                    )}
                                </div>
                            ))}
                        </div>

                        <SheetFooter>
                            <div className='flex w-full flex-wrap justify-end gap-2'>
                                <Button
                                    type='button'
                                    variant='outline'
                                    onClick={() => openPreview(form, form.spell_ids[0])}
                                    disabled={invalidJson.length > 0}
                                    data-testid='preview-draft'
                                >
                                    <Eye className='mr-2 h-4 w-4' />
                                    {t('admin.spellConfigurations.preview.draft')}
                                </Button>
                                <Button type='submit' loading={saving} disabled={invalidJson.length > 0}>
                                    {form.id === null
                                        ? t('admin.spellConfigurations.form.submitCreate')
                                        : t('admin.spellConfigurations.form.submitUpdate')}
                                </Button>
                            </div>
                        </SheetFooter>
                    </form>
                </div>
            </Sheet>

            <Dialog open={previewOpen} onOpenChange={setPreviewOpen} className='sm:max-w-4xl'>
                <DialogHeader>
                    <DialogTitle>{t('admin.spellConfigurations.preview.title')}</DialogTitle>
                    <DialogDescription>
                        {previewDraft
                            ? t('admin.spellConfigurations.preview.draftDescription')
                            : t('admin.spellConfigurations.preview.description')}
                    </DialogDescription>
                </DialogHeader>
                <div className='max-h-[70vh] space-y-4 overflow-y-auto pr-1'>
                    <div className='grid gap-3 md:grid-cols-4'>
                        <HeadlessSelect
                            label={t('admin.spellConfigurations.preview.spell')}
                            value={previewTarget.spell_id}
                            onChange={(v) => setPreviewTarget((c) => ({ ...c, spell_id: Number(v) }))}
                            options={options.spells.map((s) => ({ id: s.id, name: s.name }))}
                        />
                        <HeadlessSelect
                            label={t('admin.spellConfigurations.preview.node')}
                            value={previewTarget.node_id}
                            onChange={(v) => setPreviewTarget((c) => ({ ...c, node_id: Number(v) }))}
                            options={[
                                { id: 0, name: t('admin.spellConfigurations.preview.anyNode') },
                                ...options.nodes.map((n) => ({ id: n.id, name: n.name })),
                            ]}
                        />
                        <HeadlessSelect
                            label={t('admin.spellConfigurations.preview.location')}
                            value={previewTarget.location_id}
                            onChange={(v) => setPreviewTarget((c) => ({ ...c, location_id: Number(v) }))}
                            options={[
                                { id: 0, name: t('admin.spellConfigurations.preview.anyLocation') },
                                ...options.locations.map((l) => ({ id: l.id, name: l.name })),
                            ]}
                            disabled={previewTarget.node_id > 0}
                        />
                        <div className='space-y-2'>
                            <Label htmlFor='preview-server'>{t('admin.spellConfigurations.preview.serverId')}</Label>
                            <Input
                                id='preview-server'
                                type='number'
                                min={1}
                                value={previewTarget.server_id}
                                onChange={(e) => setPreviewTarget((c) => ({ ...c, server_id: e.target.value }))}
                            />
                        </div>
                    </div>
                    <p className='text-muted-foreground text-xs'>{t('admin.spellConfigurations.preview.targetHint')}</p>

                    {previewResult && (
                        <div className='space-y-4' data-testid='preview-result'>
                            <div className='flex flex-wrap items-center gap-2 text-sm'>
                                <span className='font-medium'>{t('admin.spellConfigurations.preview.applied')}</span>
                                {previewResult.applied.length === 0 ? (
                                    <span className='text-muted-foreground'>
                                        {t('admin.spellConfigurations.preview.noneApplied')}
                                    </span>
                                ) : (
                                    previewResult.applied.map((a, index) => (
                                        <span
                                            key={`${a.uuid}-${index}`}
                                            className='border-primary/25 bg-primary/10 text-primary inline-flex h-6 items-center rounded-md border px-2 text-xs font-medium'
                                        >
                                            {index + 1}. {a.name}
                                        </span>
                                    ))
                                )}
                            </div>
                            <div className='border-border/60 overflow-hidden rounded-lg border'>
                                <div className='bg-muted/50 text-muted-foreground grid grid-cols-[140px_1fr_1fr] gap-3 px-3 py-2 text-xs font-semibold'>
                                    <span>{t('admin.spellConfigurations.preview.field')}</span>
                                    <span>{t('admin.spellConfigurations.preview.base')}</span>
                                    <span>{t('admin.spellConfigurations.preview.effective')}</span>
                                </div>
                                {previewRows.map((row) => {
                                    const base = show(previewResult.base[row.key]);
                                    const effective = show(previewResult.effective[row.key]);
                                    const changed = base !== effective;
                                    return (
                                        <div
                                            key={row.key}
                                            className='border-border/60 grid grid-cols-[140px_1fr_1fr] gap-3 border-t px-3 py-2 text-xs'
                                        >
                                            <span className='font-medium'>{row.label}</span>
                                            <pre className='text-muted-foreground max-h-48 overflow-auto font-mono break-all whitespace-pre-wrap'>
                                                {base}
                                            </pre>
                                            <pre
                                                className={
                                                    changed
                                                        ? 'max-h-48 overflow-auto rounded-md bg-emerald-500/10 px-1.5 font-mono break-all whitespace-pre-wrap text-emerald-700 dark:text-emerald-400'
                                                        : 'text-muted-foreground max-h-48 overflow-auto font-mono break-all whitespace-pre-wrap'
                                                }
                                            >
                                                {effective}
                                            </pre>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </div>
                <DialogFooter>
                    <Button variant='outline' onClick={() => setPreviewOpen(false)}>
                        {t('common.close')}
                    </Button>
                    <Button onClick={() => void runPreview()} loading={previewBusy} data-testid='run-preview'>
                        {t('admin.spellConfigurations.preview.run')}
                    </Button>
                </DialogFooter>
            </Dialog>

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('admin.spellConfigurations.deleteDialog.title')}
                description={t('admin.spellConfigurations.deleteDialog.description', { name: deleting?.name ?? '' })}
                confirmLabel={t('admin.spellConfigurations.delete')}
                cancelLabel={t('common.cancel')}
                onConfirm={handleDelete}
                loading={deleteBusy}
                destructive
            />
        </div>
    );
}
