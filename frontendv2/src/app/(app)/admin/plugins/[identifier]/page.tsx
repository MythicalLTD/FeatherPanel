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

import { use, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Link from 'next/link';
import axios from 'axios';
import { toast } from 'sonner';
import {
    Activity,
    ArrowLeft,
    CheckCircle2,
    Copy,
    EyeOff,
    Globe,
    Loader2,
    Package,
    Puzzle,
    RefreshCw,
    Save,
    Search,
    Settings,
    ShieldCheck,
    SlidersHorizontal,
    X,
} from 'lucide-react';
import { useTranslation } from '@/contexts/TranslationContext';
import { invalidatePluginRoutesCache } from '@/hooks/usePluginRoutes';
import { usePluginWidgets } from '@/hooks/usePluginWidgets';
import { PageHeader } from '@/components/featherui/PageHeader';
import { PageCard } from '@/components/featherui/PageCard';
import { Button } from '@/components/featherui/Button';
import { Input } from '@/components/featherui/Input';
import { Badge } from '@/components/ui/badge';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { getApiErrorMessage } from '@/lib/api-errors';
import { cn } from '@/lib/utils';
import { UnsavedChangesBar } from '@/components/featherui/UnsavedChangesBar';
import { useFormBaseline } from '@/hooks/useFormBaseline';

interface ConfigField {
    name: string;
    display_name: string;
    type: 'text' | 'textarea' | 'email' | 'url' | 'password' | 'secret' | 'number' | 'boolean' | 'file' | 'select';
    options?: Array<string | { value?: string; label?: string; id?: string; name?: string; display_name?: string }>;
    scope?: string;
    description: string;
    required?: boolean | string;
    default?: string | number | boolean | null;
    validation?: {
        regex?: string;
        min?: number;
        max?: number;
        type?: string;
        message?: string;
    };
}

function isFieldRequired(field: ConfigField): boolean {
    return field.required === true || field.required === 'true';
}

function isEmptySetting(value: string | undefined): boolean {
    return value === undefined || value === null || String(value).trim() === '';
}

interface Plugin {
    identifier: string;
    name?: string;
    version?: string;
    author?: string | string[];
    description?: string;
    website?: string;
    icon?: string;
    flags?: string[];
    target?: string;
    dependencies?: string[];
    requiredConfigs?: unknown[];
    loaded?: boolean;
    unmetDependencies?: string[];
    missingConfigs?: string[];
    configured?: boolean;
    enabled?: boolean;
    pendingMigrations?: string[];
    pendingMigrationCount?: number;
    cleanupTables?: string[];
}

interface PluginConfig {
    config: Plugin;
    plugin: Plugin;
    settings: Record<string, string>;
    configSchema?: ConfigField[];
    allowedOnlyOnSpells?: number[];
}

interface PluginVisibilityEntry {
    scope: 'sidebar' | 'widget' | 'public-page' | 'ui-pack' | 'ui-page' | 'ui-action';
    id: string;
    label: string;
    settingKey: string;
    hidden: boolean;
    meta?: Record<string, string>;
}

interface PluginVisibilityPayload {
    sidebar: PluginVisibilityEntry[];
    widgets: PluginVisibilityEntry[];
    publicPages: PluginVisibilityEntry[];
    uiPacks: PluginVisibilityEntry[];
}

interface SpellOption {
    id: number;
    name: string;
    description?: string;
    realm_id?: number;
    realm_name?: string;
}

function normalizeAuthor(author: string | string[] | undefined): string {
    return Array.isArray(author) ? author.join(', ') : author || '';
}

function updateVisibilityEntry(
    payload: PluginVisibilityPayload | null,
    settingKey: string,
    hidden: boolean,
): PluginVisibilityPayload | null {
    if (!payload) return payload;
    const update = (entries: PluginVisibilityEntry[]) =>
        entries.map((entry) => (entry.settingKey === settingKey ? { ...entry, hidden } : entry));
    return {
        sidebar: update(payload.sidebar),
        widgets: update(payload.widgets),
        publicPages: update(payload.publicPages),
        uiPacks: update(payload.uiPacks),
    };
}

const surfaceClass = 'fp-surface border';
const softPanelClass = 'border-border/35 bg-background/35';
const mutedPanelClass = 'border-border/30 bg-muted/20';

export default function PluginDetailPage({ params }: { params: Promise<{ identifier: string }> }) {
    const { identifier } = use(params);
    const decodedIdentifier = decodeURIComponent(identifier);
    const { t } = useTranslation();
    const tRef = useRef(t);
    tRef.current = t;
    const { fetchWidgets } = usePluginWidgets();

    const [loading, setLoading] = useState(true);
    const [config, setConfig] = useState<PluginConfig | null>(null);
    const [visibility, setVisibility] = useState<PluginVisibilityPayload | null>(null);
    const [savingSettings, setSavingSettings] = useState(false);
    const {
        dirty: settingsUnsaved,
        markClean: markSettingsClean,
        restore: restoreSettings,
    } = useFormBaseline(config?.settings ?? null);
    const [savingVisibilityKey, setSavingVisibilityKey] = useState<string | null>(null);
    const [selectedSpellIds, setSelectedSpellIds] = useState<Set<number>>(new Set());
    const [selectedSpellsDetails, setSelectedSpellsDetails] = useState<SpellOption[]>([]);
    const [spells, setSpells] = useState<SpellOption[]>([]);
    const [spellSearchQuery, setSpellSearchQuery] = useState('');
    const [spellsLoading, setSpellsLoading] = useState(false);
    const [savingSpellRestrictions, setSavingSpellRestrictions] = useState(false);
    const [resyncingAssets, setResyncingAssets] = useState(false);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});

    const loadSelectedSpellsDetails = useCallback(async (spellIds: number[]) => {
        const spellResponses = await Promise.all(
            spellIds.map((id) => axios.get(`/api/admin/spells/${id}`).catch(() => null)),
        );
        setSelectedSpellsDetails(
            spellResponses
                .filter((response) => response?.data?.success && response.data.data?.spell)
                .map((response) => ({
                    id: response!.data.data.spell.id,
                    name: response!.data.data.spell.name,
                    description: response!.data.data.spell.description,
                    realm_id: response!.data.data.spell.realm_id,
                    realm_name: response!.data.data.spell.realm_name,
                })),
        );
    }, []);

    const [togglingEnabled, setTogglingEnabled] = useState(false);
    const [runningMigrations, setRunningMigrations] = useState(false);
    const [diagnostics, setDiagnostics] = useState<{
        lastError?: { at?: string; source?: string; message?: string; event?: string; trace?: string } | null;
        logTail?: string[];
        pendingMigrationCount?: number;
        enabled?: boolean;
        autoDisabled?: boolean;
        autoDisabledReason?: string;
        failureCount?: number;
        quarantined?: boolean;
        safeMode?: boolean;
    } | null>(null);
    const [copyingDiagnostics, setCopyingDiagnostics] = useState(false);
    const [retryingPlugin, setRetryingPlugin] = useState(false);
    const [diagnosticsStatus, setDiagnosticsStatus] = useState<'loading' | 'ok' | 'error'>('loading');

    const loadPlugin = useCallback(async () => {
        setLoading(true);
        try {
            const [configResponse, visibilityResponse] = await Promise.all([
                axios.get(`/api/admin/plugins/${decodedIdentifier}/config`),
                axios.get(`/api/admin/plugins/${decodedIdentifier}/visibility`),
            ]);
            const apiData = configResponse.data.data;
            const configPlugin = apiData.config.plugin || apiData.config;
            const pluginData = apiData.plugin.plugin || apiData.plugin;
            const settings =
                apiData.settings && typeof apiData.settings === 'object' && !Array.isArray(apiData.settings)
                    ? apiData.settings
                    : {};

            setConfig({
                config: configPlugin,
                plugin: pluginData,
                settings,
                configSchema: apiData.configSchema || [],
                allowedOnlyOnSpells: apiData.allowedOnlyOnSpells || [],
            });
            markSettingsClean();
            setVisibility(visibilityResponse.data.data.visibility || null);

            const spellIds = Array.isArray(apiData.allowedOnlyOnSpells) ? apiData.allowedOnlyOnSpells : [];
            setSelectedSpellIds(new Set(spellIds));
            if (spellIds.length > 0) {
                await loadSelectedSpellsDetails(spellIds);
            } else {
                setSelectedSpellsDetails([]);
            }
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, tRef.current, 'admin.plugins.messages.config_load_failed'));
        } finally {
            setLoading(false);
        }
    }, [decodedIdentifier, loadSelectedSpellsDetails, markSettingsClean]);

    const fetchSpells = useCallback(async () => {
        setSpellsLoading(true);
        try {
            const response = await axios.get('/api/admin/spells', {
                params: { page: 1, limit: 50, search: spellSearchQuery.trim() || undefined },
            });
            setSpells(response.data.data.spells || []);
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'admin.plugins.messages.spells_load_failed'));
        } finally {
            setSpellsLoading(false);
        }
    }, [spellSearchQuery, t]);

    useEffect(() => {
        void loadPlugin();
    }, [loadPlugin]);

    const loadDiagnostics = useCallback(async () => {
        setDiagnosticsStatus('loading');
        try {
            const response = await axios.get(`/api/admin/plugins/${decodedIdentifier}/diagnostics`);
            setDiagnostics(response.data?.data ?? response.data ?? null);
            setDiagnosticsStatus('ok');
        } catch {
            setDiagnostics(null);
            setDiagnosticsStatus('error');
        }
    }, [decodedIdentifier]);

    useEffect(() => {
        void loadDiagnostics();
    }, [loadDiagnostics]);

    const copyDiagnostics = async () => {
        setCopyingDiagnostics(true);
        try {
            const response = await axios.get(`/api/admin/plugins/${decodedIdentifier}/diagnostics`);
            const payload = response.data?.data ?? response.data ?? {};
            setDiagnostics(payload);
            setDiagnosticsStatus('ok');
            await navigator.clipboard.writeText(JSON.stringify(payload, null, 2));
            toast.success(t('admin.plugins.detail.diagnostics_copied'));
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.plugins.detail.diagnostics_failed'));
        } finally {
            setCopyingDiagnostics(false);
        }
    };

    useEffect(() => {
        const timer = setTimeout(() => void fetchSpells(), spellSearchQuery ? 500 : 0);
        return () => clearTimeout(timer);
    }, [fetchSpells, spellSearchQuery]);

    const toggleEnabled = async (enabled: boolean) => {
        setTogglingEnabled(true);
        try {
            await axios.post(`/api/admin/plugins/${decodedIdentifier}/enabled`, { enabled });
            toast.success(
                enabled ? t('admin.plugins.messages.enabled_success') : t('admin.plugins.messages.disabled_success'),
            );
            await loadPlugin();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.plugins.messages.enable_failed'));
        } finally {
            setTogglingEnabled(false);
        }
    };

    const retryPlugin = async () => {
        setRetryingPlugin(true);
        try {
            await axios.post(`/api/admin/plugins/${decodedIdentifier}/retry`);
            toast.success(t('admin.plugins.messages.retry_success'));
            await loadPlugin();
            await loadDiagnostics();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.plugins.messages.retry_failed'));
        } finally {
            setRetryingPlugin(false);
        }
    };

    const runMigrations = async () => {
        setRunningMigrations(true);
        try {
            await axios.post(`/api/admin/plugins/${decodedIdentifier}/migrations/run`);
            toast.success(t('admin.plugins.messages.migrations_success'));
            await loadPlugin();
        } catch (error) {
            toast.error(getApiErrorMessage(error, t, 'admin.plugins.messages.migrations_failed'));
        } finally {
            setRunningMigrations(false);
        }
    };

    const allConfigFields = config?.configSchema || [];
    const configFields = allConfigFields.filter((field) => field.scope !== 'server');
    const hasServerScopedSettings = allConfigFields.some((field) => field.scope === 'server');
    const plugin = config?.plugin || config?.config;
    const author = normalizeAuthor(plugin?.author);
    const missingConfigs = plugin?.missingConfigs ?? [];
    const hasIssues = Boolean(
        plugin &&
        ((plugin.unmetDependencies?.length || 0) > 0 || (plugin.missingConfigs?.length || 0) > 0 || !plugin.loaded),
    );

    const visibilityGroups = useMemo(
        () =>
            visibility
                ? [
                      {
                          key: 'sidebar',
                          title: t('admin.plugins.drawers.config.visibility.groups.sidebar'),
                          entries: visibility.sidebar,
                      },
                      {
                          key: 'widgets',
                          title: t('admin.plugins.drawers.config.visibility.groups.widgets'),
                          entries: visibility.widgets,
                      },
                      {
                          key: 'publicPages',
                          title: t('admin.plugins.drawers.config.visibility.groups.public_pages'),
                          entries: visibility.publicPages,
                      },
                      {
                          key: 'uiPacks',
                          title: t('admin.plugins.drawers.config.visibility.groups.ui_packs'),
                          entries: visibility.uiPacks,
                      },
                  ]
                : [],
        [t, visibility],
    );
    const visibilityEntryCount = visibilityGroups.reduce((total, group) => total + group.entries.length, 0);
    const hiddenEntryCount = visibilityGroups.reduce(
        (total, group) => total + group.entries.filter((entry) => entry.hidden).length,
        0,
    );

    const saveAllSettings = async () => {
        if (!config) return;

        const missingRequired = configFields.filter(
            (field) => isFieldRequired(field) && isEmptySetting(config.settings[field.name]),
        );
        if (missingRequired.length > 0) {
            const errors: Record<string, string> = {};
            missingRequired.forEach((field) => {
                errors[field.name] = t('admin.plugins.drawers.config.required');
            });
            setFieldErrors(errors);
            toast.error(
                t('admin.plugins.messages.required_missing', {
                    fields: missingRequired.map((field) => field.display_name || field.name).join(', '),
                }),
            );
            return;
        }

        setFieldErrors({});
        setSavingSettings(true);
        try {
            await Promise.all(
                Object.entries(config.settings).map(([key, value]) =>
                    axios.post(`/api/admin/plugins/${decodedIdentifier}/settings/set`, { key, value }),
                ),
            );
            toast.success(t('admin.plugins.messages.save_success'));
            await loadPlugin();
        } catch (error) {
            console.error(error);
            const message = getApiErrorMessage(error, t, 'admin.plugins.messages.save_failed');
            const failedKey = axios.isAxiosError(error) ? error.response?.data?.data?.key : undefined;
            if (typeof failedKey === 'string' && failedKey !== '') {
                setFieldErrors({ [failedKey]: message });
            }
            toast.error(message);
        } finally {
            setSavingSettings(false);
        }
    };

    const toggleVisibility = async (entry: PluginVisibilityEntry, hidden: boolean) => {
        setSavingVisibilityKey(entry.settingKey);
        setVisibility((prev) => updateVisibilityEntry(prev, entry.settingKey, hidden));
        try {
            await axios.post(`/api/admin/plugins/${decodedIdentifier}/settings/set`, {
                key: entry.settingKey,
                value: hidden ? 'true' : 'false',
            });
            invalidatePluginRoutesCache();
            await fetchWidgets(undefined, true);
            toast.success(t('admin.plugins.messages.visibility_saved'));
        } catch (error) {
            console.error(error);
            setVisibility((prev) => updateVisibilityEntry(prev, entry.settingKey, entry.hidden));
            toast.error(getApiErrorMessage(error, t, 'admin.plugins.messages.visibility_save_failed'));
        } finally {
            setSavingVisibilityKey(null);
        }
    };

    const saveSpellRestrictions = async () => {
        setSavingSpellRestrictions(true);
        try {
            await axios.post(`/api/admin/plugins/${decodedIdentifier}/spell-restrictions`, {
                allowedOnlyOnSpells: Array.from(selectedSpellIds),
            });
            invalidatePluginRoutesCache();
            toast.success(t('admin.plugins.messages.spell_restrictions_saved'));
            await loadPlugin();
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'admin.plugins.messages.spell_restrictions_save_failed'));
        } finally {
            setSavingSpellRestrictions(false);
        }
    };

    const resyncAssets = async () => {
        setResyncingAssets(true);
        try {
            await axios.post(`/api/admin/plugins/${decodedIdentifier}/resync-symlinks`);
            toast.success(t('admin.plugins.messages.assets_resynced'));
        } catch (error) {
            console.error(error);
            toast.error(getApiErrorMessage(error, t, 'admin.plugins.messages.assets_resync_failed'));
        } finally {
            setResyncingAssets(false);
        }
    };

    const spellsByRealm = useMemo(() => {
        const groups = new Map<string, SpellOption[]>();
        spells.forEach((spell) => {
            const realm = spell.realm_name || t('admin.plugins.detail.spells.no_realm');
            groups.set(realm, [...(groups.get(realm) || []), spell]);
        });
        return Array.from(groups.entries()).sort(([a], [b]) => a.localeCompare(b));
    }, [spells, t]);

    const toggleSpell = (spell: SpellOption) => {
        const next = new Set(selectedSpellIds);
        if (next.has(spell.id)) {
            next.delete(spell.id);
            setSelectedSpellsDetails((prev) => prev.filter((item) => item.id !== spell.id));
        } else {
            next.add(spell.id);
            setSelectedSpellsDetails((prev) => (prev.some((item) => item.id === spell.id) ? prev : [...prev, spell]));
        }
        setSelectedSpellIds(next);
    };

    if (loading) {
        return (
            <div className='text-muted-foreground flex items-center gap-2 py-16 text-sm'>
                <Loader2 className='h-4 w-4 animate-spin' />
                {t('admin.plugins.drawers.config.loading')}
            </div>
        );
    }

    if (!plugin || !config) {
        return (
            <div className='space-y-4'>
                <Button variant='outline' asChild>
                    <Link href='/admin/plugins'>
                        <ArrowLeft className='mr-2 h-4 w-4' />
                        {t('admin.plugins.detail.back')}
                    </Link>
                </Button>
                <PageCard title={t('admin.plugins.detail.not_found')} icon={Puzzle}>
                    <p className='text-muted-foreground text-sm'>{decodedIdentifier}</p>
                </PageCard>
            </div>
        );
    }

    return (
        <div className='space-y-6'>
            <PageHeader
                title={plugin.name || decodedIdentifier}
                description={plugin.description || t('admin.plugins.grid.no_description')}
                icon={Puzzle}
                actions={
                    <div className='flex flex-wrap gap-2'>
                        <Button size='sm' variant='outline' asChild>
                            <Link href='/admin/plugins'>
                                <ArrowLeft className='mr-2 h-4 w-4' />
                                {t('admin.plugins.detail.back')}
                            </Link>
                        </Button>
                        <Button size='sm' variant='outline' onClick={() => void loadPlugin()}>
                            <RefreshCw className='mr-2 h-4 w-4' />
                            {t('admin.plugins.actions.refresh')}
                        </Button>
                        <Button size='sm' variant='outline' onClick={resyncAssets} disabled={resyncingAssets}>
                            {resyncingAssets ? (
                                <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                            ) : (
                                <Package className='mr-2 h-4 w-4' />
                            )}
                            {t('admin.plugins.detail.actions.resync_assets')}
                        </Button>
                    </div>
                }
            />

            <div className='grid gap-3 sm:grid-cols-2 xl:grid-cols-4'>
                <div className={cn('rounded-lg border px-4 py-3', surfaceClass)}>
                    <p className='text-muted-foreground text-xs'>{t('admin.plugins.grid.version')}</p>
                    <p className='mt-1 text-sm font-medium'>v{plugin.version || '?'}</p>
                </div>
                <div className={cn('rounded-lg border px-4 py-3', surfaceClass)}>
                    <p className='text-muted-foreground text-xs'>{t('admin.plugins.grid.author')}</p>
                    <p className='mt-1 truncate text-sm font-medium'>
                        {author || t('admin.plugins.grid.author_unknown')}
                    </p>
                </div>
                <div className={cn('rounded-lg border px-4 py-3', surfaceClass)}>
                    <p className='text-muted-foreground text-xs'>{t('admin.plugins.detail.status')}</p>
                    <div className='mt-1 flex items-center justify-between gap-3'>
                        <p className='inline-flex items-center gap-1.5 text-sm font-medium'>
                            {diagnostics?.autoDisabled || plugin.enabled === false ? (
                                diagnostics?.autoDisabled ? (
                                    t('admin.plugins.grid.auto_disabled')
                                ) : (
                                    t('admin.plugins.grid.disabled')
                                )
                            ) : plugin.loaded ? (
                                <>
                                    <CheckCircle2 className='h-4 w-4 text-emerald-500' />
                                    {t('admin.plugins.detail.loaded')}
                                </>
                            ) : (
                                <>
                                    <X className='h-4 w-4 text-amber-500' />
                                    {t('admin.plugins.grid.not_loaded')}
                                </>
                            )}
                        </p>
                        <Switch
                            checked={plugin.enabled !== false}
                            disabled={togglingEnabled}
                            onCheckedChange={(checked) => void toggleEnabled(checked)}
                            aria-label={t('admin.plugins.actions.toggle_enabled')}
                            data-testid={`plugin-enabled-${plugin.identifier}`}
                        />
                    </div>
                </div>
                <div className={cn('rounded-lg border px-4 py-3', surfaceClass)}>
                    <p className='text-muted-foreground text-xs'>
                        {t('admin.plugins.drawers.config.visibility.title')}
                    </p>
                    <p className='mt-1 text-sm font-medium'>
                        {hiddenEntryCount}/{visibilityEntryCount} {t('admin.plugins.detail.hidden')}
                    </p>
                </div>
            </div>

            {(plugin.pendingMigrationCount ?? plugin.pendingMigrations?.length ?? 0) > 0 ? (
                <div
                    className='flex flex-col gap-3 rounded-lg border px-4 py-3 sm:flex-row sm:items-center sm:justify-between'
                    data-testid='plugin-pending-migrations-banner'
                >
                    <div>
                        <p className='text-sm font-medium'>{t('admin.plugins.detail.pending_migrations_title')}</p>
                        <p className='text-muted-foreground text-xs'>
                            {t('admin.plugins.detail.pending_migrations_description', {
                                count: String(plugin.pendingMigrationCount ?? plugin.pendingMigrations?.length ?? 0),
                            })}
                        </p>
                    </div>
                    <Button
                        size='sm'
                        variant='outline'
                        disabled={runningMigrations}
                        onClick={() => void runMigrations()}
                        data-testid={`plugin-run-migrations-${plugin.identifier}`}
                    >
                        {runningMigrations ? <Loader2 className='mr-2 h-4 w-4 animate-spin' /> : null}
                        {t('admin.plugins.actions.run_migrations')}
                    </Button>
                </div>
            ) : null}

            <Tabs defaultValue='overview' className='space-y-6'>
                <TabsList className='fp-surface flex h-auto w-full flex-wrap justify-start gap-1 rounded-lg border p-1'>
                    <TabsTrigger value='overview'>{t('admin.plugins.detail.tabs.overview')}</TabsTrigger>
                    <TabsTrigger value='settings'>{t('admin.plugins.detail.tabs.settings')}</TabsTrigger>
                    <TabsTrigger value='visibility'>{t('admin.plugins.detail.tabs.visibility')}</TabsTrigger>
                    <TabsTrigger value='spells'>{t('admin.plugins.detail.tabs.spells')}</TabsTrigger>
                    <TabsTrigger value='actions'>{t('admin.plugins.detail.tabs.actions')}</TabsTrigger>
                    <TabsTrigger value='health'>{t('admin.plugins.detail.tabs.health')}</TabsTrigger>
                </TabsList>

                <TabsContent value='overview'>
                    <PageCard
                        title={t('admin.plugins.detail.tabs.overview')}
                        icon={ShieldCheck}
                        className='fp-surface rounded-lg border p-6'
                    >
                        <div className='grid gap-5 lg:grid-cols-[minmax(0,1fr)_320px]'>
                            <div className='space-y-4'>
                                <div>
                                    <p className='text-muted-foreground text-xs'>
                                        {t('admin.plugins.detail.identifier')}
                                    </p>
                                    <p className='mt-1 font-mono text-sm break-all'>{decodedIdentifier}</p>
                                </div>
                                {plugin.target ? (
                                    <div>
                                        <p className='text-muted-foreground text-xs'>
                                            {t('admin.plugins.detail.target')}
                                        </p>
                                        <p className='mt-1 text-sm'>{plugin.target}</p>
                                    </div>
                                ) : null}
                                {plugin.website ? (
                                    <Button variant='outline' size='sm' asChild>
                                        <a href={plugin.website} target='_blank' rel='noreferrer'>
                                            <Globe className='mr-2 h-4 w-4' />
                                            {t('admin.plugins.grid.visit_action')}
                                        </a>
                                    </Button>
                                ) : null}
                            </div>
                            <div className='space-y-3'>
                                <InfoList
                                    title={t('admin.plugins.detail.dependencies')}
                                    items={plugin.dependencies || []}
                                    empty='-'
                                />
                                <InfoList
                                    title={t('admin.plugins.detail.flags')}
                                    items={plugin.flags || []}
                                    empty='-'
                                />
                            </div>
                        </div>
                        {hasIssues ? (
                            <div className='mt-6 rounded-lg border border-amber-500/25 bg-amber-500/[0.06] p-4'>
                                <p className='text-sm font-medium text-amber-700 dark:text-amber-400'>
                                    {t('admin.plugins.detail.attention')}
                                </p>
                                <div className='mt-3 flex flex-wrap gap-2'>
                                    {plugin.unmetDependencies?.map((dep) => (
                                        <Badge key={dep} variant='outline'>
                                            {t('admin.plugins.grid.missing_badge', { dep })}
                                        </Badge>
                                    ))}
                                    {plugin.missingConfigs?.map((cfg) => (
                                        <Badge key={String(cfg)} variant='outline'>
                                            {t('admin.plugins.grid.config_badge', { cfg: String(cfg) })}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                        ) : null}
                    </PageCard>
                </TabsContent>

                <TabsContent value='settings'>
                    <PageCard
                        title={t('admin.plugins.drawers.config.settings_title')}
                        description={t('admin.plugins.detail.settings_description')}
                        icon={Settings}
                        className='fp-surface rounded-lg border p-6'
                        action={
                            configFields.length > 0 ? (
                                <Button
                                    size='sm'
                                    onClick={saveAllSettings}
                                    disabled={savingSettings}
                                    data-fp-save-shortcut
                                >
                                    {savingSettings ? (
                                        <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                    ) : (
                                        <Save className='mr-2 h-4 w-4' />
                                    )}
                                    {t('admin.plugins.actions.save_settings')}
                                </Button>
                            ) : null
                        }
                    >
                        {missingConfigs.length > 0 ? (
                            <div
                                role='alert'
                                className='mb-5 rounded-lg border border-amber-500/25 bg-amber-500/[0.06] p-4'
                            >
                                <p className='text-sm font-medium text-amber-700 dark:text-amber-400'>
                                    {t('admin.plugins.detail.not_configured_title')}
                                </p>
                                <p className='text-muted-foreground mt-1 text-sm'>
                                    {t('admin.plugins.detail.not_configured_description', {
                                        fields: missingConfigs.map(String).join(', '),
                                    })}
                                </p>
                            </div>
                        ) : null}
                        {hasServerScopedSettings ? (
                            <p className='text-muted-foreground text-sm'>
                                {t('admin.plugins.detail.server_scope_note')}
                            </p>
                        ) : null}
                        {configFields.length === 0 ? (
                            <div className='border-border/30 bg-muted/15 text-muted-foreground rounded-lg border border-dashed py-12 text-center text-sm'>
                                {t('admin.plugins.drawers.config.no_schema')}
                            </div>
                        ) : (
                            <div className='grid gap-5 lg:grid-cols-2'>
                                {configFields.map((field) => (
                                    <div key={field.name} className='space-y-2'>
                                        <div className='flex items-center justify-between gap-3'>
                                            <label className='text-sm font-medium'>{field.display_name}</label>
                                            {isFieldRequired(field) ? (
                                                <Badge variant='secondary'>
                                                    {t('admin.plugins.drawers.config.required')}
                                                </Badge>
                                            ) : null}
                                        </div>
                                        {field.type === 'boolean' ? (
                                            <label
                                                className={cn(
                                                    'flex items-center gap-3 rounded-lg border p-3',
                                                    mutedPanelClass,
                                                )}
                                            >
                                                <input
                                                    type='checkbox'
                                                    checked={config.settings[field.name] === 'true'}
                                                    onChange={(event) =>
                                                        setConfig((prev) =>
                                                            prev
                                                                ? {
                                                                      ...prev,
                                                                      settings: {
                                                                          ...prev.settings,
                                                                          [field.name]: event.currentTarget.checked
                                                                              ? 'true'
                                                                              : 'false',
                                                                      },
                                                                  }
                                                                : prev,
                                                        )
                                                    }
                                                    className='h-4 w-4'
                                                />
                                                <span className='text-sm'>
                                                    {field.description || field.display_name}
                                                </span>
                                            </label>
                                        ) : field.type === 'select' ? (
                                            <select
                                                className='border-input bg-background ring-offset-background focus-visible:ring-ring flex h-10 w-full rounded-md border px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-none'
                                                value={config.settings[field.name] || ''}
                                                required={isFieldRequired(field)}
                                                data-testid={`plugin-setting-select-${field.name}`}
                                                onChange={(event) => {
                                                    const nextValue = event.target.value;
                                                    setFieldErrors((prev) => {
                                                        if (!prev[field.name]) return prev;
                                                        const next = { ...prev };
                                                        delete next[field.name];
                                                        return next;
                                                    });
                                                    setConfig((prev) =>
                                                        prev
                                                            ? {
                                                                  ...prev,
                                                                  settings: {
                                                                      ...prev.settings,
                                                                      [field.name]: nextValue,
                                                                  },
                                                              }
                                                            : prev,
                                                    );
                                                }}
                                            >
                                                <option value=''></option>
                                                {(field.options || []).map((option) => {
                                                    const value =
                                                        typeof option === 'string'
                                                            ? option
                                                            : String(option.value ?? option.id ?? option.name ?? '');
                                                    const label =
                                                        typeof option === 'string'
                                                            ? option
                                                            : String(option.label ?? option.display_name ?? value);
                                                    return (
                                                        <option key={value} value={value}>
                                                            {label}
                                                        </option>
                                                    );
                                                })}
                                            </select>
                                        ) : (
                                            <Input
                                                type={
                                                    field.type === 'password' || field.type === 'secret'
                                                        ? 'password'
                                                        : field.type === 'number'
                                                          ? 'number'
                                                          : 'text'
                                                }
                                                data-testid={
                                                    field.type === 'password' || field.type === 'secret'
                                                        ? `plugin-setting-secret-${field.name}`
                                                        : undefined
                                                }
                                                value={config.settings[field.name] || ''}
                                                placeholder={
                                                    field.default !== undefined && field.default !== null
                                                        ? String(field.default)
                                                        : undefined
                                                }
                                                required={isFieldRequired(field)}
                                                error={fieldErrors[field.name]}
                                                onChange={(event) => {
                                                    const nextValue = event.target.value;
                                                    setFieldErrors((prev) => {
                                                        if (!prev[field.name]) return prev;
                                                        const next = { ...prev };
                                                        delete next[field.name];
                                                        return next;
                                                    });
                                                    setConfig((prev) =>
                                                        prev
                                                            ? {
                                                                  ...prev,
                                                                  settings: {
                                                                      ...prev.settings,
                                                                      [field.name]: nextValue,
                                                                  },
                                                              }
                                                            : prev,
                                                    );
                                                }}
                                            />
                                        )}
                                        {field.type === 'boolean' && fieldErrors[field.name] ? (
                                            <p className='text-destructive text-xs'>{fieldErrors[field.name]}</p>
                                        ) : null}
                                        {field.description && field.type !== 'boolean' ? (
                                            <p className='text-muted-foreground text-xs'>{field.description}</p>
                                        ) : null}
                                    </div>
                                ))}
                            </div>
                        )}
                    </PageCard>
                </TabsContent>

                <TabsContent value='visibility'>
                    <PageCard
                        title={t('admin.plugins.drawers.config.visibility.title')}
                        description={t('admin.plugins.drawers.config.visibility.description')}
                        icon={EyeOff}
                        className='fp-surface rounded-lg border p-6'
                    >
                        {visibilityEntryCount === 0 ? (
                            <div className='border-border/30 bg-muted/15 text-muted-foreground rounded-lg border border-dashed py-12 text-center text-sm'>
                                {t('admin.plugins.drawers.config.visibility.empty')}
                            </div>
                        ) : (
                            <div className='grid gap-5 xl:grid-cols-2'>
                                {visibilityGroups
                                    .filter((group) => group.entries.length > 0)
                                    .map((group) => (
                                        <div key={group.key} className='space-y-2'>
                                            <div className='flex items-center justify-between'>
                                                <h3 className='text-sm font-medium'>{group.title}</h3>
                                                <Badge variant='outline'>{group.entries.length}</Badge>
                                            </div>
                                            <div
                                                className={cn(
                                                    'divide-border/40 divide-y overflow-hidden rounded-lg border',
                                                    softPanelClass,
                                                )}
                                            >
                                                {group.entries.map((entry) => (
                                                    <VisibilityRow
                                                        key={entry.settingKey}
                                                        entry={entry}
                                                        saving={savingVisibilityKey === entry.settingKey}
                                                        hiddenLabel={t(
                                                            'admin.plugins.drawers.config.visibility.hidden_badge',
                                                        )}
                                                        onToggle={(hidden) => void toggleVisibility(entry, hidden)}
                                                    />
                                                ))}
                                            </div>
                                        </div>
                                    ))}
                            </div>
                        )}
                    </PageCard>
                </TabsContent>

                <TabsContent value='spells'>
                    <PageCard
                        title={t('admin.plugins.drawers.config.spell_restrictions.title')}
                        description={t('admin.plugins.drawers.config.spell_restrictions.description')}
                        icon={SlidersHorizontal}
                        className='fp-surface rounded-lg border p-6'
                        action={
                            <Button
                                size='sm'
                                onClick={saveSpellRestrictions}
                                disabled={savingSpellRestrictions}
                                data-fp-save-shortcut
                            >
                                {savingSpellRestrictions ? (
                                    <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                ) : (
                                    <Save className='mr-2 h-4 w-4' />
                                )}
                                {t('admin.plugins.drawers.config.spell_restrictions.save')}
                            </Button>
                        }
                    >
                        {selectedSpellsDetails.length > 0 ? (
                            <div className='mb-5 flex flex-wrap gap-2'>
                                {selectedSpellsDetails.map((spell) => (
                                    <Badge
                                        key={spell.id}
                                        variant='secondary'
                                        className='bg-primary/10 text-primary border-primary/20 gap-1.5'
                                    >
                                        <span className='text-primary/70'>
                                            {spell.realm_name || t('admin.plugins.detail.spells.no_realm')}
                                        </span>
                                        <span>{spell.name}</span>
                                        <button onClick={() => toggleSpell(spell)}>
                                            <X className='h-3 w-3' />
                                        </button>
                                    </Badge>
                                ))}
                            </div>
                        ) : null}
                        <div className='relative mb-4'>
                            <Search className='text-muted-foreground absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2' />
                            <Input
                                value={spellSearchQuery}
                                onChange={(event) => setSpellSearchQuery(event.target.value)}
                                placeholder={t('admin.plugins.drawers.config.spell_restrictions.search_placeholder')}
                                className='pl-9'
                            />
                        </div>
                        <div
                            className={cn(
                                'divide-border/40 divide-y overflow-hidden rounded-lg border',
                                softPanelClass,
                            )}
                        >
                            {spellsLoading ? (
                                <div className='text-muted-foreground flex items-center justify-center gap-2 py-10 text-sm'>
                                    <Loader2 className='h-4 w-4 animate-spin' />
                                    {t('admin.plugins.drawers.config.spell_restrictions.loading')}
                                </div>
                            ) : spells.length === 0 ? (
                                <div className='text-muted-foreground py-10 text-center text-sm'>
                                    {t('admin.plugins.drawers.config.spell_restrictions.no_spells')}
                                </div>
                            ) : (
                                spellsByRealm.map(([realm, realmSpells]) => (
                                    <div key={realm} className='bg-background/20'>
                                        <div className='border-border/30 bg-muted/20 flex items-center justify-between border-b px-3 py-2'>
                                            <span className='text-muted-foreground text-xs font-medium tracking-wide uppercase'>
                                                {realm}
                                            </span>
                                            <Badge
                                                variant='outline'
                                                className='border-border/40 bg-background/40 text-[10px]'
                                            >
                                                {realmSpells.length}
                                            </Badge>
                                        </div>
                                        <div className='divide-border/30 divide-y'>
                                            {realmSpells.map((spell) => {
                                                const selected = selectedSpellIds.has(spell.id);
                                                return (
                                                    <button
                                                        key={spell.id}
                                                        type='button'
                                                        onClick={() => toggleSpell(spell)}
                                                        className={cn(
                                                            'flex w-full items-start justify-between gap-4 p-3 text-left transition-colors',
                                                            selected ? 'bg-primary/10' : 'hover:bg-muted/30',
                                                        )}
                                                    >
                                                        <span className='min-w-0'>
                                                            <span className='block text-sm font-medium'>
                                                                {spell.name}
                                                            </span>
                                                            {spell.description ? (
                                                                <span className='text-muted-foreground mt-1 line-clamp-2 block text-xs'>
                                                                    {spell.description}
                                                                </span>
                                                            ) : null}
                                                        </span>
                                                        <input
                                                            type='checkbox'
                                                            readOnly
                                                            checked={selected}
                                                            className='accent-primary mt-0.5 h-4 w-4'
                                                        />
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>
                                ))
                            )}
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='actions'>
                    <PageCard
                        title={t('admin.plugins.detail.tabs.actions')}
                        icon={Package}
                        className='fp-surface rounded-lg border p-6'
                    >
                        <div className='grid gap-3 sm:grid-cols-2 xl:grid-cols-3'>
                            <Button variant='outline' onClick={() => void loadPlugin()}>
                                <RefreshCw className='mr-2 h-4 w-4' />
                                {t('admin.plugins.actions.refresh')}
                            </Button>
                            <Button variant='outline' onClick={resyncAssets} disabled={resyncingAssets}>
                                <Package className='mr-2 h-4 w-4' />
                                {t('admin.plugins.detail.actions.resync_assets')}
                            </Button>
                            <Button
                                variant='outline'
                                onClick={() => void runMigrations()}
                                disabled={runningMigrations}
                                data-testid={`plugin-run-migrations-action-${decodedIdentifier}`}
                            >
                                {t('admin.plugins.actions.run_migrations')}
                            </Button>
                        </div>
                    </PageCard>
                </TabsContent>

                <TabsContent value='health'>
                    <PageCard
                        title={t('admin.plugins.detail.health_title')}
                        icon={Activity}
                        className='fp-surface rounded-lg border p-6'
                    >
                        <div className='space-y-4' data-testid='plugin-health-panel'>
                            <div className='flex flex-wrap items-center justify-between gap-3'>
                                <p className='text-muted-foreground text-sm'>
                                    {diagnosticsStatus === 'error'
                                        ? t('admin.plugins.detail.health_unavailable')
                                        : diagnostics?.lastError?.message
                                          ? t('admin.plugins.detail.last_error')
                                          : t('admin.plugins.detail.health_ok')}
                                </p>
                                {diagnosticsStatus === 'error' ? (
                                    <Button
                                        size='sm'
                                        variant='outline'
                                        onClick={() => void loadDiagnostics()}
                                        data-testid='plugin-health-retry'
                                    >
                                        {t('admin.plugins.detail.health_retry')}
                                    </Button>
                                ) : null}
                                {diagnostics?.autoDisabled || diagnostics?.quarantined ? (
                                    <Button
                                        size='sm'
                                        variant='outline'
                                        onClick={() => void retryPlugin()}
                                        disabled={retryingPlugin}
                                        data-testid='plugin-retry'
                                    >
                                        {retryingPlugin ? <Loader2 className='mr-2 h-4 w-4 animate-spin' /> : null}
                                        {t('admin.plugins.detail.retry_plugin')}
                                    </Button>
                                ) : null}
                                <Button
                                    size='sm'
                                    variant='outline'
                                    onClick={() => void copyDiagnostics()}
                                    disabled={copyingDiagnostics || diagnosticsStatus !== 'ok'}
                                    data-testid='plugin-copy-diagnostics'
                                >
                                    {copyingDiagnostics ? (
                                        <Loader2 className='mr-2 h-4 w-4 animate-spin' />
                                    ) : (
                                        <Copy className='mr-2 h-4 w-4' />
                                    )}
                                    {t('admin.plugins.detail.copy_diagnostics')}
                                </Button>
                            </div>
                            {diagnostics?.autoDisabled ? (
                                <div
                                    className='border-border bg-muted/40 rounded-lg border p-3 text-sm'
                                    data-testid='plugin-auto-disabled-reason'
                                >
                                    <p className='text-foreground font-medium'>
                                        {t('admin.plugins.detail.auto_disabled_title')}
                                    </p>
                                    {diagnostics.autoDisabledReason ? (
                                        <p className='text-muted-foreground mt-1'>
                                            {t('admin.plugins.detail.auto_disabled_reason', {
                                                reason: diagnostics.autoDisabledReason,
                                            })}
                                        </p>
                                    ) : null}
                                </div>
                            ) : null}
                            {diagnostics?.lastError?.message ? (
                                <pre
                                    className='bg-muted/40 overflow-x-auto rounded-lg border p-3 text-xs leading-5'
                                    data-testid='plugin-last-error'
                                >
                                    {[
                                        diagnostics.lastError.source,
                                        diagnostics.lastError.event,
                                        diagnostics.lastError.at,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                    {'\n'}
                                    {diagnostics.lastError.message}
                                    {diagnostics.lastError.trace ? (
                                        <>
                                            {'\n\n'}
                                            {t('admin.plugins.detail.stack_trace')}
                                            {'\n'}
                                            {diagnostics.lastError.trace}
                                        </>
                                    ) : null}
                                </pre>
                            ) : null}
                            <div>
                                <p className='mb-2 text-sm font-medium'>{t('admin.plugins.detail.logs_title')}</p>
                                {diagnostics?.logTail && diagnostics.logTail.length > 0 ? (
                                    <pre className='bg-muted/40 max-h-80 overflow-auto rounded-lg border p-3 text-xs leading-5'>
                                        {diagnostics.logTail.join('\n')}
                                    </pre>
                                ) : (
                                    <p className='text-muted-foreground text-sm'>
                                        {t('admin.plugins.detail.logs_empty')}
                                    </p>
                                )}
                            </div>
                        </div>
                    </PageCard>
                </TabsContent>
            </Tabs>

            <UnsavedChangesBar
                dirty={settingsUnsaved}
                saving={savingSettings}
                onSave={() => void saveAllSettings()}
                onDiscard={() => {
                    const saved = restoreSettings();
                    if (saved) setConfig((prev) => (prev ? { ...prev, settings: saved } : prev));
                }}
            />
        </div>
    );
}

function InfoList({ title, items, empty }: { title: string; items: string[]; empty: string }) {
    return (
        <div>
            <p className='text-muted-foreground text-xs'>{title}</p>
            <div className='mt-2 flex flex-wrap gap-1.5'>
                {items.length > 0 ? (
                    items.map((item) => (
                        <Badge key={item} variant='secondary' className='bg-muted/50 text-foreground/80'>
                            {item}
                        </Badge>
                    ))
                ) : (
                    <span className='text-sm'>{empty}</span>
                )}
            </div>
        </div>
    );
}

function VisibilityRow({
    entry,
    saving,
    hiddenLabel,
    onToggle,
}: {
    entry: PluginVisibilityEntry;
    saving: boolean;
    hiddenLabel: string;
    onToggle: (hidden: boolean) => void;
}) {
    return (
        <label className='hover:bg-muted/30 flex cursor-pointer items-start gap-3 p-3 transition-colors'>
            <input
                type='checkbox'
                checked={entry.hidden}
                disabled={saving}
                onChange={(event) => onToggle(event.currentTarget.checked)}
                className='accent-primary mt-0.5 h-4 w-4'
            />
            <span className='min-w-0 flex-1'>
                <span className='flex min-w-0 items-center gap-2'>
                    <span className='truncate text-sm font-medium'>{entry.label}</span>
                    {entry.hidden ? (
                        <Badge variant='secondary' className='bg-primary/10 text-primary border-primary/20 text-[10px]'>
                            {hiddenLabel}
                        </Badge>
                    ) : null}
                </span>
                <span className='text-muted-foreground mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs'>
                    {entry.meta?.section ? <span>{entry.meta.section}</span> : null}
                    {entry.meta?.page ? <span>{entry.meta.page}</span> : null}
                    {entry.meta?.location ? <span>{entry.meta.location}</span> : null}
                    {entry.meta?.path ? <span>{entry.meta.path}</span> : null}
                    {entry.meta?.match ? <span>{entry.meta.match}</span> : null}
                    {entry.meta?.slot ? <span>{entry.meta.slot}</span> : null}
                </span>
            </span>
            {saving ? <Loader2 className='text-muted-foreground mt-0.5 h-4 w-4 animate-spin' /> : null}
        </label>
    );
}
